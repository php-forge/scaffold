<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Console\Message;
use PHPForge\Scaffold\Exception\Message as ExceptionMessage;
use PHPForge\Scaffold\Manifest\ManifestLoader;
use PHPForge\Scaffold\Services\{AddService, ContributionRecord, EjectService, PruneService, RemoveService, StatusService};
use PHPForge\Scaffold\Services\{ProviderContributions, ProviderLines, RootManifest};
use PHPForge\Scaffold\Services\SyncService;
use PHPForge\Scaffold\Tests\Provider\LayerSelectionRoutesProvider;
use PHPForge\Scaffold\Tests\Support\{BufferedOutputWriter, HookedOutputWriter, InspectionProject, TempDirectoryTrait};
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

use function file_get_contents;
use function is_array;
use function is_file;
use function json_decode;
use function json_encode;
use function ksort;
use function md5;
use function mkdir;
use function rmdir;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtr;
use function substr;
use function unlink;

use const JSON_THROW_ON_ERROR;

/**
 * Unit tests for the routes through {@see AddService} and {@see RemoveService} that lead a project to one
 * selection of layers, whose files, `composer.json` and `scaffold-lock.json` must be the same whatever the route.
 *
 * {@see LayerSelectionRoutesProvider} for test case data providers.
 */
#[Test]
#[Covers(AddService::class)]
#[Covers(ContributionRecord::class)]
#[Covers(RemoveService::class)]
#[Covers(ManifestLoader::class)]
#[Covers(ProviderContributions::class)]
#[Covers(ProviderLines::class)]
#[Covers(RootManifest::class)]
final class LayerSelectionRoutesTest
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

    /**
     * @param string $text Content of the file the replaced layer ships as text.
     */
    #[DataProvider(LayerSelectionRoutesProvider::class . '::textReplacedByJson')]
    public function addOfALayerThatMergesAsJsonReplacesTheTextOfTheLayerItReplaces(string $text): void
    {
        $root = "{$this->tempDir}/strategy";

        $project = (new InspectionProject($root))
            ->file('composer.json', self::ROOT)
            ->installed(['p/rt' => '1.0.0'])
            ->file('vendor/p/rt/a.txt', $text)
            ->file('vendor/p/rt/b.json', "{\"k\": 1}\n")
            ->file(
                'vendor/p/rt/composer.json',
                <<<JSON
                {
                    "name": "p/rt",
                    "extra": {
                        "scaffold": {
                            "layers": {
                                "a": {
                                    "group": "kind",
                                    "copy": [{"from": "a.txt", "to": "conf"}],
                                    "modes": {"conf": "append"},
                                    "merge": {"conf": "text"}
                                },
                                "b": {
                                    "group": "kind",
                                    "copy": [{"from": "b.json", "to": "conf"}],
                                    "modes": {"conf": "append"},
                                    "merge": {"conf": "json"}
                                }
                            }
                        }
                    }
                }
                JSON,
            );

        $project->change(new BufferedOutputWriter(), 'add', 'p/rt', ['a']);
        $project->change(new BufferedOutputWriter(), 'add', 'p/rt', ['b']);

        Assert::same(
            file_get_contents("{$root}/conf"),
            "{\"k\": 1}\n",
            'A layer that merges the file as JSON must replace the text of the layer it takes the place of.',
        );
    }

    public function addOfAnotherLayerLeavesAJsonFileByteForByteAndPruneDeletesItOnceOrphaned(): void
    {
        $root = "{$this->tempDir}/json";

        $extensions = <<<JSON
        {
            "recommendations": ["xdebug.php-debug"]
        }

        JSON;

        $project = (new InspectionProject($root))
            ->file('composer.json', self::ROOT)
            ->installed(['p/rt' => '1.0.0'])
            ->file('vendor/p/rt/nginx.txt', "nginx\n")
            ->file('vendor/p/rt/extensions.json', $extensions)
            ->file('vendor/p/rt/yaml.txt', "yaml\n")
            ->file('vendor/p/rt/phpstorm.txt', "phpstorm\n")
            ->file(
                'vendor/p/rt/composer.json',
                <<<JSON
                {
                    "name": "p/rt",
                    "extra": {
                        "scaffold": {
                            "groups": {"extensions": {"multiple": true}},
                            "layers": {
                                "nginx": {"group": "runtime", "copy": ["nginx.txt"]},
                                "vscode": {
                                    "group": "ide",
                                    "copy": [{"from": "extensions.json", "to": ".vscode/extensions.json"}],
                                    "modes": {".vscode/extensions.json": "append"}
                                },
                                "yaml": {"group": "extensions", "copy": ["yaml.txt"]},
                                "phpstorm": {"group": "ide", "copy": ["phpstorm.txt"]}
                            }
                        }
                    }
                }
                JSON,
            );

        $project->change(new BufferedOutputWriter(), 'add', 'p/rt', ['nginx', 'vscode']);
        $project->change(new BufferedOutputWriter(), 'add', 'p/rt', ['yaml']);

        $kept = file_get_contents("{$root}/.vscode/extensions.json");

        // `phpstorm` replaces `vscode`, so the file is an orphan that holds only the stub, which `prune` deletes.
        $project->change(new BufferedOutputWriter(), 'add', 'p/rt', ['phpstorm']);

        (new PruneService())->run($project->context(), new BufferedOutputWriter(), true);

        Assert::same(
            [
                $kept,
                is_file("{$root}/.vscode/extensions.json"),
            ],
            [
                $extensions,
                false,
            ],
            'A layer that does not ship the file must leave its bytes, and prune must delete it as an orphan.',
        );
    }

    /**
     * @param list<array{string, list<string>}> $steps Command and layers of each step of the route.
     * @param string $root Root `composer.json` of both projects before the first step.
     */
    #[DataProvider(LayerSelectionRoutesProvider::class . '::routes')]
    public function everyRouteToASelectionLeavesTheSameProject(array $steps, string $root = self::ROOT): void
    {
        $once = $this->project('once', $root);
        $route = $this->project('route', $root);

        $once->change(
            new BufferedOutputWriter(),
            'add',
            'p/rt',
            [
                'nginx',
                'xdebug',
                'vscode',
            ],
        );

        foreach ($steps as [$command, $layers]) {
            $route->change(
                new BufferedOutputWriter(),
                $command,
                'p/rt',
                $layers,
            );
        }

        // The files only a dropped layer shipped are orphans, which `prune` deletes, as everywhere else.
        foreach ([$once, $route] as $each) {
            (new PruneService())->run(
                $each->context(),
                new BufferedOutputWriter(),
                true,
            );
        }

        $expected = self::state($once);

        Assert::same(
            [
                self::state($route),
                str_contains(
                    (string) ($expected['composer.json'] ?? ''),
                    'host-user',
                ),
                str_contains(
                    (string) ($expected['composer.json'] ?? ''),
                    'xdebug-serve',
                ),
            ],
            [
                $expected,
                true,
                true,
            ],
            'The route must leave the project of one call, with the scripts of the provider and of the layer.',
        );
    }

    public function removeOfALayerTakesItsLinesOutOfTheFilesItAddsTo(): void
    {
        $project = $this->project('lines');
        $once = $this->project('once');

        foreach ([$project, $once] as $each) {
            $each->file(
                '.gitignore',
                "/own/\n",
            );
        }

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/rt',
            true,
            false,
            [
                'nginx',
                'xdebug',
            ],
        );

        $added = file_get_contents("{$project->root}/.gitignore");

        $plan = new BufferedOutputWriter();

        (new RemoveService())->run(
            $project->context(),
            $plan,
            'p/rt',
            false,
            false,
            'xdebug',
        );
        (new RemoveService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/rt',
            true,
            false,
            'xdebug',
        );

        $dropped = file_get_contents("{$project->root}/.gitignore");

        $status = new BufferedOutputWriter();

        (new StatusService())->run(
            $project->context(),
            $status,
            true,
        );

        $report = json_decode(
            $status->stdoutBuffer,
            true,
        );

        // The provider taken with the layer that stays, then dropped whole, must end where the round trip ends.
        (new AddService())->run(
            $once->context(),
            new BufferedOutputWriter(),
            'p/rt',
            true,
            false,
            ['nginx'],
        );

        foreach ([$project, $once] as $each) {
            (new RemoveService())->run(
                $each->context(),
                new BufferedOutputWriter(),
                'p/rt',
                true,
            );
            (new PruneService())->run(
                $each->context(),
                new BufferedOutputWriter(),
                true,
            );
        }

        Assert::same(
            [
                $added,
                str_contains(
                    $plan->stdoutBuffer,
                    "--- a/.gitignore\n+++ b/.gitignore",
                ),
                str_contains(
                    $plan->stdoutBuffer,
                    '-/xdebug/',
                ),
                $dropped,
                is_array($report) && is_array($report['files'] ?? null) && is_array($report['files']['.gitignore'] ?? null)
                    ? $report['files']['.gitignore']['status'] ?? null
                    : null,
                self::state($project),
            ],
            [
                "/own/\n\n/nginx/\n\n/xdebug/\n",
                true,
                true,
                "/own/\n\n/nginx/\n",
                'synced',
                self::state($once),
            ],
            'The lines of the dropped layer must go, in the plan too, and the provider must then leave as if never taken.',
        );
    }

    public function removeOfAProviderLeavesEjectedAndUntrackedFilesAlone(): void
    {
        $project = $this
            ->project('ejected')
            ->file(
                '.gitignore',
                "/own/\n",
            )
            ->file(
                'header.txt',
                "body\n",
            );

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/other',
            true,
        );
        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/plain',
            true,
        );
        (new EjectService())->run(
            $project->root,
            new BufferedOutputWriter(),
            '.gitignore',
            true,
        );

        $data = $project
            ->lock()
            ->read();

        unset($data['files']['header.txt']);

        $project
            ->lock()
            ->write($data);

        $ignored = file_get_contents("{$project->root}/.gitignore");
        $header = file_get_contents("{$project->root}/header.txt");

        (new RemoveService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/plain',
            true,
        );

        Assert::same(
            [
                file_get_contents("{$project->root}/.gitignore"),
                file_get_contents("{$project->root}/header.txt"),
            ],
            [
                $ignored,
                $header,
            ],
            'An ejected file and an untracked file must keep every line.',
        );
    }

    /**
     * @param string $package Provider the project takes.
     * @param list<string> $layers Layers of the provider the project takes.
     * @param string $line Line the provider adds to `.gitignore`.
     * @param bool $shared Whether `p/other`, which ships the same files, is added first.
     */
    #[DataProvider(LayerSelectionRoutesProvider::class . '::removedProviders')]
    public function removeOfAProviderLeavesTheProjectAsIfNeverAdded(
        string $package,
        array $layers,
        string $line,
        bool $shared,
    ): void {
        $never = $this->project('never');
        $added = $this->project('added');

        foreach ([$never, $added] as $each) {
            // A project that never took a provider holds no `extra`, which removing the last one takes away.
            $each->file('composer.json', "{\n    \"name\": \"app/app\"\n}\n");

            if ($shared) {
                $each
                    ->file(
                        '.gitignore',
                        "/own/\n",
                    )
                    ->file(
                        'header.txt',
                        "body\n",
                    );

                $each->change(
                    new BufferedOutputWriter(),
                    'add',
                    'p/other',
                );
            }
        }

        $added->change(
            new BufferedOutputWriter(),
            'add',
            $package,
            $layers,
        );

        $ignored = (string) file_get_contents("{$added->root}/.gitignore");

        $plan = new BufferedOutputWriter();

        (new RemoveService())->run(
            $added->context(),
            $plan,
            $package,
        );

        $planned = (string) file_get_contents("{$added->root}/.gitignore");

        $added->change(new BufferedOutputWriter(), 'remove', $package);

        foreach ([$never, $added] as $each) {
            (new PruneService())->run($each->context(), new BufferedOutputWriter(), true);
        }

        $state = self::state($never);

        Assert::same(
            [
                str_contains($ignored, $line),
                $planned,
                str_contains($plan->stdoutBuffer, "--- a/.gitignore\n+++ b/.gitignore"),
                $state['.gitignore'] ?? null,
                $state['header.txt'] ?? null,
                self::state($added),
            ],
            [
                true,
                $ignored,
                $shared,
                $shared ? "/own/\n\n/vendor/\n/other/\n" : null,
                $shared ? "// other\nbody\n" : null,
                $state,
            ],
            'The plan must write nothing, and the project must end as the one that never added the provider.',
        );
    }

    public function removeOfAProviderWritesBackTheFilesItChangedWhenTheLockCannotBeWritten(): void
    {
        $project = $this
            ->project('restore')
            ->file(
                '.gitignore',
                "/own/\n",
            )
            ->file(
                'header.txt',
                "body\n",
            );

        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/other',
            true,
        );
        (new AddService())->run(
            $project->context(),
            new BufferedOutputWriter(),
            'p/plain',
            true,
        );

        $before = self::state($project);
        $path = $project->lock()->getPath();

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
                'p/plain',
                true,
            );
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        rmdir("{$path}/entry");
        rmdir($path);

        $project->file(
            'scaffold-lock.json',
            (string) ($before['scaffold-lock.json'] ?? ''),
        );

        Assert::same(
            [
                str_ends_with(
                    (string) $message,
                    ExceptionMessage::ROOT_MANIFEST_RESTORED->getMessage('', RootManifest::read($project->root)->path),
                ),
                str_contains($out->stdoutBuffer, "--- a/header.txt\n+++ b/header.txt"),
                self::state($project),
            ],
            [
                true,
                true,
                $before,
            ],
            'The failure must be reported and every file written back as it was.',
        );
    }

    /**
     * @param list<string> $taken Layers the project takes before the change; none when it has not added `p/rt` yet.
     * @param string $command Command of the change, `add` or `remove`.
     * @param list<string> $layers Layers given to the command; none removes the provider.
     * @param bool $broken Whether `p/other` cannot be read, or else is not installed.
     * @param list<string> $selection Layers one `add` takes to reach the same project; none for no `add`.
     * @param bool $refused Whether the change is refused while `p/other` cannot be read.
     */
    #[DataProvider(LayerSelectionRoutesProvider::class . '::unreadableProviders')]
    public function selectionWaitsWhileAnotherAllowedProviderCannotBeRead(
        array $taken,
        string $command,
        array $layers,
        bool $broken,
        array $selection,
        bool $refused,
    ): void {
        $fresh = $this->project('fresh');
        $route = $this->project('route');

        foreach ([$fresh, $route] as $each) {
            $each->change(
                new BufferedOutputWriter(),
                'add',
                'p/other',
            );
        }

        if ($selection !== []) {
            $fresh->change(
                new BufferedOutputWriter(),
                'add',
                'p/rt',
                $selection,
            );
        }

        if ($taken !== []) {
            $route->change(
                new BufferedOutputWriter(),
                'add',
                'p/rt',
                $taken,
            );
        }

        $before = self::state($route);

        $manifest = (string) file_get_contents("{$route->root}/vendor/p/other/composer.json");

        if ($broken) {
            $route->file(
                'vendor/p/other/composer.json',
                '{broken',
            );
        } else {
            $route->installed(
                [
                    'p/rt' => '1.0.0',
                    'p/plain' => '1.0.0',
                ],
            );
        }

        $out = new BufferedOutputWriter();

        $code = $route->change(
            $out,
            $command,
            'p/rt',
            $layers,
        );

        $waited = self::state($route) === $before;

        $route
            ->file(
                'vendor/p/other/composer.json',
                $manifest,
            )
            ->installed(
                [
                    'p/rt' => '1.0.0',
                    'p/plain' => '1.0.0',
                    'p/other' => '1.0.0',
                ],
            );

        $route->change(
            new BufferedOutputWriter(),
            $command,
            'p/rt',
            $layers,
        );

        // The next run writes what a first `add` could not sync, and `prune` deletes the orphans of dropped layers.
        foreach ([$fresh, $route] as $each) {
            (new SyncService())->run(
                $each->context(),
                new BufferedOutputWriter(),
            );
            (new PruneService())->run(
                $each->context(),
                new BufferedOutputWriter(),
                true,
            );
        }

        Assert::same(
            [
                $refused ? [$code, $out->stderrBuffer, $waited] : [$waited],
                self::state($route),
            ],
            [
                $refused
                    ? [
                        1,
                        Message::CONTRIBUTIONS_PROVIDER_UNREADABLE->getMessage('p/rt', 'p/other', 'p/rt', 'p/other')
                        . PHP_EOL,
                        true,
                    ]
                    : [false],
                self::state($fresh),
            ],
            'The change must wait for the provider, then leave the project of one add of the selection.',
        );
    }

    /**
     * Writes a project with `p/rt` installed: a provider whose body declares scripts and adds to `.gitignore`, with
     * the layers `nginx` and `frankenphp` of the group `runtime`, `xdebug` of `debug` that requires a runtime and
     * declares a script and a development requirement, `vscode` of `ide` with a development requirement, and
     * `tailwind` of `css`; and with `p/plain` and `p/other` installed, two providers without layers that add to
     * `.gitignore` and prepend to `header.txt`.
     *
     * @param string $name Directory of the project, below the temporary directory.
     * @param string $composer Root `composer.json` of the project.
     *
     * @return InspectionProject Builder of the project.
     */
    private function project(string $name, string $composer = self::ROOT): InspectionProject
    {
        $root = "{$this->tempDir}/" . md5($name);

        mkdir($root);

        $layer = static fn(string $name, string $group, array $extra = []): array => [
            'group' => $group,
            'copy' => [
                [
                    'from' => "layers/{$name}",
                    'to' => '.',
                ],
            ],
            ...$extra,
        ];

        $project = (new InspectionProject($root))
            ->file('composer.json', $composer)
            ->installed(['p/rt' => '1.0.0', 'p/plain' => '1.0.0', 'p/other' => '1.0.0'])
            ->file(
                'vendor/p/rt/composer.json',
                json_encode(
                    [
                        'name' => 'p/rt',
                        'extra' => [
                            'scaffold' => [
                                'modes' => [
                                    '.gitignore' => 'append',
                                    'tailwind.list' => 'append',
                                ],
                                'composer' => [
                                    'scripts' => [
                                        'post-install-cmd' => ['php docker/host-user.php'],
                                        'post-update-cmd' => ['php docker/host-user.php'],
                                    ],
                                ],
                                'layers' => [
                                    'nginx' => $layer('nginx', 'runtime', ['recommended' => true]),
                                    'frankenphp' => $layer(
                                        'frankenphp',
                                        'runtime',
                                        ['composer' => ['require' => ['x/caddy' => '^1.0']]],
                                    ),
                                    'xdebug' => $layer(
                                        'xdebug',
                                        'debug',
                                        [
                                            'requires-groups' => ['runtime'],
                                            'composer' => [
                                                'scripts' => ['xdebug-serve' => 'php -d xdebug.mode=debug'],
                                                'require-dev' => ['x/xdebug' => '^1.0'],
                                            ],
                                        ],
                                    ),
                                    'vscode' => $layer(
                                        'vscode',
                                        'ide',
                                        [
                                            'composer' => [
                                                'scripts' => ['post-update-cmd' => ['php docker/host-user.php', 'code']],
                                                'require-dev' => ['a/vscode' => '^1.0'],
                                            ],
                                        ],
                                    ),
                                    'tailwind' => $layer(
                                        'tailwind',
                                        'css',
                                        ['composer' => ['config' => ['allow-plugins' => ['x/tailwind' => true]]]],
                                    ),
                                ],
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            );

        foreach (['nginx', 'frankenphp', 'xdebug', 'vscode', 'tailwind'] as $layerName) {
            $project
                ->file(
                    "vendor/p/rt/layers/{$layerName}/{$layerName}.txt",
                    "{$layerName}\n",
                )
                ->file(
                    "vendor/p/rt/layers/{$layerName}/.gitignore",
                    "/{$layerName}/\n",
                );
        }

        // A file only one layer adds to, which becomes an orphan when the layer goes.
        $project->file(
            'vendor/p/rt/layers/tailwind/tailwind.list',
            "tw\n",
        );

        $modes = [
            '.gitignore' => 'append',
            'header.txt' => 'prepend',
        ];

        return $project
            ->provider(
                'p/plain',
                [
                    '.gitignore' => "/vendor/\n/plain/\n",
                    'header.txt' => "// plain\n",
                    'plain.txt' => "plain\n",
                ],
                $modes,
                composer: ['scripts' => ['plain-serve' => 'php -S localhost:8080']],
            )
            ->provider(
                'p/other',
                [
                    '.gitignore' => "/vendor/\n/other/\n",
                    'header.txt' => "// other\n",
                ],
                $modes,
            );
    }

    /**
     * Returns every file of a project outside `vendor`, keyed by its relative path with `/` as separator.
     *
     * @param InspectionProject $project Project to read.
     *
     * @return array<string, false|string>
     */
    private static function state(InspectionProject $project): array
    {
        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($project->root, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            // The iterator joins with the native separator, so a key reads the same on every platform with `/`.
            $path = strtr(substr($file->getPathname(), strlen($project->root) + 1), '\\', '/');

            if (!str_starts_with($path, 'vendor/')) {
                $files[$path] = file_get_contents($file->getPathname());
            }
        }

        ksort($files);

        return $files;
    }
}
