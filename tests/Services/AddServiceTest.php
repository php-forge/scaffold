<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Services\{AddService, ContributionRecord, RootManifest, SyncService};
use PHPForge\Scaffold\Tests\Provider\AddServiceProvider;
use PHPForge\Scaffold\Tests\Support\{
    BufferedOutputWriter,
    ExpectedSummary,
    Fixture,
    InspectionProject,
    PhpMessageHelper,
    TempDirectoryTrait,
};
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Data\DataSet;
use Testo\Test;

use function file_get_contents;
use function is_array;
use function is_file;
use function json_decode;
use function json_encode;
use function mkdir;
use function rmdir;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strstr;
use function substr_count;

/**
 * Unit tests for {@see AddService} adding an installed provider to the root `composer.json` and syncing the project.
 *
 * {@see AddServiceProvider} for test case data providers.
 */
#[Test]
#[Covers(AddService::class)]
#[Covers(RootManifest::class)]
#[Covers(ContributionRecord::class)]
final class AddServiceTest
{
    use TempDirectoryTrait;

    /**
     * Diff between {@see self::ROOT} and {@see self::ROOT_WITH_LAYER}.
     */
    private const string DIFF = "--- a/composer.json\n+++ b/composer.json\n@@ -2,17 +2,26 @@\n"
        . "   \"name\": \"acme/app\",\n   \"config\": {\n     \"allow-plugins\": {\n-      \"y/known\": true\n"
        . "+      \"y/known\": true,\n+      \"x/plugin\": true,\n+      \"z/off\": false\n     }\n   },\n"
        . "   \"scripts\": {\n-    \"build\": \"mine\"\n+    \"build\": \"mine\",\n+    \"test\": \"phpunit\"\n   },\n"
        . "   \"extra\": {\n     \"scaffold\": {\n       \"allowed-packages\": [\n-        \"p/base\"\n"
        . "+        \"p/base\",\n+        \"p/layer\"\n       ]\n     }\n+  },\n+  \"autoload\": {\n+    \"psr-4\": {\n"
        . "+      \"app\\\\\": \"src/\"\n+    }\n   }\n }";

    /**
     * Fixture with the root `composer.json` that allows `p/base`, already lists one plugin and declares its own
     * `build` script.
     */
    private const string ROOT = 'add-service/root.json';

    /**
     * Fixture with the root `composer.json` after `p/layer` is added to {@see self::ROOT}.
     */
    private const string ROOT_WITH_LAYER = 'add-service/root-with-layer.json';

    /**
     * Ensures a project without `extra.scaffold` gets it, that a contributed list is merged into the list the project
     * has, and that a contribution is not announced as a plugin when the project decides plugins with a single value
     * or the provider turns the plugin off.
     */
    public function addCreatesTheScaffoldSectionAndAnnouncesOnlyPluginsThatWouldBeAllowed(): void
    {
        $project = $this->project()
            ->file(
                'composer.json',
                <<<JSON
                {
                    "config": {"allow-plugins": false},
                    "scripts": {"lint": ["own"]},
                    "extra": {}
                }

                JSON,
            )
            ->provider(
                'p/solo',
                ['s.txt' => "s\n"],
                composer: [
                    'config' => ['allow-plugins' => ['x/plugin' => true]],
                    'extra' => ['branch' => ['a' => 1]],
                    'scripts' => ['lint' => ['ecs']],
                ],
            )
            ->provider('p/off', ['o.txt' => "o\n"], composer: ['config' => ['allow-plugins' => ['x/off' => false]]])
            ->installed(['p/solo' => '1.0.0', 'p/off' => '1.0.0']);

        $solo = new BufferedOutputWriter();
        $off = new BufferedOutputWriter();

        (new AddService())->run(
            $project->context(),
            $solo,
            'p/solo',
            true,
        );

        $project->file(
            'composer.json',
            "{\n    \"extra\": {}\n}\n",
        );

        (new AddService())->run(
            $project->context(),
            $off,
            'p/off',
        );

        Assert::same(
            [
                file_get_contents("{$this->tempDir}/s.txt"),
                str_contains(
                    $solo->stdoutBuffer,
                    ConsoleMessage::ADD_VALUE_KEPT->getMessage('config.allow-plugins', 'p/solo'),
                ),
                str_contains(
                    $solo->stdoutBuffer,
                    'asks Composer',
                ),
                str_contains(
                    $solo->stdoutBuffer,
                    'scripts.lint',
                ),
                str_contains(
                    $solo->stdoutBuffer,
                    '+            "ecs"',
                ),
                str_contains(
                    $solo->stdoutBuffer,
                    '+        "branch": {',
                ),
                str_contains(
                    $off->stdoutBuffer,
                    'asks Composer',
                ),
                str_contains(
                    $off->stdoutBuffer,
                    '+            "x/off": false',
                ),
            ],
            [
                "s\n",
                true,
                false,
                false,
                true,
                true,
                false,
                true,
            ],
            'The section must be created, and only a plugin that would be allowed may be announced.',
        );
    }

    /**
     * Ensures an add that writes no contribution and no file leaves no lock behind.
     */
    public function addThatRecordsAndSyncsNothingWritesNoLock(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->file(
                'composer.json',
                '{"extra": {"scaffold": {"allowed-packages": [], "ignore": ["i.txt"]}}}',
            )
            ->installed(['p/ignored' => '1.0.0'])
            ->provider(
                'p/ignored',
                ['i.txt' => "i\n"],
            );

        Assert::same(
            [
                (new AddService())->run(
                    $project->context(),
                    new BufferedOutputWriter(),
                    'p/ignored',
                    true,
                ),
                $project->lock()->exists(),
            ],
            [
                0,
                false,
            ],
            'The provider must be added without creating the lock.',
        );
    }

    /**
     * Ensures an add whose record cannot be written puts `composer.json` back as it was, claims no update, syncs
     * nothing, and records the contributions when it runs again once the lock can be written.
     */
    public function addWhoseRecordCannotBeWrittenChangesNothingAndCanRunAgain(): void
    {
        $project = $this->project();

        $lock = $project->lock()->getPath();

        // A non-empty directory at the lock path reads as no lock and makes writing one fail.
        mkdir("{$lock}/entry", 0o777, true);

        $out = new BufferedOutputWriter();

        $message = null;

        try {
            (new AddService())->run($project->context(), $out, 'p/layer', true);
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        $failed = [
            file_get_contents("{$this->tempDir}/composer.json"),
            is_file("{$this->tempDir}/a.txt"),
        ];

        rmdir("{$lock}/entry");
        rmdir($lock);

        Assert::same(
            [
                str_starts_with(
                    (string) $message,
                    Message::LOCK_UNWRITABLE->getMessage($lock),
                ),
                str_ends_with(
                    (string) $message,
                    Message::ROOT_MANIFEST_RESTORED->getMessage('', RootManifest::read($this->tempDir)->path),
                ),
                str_contains(
                    $out->stdoutBuffer,
                    'Updated composer.json',
                ),
                $failed,
                (new AddService())->run(
                    $project->context(),
                    new BufferedOutputWriter(),
                    'p/layer',
                    true,
                ),
                file_get_contents("{$this->tempDir}/composer.json"),
                $project->lock()->composer() !== null,
            ],
            [
                true,
                true,
                false,
                [
                    Fixture::json(self::ROOT),
                    false,
                ],
                0,
                Fixture::json(self::ROOT_WITH_LAYER),
                true,
            ],
            'The failed add must leave the manifest as it was, and the next one must write and record it.',
        );
    }

    /**
     * Ensures a provider cannot be listed when `allowed-packages` is not a list, which the merge leaves alone.
     */
    public function allowedPackagesThatIsNotAListIsAnError(): void
    {
        $root = '{"extra": {"scaffold": {"allowed-packages": "p/base"}}}';

        $project = $this->project()->file('composer.json', $root);

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new AddService())->run(
                    $project->context(),
                    $out,
                    'p/base',
                    true,
                ),
                $out->stderrBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
            ],
            [
                1,
                ConsoleMessage::ADD_ALLOWED_NOT_LIST->getMessage('p/base') . PHP_EOL,
                $root,
            ],
            'The provider cannot be listed and nothing may be written.',
        );
    }

    /**
     * Ensures a confirmed add records in the lock what it wrote into `composer.json`, and nothing the project already
     * held, keeps the entries the lock has for the files, and that a plan records nothing.
     */
    public function confirmedAddRecordsWhatItWroteIntoTheManifest(): void
    {
        $project = $this->project();

        (new SyncService())->run(
            $project->context(),
            new BufferedOutputWriter(),
        );

        $project->file(
            'b.txt',
            "mine\n",
        );

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/layer',
        );

        $planned = $project
            ->lock()
            ->composer();

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/layer',
            true,
        );

        Assert::same(
            [
                $planned,
                file_get_contents("{$this->tempDir}/b.txt"),
                json_encode(
                    $project->lock()->composer(),
                    JSON_UNESCAPED_SLASHES,
                ),
            ],
            [
                null,
                "mine\n",
                json_encode(
                    json_decode(
                        <<<JSON
                        {
                            "created": [["autoload"], ["autoload", "psr-4"]],
                            "entries": [
                                {"path": ["config", "allow-plugins", "x/plugin"], "value": true, "providers": ["p/layer"]},
                                {"path": ["config", "allow-plugins", "z/off"], "value": false, "providers": ["p/layer"]},
                                {"path": ["scripts", "test"], "value": "phpunit", "providers": ["p/layer"]},
                                {"path": ["autoload", "psr-4", "app\\\\"], "value": "src/", "providers": ["p/layer"]}
                            ]
                        }
                        JSON,
                    ),
                    JSON_UNESCAPED_SLASHES,
                ),
            ],
            'Only the values the add wrote may be recorded, once it is confirmed, and an edited file must stay edited.',
        );
    }

    /**
     * Ensures a confirmed add writes `composer.json` with the provider listed and its contributions merged, and
     * scaffolds the project as if both providers had been listed from the start.
     */
    public function confirmedAddWritesTheManifestAndSyncsLikeAProjectThatListedBothProviders(): void
    {
        $project = $this->project();

        $out = new BufferedOutputWriter();

        $exitCode = (new AddService())->run(
            $project->context(),
            $out,
            'p/layer',
            true,
        );

        $added = [
            file_get_contents("{$this->tempDir}/a.txt"),
            file_get_contents("{$this->tempDir}/b.txt"),
            $project->lock()->read(),
        ];

        mkdir("{$this->tempDir}/fresh");

        $fresh = $this
            ->project("{$this->tempDir}/fresh")
            ->file(
                'composer.json',
                Fixture::json(self::ROOT_WITH_LAYER),
            );

        (new SyncService())->run(
            $fresh->context(),
            new BufferedOutputWriter(),
        );

        Assert::same(
            [
                $exitCode,
                file_get_contents("{$this->tempDir}/composer.json"),
                $out->stdoutBuffer,
                $added[0],
                [$added[1], $added[2]['files']],
            ],
            [
                0,
                Fixture::json(self::ROOT_WITH_LAYER),
                ConsoleMessage::ADD_PLUGIN->getMessage('p/layer', 'x/plugin') . PHP_EOL
                . ConsoleMessage::ADD_VALUE_KEPT->getMessage('scripts.build', 'p/layer') . PHP_EOL
                . self::DIFF . PHP_EOL
                . ConsoleMessage::ROOT_UPDATED->getMessage('composer.json') . PHP_EOL
                . ConsoleMessage::SCAFFOLD_OVERRIDE->getMessage('p/layer', 1, 'file', 'p/base') . PHP_EOL
                . ExpectedSummary::withCommand('sync', 2, 0) . PHP_EOL,
                "layer\n",
                [file_get_contents("{$this->tempDir}/fresh/b.txt"), $fresh->lock()->read()['files']],
            ],
            'The manifest must hold the provider and its contributions, and the project must match a fresh one.',
        );
    }

    /**
     * Ensures contributed values reach `composer.json` with their JSON types, and that a contributed `vendor-dir` does
     * not hide the provider from the sync that follows: Composer has not moved the packages yet.
     */
    public function contributionsKeepTheirTypesAndTheSyncUsesTheCurrentInstallation(): void
    {
        $project = $this->project()
            ->provider(
                'p/typed',
                ['t.txt' => "t\n"],
            )
            ->file(
                'vendor/p/typed/composer.json',
                <<<JSON
                {
                    "name": "p/typed",
                    "extra": {
                        "scaffold": {
                            "copy": [{"from": "stubs/t.txt", "to": "t.txt"}],
                            "composer": {
                                "config": {"vendor-dir": "dependencies"},
                                "extra": {
                                    "tool": {
                                        "options": {},
                                        "labels": {"0": "first"}
                                    }
                                }
                            }
                        }
                    }
                }
                JSON,
            )
            ->file(
                'composer.json',
                '{"extra": {"scaffold": {"allowed-packages": []}}}',
            )
            ->installed(['p/typed' => '1.0.0']);

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new AddService())->run(
                    $project->context(),
                    $out,
                    'p/typed',
                    true,
                ),
                $out->stderrBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
                file_get_contents("{$this->tempDir}/t.txt"),
            ],
            [
                0,
                '',
                <<<JSON
                {
                    "extra": {
                        "scaffold": {
                            "allowed-packages": [
                                "p/typed"
                            ]
                        },
                        "tool": {
                            "options": {},
                            "labels": {
                                "0": "first"
                            }
                        }
                    },
                    "config": {
                        "vendor-dir": "dependencies"
                    }
                }
                JSON,
                "t\n",
            ],
            'Objects must stay objects, and the file of the provider must be written from the current vendor directory.',
        );
    }

    /**
     * Ensures a layer that replaces another in a root `composer.json` its layers add to in the `append` mode writes one
     * document that holds the new selection and the lines of the new layer, with one diff.
     */
    public function layerReplacementInAManifestTheLayersAddToTakesBothChanges(): void
    {
        $layer = static fn(string $name): array => [
            'group' => 'one',
            'copy' => [
                [
                    'from' => "{$name}.json",
                    'to' => 'composer.json',
                ],
            ],
            'modes' => ['composer.json' => 'append'],
        ];

        $project = (new InspectionProject($this->tempDir))
            ->file(
                'composer.json',
                '{"extra": {"scaffold": {"allowed-packages": ["p/a"], "layer": {"p/a": "x"}}}}',
            )
            ->installed(['p/a' => '1.0.0'])
            ->file(
                'vendor/p/a/x.json',
                '{"scripts": {"x": "x"}}',
            )
            ->file(
                'vendor/p/a/z.json',
                '{"scripts": {"z": "z"}}',
            )
            ->file(
                'vendor/p/a/composer.json',
                json_encode(
                    [
                        'name' => 'p/a',
                        'extra' => [
                            'scaffold' => [
                                'layers' => [
                                    'x' => $layer('x'),
                                    'z' => $layer('z'),
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            );

        (new SyncService())->run(
            $project->context(),
            new BufferedOutputWriter(),
        );

        $out = new BufferedOutputWriter();

        (new AddService())->run(
            $project->context(),
            $out,
            'p/a',
            true,
            false,
            ['z'],
        );

        $manifest = json_decode(
            (string) file_get_contents("{$this->tempDir}/composer.json"),
            true,
        );

        Assert::same(
            [
                substr_count($out->stdoutBuffer, '--- a/composer.json'),
                is_array($manifest) ? [$manifest['extra'] ?? null, $manifest['scripts'] ?? null] : null,
            ],
            [
                1,
                [
                    [
                        'scaffold' => [
                            'allowed-packages' => ['p/a'],
                            'layer' => ['p/a' => 'z'],
                        ],
                    ],
                    ['z' => 'z'],
                ],
            ],
            'The new layer must be selected and its lines must take the place of the ones of the old layer.',
        );
    }

    /**
     * Ensures a package that cannot be added is reported and nothing is written.
     */
    #[DataProvider(AddServiceProvider::class . '::rejectedPackages')]
    public function packageThatCannotBeAddedIsRejected(string $package, string $expected): void
    {
        $project = $this->project()
            ->file(
                'vendor/p/plain/composer.json',
                '{"name": "p/plain"}',
            )
            ->file(
                'vendor/p/broken/composer.json',
                '{"extra": {"scaffold": {"copy": "nope"}}}',
            )
            ->file(
                'vendor/p/listed/composer.json',
                '{"extra": {"scaffold": {"layers": ["nope"]}}}',
            )
            ->provider(
                'p/orphan',
                ['o.txt' => "o\n"],
                extends: [
                    'p/orphan',
                    'p/absent',
                ],
            )
            ->provider(
                'p/bigint',
                ['n.txt' => "n\n"],
            )
            ->file(
                'vendor/p/bigint/composer.json',
                <<<JSON
                {
                    "extra": {
                        "scaffold": {
                            "copy": ["stubs"],
                            "composer": {"extra": {"id": 9223372036854775809}}
                        }
                    }
                }
                JSON,
            )
            ->installed(
                [
                    'p/base' => '1.0.0',
                    'p/plain' => '1.0.0',
                    'p/broken' => '1.0.0',
                    'p/listed' => '1.0.0',
                    'p/orphan' => '1.0.0',
                    'p/bigint' => '1.0.0',
                ],
            );

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new AddService())->run(
                    $project->context(),
                    $out,
                    $package,
                    true,
                ),
                $out->stderrBuffer,
                $out->stdoutBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
            ],
            [
                1,
                $expected . PHP_EOL,
                '',
                Fixture::json(self::ROOT),
            ],
            'The reason must be the only output and the manifest must stay as it is.',
        );
    }

    /**
     * Ensures the diff of the plan is colored only when the output is decorated.
     */
    #[DataSet([true], 'decorated')]
    #[DataSet([false], 'not decorated')]
    public function planDiffFollowsTheOutputDecoration(bool $decorated): void
    {
        $out = new BufferedOutputWriter();

        (new AddService())->run(
            $this->project()->context(),
            $out,
            'p/layer',
            decorated: $decorated,
        );

        Assert::same(
            str_contains($out->stdoutBuffer, "\e["),
            $decorated,
            'Output must hold ANSI codes only when decorated.',
        );
    }

    /**
     * Ensures the plan names every plugin the provider asks for and every value the project keeps, including a value
     * of another type than the one contributed.
     */
    public function planNamesEveryPluginAndEveryKeptValue(): void
    {
        $project = $this->project()
            ->file(
                'composer.json',
                <<<JSON
                {
                    "scripts": {
                        "a": "mine",
                        "b": ["mine"],
                        "c": "same",
                        "d": {"e": 1}
                    },
                    "extra": {
                        "scaffold": {
                            "allowed-packages": []
                        }
                    }
                }
                JSON,
            )
            ->provider(
                'p/many',
                ['m.txt' => "m\n"],
                composer: [
                    'config' => [
                        'allow-plugins' => [
                            'x/one' => true,
                            'x/two' => true,
                        ],
                    ],
                    'scripts' => [
                        'a' => 'theirs',
                        'b' => 'theirs',
                        'c' => 'same',
                        'd' => [
                            'e' => 2,
                            'f' => 3,
                        ],
                    ],
                ],
            )
            ->installed(['p/many' => '1.0.0']);

        $out = new BufferedOutputWriter();

        (new AddService())->run(
            $project->context(),
            $out,
            'p/many',
        );

        Assert::same(
            strstr(
                $out->stdoutBuffer,
                '--- a/composer.json',
                true,
            ),
            ConsoleMessage::ADD_PLUGIN->getMessage('p/many', 'x/one') . PHP_EOL
            . ConsoleMessage::ADD_PLUGIN->getMessage('p/many', 'x/two') . PHP_EOL
            . ConsoleMessage::ADD_VALUE_KEPT->getMessage('scripts.a', 'p/many') . PHP_EOL
            . ConsoleMessage::ADD_VALUE_KEPT->getMessage('scripts.b', 'p/many') . PHP_EOL
            . ConsoleMessage::ADD_VALUE_KEPT->getMessage('scripts.d.e', 'p/many') . PHP_EOL,
            'Both plugins and the three kept values must be named, in the order the provider declares them.',
        );
    }

    /**
     * Ensures a plan names no package to install, because nothing was written.
     */
    public function planOfAProviderWithRequirementsAsksForNoComposerRun(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->file(
                'composer.json',
                '{"extra": {}}',
            )
            ->installed(['p/req' => '1.0.0'])
            ->provider(
                'p/req',
                ['r.txt' => "r\n"],
                composer: ['require' => ['x/n' => '^1.0']],
            );

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new AddService())->run(
                    $project->context(),
                    $out,
                    'p/req',
                ),
                str_contains(
                    $out->stdoutBuffer,
                    '+        "x/n": "^1.0"',
                ),
                str_contains(
                    $out->stdoutBuffer,
                    'composer update',
                ),
                file_get_contents("{$this->tempDir}/composer.json"),
            ],
            [
                0,
                true,
                false,
                '{"extra": {}}',
            ],
            'The plan must show the requirement and leave the manifest and the Composer hint out.',
        );
    }

    /**
     * Ensures the plan names the plugin the provider asks for and the value the project keeps, shows the diff of
     * `composer.json`, and writes nothing without confirmation.
     */
    public function planShowsTheChangeAndWritesNothing(): void
    {
        $project = $this->project();

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new AddService())->run(
                    $project->context(),
                    $out,
                    'p/layer',
                ),
                $out->stdoutBuffer,
                $out->stderrBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
                is_file("{$this->tempDir}/a.txt"),
            ],
            [
                0,
                ConsoleMessage::ADD_PLUGIN->getMessage('p/layer', 'x/plugin') . PHP_EOL
                . ConsoleMessage::ADD_VALUE_KEPT->getMessage('scripts.build', 'p/layer') . PHP_EOL
                . self::DIFF . PHP_EOL
                . ConsoleMessage::ROOT_CONFIRMATION_REQUIRED->getMessage() . PHP_EOL,
                '',
                Fixture::json(self::ROOT),
                false,
            ],
            'The plan must be complete and nothing may be written.',
        );
    }

    /**
     * Ensures a provider that is already listed and contributes nothing new changes nothing, also when confirmed.
     */
    public function providerAlreadyAddedChangesNothing(): void
    {
        $project = $this
            ->project()
            ->file('composer.json', Fixture::json(self::ROOT_WITH_LAYER));

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new AddService())->run(
                    $project->context(),
                    $out,
                    'p/layer',
                    true,
                ),
                $out->stdoutBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
                $project->lock()->exists(),
            ],
            [
                0,
                ConsoleMessage::ADD_NOTHING_TO_ADD->getMessage('p/layer') . PHP_EOL,
                Fixture::json(self::ROOT_WITH_LAYER),
                false,
            ],
            'Nothing may be written or synced.',
        );
    }

    /**
     * Ensures a confirmed add writes the packages the provider requires, keeps the constraint and the section the
     * project chose for a package it already requires, and names the new packages once the project is synced.
     *
     * @param array<string, array<string, string>> $composer Manifest `composer` contributions.
     * @param array<string, string>|null $require Expected `require` section.
     * @param array<string, string>|null $requireDev Expected `require-dev` section.
     */
    #[DataProvider(AddServiceProvider::class . '::requirements')]
    public function requirementsAreWrittenOnceAndNamedForComposer(
        string $root,
        array $composer,
        string $notices,
        array|null $require,
        array|null $requireDev,
        string|false $added,
    ): void {
        $project = (new InspectionProject($this->tempDir))
            ->file('composer.json', $root)
            ->installed(['p/req' => '1.0.0'])
            ->provider('p/req', ['r.txt' => "r\n"], composer: $composer);

        $out = new BufferedOutputWriter();

        $exitCode = (new AddService())->run(
            $project->context(),
            $out,
            'p/req',
            true,
        );

        $manifest = json_decode(
            (string) file_get_contents("{$this->tempDir}/composer.json"),
            true,
        );

        Assert::same(
            [
                $exitCode,
                strstr($out->stdoutBuffer, '--- a/composer.json', true),
                is_array($manifest) ? [$manifest['require'] ?? null, $manifest['require-dev'] ?? null] : null,
                strstr($out->stdoutBuffer, '[scaffold] composer.json requires'),
                file_get_contents("{$this->tempDir}/r.txt"),
                [
                    str_contains(
                        $out->stdoutBuffer,
                        ConsoleMessage::ROOT_UPDATED->getMessage('composer.json') . PHP_EOL,
                    ),
                    str_contains(
                        $out->stdoutBuffer,
                        ConsoleMessage::ROOT_UPDATED_WITH_REQUIREMENTS->getMessage('composer.json') . PHP_EOL,
                    ),
                ],
            ],
            [
                0,
                $notices,
                [
                    $require,
                    $requireDev,
                ],
                $added,
                "r\n",
                [
                    $added === false,
                    $added !== false,
                ],
            ],
            'Each package must be required once, in the section of the project, and the new ones named last; a lock '
            . 'refresh must be asked for only when no package is new.',
        );
    }

    /**
     * Ensures the `require` section of the layer a project takes merges with the one of the provider key by key, the
     * layer deciding the constraint of a package both require, and a section only the provider declares is still
     * contributed.
     */
    public function requirementsOfTheSelectedLayerMergeWithTheOnesOfTheProviderKeyByKey(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->file('composer.json', '{"extra": {}}')
            ->installed(['p/runtime' => '1.0.0'])
            ->provider('p/runtime', ['r.txt' => "r\n"])
            ->file(
                'vendor/p/runtime/composer.json',
                <<<JSON
                {
                    "name": "p/runtime",
                    "extra": {
                        "scaffold": {
                            "copy": [{"from": "stubs/r.txt", "to": "r.txt"}],
                            "composer": {
                                "require": {"x/server": "^1.0"},
                                "require-dev": {"x/debug": "^2.0"}
                            },
                            "layers": {
                                "worker": {"composer": {"require": {"x/server": "^2.0", "x/worker": "^3.0"}}}
                            }
                        }
                    }
                }
                JSON,
            );

        $out = new BufferedOutputWriter();

        $exitCode = (new AddService())
            ->run(
                $project->context(),
                $out,
                'p/runtime',
                true,
                false,
                ['worker'],
            );

        $manifest = json_decode(
            (string) file_get_contents("{$this->tempDir}/composer.json"),
            true,
        );

        Assert::same(
            [
                $exitCode,
                is_array($manifest) ? [$manifest['require'] ?? null, $manifest['require-dev'] ?? null] : null,
                strstr($out->stdoutBuffer, '[scaffold] composer.json requires'),
            ],
            [
                0,
                [
                    [
                        'x/server' => '^2.0',
                        'x/worker' => '^3.0',
                    ],
                    ['x/debug' => '^2.0'],
                ],
                ConsoleMessage::ADD_REQUIREMENTS_ADDED->getMessage('x/server, x/worker, x/debug') . PHP_EOL,
            ],
            'The sections must merge key by key, and the packages must be named after the sync.',
        );
    }

    /**
     * Ensures a lock that cannot be read stops the add before `composer.json` is written.
     */
    public function throwRuntimeExceptionWhenTheLockCannotBeRead(): void
    {
        $project = $this->project()->file('scaffold-lock.json', '{broken');

        $message = null;

        try {
            (new AddService())->run(
                $project->context(),
                new BufferedOutputWriter(),
                'p/layer',
                true,
            );
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        Assert::same(
            [
                $message,
                file_get_contents("{$this->tempDir}/composer.json"),
            ],
            [
                Message::LOCK_INVALID_JSON->getMessage(
                    $project->lock()->getPath(),
                    PhpMessageHelper::jsonError('{broken'),
                ),
                Fixture::json(self::ROOT),
            ],
            'The add must fail on the lock and leave the manifest as it is.',
        );
    }

    /**
     * Returns a project in `$root` that allows `p/base` and has `p/base` and the layer `p/layer` installed.
     */
    private function project(string|null $root = null): InspectionProject
    {
        return (new InspectionProject($root ?? $this->tempDir))
            ->file(
                'composer.json',
                Fixture::json(self::ROOT),
            )
            ->installed(
                [
                    'p/base' => '1.0.0',
                    'p/layer' => '1.0.0',
                ],
            )
            ->provider(
                'p/base',
                [
                    'a.txt' => "base\n",
                    'b.txt' => "b\n",
                ],
            )
            ->provider(
                'p/layer',
                ['a.txt' => "layer\n"],
                extends: ['p/base'],
                composer: [
                    'config' => [
                        'allow-plugins' => [
                            'x/plugin' => true,
                            'y/known' => true,
                            'z/off' => false,
                        ],
                    ],
                    'scripts' => [
                        'build' => 'layer',
                        'test' => 'phpunit',
                    ],
                    'autoload' => ['psr-4' => ['app\\' => 'src/']],
                ],
            );
    }
}
