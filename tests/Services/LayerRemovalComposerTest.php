<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Console\Message;
use PHPForge\Scaffold\Services\{AddService, ContributionRecord, RemoveService, RootManifest};
use PHPForge\Scaffold\Services\ProviderContributions;
use PHPForge\Scaffold\Tests\Provider\RemoveServiceProvider;
use PHPForge\Scaffold\Tests\Support\{BufferedOutputWriter, InspectionProject, TempDirectoryTrait};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

use function file_get_contents;
use function is_array;
use function json_decode;
use function json_encode;
use function mkdir;
use function sort;
use function str_contains;
use function str_replace;
use function strstr;

use const JSON_THROW_ON_ERROR;
use const PHP_EOL;

/**
 * Unit tests for what {@see RemoveService} leaves in the root `composer.json` and in the lock when it drops a
 * layer: what a fresh {@see AddService} of the layers that stay would write.
 *
 * {@see RemoveServiceProvider} for test case data providers.
 */
#[Test]
#[Covers(AddService::class)]
#[Covers(ContributionRecord::class)]
#[Covers(RemoveService::class)]
#[Covers(RootManifest::class)]
#[Covers(ProviderContributions::class)]
final class LayerRemovalComposerTest
{
    use TempDirectoryTrait;

    /**
     * Root `composer.json` of a project before anything is added.
     */
    private const string ROOT = <<<JSON
    {
        "name": "app/app",
        "extra": {
            "scaffold": {
                "allowed-packages": []
            }
        }
    }

    JSON;

    public function layerChangesNameThePluginsTheyAllowAndTheConstraintsTheyChange(): void
    {
        mkdir("{$this->tempDir}/plugins");

        $project = (new InspectionProject("{$this->tempDir}/plugins"))
            ->file(
                'composer.json',
                self::ROOT,
            )
            ->installed(['p/a' => '1.0.0'])
            ->file(
                'vendor/p/a/own.txt',
                "own\n",
            )
            ->file(
                'vendor/p/a/x.txt',
                "x\n",
            )
            ->file(
                'vendor/p/a/z.txt',
                "z\n",
            )
            ->file(
                'vendor/p/a/y.txt',
                "y\n",
            )
            ->file(
                'vendor/p/a/composer.json',
                json_encode(
                    [
                        'name' => 'p/a',
                        'extra' => [
                            'scaffold' => [
                                'copy' => ['own.txt'],
                                'composer' => [
                                    'config' => ['allow-plugins' => ['x/base' => true]],
                                    'require' => ['x/dep' => '^1.0'],
                                ],
                                'layers' => [
                                    'x' => [
                                        'group' => 'one',
                                        'copy' => ['x.txt'],
                                        'composer' => [
                                            'config' => ['allow-plugins' => ['x/installer' => false]],
                                            'require' => ['x/pkg' => '^1.0', 'x/other' => '^1.0'],
                                        ],
                                    ],
                                    'z' => [
                                        'group' => 'one',
                                        'copy' => ['z.txt'],
                                        'composer' => [
                                            'config' => ['allow-plugins' => ['x/installer' => true]],
                                            'require' => ['x/pkg' => '^2.0', 'x/other' => '^2.0'],
                                        ],
                                    ],
                                    'y' => [
                                        'group' => 'two',
                                        'copy' => ['y.txt'],
                                        'composer' => [
                                            'config' => ['allow-plugins' => ['x/base' => false]],
                                            'require' => ['x/dep' => '^2.0'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            );

        $project->change(
            new BufferedOutputWriter(),
            'add',
            'p/a',
            [
                'x',
                'y',
            ],
        );

        $replaced = new BufferedOutputWriter();
        $removed = new BufferedOutputWriter();

        $project->change(
            $replaced,
            'add',
            'p/a',
            ['z'],
        );
        $project->change(
            $removed,
            'remove',
            'p/a',
            ['y'],
        );

        Assert::same(
            [
                str_contains(
                    $replaced->stdoutBuffer,
                    Message::ADD_PLUGIN->getMessage('p/a', 'x/installer'),
                ),
                str_contains(
                    $replaced->stderrBuffer,
                    Message::ROOT_REQUIREMENTS_CHANGED->getMessage('x/pkg, x/other', 'x/pkg x/other'),
                ),
                str_contains(
                    $replaced->stdoutBuffer,
                    Message::ROOT_UPDATED_WITH_REQUIREMENTS->getMessage('composer.json'),
                ),
                str_contains(
                    $replaced->stdoutBuffer,
                    Message::ADD_PLUGIN->getMessage('p/a', 'x/base'),
                ),
                str_contains(
                    $removed->stdoutBuffer,
                    Message::ADD_PLUGIN->getMessage('p/a', 'x/base'),
                ),
                str_contains(
                    $removed->stderrBuffer,
                    Message::ROOT_REQUIREMENTS_CHANGED->getMessage('x/dep', 'x/dep'),
                ),
                self::document($project)['require'] ?? null,
            ],
            [
                true,
                true,
                true,
                false,
                true,
                true,
                [
                    'x/dep' => '^1.0',
                    'x/pkg' => '^2.0',
                    'x/other' => '^2.0',
                ],
            ],
            'Each plugin the change allows and each constraint it changes must be named, and no other.',
        );
    }

    public function removeOfALayerKeepsAndNamesAValueTheProjectChanged(): void
    {
        $project = $this->project('changed');

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/a',
            true,
            false,
            ['x'],
        );

        $project->file(
            'composer.json',
            str_replace(
                '"layer build"',
                '"mine"',
                (string) file_get_contents("{$project->root}/composer.json"),
            ),
        );

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run(
                    $project->context(),
                    $out,
                    'p/a',
                    true,
                    false,
                    'x',
                ),
                self::document($project)['scripts'] ?? null,
                strstr(
                    $out->stdoutBuffer,
                    Message::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.build', 'p/a'),
                ) !== false,
                self::entries($project, 'scripts'),
            ],
            [
                0,
                [
                    'build' => 'mine',
                    'test' => 'base test',
                ],
                true,
                [['scripts', 'test']],
            ],
            'The changed value must stay, be named and leave the record; the other script must be written.',
        );
    }

    public function removeOfALayerLeavesWhatAFreshAddOfTheKeptSelectionWrites(): void
    {
        $project = $this->project('removed');

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/a',
            true,
            false,
            ['x'],
        );

        $before = file_get_contents("{$project->root}/composer.json");

        $plan = new BufferedOutputWriter();
        $planCode = (new RemoveService())->run(
            $project->context(),
            $plan,
            'p/a',
            false,
            false,
            'x',
        );

        $planned = file_get_contents("{$project->root}/composer.json");

        $out = new BufferedOutputWriter();
        $code = (new RemoveService())->run(
            $project->context(),
            $out,
            'p/a',
            true,
            false,
            'x',
        );

        $fresh = $this->project('fresh');

        (new AddService())->run(
            $fresh->context(),
            new BufferedOutputWriter(),
            'p/a',
            true,
        );

        $again = new BufferedOutputWriter();

        Assert::same(
            [
                $planCode,
                $planned === $before,
                strstr(
                    $plan->stdoutBuffer,
                    '[scaffold]',
                    true,
                ) === strstr(
                    $out->stdoutBuffer,
                    '[scaffold]',
                    true,
                ),
                $code,
                file_get_contents("{$project->root}/composer.json"),
                self::entries($project),
                str_replace(
                    PHP_EOL,
                    '',
                    (string) strstr(
                        (string) strstr(
                            $out->stdoutBuffer,
                            '[scaffold] Updated',
                        ),
                        PHP_EOL,
                        true,
                    ),
                ),
                strstr(
                    $out->stderrBuffer,
                    Message::REMOVE_REQUIREMENTS_RELEASED->getMessage('x/layer, x/other', 'x/layer x/other'),
                ) !== false,
                (new AddService())->run(
                    $project->context(),
                    $again,
                    'p/a',
                    true,
                ),
                $again->stdoutBuffer,
            ],
            [
                0,
                true,
                true,
                0,
                file_get_contents("{$fresh->root}/composer.json"),
                self::entries($fresh),
                Message::ROOT_UPDATED_WITH_REQUIREMENTS->getMessage('composer.json'),
                true,
                0,
                Message::ADD_NOTHING_TO_ADD->getMessage('p/a') . PHP_EOL,
            ],
            'Composer.json and the record must match a fresh add, and adding again must find nothing to add.',
        );
    }

    public function removeOfALayerNamesAValueOfTheLayerThatTheProjectHeldBeforeTheAdd(): void
    {
        $project = $this
            ->project('held')
            ->file(
                'composer.json',
                <<<JSON
                {
                    "name": "app/app",
                    "scripts": {
                        "lint": "y lint"
                    },
                    "extra": {
                        "scaffold": {
                            "allowed-packages": []
                        }
                    }
                }

                JSON,
            );

        $project->change(
            new BufferedOutputWriter(),
            'add',
            'p/a',
            [
                'x',
                'y',
            ],
        );

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                $project->change(
                    $out,
                    'remove',
                    'p/a',
                    ['y'],
                ),
                str_contains(
                    $out->stdoutBuffer,
                    Message::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.lint', 'p/a'),
                ),
                self::document($project)['scripts'] ?? null,
            ],
            [
                0,
                true,
                [
                    'lint' => 'y lint',
                    'build' => 'layer build',
                    'test' => 'base test',
                ],
            ],
            "The value of the project must stay and be named as left: 'y lint'.",
        );
    }

    /**
     * @param string $first Value the layer `a` gives `config.foo`, as JSON.
     * @param string $second Value the layer `b` gives `config.foo` after a release, as JSON.
     * @param string $dropped Layer removed.
     * @param string $kept Layer that stays.
     */
    #[DataProvider(RemoveServiceProvider::class . '::releasedClashes')]
    public function removeOfALayerRepairsASelectionAReleaseMadeConflicting(
        string $first,
        string $second,
        string $dropped,
        string $kept,
    ): void {
        $project = $this->clashing('selected', $first, '"other": true');
        $fresh = $this->clashing('fresh', $first, "\"foo\": {$second}");

        $project->change(
            new BufferedOutputWriter(),
            'add',
            'p/c',
            [
                'a',
                'b',
            ],
        );
        $project->file(
            'vendor/p/c/composer.json',
            (string) file_get_contents("{$fresh->root}/vendor/p/c/composer.json"),
        );
        $fresh->change(
            new BufferedOutputWriter(),
            'add',
            'p/c',
            [$kept],
        );

        Assert::same(
            [
                $project->change(
                    new BufferedOutputWriter(),
                    'remove',
                    'p/c',
                    [$dropped],
                ),
                file_get_contents("{$project->root}/composer.json"),
                self::entries($project),
            ],
            [
                0,
                file_get_contents("{$fresh->root}/composer.json"),
                self::entries($fresh),
            ],
            'Exit code, composer.json and the record must be those of a fresh add of the layer that stays.',
        );
    }

    public function removeOfOneOfTwoLayersRecordsWhatStaysAsAFreshAddOfTheOther(): void
    {
        $project = $this->project('two');

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/a',
            true,
            false,
            [
                'x',
                'y',
            ],
        );

        $dropped = new BufferedOutputWriter();

        (new RemoveService())->run(
            $project->context(),
            $dropped,
            'p/a',
            true,
            false,
            'y',
        );

        $fresh = $this->project('one');

        (new AddService())->run(
            $fresh->context(),
            new BufferedOutputWriter(),
            'p/a',
            true,
            false,
            ['x'],
        );

        $shared = $this
            ->project('shared')
            ->installed(
                [
                    'p/a' => '1.0.0',
                    'p/b' => '1.0.0',
                ],
            )
            ->provider(
                'p/b',
                ['b.txt' => "b\n"],
                composer: ['scripts' => ['build' => 'layer build']],
            );

        (new AddService())->run(
            $shared->context(),
            new BufferedOutputWriter(),
            'p/a',
            true,
            false,
            ['x'],
        );
        (new AddService())->run(
            $shared->context(),
            new BufferedOutputWriter(),
            'p/b',
            true,
        );
        (new RemoveService())->run(
            $shared->context(),
            new BufferedOutputWriter(),
            'p/a',
            true,
            false,
            'x',
        );

        Assert::same(
            [
                file_get_contents("{$project->root}/composer.json"),
                self::entries($project),
                self::document($shared)['scripts'] ?? null,
                str_contains(
                    $dropped->stdoutBuffer,
                    Message::ROOT_UPDATED->getMessage('composer.json'),
                ),
            ],
            [
                file_get_contents("{$fresh->root}/composer.json"),
                self::entries($fresh),
                [
                    'build' => 'layer build',
                    'test' => 'base test',
                ],
                true,
            ],
            'The layer that stays must be recorded for the provider, and a value another provider gives must stay.',
        );
    }

    public function replacementOfALayerNamesAValueTheProjectChangedThatTheNewLayerDoesNotGive(): void
    {
        $project = $this->project('replaced');

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/a',
            true,
            false,
            ['x'],
        );

        $project->file(
            'composer.json',
            str_replace(
                ['"x/other": "^1.0"', '"layer build"'],
                ['"x/other": "^9.0"', '"mine"'],
                (string) file_get_contents("{$project->root}/composer.json"),
            ),
        );

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new AddService())->run(
                    $project->context(),
                    $out,
                    'p/a',
                    true,
                    false,
                    ['z'],
                ),
                str_contains(
                    $out->stdoutBuffer,
                    Message::REMOVE_CONTRIBUTION_LEFT->getMessage('require-dev.x/other', 'p/a'),
                ),
                str_contains(
                    $out->stdoutBuffer,
                    Message::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.build', 'p/a'),
                ),
                str_contains(
                    $out->stdoutBuffer,
                    Message::ADD_VALUE_KEPT->getMessage('scripts.build', 'p/a'),
                ),
                str_contains(
                    $out->stderrBuffer,
                    Message::REMOVE_REQUIREMENTS_RELEASED->getMessage('x/layer', 'x/layer'),
                ),
                self::document($project)['require-dev'] ?? null,
                str_contains(
                    (string) file_get_contents("{$project->root}/composer.json"),
                    '"p/a": "z"',
                ),
            ],
            [
                0,
                true,
                false,
                true,
                true,
                [
                    'x/dev' => '^1.0',
                    'x/other' => '^9.0',
                ],
                true,
            ],
            'The changed value must stay and be named, and the new layer must take the place of the old one.',
        );
    }

    /**
     * Writes a project with `p/c` installed, whose layers `a` and `b` of two groups each ship a file and give `config`.
     *
     * @param string $name Directory of the project, below the temporary directory.
     * @param string $first Value the layer `a` gives `config.foo`, as JSON.
     * @param string $second Member the layer `b` gives `config`, as JSON.
     *
     * @return InspectionProject Builder of the project.
     */
    private function clashing(string $name, string $first, string $second): InspectionProject
    {
        mkdir("{$this->tempDir}/{$name}");

        return (new InspectionProject("{$this->tempDir}/{$name}"))
            ->file(
                'composer.json',
                self::ROOT,
            )
            ->installed(['p/c' => '1.0.0'])
            ->file(
                'vendor/p/c/a.txt',
                "a\n",
            )
            ->file(
                'vendor/p/c/b.txt',
                "b\n",
            )
            ->file(
                'vendor/p/c/composer.json',
                <<<JSON
                {
                    "name": "p/c",
                    "extra": {
                        "scaffold": {
                            "layers": {
                                "a": {"group": "g1", "copy": ["a.txt"], "composer": {"config": {"foo": {$first}}}},
                                "b": {"group": "g2", "copy": ["b.txt"], "composer": {"config": {{$second}}}}
                            }
                        }
                    }
                }
                JSON,
            );
    }

    /**
     * Returns the root `composer.json` of a project decoded as arrays.
     *
     * @param InspectionProject $project Project that holds the manifest.
     *
     * @return array<array-key, mixed>
     */
    private static function document(InspectionProject $project): array
    {
        $document = json_decode(
            (string) file_get_contents("{$project->root}/composer.json"),
            true,
        );

        return is_array($document)
            ? $document
            : [];
    }

    /**
     * Returns the record of the lock as sorted lines followed by its created containers, so two records that hold the
     * same entries in another order compare equal; or the paths recorded in one section.
     *
     * @param InspectionProject $project Project that holds the lock.
     * @param string $section Section whose paths are returned, or an empty string for the whole record.
     *
     * @return list<mixed>
     */
    private static function entries(InspectionProject $project, string $section = ''): array
    {
        $record = json_decode(
            json_encode(
                $project->lock()->composer(),
                JSON_THROW_ON_ERROR,
            ),
            true,
        );
        $record = is_array($record) ? $record : [];
        $entries = is_array($record['entries'] ?? null) ? $record['entries'] : [];

        $lines = [];

        foreach ($entries as $entry) {
            $path = is_array($entry) && is_array($entry['path'] ?? null) ? $entry['path'] : [];

            if ($section === '') {
                $lines[] = json_encode(
                    $entry,
                    JSON_THROW_ON_ERROR,
                );
            } elseif (($path[0] ?? null) === $section) {
                $lines[] = $path;
            }
        }

        if ($section === '') {
            sort($lines);

            $lines[] = json_encode(
                $record['created'] ?? [],
                JSON_THROW_ON_ERROR,
            );
        }

        return $lines;
    }

    /**
     * Writes a project with `p/a` installed: a provider with a file of its own, whose `composer` the layer `x`
     * replaces section by section, and a layer `y` of another group that replaces its scripts.
     *
     * @param string $name Directory of the project, below the temporary directory.
     *
     * @return InspectionProject Builder of the project.
     */
    private function project(string $name): InspectionProject
    {
        mkdir("{$this->tempDir}/{$name}");

        return (new InspectionProject("{$this->tempDir}/{$name}"))
            ->file(
                'composer.json',
                self::ROOT,
            )
            ->installed(['p/a' => '1.0.0'])
            ->file(
                'vendor/p/a/own.txt',
                "own\n",
            )
            ->file(
                'vendor/p/a/x.txt',
                "x\n",
            )
            ->file(
                'vendor/p/a/y.txt',
                "y\n",
            )
            ->file(
                'vendor/p/a/composer.json',
                json_encode(
                    [
                        'name' => 'p/a',
                        'extra' => [
                            'scaffold' => [
                                'copy' => [
                                    [
                                        'from' => 'own.txt',
                                        'to' => 'own.txt',
                                    ],
                                ],
                                'composer' => [
                                    'scripts' => [
                                        'build' => 'base build',
                                        'test' => 'base test',
                                    ],
                                    'config' => [
                                        'platform' => ['php' => '8.3'],
                                        'sort-packages' => true,
                                    ],
                                    'extra' => ['tools' => ['base', 'shared']],
                                    'require' => ['x/tool' => '^1.0'],
                                    'require-dev' => ['x/dev' => '^1.0'],
                                ],
                                'layers' => [
                                    'x' => [
                                        'group' => 'one',
                                        'copy' => [
                                            [
                                                'from' => 'x.txt',
                                                'to' => 'x.txt',
                                            ],
                                        ],
                                        'composer' => [
                                            'scripts' => ['build' => 'layer build'],
                                            'config' => ['platform' => ['php' => '8.4']],
                                            'extra' => ['tools' => ['x', 'shared']],
                                            'require' => [
                                                'x/tool' => '^2.0',
                                                'x/layer' => '^1.0',
                                            ],
                                            'require-dev' => ['x/other' => '^1.0'],
                                        ],
                                    ],
                                    'z' => [
                                        'group' => 'one',
                                        'copy' => [
                                            [
                                                'from' => 'y.txt',
                                                'to' => 'z.txt',
                                            ],
                                        ],
                                    ],
                                    'y' => [
                                        'group' => 'two',
                                        'copy' => [
                                            [
                                                'from' => 'y.txt',
                                                'to' => 'y.txt',
                                            ],
                                        ],
                                        'composer' => ['scripts' => ['lint' => 'y lint']],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            );
    }
}
