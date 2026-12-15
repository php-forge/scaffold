<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Manifest\{ManifestExpander, ManifestLoader, ManifestSchema};
use PHPForge\Scaffold\Scaffold\{ExpectedState, ScaffoldRunner};
use PHPForge\Scaffold\Services\{AddService, RemoveService, StatusService, SyncService};
use PHPForge\Scaffold\Tests\Support\{BufferedOutputWriter, FileAssert, InspectionProject, TempDirectoryTrait};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

use function array_keys;
use function file_get_contents;
use function is_array;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;
use const PHP_EOL;

/**
 * Functional tests for the layer a project selects of a provider, through {@see SyncService}, {@see StatusService},
 * {@see AddService} and {@see RemoveService}.
 */
#[Test]
#[Covers(AddService::class)]
#[Covers(ExpectedState::class)]
#[Covers(ManifestLoader::class)]
#[Covers(RemoveService::class)]
#[Covers(ScaffoldRunner::class)]
final class LayerSyncTest
{
    use TempDirectoryTrait;

    public function addLeavesAManifestThatAlreadyHoldsTheLayerAsItIsWritten(): void
    {
        $manifest = <<<JSON
        {
            "scripts": {"build": "base"},
            "config": {"sort-packages": true},
            "extra": {
                "scaffold": {
                    "allowed-packages": ["p/frontend"],
                    "layer": {"p/frontend": "plain"}
                }
            }
        }

        JSON;

        $project = $this
            ->project('bootstrap')
            ->installed(['p/frontend' => '1.0.0'])
            ->file('composer.json', $manifest);

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new AddService())->run(
                    $project->context(),
                    $out,
                    'p/frontend',
                    true,
                    false,
                    ['plain'],
                ),
                $out->stdoutBuffer,
            ],
            [
                0,
                ConsoleMessage::ADD_NOTHING_TO_ADD->getMessage('p/frontend') . PHP_EOL,
            ],
            'A provider that is added with that very layer must report that there is nothing to add.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/composer.json",
            $manifest,
            'Manifest must not be rewritten.',
        );
        FileAssert::fileDoesNotExist(
            "{$this->tempDir}/plain.css",
            'Nothing must be synced.',
        );
    }

    public function addRecordsTheLayerAndRemoveTakesTheSelectionAway(): void
    {
        $project = $this->project('bootstrap')
            ->file(
                'composer.json',
                json_encode(
                    [
                        'extra' => [
                            'scaffold' => ['allowed-packages' => ['p/other'], 'layer' => ['p/other' => 'x']],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->file(
                'vendor/p/other/x.txt',
                "x\n",
            )
            ->file(
                'vendor/p/other/composer.json',
                '{"name": "p/other", "extra": {"scaffold": {"layers": {"x": {"copy": ["x.txt"]}}}}}',
            )
            ->installed(
                [
                    'p/frontend' => '1.0.0',
                    'p/other' => '1.0.0',
                ],
            );

        $plan = new BufferedOutputWriter();
        $taken = new BufferedOutputWriter();

        $planCode = (new AddService())->run(
            $project->context(),
            $plan,
            'p/frontend',
            false,
            false,
            ['plain'],
        );
        $addCode = (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/frontend',
            true,
            false,
            ['plain'],
        );

        $added = self::scaffold($this->tempDir);

        $again = new BufferedOutputWriter();
        $sameCode = (new AddService())->run(
            $project->context(),
            $again,
            'p/frontend',
            true,
        );
        $takenCode = (new AddService())->run(
            $project->context(),
            $taken,
            'p/frontend',
            true,
            false,
            ['bootstrap'],
        );

        Assert::same(
            [
                $planCode,
                $addCode,
                $sameCode,
                $takenCode,
            ],
            [
                0,
                0,
                0,
                0,
            ],
            'A plan, the first add, a repeated add and another layer in place of the first must pass.',
        );
        Assert::string($plan->stdoutBuffer)
            ->contains(
                '"p/frontend": "plain"',
                'Plan must show the selection.',
            );
        Assert::same(
            [
                $added,
                $again->stdoutBuffer,
                self::scaffold($this->tempDir)['layer'] ?? null,
            ],
            [
                [
                    'allowed-packages' => [
                        'p/other',
                        'p/frontend',
                    ],
                    'layer' => [
                        'p/other' => 'x',
                        'p/frontend' => 'plain',
                    ],
                ],
                ConsoleMessage::ADD_NOTHING_TO_ADD->getMessage('p/frontend') . PHP_EOL,
                [
                    'p/other' => 'x',
                    'p/frontend' => 'bootstrap',
                ],
            ],
            'The layer must be recorded next to the others, kept by a repeated add, and replaced by another.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/plain.css",
            "plain\n",
            'File of the layer must be written.',
        );

        (new RemoveService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/frontend',
            true,
        );

        $removed = self::scaffold($this->tempDir);

        (new RemoveService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/other',
            true,
        );

        Assert::same(
            [
                $removed,
                self::scaffold($this->tempDir),
            ],
            [
                [
                    'allowed-packages' => ['p/other'],
                    'layer' => ['p/other' => 'x'],
                ],
                ['allowed-packages' => []],
            ],
            'Removing a provider must take its selection away, and the last one must take the key with it.',
        );
    }

    public function addReplacesASelectionLeftForAProviderThatIsNotAllowed(): void
    {
        $project = $this->project('bootstrap')
            ->installed(['p/frontend' => '1.0.0'])
            ->file(
                'composer.json',
                <<<JSON
                {
                    "extra": {
                        "scaffold": {
                            "allowed-packages": [],
                            "layer": {"p/frontend": "bootstrap"}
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
                    'p/frontend',
                    true,
                    false,
                    ['plain'],
                ),
                $out->stderrBuffer,
                self::scaffold($this->tempDir),
            ],
            [
                0,
                '', [
                    'allowed-packages' => ['p/frontend'],
                    'layer' => ['p/frontend' => 'plain'],
                ],
            ],
            'A selection nothing uses must not block the first add of the provider with another layer.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/plain.css",
            "plain\n",
            'File of the layer asked for must be written.',
        );
        FileAssert::fileDoesNotExist(
            "{$this->tempDir}/site.css",
            'File of the stale selection must not be written.',
        );
    }

    public function addWritesTheLayerOverASelectionThatSelectsNothing(): void
    {
        $project = $this
            ->project('bootstrap')
            ->installed(['p/frontend' => '1.0.0']);

        $results = [];
        $nothings = [
            '""',
            '["bootstrap"]',
        ];

        foreach ($nothings as $nothing) {
            $selections = [
                "{\"p/frontend\":$nothing}",
                $nothing,
            ];

            foreach ($selections as $selection) {
                $project->file(
                    'composer.json',
                    <<<JSON
                    {
                        "scripts": {"build": "npm run build"},
                        "extra": {
                            "scaffold": {
                                "allowed-packages": ["p/frontend"],
                                "layer": $selection
                            }
                        }
                    }
                    JSON,
                );

                $code = (new AddService())->run(
                    $project->context(),
                    new BufferedOutputWriter(),
                    'p/frontend',
                    true,
                    false,
                    ['plain'],
                );

                $results[] = [
                    $code,
                    self::scaffold($this->tempDir)['layer'] ?? null,
                ];
            }
        }

        Assert::same(
            $results,
            [
                [0, ['p/frontend' => 'plain']],
                [0, ['p/frontend' => 'plain']],
                [0, ['p/frontend' => 'plain']],
                [0, ['p/frontend' => 'plain']],
            ],
            'An empty selection, a list for the whole key and the layer the provider takes must give way.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/plain.css",
            "plain\n",
            'File of the layer must be written.',
        );
    }

    public function contributionsOfTheSelectedLayerOverrideTheKeysOfTheProvider(): void
    {
        $this->project('bootstrap');

        $loader = new ManifestLoader(new ManifestSchema(), new ManifestExpander());

        $root = "{$this->tempDir}/vendor/p/frontend";

        Assert::same(
            [
                json_encode(
                    $loader->contributions(
                        $loader->manifestFromPath('p/frontend', $root, ['bootstrap']),
                        $root,
                        ['bootstrap'],
                    ),
                    JSON_THROW_ON_ERROR,
                ),
                json_encode(
                    $loader->contributions(
                        $loader->manifestFromPath('p/frontend', $root, ['plain']),
                        $root,
                        ['plain'],
                    ),
                    JSON_THROW_ON_ERROR,
                ),
                json_encode(
                    $loader->contributions(
                        $loader->manifestFromPath('p/frontend', $root),
                        $root,
                    ),
                    JSON_THROW_ON_ERROR,
                ),
            ],
            [
                '{"scripts":{"build":"npm run build"},"config":{"sort-packages":true}}',
                '{"scripts":{"build":"base"},"config":{"sort-packages":true}}',
                '{"scripts":{"build":"base"},"config":{"sort-packages":true}}',
            ],
            'A key of the layer must win over the same key of the provider, and the other keys must stay.',
        );
    }

    public function layerSelectedOfAPackageThatIsNoProviderFailsTheRun(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->file(
                'composer.json',
                json_encode(
                    [
                        'extra' => [
                            'scaffold' => [
                                'allowed-packages' => ['p/plain'],
                                'layer' => ['p/plain' => 'x'],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->file('vendor/p/plain/composer.json', json_encode(['name' => 'p/plain'], JSON_THROW_ON_ERROR));

        $out = new BufferedOutputWriter();
        $loader = new ManifestLoader(new ManifestSchema(), new ManifestExpander());

        Assert::same(
            [
                (new SyncService())->run(
                    $project->context(),
                    $out,
                ),
                $loader
                    ->manifestFromPath('p/plain', "{$this->tempDir}/vendor/p/plain")
                    ->mappings,
            ],
            [
                1,
                [],
            ],
            "A selection for a package without a manifest must fail with '1'; without one it ships nothing.",
        );
        Assert::string($out->stderrBuffer)->contains(
            'The project selects the layer "x" of a provider that declares no layers.',
            'Failure must name the selection.',
        );
    }

    public function selectedLayerDecidesWhatTheProviderShipsAndSwitchingItOrphansTheOldFiles(): void
    {
        $project = $this->project('bootstrap');

        Assert::same(
            (new SyncService())->run(
                $project->context(),
                new BufferedOutputWriter(),
            ),
            0,
            "Exit code must be '0'.",
        );
        FileAssert::contentSame(
            "{$this->tempDir}/shared.txt",
            "shared\n",
            'File of the provider must be written.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/site.css",
            "bootstrap\n",
            'File of the layer must be written.',
        );
        FileAssert::fileDoesNotExist(
            "{$this->tempDir}/plain.css",
            'File of another layer must not be written.',
        );
        Assert::same(
            array_keys($project->lock()->read()['providers']),
            ['p/frontend'],
            'Provider in the lock must be the package, whatever its layer.',
        );

        $this->root('plain');

        $out = new BufferedOutputWriter();

        (new SyncService())->run(
            $project->context(),
            $out,
        );

        FileAssert::contentSame(
            "{$this->tempDir}/plain.css",
            "plain\n",
            'File of the new layer must be written.',
        );
        Assert::string($out->stderrBuffer)->contains(
            'site.css',
            'File only the old layer shipped must be reported as an orphan.',
        );

        $this->root('tailwind');

        $failed = new BufferedOutputWriter();

        Assert::same(
            (new SyncService())->run(
                $project->context(),
                $failed,
            ),
            1,
            "A layer the provider does not have must fail the run with '1'.",
        );
        Assert::string($failed->stderrBuffer)->contains(
            'Failed to load manifest for "p/frontend": The provider has no layer "tailwind". Available layers: '
            . 'bootstrap, plain.',
            'Failure must name the provider and its layers.',
        );
    }

    public function statusAndRemoveReadTheProviderWithItsSelectedLayer(): void
    {
        $project = $this->project('bootstrap');

        (new SyncService())->run(
            $project->context(),
            new BufferedOutputWriter(),
        );

        $status = new BufferedOutputWriter();
        $remove = new BufferedOutputWriter();

        Assert::same(
            [
                (new StatusService())->run(
                    $project->context(),
                    $status,
                    exitCode: true,
                ),
                (new RemoveService())->run(
                    $project->context(),
                    $remove,
                    'p/frontend',
                ),
            ],
            [
                0,
                0,
            ],
            'A project in sync with its layer must report nothing, and the provider must be removable.',
        );
        Assert::string(
            $remove->stdoutBuffer
        )->contains(
            'npm run build',
            'Contribution of the layer must be named.',
        );
    }

    /**
     * Writes a project that allows `p/frontend`, a provider with a file of its own and two layers, and selects one.
     */
    private function project(string $layer): InspectionProject
    {
        $project = new InspectionProject($this->tempDir);

        $this->root($layer);

        return $project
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
                                ],
                                'composer' => [
                                    'scripts' => ['build' => 'base'],
                                    'config' => ['sort-packages' => true],
                                ],
                                'layers' => [
                                    'bootstrap' => [
                                        'summary' => 'Bootstrap views.',
                                        'requires-tools' => ['npm'],
                                        'copy' => [
                                            [
                                                'from' => 'layers/bootstrap/site.css',
                                                'to' => 'site.css',
                                            ],
                                        ],
                                        'composer' => ['scripts' => ['build' => 'npm run build']],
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
                'vendor/p/frontend/layers/bootstrap/site.css',
                "bootstrap\n",
            )
            ->file(
                'vendor/p/frontend/layers/plain/plain.css',
                "plain\n",
            );
    }

    /**
     * Writes the root `composer.json` with the layer the project selects of `p/frontend`.
     */
    private function root(string $layer): void
    {
        (new InspectionProject($this->tempDir))->file(
            'composer.json',
            json_encode(
                [
                    'scripts' => ['build' => 'npm run build'],
                    'extra' => [
                        'scaffold' => [
                            'allowed-packages' => ['p/frontend'],
                            'layer' => ['p/frontend' => $layer],
                        ],
                    ],
                ],
                JSON_THROW_ON_ERROR,
            ),
        );
    }

    /**
     * Returns `extra.scaffold` of the root `composer.json`.
     *
     * @return array<array-key, mixed>
     */
    private static function scaffold(string $root): array
    {
        $document = json_decode(
            (string) file_get_contents("{$root}/composer.json"),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        return is_array($document) && is_array($document['extra'] ?? null)
            && is_array($document['extra']['scaffold'] ?? null)
            ? $document['extra']['scaffold']
            : [];
    }
}
