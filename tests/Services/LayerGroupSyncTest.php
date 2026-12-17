<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Exception\LayerSelectionException;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Manifest\{FileMapping, ManifestExpander, ManifestLoader, ManifestSchema, ProviderLayers};
use PHPForge\Scaffold\Scaffold\{ExpectedState, MappingMerger, ScaffoldRunner};
use PHPForge\Scaffold\Services\{AddService, ContributionRecord, RemoveService, StatusService, SyncService};
use PHPForge\Scaffold\Services\{ProviderContributions, ProviderLines, RootManifest};
use PHPForge\Scaffold\Tests\Provider\LayerGroupSyncProvider;
use PHPForge\Scaffold\Tests\Support\{BufferedOutputWriter, FileAssert, InspectionProject, TempDirectoryTrait};
use stdClass;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

use function array_keys;
use function array_map;
use function file_get_contents;
use function is_array;
use function json_decode;
use function json_encode;
use function preg_match;
use function str_contains;
use function str_replace;

use const JSON_THROW_ON_ERROR;
use const PHP_EOL;

/**
 * Unit tests for the layers a project takes of several groups of one provider, through {@see SyncService},
 * {@see AddService} and {@see RemoveService}.
 *
 * {@see LayerGroupSyncProvider} for test case data providers.
 */
#[Test]
#[Covers(AddService::class)]
#[Covers(ContributionRecord::class)]
#[Covers(ExpectedState::class)]
#[Covers(ManifestLoader::class)]
#[Covers(ManifestSchema::class)]
#[Covers(MappingMerger::class)]
#[Covers(ProviderLayers::class)]
#[Covers(RemoveService::class)]
#[Covers(ScaffoldRunner::class)]
#[Covers(ConsoleMessage::class)]
#[Covers(LayerSelectionException::class)]
#[Covers(ProviderContributions::class)]
#[Covers(ProviderLines::class)]
#[Covers(RootManifest::class)]
final class LayerGroupSyncTest
{
    use TempDirectoryTrait;

    /**
     * Root `composer.json` of the project before anything is added.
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

    /**
     * @param list<string> $layers Layers the project selects.
     * @param string $layer Layer of the selection added again.
     */
    #[DataProvider(LayerGroupSyncProvider::class . '::orderedSelections')]
    public function addLeavesASelectionOfTheSameLayersAsItIsWritten(array $layers, string $layer): void
    {
        $project = $this->project();

        $project->file('composer.json', self::root($layers));

        Assert::same(
            [
                $project->change(new BufferedOutputWriter(), 'add', 'p/runtime', [$layer]),
                self::scaffold($this->tempDir)['layer'] ?? null,
            ],
            [
                0,
                ['p/runtime' => $layers],
            ],
            'A list of the same layers in another order than the declaration must be left as it is written.',
        );
    }

    public function addOfASecondGroupKeepsTheFirstLayerAndRecordsOnlyWhatTheNewLayerWrites(): void
    {
        $project = $this->project();

        $add = new AddService();

        $add->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/runtime',
            true,
            false,
            ['nginx'],
        );

        $single = [
            self::scaffold($this->tempDir)['layer'] ?? null,
            json_encode($project->lock()->composer()),
        ];

        $second = new BufferedOutputWriter();
        $again = new BufferedOutputWriter();

        $secondCode = $add->run(
            $project->context(),
            $second,
            'p/runtime',
            true,
            false,
            ['vscode', ''],
        );
        $againCode = $add->run(
            $project->context(),
            $again,
            'p/runtime',
            true,
            false,
            ['vscode'],
        );

        Assert::same(
            [
                $single,
                $secondCode,
                self::scaffold($this->tempDir)['layer'] ?? null,
                $againCode,
                $again->stdoutBuffer,
                json_encode($project->lock()->composer()),
            ],
            [
                [
                    ['p/runtime' => 'nginx'],
                    '{"created":[["config"],["config","allow-plugins"],["require"],["scripts"]],"entries":['
                    . '{"path":["extra","runtime"],"value":"p\/runtime","providers":["p\/runtime"]},'
                    . '{"path":["config","allow-plugins","x\/nginx"],"value":true,"providers":["p\/runtime"]},'
                    . '{"path":["config","allow-plugins","x\/shared"],"value":true,"providers":["p\/runtime"]},'
                    . '{"path":["require","x\/nginx"],"value":"^1.0","providers":["p\/runtime"]},'
                    . '{"path":["scripts","serve"],"value":"nginx serve","providers":["p\/runtime"]}]}',
                ],
                0,
                [
                    'p/runtime' => [
                        'vscode',
                        'nginx',
                    ],
                ],
                0,
                ConsoleMessage::ADD_NOTHING_TO_ADD->getMessage('p/runtime') . PHP_EOL,
                '{"created":[["config"],["config","allow-plugins"],["require-dev"],["require"],["scripts"]],"entries":['
                . '{"path":["extra","runtime"],"value":"p\/runtime","providers":["p\/runtime"]},'
                . '{"path":["config","allow-plugins","x\/vscode"],"value":true,"providers":["p\/runtime#vscode"]},'
                . '{"path":["require-dev","x\/vscode"],"value":"^1.0","providers":["p\/runtime#vscode"]},'
                . '{"path":["config","allow-plugins","x\/nginx"],"value":true,"providers":["p\/runtime#nginx"]},'
                . '{"path":["config","allow-plugins","x\/shared"],"value":true,"providers":["p\/runtime#nginx"]},'
                . '{"path":["require","x\/nginx"],"value":"^1.0","providers":["p\/runtime#nginx"]},'
                . '{"path":["scripts","serve"],"value":"nginx serve","providers":["p\/runtime#nginx"]}]}',
            ],
            'One layer is owned by the package; a second records each layer as a fresh add of both; a repeat adds nothing.',
        );
        Assert::string($second->stdoutBuffer)->contains(
            ConsoleMessage::ADD_PLUGIN->getMessage('p/runtime', 'x/vscode') . PHP_EOL,
            'Plan must name the plugin of the new layer.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/.vscode/launch.json",
            "vscode\n",
            'File of the new layer must be written.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/docker/nginx.conf",
            "nginx\n",
            'File of the first layer must stay.',
        );
    }

    public function addOfLayersWithAnEmptyComposerSectionKeepsTheEntriesOfTheOtherLayer(): void
    {
        $project = $this->project()
            ->file(
                'vendor/p/empty/composer.json',
                json_encode(
                    [
                        'name' => 'p/empty',
                        'extra' => [
                            'scaffold' => [
                                'copy' => ['stubs'],
                                'layers' => [
                                    'x' => [
                                        'group' => 'one',
                                        'composer' => ['scripts' => ['build' => 'x build']],
                                    ],
                                    'y' => [
                                        'group' => 'two',
                                        'composer' => ['scripts' => new stdClass()],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->file('vendor/p/empty/stubs/e.txt', "e\n")
            ->installed(
                [
                    'p/runtime' => '1.0.0',
                    'p/empty' => '1.0.0',
                ],
            );

        Assert::same(
            [
                (new AddService())->run(
                    $project->context(),
                    new BufferedOutputWriter(),
                    'p/empty',
                    true,
                    false,
                    [
                        'x',
                        'y',
                    ],
                ),
                self::document($this->tempDir)['scripts'] ?? null,
            ],
            [
                0,
                ['build' => 'x build'],
            ],
            'An empty section must add nothing and keep the entries the other layer contributes.',
        );
    }

    public function addTakesSeveralLayersAtOnceAndRecordsEachForItsLayer(): void
    {
        $project = $this->project()->file(
            'composer.json',
            <<<JSON
            {
                "name": "app/app",
                "require-dev": {"x/nginx": "^0.9"},
                "extra": {
                    "scaffold": {
                        "allowed-packages": []
                    }
                }
            }

            JSON,
        );

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new AddService())->run(
                    $project->context(),
                    $out,
                    'p/runtime',
                    true,
                    false,
                    [
                        'nginx',
                        'vscode',
                    ],
                ),
                self::scaffold($this->tempDir),
                json_encode($project->lock()->composer()),
            ],
            [
                0,
                [
                    'allowed-packages' => ['p/runtime'],
                    'layer' => [
                        'p/runtime' => [
                            'vscode',
                            'nginx',
                        ],
                    ],
                ],
                '{"created":[["config"],["config","allow-plugins"],["scripts"]],"entries":['
                . '{"path":["extra","runtime"],"value":"p\/runtime","providers":["p\/runtime"]},'
                . '{"path":["config","allow-plugins","x\/vscode"],"value":true,"providers":["p\/runtime#vscode"]},'
                . '{"path":["require-dev","x\/vscode"],"value":"^1.0","providers":["p\/runtime#vscode"]},'
                . '{"path":["config","allow-plugins","x\/nginx"],"value":true,"providers":["p\/runtime#nginx"]},'
                . '{"path":["config","allow-plugins","x\/shared"],"value":true,"providers":["p\/runtime#nginx"]},'
                . '{"path":["scripts","serve"],"value":"nginx serve","providers":["p\/runtime#nginx"]}]}',
            ],
            'Layers must be in declaration order, entries owned per layer, no requirement held in the other section.',
        );
        Assert::string($out->stdoutBuffer)->contains(
            ConsoleMessage::ADD_PLUGIN->getMessage('p/runtime', 'x/vscode') . PHP_EOL
            . ConsoleMessage::ADD_PLUGIN->getMessage('p/runtime', 'x/nginx'),
            'Plan must name the plugins of both layers.',
        );
    }

    public function contributionsOfTwoLayersThatDisagreeStopTheAdd(): void
    {
        $project = $this->project()
            ->file(
                'vendor/p/conflict/composer.json',
                json_encode(
                    [
                        'name' => 'p/conflict',
                        'extra' => [
                            'scaffold' => [
                                'copy' => ['stubs'],
                                'layers' => [
                                    'a' => [
                                        'group' => 'one',
                                        'composer' => [
                                            'scripts' => ['serve' => 'a'],
                                            'config' => ['platform' => ['php' => '8.3']],
                                        ],
                                    ],
                                    'b' => [
                                        'group' => 'two',
                                        'composer' => ['config' => ['platform' => ['php' => '8.4']]],
                                    ],
                                    'd' => [
                                        'group' => 'four',
                                        'composer' => ['config' => ['platform' => 'none']],
                                    ],
                                    'c' => [
                                        'group' => 'three',
                                        'composer' => ['scripts' => ['serve' => 'c']],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->file('vendor/p/conflict/stubs/c.txt', "c\n")
            ->installed(
                [
                    'p/runtime' => '1.0.0',
                    'p/conflict' => '1.0.0',
                ],
            );

        $nested = new BufferedOutputWriter();
        $value = new BufferedOutputWriter();
        $object = new BufferedOutputWriter();

        Assert::same(
            [
                (new AddService())->run(
                    $project->context(),
                    $nested,
                    'p/conflict',
                    true,
                    false,
                    [
                        'b',
                        'a',
                    ],
                ),
                $nested->stderrBuffer,
                (new AddService())->run(
                    $project->context(),
                    $value,
                    'p/conflict',
                    true,
                    false,
                    [
                        'c',
                        'a',
                    ],
                ),
                $value->stderrBuffer,
                (new AddService())->run(
                    $project->context(),
                    $object,
                    'p/conflict',
                    true,
                    false,
                    [
                        'd',
                        'a',
                    ],
                ),
                $object->stderrBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
            ],
            [
                1,
                Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
                    'p/conflict',
                    Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'b', 'config.platform.php'),
                ) . PHP_EOL,
                1,
                Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
                    'p/conflict',
                    Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'c', 'scripts.serve'),
                ) . PHP_EOL,
                1,
                Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
                    'p/conflict',
                    Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'd', 'config.platform'),
                ) . PHP_EOL,
                self::ROOT,
            ],
            'Two layers that give one key different values must stop the add, named in declaration order.',
        );
    }

    public function layersOfAGroupThatTakesSeveralAreAddedAndRemovedOneByOne(): void
    {
        $extension = static fn(string $name): array => [
            'group' => 'extensions',
            'requires-groups' => ['runtime'],
            'copy' => [
                [
                    'from' => "layers/{$name}",
                    'to' => '.',
                ],
            ],
        ];

        $project = (new InspectionProject($this->tempDir))
            ->file('composer.json', self::ROOT)
            ->installed(['p/runtime' => '1.0.0'])
            ->file(
                'vendor/p/runtime/composer.json',
                json_encode(
                    [
                        'name' => 'p/runtime',
                        'extra' => [
                            'scaffold' => [
                                'modes' => ['docker/php/extensions' => 'append'],
                                'groups' => [
                                    'extensions' => [
                                        'multiple' => true,
                                        'summary' => 'PHP extensions to add to the image.',
                                    ],
                                ],
                                'layers' => [
                                    'nginx' => [
                                        'group' => 'runtime',
                                        'copy' => [
                                            [
                                                'from' => 'layers/nginx',
                                                'to' => '.',
                                            ],
                                        ],
                                    ],
                                    'yaml' => $extension('yaml'),
                                    'soap' => $extension('soap'),
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->file('vendor/p/runtime/layers/nginx/docker/nginx.conf', "nginx\n")
            ->file('vendor/p/runtime/layers/yaml/docker/php/extensions', "yaml\n")
            ->file('vendor/p/runtime/layers/soap/docker/php/extensions', "soap\n");

        $added = $project->change(new BufferedOutputWriter(), 'add', 'p/runtime', ['nginx', 'yaml', 'soap']);
        $all = [
            self::scaffold($this->tempDir)['layer'] ?? null,
            file_get_contents("{$this->tempDir}/docker/php/extensions"),
        ];
        $removed = $project->change(new BufferedOutputWriter(), 'remove', 'p/runtime', ['yaml']);
        $left = [
            self::scaffold($this->tempDir)['layer'] ?? null,
            file_get_contents("{$this->tempDir}/docker/php/extensions"),
        ];
        $again = $project->change(new BufferedOutputWriter(), 'add', 'p/runtime', ['yaml']);

        Assert::same(
            [
                $added,
                $all,
                $removed,
                $left,
                $again,
                self::scaffold($this->tempDir)['layer'] ?? null,
                file_get_contents("{$this->tempDir}/docker/php/extensions"),
            ],
            [
                0,
                [
                    [
                        'p/runtime' => [
                            'nginx',
                            'yaml',
                            'soap',
                        ],
                    ],
                    "yaml\n\nsoap\n",
                ],
                0,
                [
                    [
                        'p/runtime' => [
                            'nginx',
                            'soap',
                        ],
                    ],
                    "soap\n",
                ],
                0,
                [
                    'p/runtime' => [
                        'nginx',
                        'yaml',
                        'soap',
                    ],
                ],
                "yaml\n\nsoap\n",
            ],
            'Each layer of a group that takes several must be added and removed without touching the others.',
        );
    }

    public function layersOfAProviderStackOnTheFileAnEarlierProviderAddsTo(): void
    {
        $project = $this->project()
            ->provider(
                'p/base',
                ['.gitignore' => "/vendor/\n"],
                modes: ['.gitignore' => 'append'],
            )
            ->installed(
                [
                    'p/base' => '1.0.0',
                    'p/runtime' => '1.0.0',
                ],
            )
            ->file(
                'composer.json',
                self::root(
                    [
                        'vscode',
                        'nginx'],
                    [
                        'p/base',
                        'p/runtime',
                        'p/base',
                        'p/runtime'],
                ),
            );

        Assert::same(
            [
                (new SyncService())->run(
                    $project->context(),
                    new BufferedOutputWriter(),
                ),
                file_get_contents("{$this->tempDir}/.gitignore"),
                (new SyncService())->run(
                    $project->context(),
                    new BufferedOutputWriter(),
                ),
                file_get_contents("{$this->tempDir}/.gitignore"),
            ],
            [
                0,
                "/vendor/\n\n/.vscode/*\n\n/runtime/\n",
                0,
                "/vendor/\n\n/.vscode/*\n\n/runtime/\n",
            ],
            'The stubs of both layers must follow the stub of the earlier provider, each once.',
        );
    }

    public function layersOfSeveralGroupsAreAppliedInDeclarationOrderAndStackTheFilesTheyAddTo(): void
    {
        $project = $this->project()->file('composer.json', self::root(['xdebug', 'nginx', 'vscode']));

        $out = new BufferedOutputWriter();

        Assert::same(
            (new SyncService())->run($project->context(), $out),
            0,
            "Exit code must be '0'.",
        );

        $lock = (string) file_get_contents($project->lock()->getPath());

        Assert::same(
            [
                file_get_contents("{$this->tempDir}/.gitignore"),
                file_get_contents("{$this->tempDir}/README.md"),
                file_get_contents("{$this->tempDir}/.vscode/launch.json"),
                file_get_contents("{$this->tempDir}/docker/nginx.conf"),
                file_get_contents("{$this->tempDir}/docker/xdebug.ini"),
                $project->lock()->read()['files']['.gitignore']['source'] ?? null,
                $project->lock()->read()['files']['README.md']['source'] ?? null,
                array_keys($project->lock()->read()['providers']),
            ],
            [
                "/.vscode/*\n\n/runtime/\n",
                "# xdebug\n# nginx\n",
                "vscode\n",
                "nginx\n",
                "xdebug\n",
                'layers/nginx/.gitignore',
                'layers/xdebug/README.md',
                ['p/runtime'],
            ],
            'Each layer must ship its files, and a file two layers add to must hold both stubs in declaration order.',
        );

        $again = new BufferedOutputWriter();

        Assert::same(
            [
                (new SyncService())->run(
                    $project->context(),
                    $again,
                ),
                file_get_contents($project->lock()->getPath()),
                file_get_contents("{$this->tempDir}/.gitignore"),
            ],
            [
                0,
                $lock,
                "/.vscode/*\n\n/runtime/\n",
            ],
            'A second sync must leave the files and the lock as they are.',
        );
        FileAssert::fileDoesNotExist(
            "{$this->tempDir}/.idea/php.xml",
            'File of a layer that is not selected must not be written.',
        );

        $stacks = [];

        $mappings = (new ManifestLoader(new ManifestSchema(), new ManifestExpander()))
            ->manifestFromPath(
                'p/runtime',
                "{$this->tempDir}/vendor/p/runtime",
                [
                    'xdebug',
                    'nginx',
                    'vscode',
                ],
            )
            ->mappings;

        foreach ($mappings as $mapping) {
            $stacks[$mapping->destination] = [
                $mapping->source,
                ...array_map(static fn(FileMapping $part): string => $part->source, $mapping->stack),
            ];
        }

        Assert::same(
            $stacks,
            [
                '.gitignore' => [
                    'layers/nginx/.gitignore',
                    'layers/vscode/.gitignore',
                ],
                '.vscode/launch.json' => ['layers/vscode/.vscode/launch.json'],
                'README.md' => [
                    'layers/xdebug/README.md',
                    'layers/nginx/README.md',
                ],
                'docker/nginx.conf' => ['layers/nginx/docker/nginx.conf'],
                'docker/xdebug.ini' => ['layers/xdebug/docker/xdebug.ini'],
            ],
            'Each destination must be shipped by the last layer, with the stubs of the earlier layers under it.',
        );
    }

    public function layersThatGiveOnePatternDifferentValuesFailTheRunUntilOneOfThemIsDropped(): void
    {
        $project = $this->project()
            ->file(
                'vendor/p/runtime/composer.json',
                json_encode(
                    [
                        'name' => 'p/runtime',
                        'extra' => [
                            'scaffold' => [
                                'layers' => [
                                    'nginx' => [
                                        'group' => 'runtime',
                                        'copy' => ['layers/nginx'],
                                        'modes' => ['README.md' => 'append'],
                                    ],
                                    'xdebug' => [
                                        'group' => 'debug',
                                        'copy' => ['layers/xdebug'],
                                        'modes' => ['README.md' => 'prepend'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->file('composer.json', self::root(['nginx']));

        $failure = Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
            'p/runtime',
            Message::MANIFEST_LAYER_MAP_CONFLICT->getMessage('nginx', 'xdebug', 'README.md', 'modes'),
        ) . PHP_EOL;

        $add = new BufferedOutputWriter();
        $sync = new BufferedOutputWriter();
        $remove = new BufferedOutputWriter();

        $addCode = (new AddService())->run(
            $project->context(),
            $add,
            'p/runtime',
            true,
            false,
            ['xdebug'],
        );

        $added = file_get_contents("{$this->tempDir}/composer.json");

        $project->file(
            'composer.json',
            self::root(['nginx', 'xdebug']),
        );

        Assert::same(
            [
                $addCode,
                $add->stderrBuffer,
                $added,
                (new SyncService())->run(
                    $project->context(),
                    $sync,
                ),
                $sync->stderrBuffer,
                (new RemoveService())->run(
                    $project->context(),
                    $remove,
                    'p/runtime',
                    true,
                    false,
                    'xdebug',
                ),
                $remove->stderrBuffer,
                self::scaffold($this->tempDir)['layer'] ?? null,
                (new SyncService())->run(
                    $project->context(),
                    new BufferedOutputWriter(),
                ),
            ],
            [
                1,
                $failure,
                self::root(['nginx']),
                1,
                $failure,
                0,
                '',
                ['p/runtime' => 'nginx'],
                0,
            ],
            'Add and sync must name both layers; dropping one of them must repair the selection.',
        );
    }

    public function removeOfALayerRecordedForItsProviderTakesBackWhatOnlyThatLayerContributes(): void
    {
        $project = $this->project()
            ->provider(
                'p/base',
                ['base.txt' => "base\n"],
                composer: ['config' => ['allow-plugins' => ['x/base' => true]]],
            )
            ->installed(
                [
                    'p/base' => '1.0.0',
                    'p/runtime' => '1.0.0',
                ],
            );

        $add = new AddService();

        $add->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/runtime',
            true,
            false,
            ['phpstorm'],
        );
        $add->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/base',
            true,
        );
        $add->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/runtime',
            true,
            false,
            ['nginx'],
        );

        Assert::same(
            [
                (new RemoveService())->run(
                    $project->context(),
                    new BufferedOutputWriter(),
                    'p/runtime',
                    true,
                    false,
                    'phpstorm',
                ),
                self::document($this->tempDir)['config'] ?? null,
                self::scaffold($this->tempDir)['layer'] ?? null,
                json_encode($project->lock()->composer()),
            ],
            [
                0,
                [
                    'allow-plugins' => [
                        'x/base' => true,
                        'x/nginx' => true,
                        'x/shared' => true,
                    ],
                ],
                ['p/runtime' => 'nginx'],
                '{"created":[["config"],["config","allow-plugins"],["require"],["scripts"]],"entries":['
                . '{"path":["config","allow-plugins","x\\/base"],"value":true,"providers":["p\\/base"]},'
                . '{"path":["extra","runtime"],"value":"p\\/runtime","providers":["p\\/runtime"]},'
                . '{"path":["config","allow-plugins","x\\/nginx"],"value":true,"providers":["p\\/runtime"]},'
                . '{"path":["config","allow-plugins","x\\/shared"],"value":true,"providers":["p\\/runtime"]},'
                . '{"path":["require","x\\/nginx"],"value":"^1.0","providers":["p\\/runtime"]},'
                . '{"path":["scripts","serve"],"value":"nginx serve","providers":["p\\/runtime"]}]}',
            ],
            'Only what the dropped layer alone contributes must go; the rest stays, owned by who contributes it.',
        );
    }

    public function removeOfALayerTakesBackOnlyWhatThatLayerContributesAndOrphansItsFiles(): void
    {
        $project = $this->project();

        $add = new AddService();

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
            'p/runtime',
            true,
            false,
            ['vscode', 'xdebug'],
        );

        $plan = new BufferedOutputWriter();
        $out = new BufferedOutputWriter();

        $planCode = (new RemoveService())->run(
            $project->context(),
            $plan,
            'p/runtime',
            false,
            false,
            'vscode',
        );
        $code = (new RemoveService())->run(
            $project->context(),
            $out,
            'p/runtime',
            true,
            false,
            'vscode',
        );

        Assert::same(
            [
                $planCode,
                $code,
                self::document($this->tempDir),
                json_encode($project->lock()->composer()),
            ],
            [
                0,
                0,
                [
                    'name' => 'app/app',
                    'extra' => [
                        'scaffold' => [
                            'allowed-packages' => ['p/runtime'],
                            'layer' => [
                                'p/runtime' => [
                                    'nginx',
                                    'xdebug',
                                ],
                            ],
                        ],
                        'runtime' => 'p/runtime',
                    ],
                    'config' => [
                        'allow-plugins' => [
                            'x/nginx' => true,
                            'x/shared' => true,
                        ],
                    ],
                    'require' => ['x/nginx' => '^1.0'],
                    'scripts' => ['serve' => 'nginx serve'],
                ],
                '{"created":[["config"],["config","allow-plugins"],["require"],["scripts"]],"entries":['
                . '{"path":["extra","runtime"],"value":"p\\/runtime","providers":["p\\/runtime"]},'
                . '{"path":["config","allow-plugins","x\\/nginx"],"value":true,"providers":["p\\/runtime#nginx"]},'
                . '{"path":["config","allow-plugins","x\\/shared"],"value":true,"providers":["p\\/runtime#nginx"]},'
                . '{"path":["require","x\\/nginx"],"value":"^1.0","providers":["p\\/runtime#nginx"]},'
                . '{"path":["scripts","serve"],"value":"nginx serve","providers":["p\\/runtime#nginx"]}]}',
            ],
            'Only the entries of the dropped layer must leave composer.json and the record, with its selection.',
        );
        Assert::string($plan->stdoutBuffer)->contains(
            '"x/vscode": true',
            'Plan must show what leaves.',
        );
        Assert::string($out->stderrBuffer)->contains(
            '.vscode/launch.json',
            'File only the dropped layer shipped must be reported as an orphan.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/.vscode/launch.json",
            "vscode\n",
            'File of the dropped layer must stay until it is pruned.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/.gitignore",
            "/runtime/\n",
            'A file the layers add to must lose the lines only the dropped layer ships.',
        );

        $last = new BufferedOutputWriter();

        (new RemoveService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/runtime',
            true,
            false,
            'xdebug',
        );

        Assert::same(
            [
                (new RemoveService())->run(
                    $project->context(),
                    $last,
                    'p/runtime',
                    true,
                    false,
                    'nginx',
                ),
                $last->stderrBuffer,
                self::scaffold($this->tempDir)['layer'] ?? null,
            ],
            [
                1,
                ConsoleMessage::REMOVE_LAYER_LAST->getMessage('p/runtime', 'nginx', 'p/runtime') . PHP_EOL,
                ['p/runtime' => 'nginx'],
            ],
            'One layer left must be written as its name, and the last layer of a provider that ships only layers '
            . 'must stay.',
        );
    }

    public function removeOfALayerTakesBackWhatItsProviderRecordedUnlessWhatStaysContributesIt(): void
    {
        $manifest = static fn(array $x): string => json_encode(
            [
                'name' => 'p/one',
                'extra' => [
                    'scaffold' => [
                        'copy' => ['stubs'],
                        'composer' => ['config' => ['sort-packages' => true]],
                        'layers' => [
                            'x' => [
                                'group' => 'one',
                                'composer' => ['scripts' => $x],
                            ],
                            'y' => [
                                'group' => 'two',
                                'composer' => ['scripts' => ['shared' => 'shared']],
                            ],
                        ],
                    ],
                ],
            ],
            JSON_THROW_ON_ERROR,
        );

        $project = $this->project()
            ->file(
                'vendor/p/one/composer.json',
                $manifest(['legacy' => 'x legacy', 'edited' => 'x edited', 'shared' => 'shared']),
            )
            ->file('vendor/p/one/stubs/one.txt', "one\n")
            ->installed(
                [
                    'p/runtime' => '1.0.0',
                    'p/one' => '1.0.0',
                ],
            );

        $add = new AddService();

        // One layer is recorded under the package name, as before groups; the second layer writes nothing new.
        $add->run($project->context(), new BufferedOutputWriter(), 'p/one', true, false, ['x']);
        $add->run($project->context(), new BufferedOutputWriter(), 'p/one', true, false, ['y']);

        // A provider update takes `legacy` out of the layer, and the project changes `edited`.
        $project->file('vendor/p/one/composer.json', $manifest(['edited' => 'x edited', 'shared' => 'shared']));
        $project->file(
            'composer.json',
            str_replace('"x edited"', '"mine"', (string) file_get_contents("{$this->tempDir}/composer.json")),
        );

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run($project->context(), $out, 'p/one', true, false, 'x'),
                self::document($this->tempDir)['config'] ?? null,
                self::document($this->tempDir)['scripts'] ?? null,
                str_contains(
                    $out->stdoutBuffer,
                    ConsoleMessage::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.edited', 'p/one'),
                ),
                json_encode($project->lock()->composer()),
            ],
            [
                0,
                ['sort-packages' => true],
                [
                    'edited' => 'mine',
                    'shared' => 'shared',
                ],
                true,
                '{"created":[["config"]],"entries":['
                . '{"path":["config","sort-packages"],"value":true,"providers":["p\\/one"]},'
                . '{"path":["scripts","shared"],"value":"shared","providers":["p\\/one"]}]}',
            ],
            'What the provider and the kept layer contribute must stay, an edited value must be named, the rest must go.',
        );
    }

    public function removeOfALayerThatAnotherLayerNeedsOrThatIsNotTakenIsRefused(): void
    {
        $project = $this->project()->file('composer.json', self::root(['nginx', 'vscode']));

        $required = new BufferedOutputWriter();
        $absent = new BufferedOutputWriter();
        $broken = new BufferedOutputWriter();

        $requiredCode = (new RemoveService())->run(
            $project->context(),
            $required,
            'p/runtime',
            true,
            false,
            'nginx',
        );
        $absentCode = (new RemoveService())->run(
            $project->context(),
            $absent,
            'p/runtime',
            true,
            false,
            'phpstorm',
        );

        $project->file(
            'vendor/p/runtime/composer.json',
            '{"extra": {"scaffold": {"layers": "nginx"}}}',
        );

        $brokenCode = (new RemoveService())->run(
            $project->context(),
            $broken,
            'p/runtime',
            true,
            false,
            'nginx',
        );

        Assert::same(
            [
                $requiredCode,
                $required->stderrBuffer,
                $absentCode,
                $absent->stderrBuffer,
                $brokenCode,
                $broken->stderrBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
            ],
            [
                1,
                ConsoleMessage::REMOVE_LAYER_REQUIRED->getMessage('vscode', 'runtime', 'p/runtime', 'vscode') . PHP_EOL,
                1,
                ConsoleMessage::REMOVE_LAYER_NOT_SELECTED->getMessage('phpstorm', 'p/runtime') . PHP_EOL,
                1,
                Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
                    'p/runtime',
                    Message::MANIFEST_LAYERS_NOT_OBJECT->getMessage(),
                ) . PHP_EOL,
                self::root(['nginx', 'vscode']),
            ],
            'Each refusal must be reported and leave composer.json unchanged.',
        );
    }

    public function removeOfTheLastLayerOfAProviderWithFilesOfItsOwnTakesTheSelectionAway(): void
    {
        $project = $this->project()
            ->provider('p/own', ['own.txt' => "own\n"])
            ->file(
                'vendor/p/own/composer.json',
                json_encode(
                    [
                        'name' => 'p/own',
                        'extra' => [
                            'scaffold' => [
                                'copy' => [
                                    [
                                        'from' => 'stubs/own.txt',
                                        'to' => 'own.txt',
                                    ],
                                ],
                                'layers' => [
                                    'extra' => [
                                        'copy' => [
                                            [
                                                'from' => 'stubs/own.txt',
                                                'to' => 'extra.txt',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->installed(['p/own' => '1.0.0'])
            ->file(
                'composer.json',
                '{"extra": {"scaffold": {"allowed-packages": ["p/own"], "layer": {"p/own": "extra"}}}}',
            );

        Assert::same(
            [
                (new RemoveService())
                    ->run(
                        $project->context(),
                        new BufferedOutputWriter(),
                        'p/own',
                        true,
                        false,
                        'extra',
                    ),
                self::scaffold($this->tempDir),
            ],
            [
                0,
                ['allowed-packages' => ['p/own']],
            ],
            'Dropping the only layer of a provider that ships files of its own must keep the provider.',
        );
    }

    public function removeOfTheProviderTakesBackTheEntriesOfThePackageAndOfEachLayer(): void
    {
        $project = $this->project();

        $add = new AddService();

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
            'p/runtime',
            true,
            false,
            ['vscode'],
        );

        Assert::same(
            [
                (new RemoveService())->run(
                    $project->context(),
                    new BufferedOutputWriter(),
                    'p/runtime',
                    true,
                ),
                self::document($this->tempDir),
                $project->lock()->composer(),
            ],
            [
                0,
                ['name' => 'app/app'],
                null,
            ],
            'Removing the provider must take back what each of its layers and the package itself recorded.',
        );
    }

    /**
     * @param array<string, mixed> $base Composer section of the provider.
     * @param array<string, mixed> $one Composer section of the layer `a`.
     * @param array<string, mixed> $two Composer section of the layer `b`.
     * @param list<string> $conflict Layers named by the conflict, in order; empty when the add succeeds.
     */
    #[DataProvider(LayerGroupSyncProvider::class . '::requirementConflicts')]
    public function requirementOfOnePackageInBothSectionsStopsTheAddOnlyBetweenTwoLayers(
        array $base,
        array $one,
        array $two,
        array $conflict,
    ): void {
        $project = $this->project()
            ->file(
                'vendor/p/req/composer.json',
                json_encode(
                    [
                        'name' => 'p/req',
                        'extra' => [
                            'scaffold' => [
                                'copy' => ['stubs'],
                                'composer' => $base,
                                'layers' => [
                                    'a' => [
                                        'group' => 'one',
                                        'composer' => $one,
                                    ],
                                    'b' => [
                                        'group' => 'two',
                                        'composer' => $two,
                                    ],
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->file('vendor/p/req/stubs/r.txt', "r\n")
            ->file('composer.json', self::ROOT)
            ->installed(
                [
                    'p/runtime' => '1.0.0',
                    'p/req' => '1.0.0',
                ],
            );

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                $project->change($out, 'add', 'p/req', ['b', 'a']),
                $out->stderrBuffer,
            ],
            $conflict === []
                ? [0, ConsoleMessage::ADD_REQUIREMENTS_ADDED->getMessage('x/tool') . PHP_EOL]
                : [
                    1,
                    Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
                        'p/req',
                        Message::MANIFEST_LAYER_REQUIREMENT_CONFLICT->getMessage(...[...$conflict, 'x/tool']),
                    ) . PHP_EOL,
                ],
            'Only two layers that require one package in both sections may stop the add.',
        );
    }

    /**
     * @param array<string, array<string, mixed>> $layers Layers the provider declares.
     * @param bool $own Whether the provider ships a file of its own.
     * @param list<string> $selected Layers the project selects.
     * @param string $hint Hint `sync` prints.
     * @param string $command Command the hint names, `add` or `remove`.
     * @param list<string> $given Layers given to the command.
     * @param string $selection Selection left, encoded as JSON.
     * @param array<string, array<string, mixed>> $groups Groups the provider declares.
     */
    #[DataProvider(LayerGroupSyncProvider::class . '::incompleteSelections')]
    public function selectionLeftWithoutRequiredGroupsIsRepairedByTheCommandItsHintNames(
        array $layers,
        bool $own,
        array $selected,
        string $hint,
        string $command,
        array $given,
        string $selection,
        array $groups = [],
    ): void {
        $project = (new InspectionProject($this->tempDir))
            ->file('composer.json', self::root($selected))
            ->installed(['p/runtime' => '1.0.0'])
            ->file('vendor/p/runtime/own.txt', "own\n")
            ->file(
                'vendor/p/runtime/composer.json',
                json_encode(
                    [
                        'name' => 'p/runtime',
                        'extra' => [
                            'scaffold' => [
                                ...($own ? ['copy' => [['from' => 'own.txt', 'to' => 'own.txt']]] : []),
                                ...($groups === [] ? [] : ['groups' => $groups]),
                                'layers' => $layers,
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            );

        foreach (array_keys($layers) as $name) {
            $project->file("vendor/p/runtime/{$name}.txt", "{$name}\n");
        }

        $out = new BufferedOutputWriter();

        (new SyncService())->run($project->context(), $out);

        Assert::same(
            [
                preg_match('/^\[scaffold\] Run "[^\r\n]*/m', $out->stderrBuffer, $named) === 1 ? $named[0] : '',
                $project->change(new BufferedOutputWriter(), $command, 'p/runtime', $given),
                json_encode(self::scaffold($this->tempDir)['layer'] ?? null),
                (new SyncService())->run($project->context(), new BufferedOutputWriter()),
            ],
            [
                $hint,
                0,
                $selection,
                0,
            ],
            'The hint must name the command that repairs the selection, and that command must repair it.',
        );
    }

    /**
     * @param list<string> $selected Layers the project selects.
     * @param string $command Command that repairs the selection, `add` or `remove`, the one the hint names.
     * @param list<string> $layers Layers given to the command, one of those the hint lists for `add`.
     * @param string $hint Hint `status` prints; empty when it names no command.
     * @param string $selection Selection left, encoded as JSON.
     */
    #[DataProvider(LayerGroupSyncProvider::class . '::staleSelections')]
    public function selectionsLeftStaleByAProviderUpdateAreRepairedByOneCommand(
        array $selected,
        string $command,
        array $layers,
        string $hint,
        string $selection,
    ): void {
        $project = $this->project();

        $project->file('composer.json', self::root($selected));

        $status = new BufferedOutputWriter();

        (new StatusService())->run($project->context(), $status);

        Assert::same(
            [
                preg_match('/^\[scaffold\] Run "[^\r\n]*/m', $status->stderrBuffer, $named) === 1 ? $named[0] : '',
                $project->change(
                    new BufferedOutputWriter(),
                    $command,
                    'p/runtime',
                    $layers,
                ),
                json_encode(self::scaffold($this->tempDir)['layer'] ?? null),
                (new SyncService())->run(
                    $project->context(),
                    new BufferedOutputWriter(),
                ),
            ],
            [
                $hint,
                0,
                $selection,
                0,
            ],
            'Status must name the command that repairs the selection, and that command must repair it.',
        );
    }

    /**
     * @param list<string> $layers Layers the project selects.
     * @param string $reason Error of the manifest that cannot honour the selection.
     * @param string $hint Hint that names the command repairing the selection.
     */
    #[DataProvider(LayerGroupSyncProvider::class . '::unhonouredSelections')]
    public function selectionsTheProviderCannotHonourFailTheRun(array $layers, string $reason, string $hint): void
    {
        $project = $this->project();

        $project->file('composer.json', self::root($layers));

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new SyncService())->run(
                    $project->context(),
                    $out,
                ),
                $out->stderrBuffer,
            ],
            [
                1,
                Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage('p/runtime', $reason) . PHP_EOL . $hint . PHP_EOL,
            ],
            'The stale selection must fail the run and name the command that repairs it.',
        );
    }

    public function singleLayerAddWritesTheSameFilesAsBeforeGroups(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->file(
                'composer.json',
                <<<JSON
                {
                    "name": "app/app",
                    "require-dev": {"x/tool": "^1.0"},
                    "extra": {
                        "scaffold": {
                            "allowed-packages": []
                        }
                    }
                }

                JSON,
            )
            ->installed(['p/frontend' => '1.0.0'])
            ->file(
                'vendor/p/frontend/composer.json',
                json_encode(
                    [
                        'name' => 'p/frontend',
                        'extra' => [
                            'scaffold' => [
                                'copy' => [
                                    [
                                        'from' => 'stubs/shared.txt',
                                        'to' => 'shared.txt',
                                    ],
                                    [
                                        'from' => 'stubs/gitignore',
                                        'to' => '.gitignore',
                                    ],
                                ],
                                'modes' => ['.gitignore' => 'append'],
                                'composer' => [
                                    'scripts' => ['build' => 'base'],
                                    'config' => [
                                        'sort-packages' => true,
                                        'allow-plugins' => ['x/plugin' => true],
                                    ],
                                    'require-dev' => ['x/tool' => '^2.0'],
                                ],
                                'layers' => [
                                    'bootstrap' => [
                                        'summary' => 'Bootstrap views.',
                                        'recommended' => true,
                                        'copy' => [
                                            [
                                                'from' => 'layers/bootstrap/site.css',
                                                'to' => 'site.css',
                                            ],
                                            [
                                                'from' => 'layers/bootstrap/gitignore',
                                                'to' => '.gitignore',
                                            ],
                                        ],
                                        'composer' => [
                                            'scripts' => ['build' => 'npm run build'],
                                            'require' => [
                                                'x/bootstrap' => '^5.0',
                                                'x/tool' => '^3.0',
                                            ],
                                        ],
                                    ],
                                    'plain' => [
                                        'copy' => [
                                            [
                                                'from' => 'layers/plain/plain.css',
                                                'to' => 'plain.css',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->file(
                'vendor/p/frontend/stubs/shared.txt',
                "shared\n",
            )
            ->file(
                'vendor/p/frontend/stubs/gitignore',
                "/vendor/\n",
            )
            ->file(
                'vendor/p/frontend/layers/bootstrap/site.css',
                "bootstrap\n",
            )
            ->file(
                'vendor/p/frontend/layers/bootstrap/gitignore',
                "/node_modules/\n",
            )
            ->file(
                'vendor/p/frontend/layers/plain/plain.css',
                "plain\n",
            );

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/frontend',
            true,
            false,
            ['bootstrap'],
        );

        // Both documents are what the release before layer groups writes for the same project, byte for byte.
        FileAssert::contentSame(
            "{$this->tempDir}/composer.json",
            <<<JSON
            {
                "name": "app/app",
                "require-dev": {
                    "x/tool": "^1.0"
                },
                "extra": {
                    "scaffold": {
                        "allowed-packages": [
                            "p/frontend"
                        ],
                        "layer": {
                            "p/frontend": "bootstrap"
                        }
                    }
                },
                "scripts": {
                    "build": "npm run build"
                },
                "config": {
                    "sort-packages": true,
                    "allow-plugins": {
                        "x/plugin": true
                    }
                },
                "require": {
                    "x/bootstrap": "^5.0"
                }
            }

            JSON,
            'Manifest must match the one written before groups.',
        );
        FileAssert::contentSame(
            $project->lock()->getPath(),
            <<<JSON
            {
                "providers": {
                    "p/frontend": {
                        "version": "1.0.0",
                        "path": "vendor/p/frontend"
                    }
                },
                "files": {
                    ".gitignore": {
                        "hash": "sha256:ca1838cde9e4cfb493f3ea87a08bf973a9d6102aac688fc8828107d5586042aa",
                        "provider": "p/frontend",
                        "source": "layers/bootstrap/gitignore",
                        "mode": "append",
                        "stub-hash": "sha256:ca1838cde9e4cfb493f3ea87a08bf973a9d6102aac688fc8828107d5586042aa"
                    },
                    "shared.txt": {
                        "hash": "sha256:cf99975aa7995fad86fae7f3b0905143f30a52501944dff26002afc99c3b8419",
                        "provider": "p/frontend",
                        "source": "stubs/shared.txt",
                        "mode": "replace",
                        "stub-hash": "sha256:cf99975aa7995fad86fae7f3b0905143f30a52501944dff26002afc99c3b8419"
                    },
                    "site.css": {
                        "hash": "sha256:b64903118ddf9b77d831cb62cbd0a1f71267ceaa32b8ac94cb2bdeaa56526358",
                        "provider": "p/frontend",
                        "source": "layers/bootstrap/site.css",
                        "mode": "replace",
                        "stub-hash": "sha256:b64903118ddf9b77d831cb62cbd0a1f71267ceaa32b8ac94cb2bdeaa56526358"
                    }
                },
                "composer": {
                    "created": [
                        [
                            "scripts"
                        ],
                        [
                            "config"
                        ],
                        [
                            "config",
                            "allow-plugins"
                        ],
                        [
                            "require"
                        ]
                    ],
                    "entries": [
                        {
                            "path": [
                                "scripts",
                                "build"
                            ],
                            "value": "npm run build",
                            "providers": [
                                "p/frontend"
                            ]
                        },
                        {
                            "path": [
                                "config",
                                "sort-packages"
                            ],
                            "value": true,
                            "providers": [
                                "p/frontend"
                            ]
                        },
                        {
                            "path": [
                                "config",
                                "allow-plugins",
                                "x/plugin"
                            ],
                            "value": true,
                            "providers": [
                                "p/frontend"
                            ]
                        },
                        {
                            "path": [
                                "require",
                                "x/bootstrap"
                            ],
                            "value": "^5.0",
                            "providers": [
                                "p/frontend"
                            ]
                        }
                    ]
                }
            }

            JSON,
            'Lock must match the one written before groups.',
        );
    }

    public function twoLayersThatShipOneFileThatIsNotAddedToFailTheRun(): void
    {
        $project = $this->project()
            ->file(
                'vendor/p/runtime/composer.json',
                json_encode(
                    [
                        'name' => 'p/runtime',
                        'extra' => [
                            'scaffold' => [
                                'layers' => [
                                    'nginx' => [
                                        'group' => 'runtime',
                                        'copy' => ['layers/nginx'],
                                    ],
                                    'xdebug' => [
                                        'group' => 'debug',
                                        'copy' => [
                                            [
                                                'from' => 'layers/nginx/docker/nginx.conf',
                                                'to' => 'layers/nginx/docker/nginx.conf',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->file('composer.json', self::root(['nginx', 'xdebug']));

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new SyncService())->run(
                    $project->context(),
                    $out,
                ),
                $out->stderrBuffer,
            ],
            [
                1,
                Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
                    'p/runtime',
                    Message::MANIFEST_LAYER_COLLISION->getMessage('nginx', 'xdebug', 'layers/nginx/docker/nginx.conf'),
                ) . PHP_EOL,
            ],
            'Two layers that ship one file in the replace mode must fail the run and be named.',
        );
        Assert::same(
            [
                (new RemoveService())->run(
                    $project->context(),
                    new BufferedOutputWriter(),
                    'p/runtime',
                    true,
                    false,
                    'xdebug',
                ),
                self::scaffold($this->tempDir)['layer'] ?? null,
            ],
            [
                0,
                ['p/runtime' => 'nginx'],
            ],
            'Dropping one of the two layers must repair the selection.',
        );
    }

    /**
     * Returns the root `composer.json` decoded as arrays.
     *
     * @param string $root Project root.
     *
     * @return array<array-key, mixed>
     */
    private static function document(string $root): array
    {
        $document = json_decode(
            (string) file_get_contents("{$root}/composer.json"),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        return is_array($document)
            ? $document
            : [];
    }

    /**
     * Writes a project with `p/runtime` installed: a provider that ships files only through layers in the groups
     * `ide`, `runtime` and `debug`, declared in that order, which is not the alphabetical one.
     *
     * @return InspectionProject Builder of the project.
     */
    private function project(): InspectionProject
    {
        $layer = static fn(string $group, string $from, array $extra = []): array => [
            'group' => $group,
            'copy' => [
                [
                    'from' => $from,
                    'to' => '.',
                ],
            ],
            ...$extra,
        ];

        return (new InspectionProject($this->tempDir))
            ->file('composer.json', self::ROOT)
            ->installed(['p/runtime' => '1.0.0'])
            ->file(
                'vendor/p/runtime/composer.json',
                json_encode(
                    [
                        'name' => 'p/runtime',
                        'extra' => [
                            'scaffold' => [
                                'modes' => [
                                    '.gitignore' => 'append',
                                    'README.md' => 'prepend',
                                ],
                                'composer' => ['extra' => ['runtime' => 'p/runtime']],
                                'layers' => [
                                    'vscode' => $layer(
                                        'ide',
                                        'layers/vscode',
                                        [
                                            'requires-groups' => ['runtime'],
                                            'composer' => [
                                                'config' => ['allow-plugins' => ['x/vscode' => true]],
                                                'require-dev' => ['x/vscode' => '^1.0'],
                                            ],
                                        ],
                                    ),
                                    'phpstorm' => $layer(
                                        'ide',
                                        'layers/phpstorm',
                                        [
                                            'composer' => [
                                                'config' => [
                                                    'allow-plugins' => [
                                                        'x/phpstorm' => true,
                                                        'x/shared' => true,
                                                        'x/base' => true,
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ),
                                    'nginx' => $layer(
                                        'runtime',
                                        'layers/nginx',
                                        [
                                            'recommended' => true,
                                            'composer' => [
                                                'config' => [
                                                    'allow-plugins' => [
                                                        'x/nginx' => true,
                                                        'x/shared' => true,
                                                    ],
                                                ],
                                                'require' => ['x/nginx' => '^1.0'],
                                                'scripts' => ['serve' => 'nginx serve'],
                                            ],
                                        ],
                                    ),
                                    'frankenphp' => $layer('runtime', 'layers/frankenphp'),
                                    'xdebug' => $layer('debug', 'layers/xdebug', ['requires-groups' => ['runtime']]),
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->file(
                'vendor/p/runtime/layers/vscode/.vscode/launch.json',
                "vscode\n",
            )
            ->file(
                'vendor/p/runtime/layers/vscode/.gitignore',
                "/.vscode/*\n",
            )
            ->file(
                'vendor/p/runtime/layers/phpstorm/.idea/php.xml',
                "phpstorm\n",
            )
            ->file(
                'vendor/p/runtime/layers/nginx/docker/nginx.conf',
                "nginx\n",
            )
            ->file(
                'vendor/p/runtime/layers/nginx/.gitignore',
                "/runtime/\n",
            )
            ->file(
                'vendor/p/runtime/layers/nginx/README.md',
                "# nginx\n",
            )
            ->file(
                'vendor/p/runtime/layers/frankenphp/docker/Caddyfile',
                "caddy\n",
            )
            ->file(
                'vendor/p/runtime/layers/xdebug/docker/xdebug.ini',
                "xdebug\n",
            )
            ->file(
                'vendor/p/runtime/layers/xdebug/README.md',
                "# xdebug\n",
            );
    }

    /**
     * Returns a root `composer.json` that allows `p/runtime` and selects `$layers` of it.
     *
     * @param list<string> $layers Layers the project selects.
     * @param list<string> $allowed Providers the project allows.
     *
     * @return string Root `composer.json` content.
     */
    private static function root(array $layers, array $allowed = ['p/runtime']): string
    {
        return json_encode(
            [
                'extra' => [
                    'scaffold' => [
                        'allowed-packages' => $allowed,
                        'layer' => ['p/runtime' => $layers],
                    ],
                ],
            ],
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Returns `extra.scaffold` of the root `composer.json`.
     *
     * @param string $root Project root.
     *
     * @return array<array-key, mixed>
     */
    private static function scaffold(string $root): array
    {
        $document = self::document($root);

        return is_array($document['extra'] ?? null) && is_array($document['extra']['scaffold'] ?? null)
            ? $document['extra']['scaffold']
            : [];
    }
}
