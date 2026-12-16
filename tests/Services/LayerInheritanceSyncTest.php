<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Manifest\{FileMapping, ManifestLoader};
use PHPForge\Scaffold\Scaffold\{ExpectedState, MappingMerger, ScaffoldRunner};
use PHPForge\Scaffold\Services\{
    AddService,
    DiffService,
    PruneService,
    RemoveService,
    RootManifest,
    StatusService,
    SyncService,
};
use PHPForge\Scaffold\Tests\Provider\LayerInheritanceSyncProvider;
use PHPForge\Scaffold\Tests\Support\{BufferedOutputWriter, InspectionProject, TempDirectoryTrait};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

use function file_get_contents;
use function json_encode;

use const JSON_THROW_ON_ERROR;
use const PHP_EOL;

/**
 * Unit tests for the selected layers of a provider that ship one destination without naming its mode and stack
 * only on the `append` or `prepend` mode they inherit, through {@see AddService}, {@see RemoveService} and
 * {@see SyncService}.
 *
 * {@see LayerInheritanceSyncProvider} for test case data providers.
 */
#[Test]
#[Covers(AddService::class)]
#[Covers(ExpectedState::class)]
#[Covers(FileMapping::class)]
#[Covers(ManifestLoader::class)]
#[Covers(MappingMerger::class)]
#[Covers(RemoveService::class)]
#[Covers(RootManifest::class)]
#[Covers(ScaffoldRunner::class)]
final class LayerInheritanceSyncTest
{
    use TempDirectoryTrait;

    /**
     * @param list<string> $allowed Providers the project allows.
     * @param array<string, list<string>|string> $layers Selection of each provider.
     * @param string $command Command to run, `add` or `remove`.
     * @param string $package Package the command acts on.
     * @param list<string> $arguments Layers given to `add`, or the one layer given to `remove`.
     * @param string $provider Provider named by the expected error.
     * @param string $first First layer named by the expected error.
     * @param string $second Second layer named by the expected error.
     * @param string $destination Destination named by the expected error.
     */
    #[DataProvider(LayerInheritanceSyncProvider::class . '::refusedChanges')]
    public function changeThatLeavesLayersOnAnotherModeIsRefusedBeforeAnythingIsWritten(
        array $allowed,
        array $layers,
        string $command,
        string $package,
        array $arguments,
        string $provider,
        string $first,
        string $second,
        string $destination,
    ): void {
        $project = $this->project();

        $root = self::root($allowed, $layers);

        $project->file(
            'composer.json',
            $root,
        );

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                $project->change($out, $command, $package, $arguments),
                $out->stderrBuffer,
                $out->stdoutBuffer,
                file_get_contents("{$this->tempDir}/composer.json") === $root,
            ],
            [
                1,
                self::collision($provider, $first, $second, $destination),
                '',
                true,
            ],
            'The change must be refused with the error a run would report, and composer.json must stay as it was.',
        );
    }

    public function layersOfAFailedProviderFailTheProvidersThatExtendIt(): void
    {
        $project = $this->project()
            ->file(
                'vendor/p/desc/composer.json',
                json_encode(
                    [
                        'name' => 'p/desc',
                        'extra' => [
                            'scaffold' => [
                                'copy' => [
                                    [
                                        'from' => 'desc.txt',
                                        'to' => 'desc.txt',
                                    ],
                                ],
                                'extends' => ['p/child'],
                                'remove' => ['README.md'],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->file(
                'vendor/p/last/composer.json',
                json_encode(
                    [
                        'name' => 'p/last',
                        'extra' => [
                            'scaffold' => [
                                'copy' => [
                                    [
                                        'from' => 'last.txt',
                                        'to' => 'last.txt',
                                    ],
                                ],
                                'extends' => ['p/desc'],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->file(
                'vendor/p/desc/desc.txt',
                "desc\n",
            )
            ->file(
                'vendor/p/last/last.txt',
                "last\n",
            )
            ->installed(
                [
                    'p/base' => '1.0.0',
                    'p/child' => '1.0.0',
                    'p/desc' => '1.0.0',
                    'p/last' => '1.0.0',
                    'p/solo' => '1.0.0',
                ],
            );

        $project->file(
            'composer.json',
            self::root(
                [
                    'p/base',
                    'p/child',
                    'p/desc',
                    'p/last',
                    'p/solo',
                ],
                [
                    'p/child' => [
                        'e',
                        'f',
                    ],
                    'p/solo' => [
                        'k',
                        'm',
                    ],
                ],
            ),
        );

        $expected = ExpectedState::build($project->context(), []);

        Assert::same(
            [
                $expected->failedProviders(),
                $expected->reason('p/desc'),
                $expected->reason('p/last'),
                $expected->mapping('README.md')?->providerName,
                $expected->mapping('desc.txt'),
                $expected->mapping('.gitignore')?->providerName,
            ],
            [
                [
                    'p/child',
                    'p/desc',
                    'p/last',
                ],
                Message::MANIFEST_EXTENDS_UNAVAILABLE->getMessage('p/child'),
                Message::MANIFEST_EXTENDS_UNAVAILABLE->getMessage('p/desc'),
                'p/base',
                null,
                'p/solo',
            ],
            'Every provider that extends the failed one must fail, and its removals must take nothing.',
        );
    }

    public function layersOfAProviderWhoseBaseIsNotAllowedFailWithTheExtendsError(): void
    {
        $project = $this->project();

        $project->file(
            'composer.json',
            self::root(['p/child'], ['p/child' => ['a', 'b']]),
        );

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new SyncService())->run(
                    $project->context(),
                    $out,
                ),
                ExpectedState::build($project->context(), [])->hasFailed('p/child'),
                $out->stderrBuffer === self::collision('p/child', 'a', 'b', '.gitignore'),
                ExpectedState::build($project->context(), [])->reason('p/base'),
            ],
            [
                1,
                true,
                false,
                null,
            ],
            'The provider must fail on its base, not on its layers.',
        );
    }

    /**
     * @param list<string> $allowed Providers the project allows.
     * @param list<string> $layers Layers of `p/child` the project selects.
     * @param string $first First layer named by the expected error.
     * @param string $second Second layer named by the expected error.
     * @param string $destination Destination named by the expected error.
     */
    #[DataProvider(LayerInheritanceSyncProvider::class . '::inheritedModes')]
    public function layersOnAnInheritedModeThatDoesNotAddToTheFileFailEveryCommand(
        array $allowed,
        array $layers,
        string $first,
        string $second,
        string $destination,
    ): void {
        $project = $this->project();

        $project->file(
            'composer.json',
            self::root($allowed, ['p/child' => $layers]),
        );

        $failure = self::collision('p/child', $first, $second, $destination);

        $sync = new BufferedOutputWriter();
        $status = new BufferedOutputWriter();
        $diff = new BufferedOutputWriter();
        $prune = new BufferedOutputWriter();

        $results = [
            (new SyncService())->run(
                $project->context(),
                $sync,
            ),
            $sync->stderrBuffer === $failure,
            (new StatusService())->run(
                $project->context(),
                $status,
            ),
            $status->stderrBuffer === $failure,
            (new DiffService())->run($project->context(), $diff),
            $diff->stderrBuffer === $failure,
            (new PruneService())->run($project->context(), $prune),
            $prune->stderrBuffer === $failure,
            // The provider contributes nothing, not even the files no two layers share.
            ExpectedState::build($project->context(), [])->mapping('own.txt'),
        ];

        $project->file(
            'composer.json',
            self::root([...$allowed, 'p/solo'], ['p/child' => $layers, 'p/solo' => ['k', 'm']]),
        );

        $results[] = ExpectedState::build($project->context(), [])
            ->mapping('.gitignore')
            ?->providerName;

        Assert::same(
            $results,
            [
                1,
                true,
                0,
                true,
                0,
                true,
                1,
                true,
                null,
                'p/solo',
            ],
            'Every command must report the failed provider, and the providers after it must still apply.',
        );
    }

    /**
     * @param list<string> $layers Layers of `p/child` the project selects.
     * @param string $ignored Expected content of `.gitignore`.
     * @param string $readme Expected content of `README.md`.
     */
    #[DataProvider(LayerInheritanceSyncProvider::class . '::stackedSelections')]
    public function layersStackOnTheModeTheyInheritFromTheExtendedProvider(
        array $layers,
        string $ignored,
        string $readme,
    ): void {
        $project = $this->project();

        $project
            ->file(
                'composer.json',
                self::root(['p/base', 'p/child'], ['p/child' => $layers]),
            );

        $first = (new SyncService())->run(
            $project->context(),
            new BufferedOutputWriter(),
        );

        $lock = (string) file_get_contents($project->lock()->getPath());

        Assert::same(
            [
                $first,
                file_get_contents("{$this->tempDir}/.gitignore"),
                file_get_contents("{$this->tempDir}/README.md"),
                $project->lock()->read()['files']['.gitignore']['provider'] ?? null,
                (new SyncService())->run(
                    $project->context(),
                    new BufferedOutputWriter(),
                ),
                file_get_contents($project->lock()->getPath()) === $lock,
            ],
            [
                0,
                $ignored,
                $readme,
                'p/child',
                0,
                true,
            ],
            'The stubs must follow the base in declaration order, and a second run must leave the lock as it is.',
        );
    }

    public function layersThatNameAModeThatDoesNotAddToTheFileFailWhenTheProviderLoads(): void
    {
        $project = $this->project();

        $project->file(
            'composer.json',
            self::root(['p/base', 'p/solo'], ['p/solo' => ['n', 'o']]),
        );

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
                self::collision('p/solo', 'n', 'o', 'notes.txt'),
            ],
            'The named mode must stop the run.',
        );
    }

    /**
     * Returns the error a run reports for a provider whose two layers cannot stack.
     *
     * @param string $provider Provider that declares the layers.
     * @param string $first First layer.
     * @param string $second Second layer.
     * @param string $destination Destination both layers ship.
     *
     * @return string Error with its line break.
     */
    private static function collision(string $provider, string $first, string $second, string $destination): string
    {
        return Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
            $provider,
            Message::MANIFEST_LAYER_COLLISION->getMessage($first, $second, $destination),
        ) . PHP_EOL;
    }

    /**
     * Writes the providers: `p/base` adds to `.gitignore` and `README.md`, ships `LICENSE` and preserves `keep.txt`;
     * `p/child` extends it with a file of its own and layers that ship those destinations, or one it does not ship,
     * without naming a mode, except `d`; `p/solo` extends nothing, and its layer `m` names the mode of `.gitignore`.
     *
     * @return InspectionProject Builder of the project.
     */
    private function project(): InspectionProject
    {
        $layer = static fn(string $group, array $extra = []): array => [
            'group' => $group,
            'copy' => [
                [
                    'from' => "layers/{$group}",
                    'to' => '.',
                ],
            ],
            ...$extra,
        ];

        $project = (new InspectionProject($this->tempDir))
            ->provider(
                'p/base',
                [
                    '.gitignore' => "/vendor/\n",
                    'README.md' => "# base\n",
                    'LICENSE' => "base\n",
                    'keep.txt' => "base\n",
                ],
                modes: [
                    '.gitignore' => 'append',
                    'README.md' => 'prepend',
                    'keep.txt' => 'preserve',
                ],
            )
            ->installed(
                [
                    'p/base' => '1.0.0',
                    'p/child' => '1.0.0',
                    'p/solo' => '1.0.0',
                ],
            )
            ->file(
                'vendor/p/child/composer.json',
                json_encode(
                    [
                        'name' => 'p/child',
                        'extra' => [
                            'scaffold' => [
                                'copy' => [
                                    [
                                        'from' => 'own.txt',
                                        'to' => 'own.txt',
                                    ],
                                ],
                                'extends' => ['p/base'],
                                'layers' => [
                                    'a' => $layer('a'),
                                    'b' => $layer('b'),
                                    'c' => $layer('c'),
                                    'd' => $layer('d', ['modes' => ['.gitignore' => 'append']]),
                                    'e' => $layer('e'),
                                    'f' => $layer('f'),
                                    'g' => $layer('g'),
                                    'h' => $layer('h'),
                                    'i' => $layer('i'),
                                    'j' => $layer('j'),
                                    'r' => $layer('r'),
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            )
            ->file('vendor/p/child/own.txt', "own\n")
            ->file(
                'vendor/p/solo/composer.json',
                json_encode(
                    [
                        'name' => 'p/solo',
                        'extra' => [
                            'scaffold' => [
                                'layers' => [
                                    'k' => $layer('k'),
                                    'l' => $layer('l'),
                                    'm' => $layer('m', ['modes' => ['.gitignore' => 'append']]),
                                    'n' => $layer('n', ['modes' => ['notes.txt' => 'replace']]),
                                    'o' => $layer('o'),
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            );

        foreach (['a', 'b', 'c', 'd'] as $name) {
            $project
                ->file(
                    "vendor/p/child/layers/{$name}/.gitignore",
                    "/{$name}/\n",
                )
                ->file(
                    "vendor/p/child/layers/{$name}/README.md",
                    "# {$name}\n",
                );
        }

        $shared = [
            'e' => 'LICENSE',
            'f' => 'LICENSE',
            'g' => 'keep.txt',
            'h' => 'keep.txt',
            'i' => 'only.txt',
            'j' => 'only.txt',
            'r' => 'LICENSE',
        ];

        foreach ($shared as $name => $file) {
            $project->file(
                "vendor/p/child/layers/{$name}/{$file}",
                "{$name}\n",
            );
        }

        foreach (['k', 'l', 'm'] as $name) {
            $project->file(
                "vendor/p/solo/layers/{$name}/.gitignore",
                "/{$name}/\n",
            );
        }

        $project
            ->file(
                'vendor/p/solo/layers/n/notes.txt',
                "n\n",
            )
            ->file(
                'vendor/p/solo/layers/o/notes.txt',
                "o\n",
            );

        return $project;
    }

    /**
     * Returns a root `composer.json` that allows `$allowed` and selects `$layers`.
     *
     * @param list<string> $allowed Providers the project allows.
     * @param array<string, list<string>|string> $layers Selection of each provider.
     *
     * @return string Root `composer.json` content.
     */
    private static function root(array $allowed, array $layers): string
    {
        return json_encode(
            [
                'extra' => [
                    'scaffold' => [
                        'allowed-packages' => $allowed,
                        'layer' => $layers,
                    ],
                ],
            ],
            JSON_THROW_ON_ERROR,
        );
    }
}
