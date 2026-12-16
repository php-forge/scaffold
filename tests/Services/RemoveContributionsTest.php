<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Console\Message;
use PHPForge\Scaffold\Exception\Message as ExceptionMessage;
use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use PHPForge\Scaffold\Services\{AddService, ContributionRecord, PruneService, RemoveService, RootManifest};
use PHPForge\Scaffold\Services\ProviderContributions;
use PHPForge\Scaffold\Tests\Provider\RemoveContributionsProvider;
use PHPForge\Scaffold\Tests\Support\{BufferedOutputWriter, HookedOutputWriter, InspectionProject, TempDirectoryTrait};
use RuntimeException;
use stdClass;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

use function array_map;
use function array_shift;
use function array_values;
use function file_get_contents;
use function implode;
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
use function unlink;

/**
 * Unit tests for {@see RemoveService} taking back what {@see AddService} wrote into the root `composer.json` and the
 * project has not changed.
 *
 * {@see RemoveContributionsProvider} for test case data providers.
 */
#[Test]
#[Covers(AddService::class)]
#[Covers(ContributionRecord::class)]
#[Covers(RemoveService::class)]
#[Covers(ProviderContributions::class)]
final class RemoveContributionsTest
{
    use TempDirectoryTrait;

    /**
     * Contributions of `p/all`, one or more to every section a provider may contribute to.
     */
    private const array CONTRIBUTIONS = [
        'autoload' => ['psr-4' => ['app\\' => 'src/']],
        'autoload-dev' => ['psr-4' => ['app\\tests\\' => 'tests/']],
        'config' => [
            'allow-plugins' => ['x/plugin' => true],
            'sort-packages' => true,
        ],
        'extra' => ['tool' => ['level' => 1]],
        'require' => ['x/run' => '^1.0'],
        'require-dev' => ['x/dev' => '^2.0'],
        'scripts' => [
            'post-install-cmd' => ['@php host.php'],
            'build' => 'vite build',
        ],
    ];

    /**
     * Root `composer.json` of the project before any provider is added, as `add` and `remove` write it.
     */
    private const string ROOT = <<<JSON
    {
        "name": "acme/app",
        "require": {
            "php": ">=8.3"
        },
        "scripts": {
            "post-install-cmd": [
                "own"
            ]
        },
        "config": {},
        "extra": {
            "scaffold": {
                "allowed-packages": [
                    "p/base"
                ]
            }
        }
    }

    JSON;

    public function consumerShapesLeaveNoScriptBehindAfterRemoveAndPrune(): void
    {
        $root = <<<JSON
        {
            "name": "acme/app",
            "config": {
                "allow-plugins": {
                    "x/installer": true
                }
            },
            "scripts": {
                "post-install-cmd": [
                    "x\\\\Installer::postInstall"
                ],
                "post-update-cmd": [
                    "x\\\\Installer::postInstall"
                ]
            },
            "extra": {
                "scaffold": {
                    "allowed-packages": [
                        "p/starter"
                    ]
                }
            }
        }

        JSON;

        $project = (new InspectionProject($this->tempDir))
            ->file('composer.json', $root)
            ->installed(
                [
                    'p/starter' => '1.0.0',
                    'p/runtime' => '1.0.0',
                    'p/frontend' => '1.0.0',
                ],
            )
            ->provider('p/starter', ['src/App.php' => "<?php\n"])
            ->file(
                'vendor/p/runtime/composer.json',
                <<<JSON
                {
                    "name": "p/runtime",
                    "extra": {
                        "scaffold": {
                            "composer": {
                                "scripts": {
                                    "post-install-cmd": ["@php docker/host-user.php"],
                                    "post-update-cmd": ["@php docker/host-user.php"]
                                }
                            },
                            "layers": {
                                "nginx": {
                                    "copy": [
                                        {"from": "layers/shared/host-user.php", "to": "docker/host-user.php"},
                                        {"from": "layers/nginx/compose.yaml", "to": "compose.yaml"}
                                    ],
                                    "extends": ["p/starter"]
                                },
                                "road-runner": {
                                    "copy": [
                                        {"from": "layers/shared/host-user.php", "to": "docker/host-user.php"},
                                        {"from": "layers/road-runner/compose.yaml", "to": "compose.yaml"}
                                    ],
                                    "extends": ["p/starter"],
                                    "composer": {
                                        "require": {"x/http-message": "^1.1", "x/road-runner": "^0.5"}
                                    }
                                }
                            }
                        }
                    }
                }
                JSON,
            )
            ->file(
                'vendor/p/runtime/layers/shared/host-user.php',
                "<?php\n",
            )
            ->file(
                'vendor/p/runtime/layers/nginx/compose.yaml',
                "nginx\n",
            )
            ->file(
                'vendor/p/runtime/layers/road-runner/compose.yaml',
                "road-runner\n"
            )
            ->file(
                'vendor/p/frontend/composer.json',
                <<<JSON
                {
                    "name": "p/frontend",
                    "extra": {
                        "scaffold": {
                            "layers": {
                                "inertia-react": {
                                    "copy": [{"from": "layers/inertia-react/package.json", "to": "package.json"}],
                                    "extends": ["p/starter"],
                                    "composer": {
                                        "require": {"x/foxy": "^0.4", "x/vite": "^0.5"},
                                        "config": {
                                            "allow-plugins": {"x/foxy": true},
                                            "foxy": {"manager": "npm"}
                                        },
                                        "scripts": {
                                            "post-update-cmd": ["npm run build --if-present"]
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
                JSON,
            )
            ->file('vendor/p/frontend/layers/inertia-react/package.json', "{}\n");

        $add = new AddService();
        $remove = new RemoveService();
        $prune = new PruneService();

        $add->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/runtime',
            true,
            false,
            ['nginx'],
        );
        $add->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/frontend',
            true,
            false,
            ['inertia-react'],
        );

        $added = self::scripts($this->tempDir);

        $remove->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/runtime',
            true,
        );
        $prune->run(
            $project->context(),
            new BufferedOutputWriter(),
            true,
        );

        $removed = (string) file_get_contents("{$this->tempDir}/composer.json");

        $remove->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/frontend',
            true,
        );
        $prune->run(
            $project->context(),
            new BufferedOutputWriter(),
            true,
        );

        Assert::same(
            [
                $added,
                self::scripts($this->tempDir, $removed),
                str_contains($removed, 'docker/host-user.php'),
                is_file("{$this->tempDir}/docker/host-user.php"),
                file_get_contents("{$this->tempDir}/composer.json"),
                $project->lock()->composer(),
            ],
            [
                [
                    'post-install-cmd' => ['x\\Installer::postInstall', '@php docker/host-user.php'],
                    'post-update-cmd' => [
                        'x\\Installer::postInstall',
                        '@php docker/host-user.php',
                        'npm run build --if-present',
                    ],
                ],
                [
                    'post-install-cmd' => ['x\\Installer::postInstall'],
                    'post-update-cmd' => ['x\\Installer::postInstall', 'npm run build --if-present'],
                ],
                false,
                false,
                $root,
                null,
            ],
            'No script may name the pruned file, and removing both providers must give back the manifest it had.',
        );
    }

    public function containerTheProjectAddedInsideACreatedOneStays(): void
    {
        $project = $this->project()
            ->installed(['p/base' => '1.0.0', 'p/a' => '1.0.0', 'p/b' => '1.0.0'])
            ->provider('p/a', ['a.txt' => "a\n"], composer: ['extra' => ['tool' => ['level' => 1]]])
            ->provider('p/b', ['b.txt' => "b\n"], composer: ['extra' => ['tool' => ['options' => ['flag' => true]]]]);

        $add = new AddService();
        $remove = new RemoveService();

        $add->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/a',
            true,
        );

        $added = (string) file_get_contents("{$this->tempDir}/composer.json");

        $project->file(
            'composer.json',
            JsonMergeStrategy::encodeLike(
                self::with(
                    json_decode($added),
                    [
                        'extra',
                        'tool',
                        'options',
                    ],
                    new stdClass(),
                ),
                $added,
            ),
        );

        $add->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/b',
            true,
        );
        $remove->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/b',
            true,
        );

        $tool = json_encode(
            JsonMergeStrategy::at(
                json_decode((string) file_get_contents("{$this->tempDir}/composer.json")),
                'extra',
                'tool',
            ),
        );

        $remove->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/a',
            true,
        );

        Assert::same(
            [
                $tool,
                json_encode(
                    JsonMergeStrategy::at(
                        json_decode((string) file_get_contents("{$this->tempDir}/composer.json")),
                        'extra',
                        'tool',
                    ),
                ),
            ],
            [
                '{"level":1,"options":{}}',
                '{"options":{}}',
            ],
            'The object the project added must stay through both removals.',
        );
    }

    /**
     * @param list<string> $path Keys of the value the project changes.
     * @param mixed $value Value the project writes at `$path`.
     * @param bool $named Whether the removal names the changed value in a notice.
     */
    #[DataProvider(RemoveContributionsProvider::class . '::edited')]
    public function editedValueIsLeftAndNamed(array $path, mixed $value, bool $named): void
    {
        $project = $this->project();

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/all',
            true,
        );

        $added = (string) file_get_contents("{$this->tempDir}/composer.json");

        $project->file(
            'composer.json',
            JsonMergeStrategy::encodeLike(
                self::with(json_decode($added), $path, $value),
                $added,
            ),
        );

        $out = new BufferedOutputWriter();

        (new RemoveService())->run($project->context(), $out, 'p/all', true);

        Assert::same(
            [
                strstr($out->stdoutBuffer, '--- a/composer.json', true),
                JsonMergeStrategy::signature(json_decode((string) file_get_contents("{$this->tempDir}/composer.json"))),
            ],
            [
                $named ? Message::REMOVE_CONTRIBUTION_LEFT->getMessage(implode('.', $path), 'p/all') . PHP_EOL : '',
                JsonMergeStrategy::signature(self::with(json_decode(self::ROOT), $path, $value)),
            ],
            'Only the changed value may stay, named when it is not a list item.',
        );
    }

    public function everySectionIsTakenBackAndTheManifestReturnsToWhatItWas(): void
    {
        $project = $this->project();

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/all',
            true,
        );

        $added = (string) file_get_contents("{$this->tempDir}/composer.json");
        $lock = (string) file_get_contents($project->lock()->getPath());

        $plan = new BufferedOutputWriter();
        $out = new BufferedOutputWriter();

        (new RemoveService())->run(
            $project->context(),
            $plan,
            'p/all',
        );

        $planned = [
            (string) file_get_contents("{$this->tempDir}/composer.json"),
            (string) file_get_contents($project->lock()->getPath()),
        ];

        Assert::same(
            [
                (new RemoveService())->run(
                    $project->context(),
                    $out,
                    'p/all',
                    true,
                ),
                $planned,
                str_contains($plan->stdoutBuffer, '-        "x/run": "^1.0"'),
                str_contains($plan->stderrBuffer, 'composer update'),
                str_contains($out->stdoutBuffer, 'review it by hand'),
                str_contains($out->stdoutBuffer, Message::ROOT_UPDATED_WITH_REQUIREMENTS->getMessage('composer.json')),
                str_contains(
                    $out->stderrBuffer,
                    Message::REMOVE_REQUIREMENTS_RELEASED->getMessage('x/run, x/dev', 'x/run x/dev') . PHP_EOL,
                ),
                file_get_contents("{$this->tempDir}/composer.json"),
                $project->lock()->composer(),
            ],
            [
                0,
                [
                    $added,
                    $lock,
                ],
                true,
                false,
                false,
                true,
                true,
                self::ROOT,
                null,
            ],
            'The plan must show the change and write nothing, and the confirmed remove must restore the manifest and '
            . 'name the packages Composer has to uninstall.',
        );
    }

    public function itemSharedByTwoProvidersStaysWhileOneOfThemRemains(): void
    {
        $shared = [
            'require' => ['x/shared' => '^1.0'],
            'scripts' => ['post-update-cmd' => ['npm run build']],
        ];

        $project = $this->project()
            ->installed(
                [
                    'p/base' => '1.0.0',
                    'p/a' => '1.0.0',
                    'p/b' => '1.0.0',
                ],
            )
            ->provider(
                'p/a',
                ['a.txt' => "a\n"],
                composer: $shared,
            )
            ->provider(
                'p/b',
                ['b.txt' => "b\n"],
                composer: $shared,
            );

        $add = new AddService();

        $add->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/a',
            true,
        );
        $add->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/b',
            true,
        );

        (new RemoveService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/a',
            true,
        );

        $sections = $this->sections('require', 'scripts');

        $record = ContributionRecord::fromLock($project->lock()->composer())->toLock();

        (new RemoveService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/b',
            true,
        );

        Assert::same(
            [
                $sections,
                $record === null ? null : array_map(
                    static fn(stdClass $entry): array => $entry->providers,
                    $record->entries,
                ),
                file_get_contents("{$this->tempDir}/composer.json"),
            ],
            [
                [
                    [
                        'php' => '>=8.3',
                        'x/shared' => '^1.0',
                    ],
                    [
                        'post-install-cmd' => ['own'],
                        'post-update-cmd' => ['npm run build'],
                    ],
                ],
                [
                    ['p/b'],
                    ['p/b'],
                ],
                self::ROOT,
            ],
            'The shared entries must stay once, recorded for the provider left, and go with it.',
        );
    }

    public function lockWithoutARecordKeepsTheContributionsAndNamesThem(): void
    {
        $project = $this->project();

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/all',
            true,
        );

        // A lock written by `0.5.1` has no `composer` key.
        $lock = new LockFile($this->tempDir);

        $lock->write(
            [
                ...$lock->read(),
                'composer' => null,
            ],
        );

        $added = $this->sections('require', 'scripts', 'autoload');

        $out = new BufferedOutputWriter();

        (new RemoveService())->run(
            $project->context(),
            $out,
            'p/all',
            true,
        );

        Assert::same(
            [
                strstr($out->stdoutBuffer, '--- a/composer.json', true),
                $this->sections('require', 'scripts', 'autoload'),
            ],
            [
                implode(
                    PHP_EOL,
                    array_map(
                        static fn(string $path): string => Message::REMOVE_CONTRIBUTION_LEFT->getMessage($path, 'p/all'),
                        [
                            'autoload.psr-4.app\\',
                            'autoload-dev.psr-4.app\\tests\\',
                            'config.allow-plugins.x/plugin',
                            'config.sort-packages',
                            'extra.tool.level',
                            'require.x/run',
                            'require-dev.x/dev',
                            'scripts.post-install-cmd',
                            'scripts.build',
                        ],
                    ),
                ) . PHP_EOL,
                $added,
            ],
            'Every contribution must stay in the manifest and be named.',
        );
    }

    public function nothingIsTakenBackWhileAnotherAllowedProviderCannotBeRead(): void
    {
        $project = $this->project();

        $before = $this->sections('require', 'scripts', 'config');

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/all',
            true,
        );

        $added = $this->sections('require', 'scripts', 'config');
        $record = json_encode($project->lock()->composer());
        $manifest = (string) file_get_contents("{$this->tempDir}/vendor/p/base/composer.json");

        $project->file(
            'vendor/p/base/composer.json',
            '{broken',
        );

        $out = new BufferedOutputWriter();

        $refused = (new RemoveService())->run(
            $project->context(),
            $out,
            'p/all',
            true,
        );

        $kept = [$this->sections('require', 'scripts', 'config'), json_encode($project->lock()->composer())];

        $project->file(
            'vendor/p/base/composer.json',
            $manifest,
        );

        Assert::same(
            [
                $refused,
                $out->stderrBuffer,
                $kept,
                (new RemoveService())->run($project->context(), new BufferedOutputWriter(), 'p/all', true),
                $this->sections('require', 'scripts', 'config'),
                $project->lock()->composer(),
            ],
            [
                1,
                Message::CONTRIBUTIONS_PROVIDER_UNREADABLE->getMessage('p/all', 'p/base', 'p/all', 'p/base') . PHP_EOL,
                [$added, $record],
                0,
                $before,
                null,
            ],
            'The removal must change nothing until the provider can be read, and then take everything back.',
        );
    }

    public function removeWhoseRecordCannotBeWrittenChangesNothingAndCanRunAgain(): void
    {
        $project = $this->project();

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/all',
            true,
        );

        $added = file_get_contents("{$this->tempDir}/composer.json");
        $path = $project->lock()->getPath();
        $lock = (string) file_get_contents($path);

        // Once the plan is shown, a non-empty directory takes the place of the lock, so writing the record fails.
        $out = new HookedOutputWriter(
            '--- a/composer.json',
            static function () use ($path): void {
                unlink($path);
                mkdir("{$path}/entry", 0o777, true);
            },
        );

        $message = null;

        try {
            (new RemoveService())->run(
                $project->context(),
                $out,
                'p/all',
                true,
            );
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        $failed = file_get_contents("{$this->tempDir}/composer.json");

        rmdir("{$path}/entry");
        rmdir($path);

        $project->file('scaffold-lock.json', $lock);

        Assert::same(
            [
                str_starts_with(
                    (string) $message,
                    ExceptionMessage::LOCK_UNWRITABLE->getMessage($path),
                ),
                str_ends_with(
                    (string) $message,
                    ExceptionMessage::ROOT_MANIFEST_RESTORED->getMessage('', RootManifest::read($this->tempDir)->path),
                ),
                str_contains(
                    $out->stdoutBuffer,
                    'Updated composer.json',
                ),
                $failed,
                (new RemoveService())->run(
                    $project->context(),
                    new BufferedOutputWriter(),
                    'p/all',
                    true,
                ),
                file_get_contents("{$this->tempDir}/composer.json"),
                $project->lock()->composer(),
            ],
            [
                true,
                true,
                false,
                $added,
                0,
                self::ROOT,
                null,
            ],
            'The failed remove must leave the manifest as it was, and the next one must take the provider back.',
        );
    }

    public function secondRemoveChangesNothing(): void
    {
        $project = $this->project();

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/all',
            true,
        );
        (new RemoveService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/all',
            true,
        );

        $removed = [
            file_get_contents("{$this->tempDir}/composer.json"),
            file_get_contents($project->lock()->getPath()),
        ];

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run(
                    $project->context(),
                    $out,
                    'p/all',
                    true,
                ),
                $out->stderrBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
                file_get_contents($project->lock()->getPath()),
            ],
            [
                1,
                Message::REMOVE_NOT_ALLOWED->getMessage('p/all') . PHP_EOL,
                ...$removed,
            ],
            'The second remove must be refused and write nothing.',
        );
    }

    public function switchingTheLayerLeavesOnlyTheEntriesOfTheNewLayer(): void
    {
        $frontend = <<<JSON
        {
            "name": "p/frontend",
            "extra": {
                "scaffold": {
                    "layers": {
                        "bootstrap": {
                            "copy": [{"from": "layers/bootstrap/site.css", "to": "site.css"}],
                            "composer": {
                                "require": {"x/foxy": "^0.4", "x/bootstrap": "^0.1"},
                                "config": {"allow-plugins": {"x/foxy": true}}
                            }
                        },
                        "inertia-vue": {
                            "copy": [{"from": "layers/inertia-vue/app.js", "to": "app.js"}],
                            "composer": {
                                "require": {"x/foxy": "^0.4", "x/vite": "^0.5"},
                                "config": {"allow-plugins": {"x/foxy": true}, "foxy": {"manager": "npm"}},
                                "scripts": {"post-update-cmd": ["npm run build --if-present"]}
                            }
                        }
                    }
                }
            }
        }
        JSON;

        $project = $this->project()
            ->installed(
                [
                    'p/base' => '1.0.0',
                    'p/frontend' => '1.0.0',
                ],
            )
            ->file('vendor/p/frontend/composer.json', $frontend)
            ->file('vendor/p/frontend/layers/bootstrap/site.css', "site\n")
            ->file('vendor/p/frontend/layers/inertia-vue/app.js', "app\n");

        mkdir("{$this->tempDir}/fresh");

        $fresh = (new InspectionProject("{$this->tempDir}/fresh"))
            ->file('composer.json', self::ROOT)
            ->installed(
                [
                    'p/base' => '1.0.0',
                    'p/frontend' => '1.0.0',
                ],
            )
            ->provider('p/base', ['base.txt' => "base\n"])
            ->file('vendor/p/frontend/composer.json', $frontend)
            ->file('vendor/p/frontend/layers/inertia-vue/app.js', "app\n");

        $add = new AddService();
        $taken = new BufferedOutputWriter();

        $add->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/frontend',
            true,
            false,
            ['bootstrap'],
        );

        $bootstrap = file_get_contents("{$this->tempDir}/composer.json");

        $takenCode = $add->run($project->context(), $taken, 'p/frontend', true, false, ['inertia-vue']);

        $switched = [
            file_get_contents("{$this->tempDir}/composer.json"),
            json_encode($project->lock()->composer()),
        ];

        (new RemoveService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/frontend',
            true,
        );

        $add->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/frontend',
            true,
            false,
            ['inertia-vue'],
        );
        $add->run(
            $fresh->context(),
            new BufferedOutputWriter(),
            'p/frontend',
            true,
            false,
            ['inertia-vue']
        );

        $expected = [
            file_get_contents("{$this->tempDir}/fresh/composer.json"),
            json_encode($fresh->lock()->composer()),
        ];

        Assert::same(
            [
                $takenCode,
                $switched,
                $bootstrap !== $switched[0],
                [
                    file_get_contents("{$this->tempDir}/composer.json"),
                    json_encode($project->lock()->composer()),
                ],
            ],
            [
                0,
                $expected,
                true,
                $expected,
            ],
            'A direct switch, and remove then add, must each match a project that took the new layer.',
        );
    }

    /**
     * Returns a project that allows `p/base` and has `p/all` installed, which contributes to every section.
     *
     * @return InspectionProject Project with the root `composer.json` and the installed providers.
     */
    private function project(): InspectionProject
    {
        return (new InspectionProject($this->tempDir))
            ->file('composer.json', self::ROOT)
            ->installed(
                [
                    'p/base' => '1.0.0',
                    'p/all' => '1.0.0',
                ],
            )
            ->provider(
                'p/base',
                ['base.txt' => "base\n"],
            )
            ->provider(
                'p/all',
                ['all.txt' => "all\n"],
                composer: self::CONTRIBUTIONS,
            );
    }

    /**
     * Returns the `post-install-cmd` and `post-update-cmd` scripts of the root `composer.json`.
     *
     * @param string $root Project root.
     * @param string|null $content Manifest content to read instead of the file, or `null` to read the file.
     *
     * @return array<array-key, mixed>|null Scripts keyed by event, or `null` when the manifest holds none.
     */
    private static function scripts(string $root, string|null $content = null): array|null
    {
        $document = json_decode($content ?? (string) file_get_contents("{$root}/composer.json"), true);

        $scripts = is_array($document) ? $document['scripts'] ?? null : null;

        return is_array($scripts)
            ? $scripts
            : null;
    }

    /**
     * Returns the sections of the root `composer.json` named in `$keys`.
     *
     * @param string ...$keys Names of the sections.
     *
     * @return list<mixed> Each section, or `null` for a section the manifest lacks.
     */
    private function sections(string ...$keys): array
    {
        $document = json_decode((string) file_get_contents("{$this->tempDir}/composer.json"), true);

        return array_map(
            static fn(string $key): mixed => is_array($document) ? $document[$key] ?? null : null,
            array_values($keys),
        );
    }

    /**
     * Returns `$document` with `$value` at `$path`, creating the objects the path goes through.
     *
     * @param mixed $document Document to set the value in, or anything else to start from an empty object.
     * @param list<string> $path Keys of the value.
     * @param mixed $value Value to set.
     *
     * @return stdClass Document with the value set.
     */
    private static function with(mixed $document, array $path, mixed $value): stdClass
    {
        $object = $document instanceof stdClass ? $document : new stdClass();

        $key = (string) array_shift($path);

        $object->{$key} = $path === [] ? $value : self::with($object->{$key} ?? null, $path, $value);

        return $object;
    }
}
