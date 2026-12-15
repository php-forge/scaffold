<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Scaffold\Lock\Hasher;
use PHPForge\Scaffold\Services\ProviderContributions;
use PHPForge\Scaffold\Services\{RemoveService, RootManifest, SyncService};
use PHPForge\Scaffold\Tests\Support\{
    BufferedOutputWriter,
    ExpectedSummary,
    Fixture,
    InspectionProject,
    TempDirectoryTrait,
};
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

use function file_get_contents;
use function is_array;
use function json_decode;
use function str_contains;
use function strstr;
use function substr_count;

/**
 * Unit tests for {@see RemoveService} taking a provider out of the root `composer.json` and syncing the project.
 */
#[Test]
#[Covers(RemoveService::class)]
#[Covers(RootManifest::class)]
#[Covers(ProviderContributions::class)]
final class RemoveServiceTest
{
    use TempDirectoryTrait;

    /**
     * Diff of {@see self::ROOT} after `p/layer` is removed.
     */
    private const string DIFF = "--- a/composer.json\n+++ b/composer.json\n@@ -13,9 +13,7 @@\n   \"extra\": {\n"
        . "     \"scaffold\": {\n       \"allowed-packages\": [\n-        \"p/layer\",\n-        \"p/base\",\n"
        . "-        \"p/layer\"\n+        \"p/base\"\n       ],\n       \"ignore\": [\n         \"x.txt\"";

    /**
     * Fixture with the root `composer.json` that allows `p/base` and `p/layer`, listed twice, and holds values
     * `p/layer` contributes.
     */
    private const string ROOT = 'remove-service/root.json';

    /**
     * Ensures a confirmed removal takes every occurrence of the provider out of the list, keeps the rest of the
     * manifest and its formatting, and syncs: the shared file goes back to the base and the layer file is an orphan.
     */
    public function confirmedRemovalWritesTheManifestAndSyncs(): void
    {
        $project = $this->project();

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run($project->context(), $out, 'p/layer', true),
                $out->stdoutBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
                file_get_contents("{$this->tempDir}/a.txt"),
                file_get_contents("{$this->tempDir}/only.txt"),
            ],
            [
                0,
                ConsoleMessage::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.test', 'p/layer') . PHP_EOL
                . ConsoleMessage::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.lint', 'p/layer') . PHP_EOL
                . self::DIFF . PHP_EOL
                . ConsoleMessage::ROOT_UPDATED->getMessage('composer.json') . PHP_EOL
                . ExpectedSummary::withCommand('sync', 1, 0, '1 orphan') . PHP_EOL,
                Fixture::json('remove-service/root-without-layer.json'),
                "base\n",
                "only\n",
            ],
            'Only the list of allowed providers may change, and the shared file must go back to the base.',
        );
    }

    /**
     * Ensures a removal names the packages the provider required that the project still requires with the same
     * constraint, and leaves them in `composer.json`.
     */
    public function contributedRequirementsAreNamedAndLeftInTheManifest(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->file(
                'composer.json',
                <<<JSON
                {
                    "require": {
                        "x/n": "^1.0",
                        "x/own": "^9.0"
                    },
                    "extra": {
                        "scaffold": {
                            "allowed-packages": ["p/req"]
                        }
                    }
                }
                JSON,
            )
            ->installed(['p/req' => '1.0.0'])
            ->provider(
                'p/req',
                ['r.txt' => "r\n"],
                composer: [
                    'require' => [
                        'x/n' => '^1.0',
                        'x/own' => '^2.0',
                        'x/gone' => '^3.0',
                    ],
                ],
            );

        $out = new BufferedOutputWriter();

        (new RemoveService())
            ->run($project->context(), $out, 'p/req', true);

        $manifest = json_decode(
            (string) file_get_contents("{$this->tempDir}/composer.json"),
            true,
        );

        Assert::same(
            [
                strstr($out->stdoutBuffer, '--- a/composer.json', true),
                is_array($manifest) ? $manifest['require'] ?? null : null,
            ],
            [
                ConsoleMessage::REMOVE_CONTRIBUTION_LEFT->getMessage('require.x/n', 'p/req') . PHP_EOL,
                [
                    'x/n' => '^1.0',
                    'x/own' => '^9.0',
                ],
            ],
            'Only the requirement the project holds as contributed must be named, and none may be taken away.',
        );
    }

    /**
     * Ensures a line the project added to an `append` file stays when the removal leaves the file to a provider that
     * replaces it, because the file still reads as changed by the project.
     */
    public function lineTheProjectAddedStaysWhenTheFileIsLeftToReplace(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/base', 'p/top'])
            ->installed(['p/base' => '1.0.0', 'p/top' => '1.0.0'])
            ->provider('p/base', ['output.txt' => "BASE\n"])
            ->provider('p/top', ['output.txt' => "OLD\n"], ['output.txt' => 'append'], extends: ['p/base']);

        (new SyncService())->run($project->context(), new BufferedOutputWriter());

        $project->file('output.txt', "OLD\nMINE\n");

        $out = new BufferedOutputWriter();

        (new RemoveService())->run($project->context(), $out, 'p/top', true);

        Assert::same(
            [
                file_get_contents("{$this->tempDir}/output.txt"),
                str_contains($out->stderrBuffer, ConsoleMessage::SCAFFOLD_USER_MODIFIED_SKIPPED->getMessage('output.txt')),
            ],
            [
                "MINE\n",
                true,
            ],
            'The line of the project must stay, and the replace must be skipped as a change of the project.',
        );
    }

    /**
     * Ensures a removal from a root `composer.json` that providers add to in the `append` mode writes one document that
     * leaves the provider list and takes the lines of the provider out, with one diff.
     */
    public function manifestTheProvidersAddToTakesBothChanges(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/a', 'p/b'])
            ->installed(['p/a' => '1.0.0', 'p/b' => '1.0.0'])
            ->provider('p/a', ['composer.json' => '{"scripts": {"a": "a"}}'], ['composer.json' => 'append'])
            ->provider('p/b', ['composer.json' => '{"scripts": {"b": "b"}}'], ['composer.json' => 'append']);

        (new SyncService())->run($project->context(), new BufferedOutputWriter());

        $out = new BufferedOutputWriter();

        (new RemoveService())->run($project->context(), $out, 'p/b', true);

        $manifest = json_decode(
            (string) file_get_contents("{$this->tempDir}/composer.json"),
            true,
        );

        Assert::same(
            [
                substr_count($out->stdoutBuffer, '--- a/composer.json'),
                is_array($manifest) ? [$manifest['extra'] ?? null, $manifest['scripts'] ?? null] : null,
                $project->lock()->read()['files']['composer.json']['hash'] ?? null,
            ],
            [
                1,
                [
                    ['scaffold' => ['allowed-packages' => ['p/a']]],
                    ['a' => 'a'],
                ],
                Hasher::content((string) file_get_contents("{$this->tempDir}/composer.json")),
            ],
            'The provider must leave the list and its lines the file, and the lock must record what is written.',
        );
    }

    /**
     * Ensures a provider is removed although its manifest cannot be loaded, without a report of contributions, and
     * although it extends itself, which holds back no removal; the empty list that is left has nothing to sync, and a
     * project without a lock is left without one.
     */
    #[DataSet(['p/broken', false], 'manifest that cannot be loaded')]
    #[DataSet(['p/self', true], 'provider that extends itself')]
    public function onlyProviderIsRemovedWhateverItsManifest(string $package, bool $reported): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer([$package])
            ->file(
                'composer.json',
                <<<JSON
                {"scripts": {"a": "b"}, "extra": {"scaffold": {"allowed-packages": ["$package"]}}}
                JSON,
            )
            ->installed(['p/self' => '1.0.0', 'p/broken' => '1.0.0'])
            ->provider('p/self', ['s.txt' => "s\n"], extends: ['p/self'], composer: ['scripts' => ['a' => 'b']])
            ->file('vendor/p/broken/composer.json', '{broken');

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run($project->context(), $out, $package, true),
                $out->stderrBuffer,
                str_contains(
                    $out->stdoutBuffer,
                    ConsoleMessage::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.a', $package) . PHP_EOL,
                ),
                str_contains($out->stdoutBuffer, ConsoleMessage::SYNC_NO_ALLOWED_PACKAGES->getMessage() . PHP_EOL),
                $project->lock()->exists(),
                file_get_contents("{$this->tempDir}/composer.json"),
            ],
            [
                0,
                '',
                $reported,
                true,
                false,
                <<<JSON
                {
                    "scripts": {
                        "a": "b"
                    },
                    "extra": {
                        "scaffold": {
                            "allowed-packages": []
                        }
                    }
                }
                JSON,
            ],
            'The provider must be removed, leaving an empty list that has nothing to sync.',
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

        (new RemoveService())->run($this->project()->context(), $out, 'p/layer', decorated: $decorated);

        Assert::same(
            str_contains($out->stdoutBuffer, "\e["),
            $decorated,
            'Output must hold ANSI codes only when decorated.',
        );
    }

    /**
     * Ensures the plan names the values the provider contributes that the project still holds with the same value,
     * shows the diff of `composer.json`, and writes nothing without confirmation.
     */
    public function planShowsTheChangeAndWritesNothing(): void
    {
        $project = $this->project();

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run($project->context(), $out, 'p/layer'),
                $out->stdoutBuffer,
                $out->stderrBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
                file_get_contents("{$this->tempDir}/a.txt"),
            ],
            [
                0,
                ConsoleMessage::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.test', 'p/layer') . PHP_EOL
                . ConsoleMessage::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.lint', 'p/layer') . PHP_EOL
                . self::DIFF . PHP_EOL
                . ConsoleMessage::ROOT_CONFIRMATION_REQUIRED->getMessage() . PHP_EOL,
                '',
                Fixture::json(self::ROOT),
                "layer\n",
            ],
            'The plan must be complete and nothing may be written.',
        );
    }

    /**
     * Ensures the provider that extends the one to remove is found wherever the project lists it.
     */
    public function providerExtendedByALaterProviderIsNotRemoved(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/other', 'p/base', 'p/layer'])
            ->installed(['p/other' => '1.0.0', 'p/base' => '1.0.0', 'p/layer' => '1.0.0'])
            ->provider('p/other', ['o.txt' => "o\n"])
            ->provider('p/base', ['a.txt' => "base\n"])
            ->provider('p/layer', ['a.txt' => "layer\n"], extends: ['p/base']);

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run($project->context(), $out, 'p/base', true),
                $out->stderrBuffer,
            ],
            [
                1,
                ConsoleMessage::REMOVE_EXTENDED->getMessage('p/base', 'p/layer', 'p/layer') . PHP_EOL,
            ],
            'The removal must be refused because of the provider listed last.',
        );
    }

    /**
     * Ensures the provider that extends the one to remove is found through the path the lock records for it when the
     * installed packages are unknown.
     */
    public function providerExtendedByAProviderKnownOnlyToTheLockIsNotRemoved(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/base', 'p/layer'])
            ->provider('p/base', ['a.txt' => "base\n"])
            ->file(
                'vendor/custom/layer/composer.json',
                <<<JSON
                {
                    "extra": {
                        "scaffold": {
                            "copy": ["composer.json"],
                            "extends": ["p/base"]
                        }
                    }
                }
                JSON,
            )
            ->file(
                'scaffold-lock.json',
                <<<JSON
                {
                    "providers": {
                        "p/layer": {"version": "1.0.0", "path": "vendor/custom/layer"}
                    },
                    "files": {}
                }
                JSON,
            );

        $out = new BufferedOutputWriter();

        Assert::same(
            [(new RemoveService())->run($project->context(), $out, 'p/base', true), $out->stderrBuffer],
            [1, ConsoleMessage::REMOVE_EXTENDED->getMessage('p/base', 'p/layer', 'p/layer') . PHP_EOL],
            'The layer must be found through its recorded path.',
        );
    }

    /**
     * Ensures a layer of a provider known only to the lock is dropped from the path the lock records for it when the
     * installed packages are unknown, as the provider itself is.
     */
    public function providerKnownOnlyToTheLockDropsALayer(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->file(
                'composer.json',
                '{"extra": {"scaffold": {"allowed-packages": ["p/l"], "layer": {"p/l": ["x", "y"]}}}}',
            )
            ->file(
                'vendor/custom/l/composer.json',
                <<<JSON
                {
                    "name": "p/l",
                    "extra": {
                        "scaffold": {
                            "layers": {
                                "x": {"group": "one", "copy": [{"from": "x.txt", "to": "x.txt"}]},
                                "y": {"group": "two", "copy": [{"from": "y.txt", "to": "y.txt"}]}
                            }
                        }
                    }
                }
                JSON,
            )
            ->file('vendor/custom/l/x.txt', "x\n")
            ->file('vendor/custom/l/y.txt', "y\n")
            ->file(
                'scaffold-lock.json',
                <<<JSON
                {
                    "providers": {
                        "p/l": {"version": "1.0.0", "path": "vendor/custom/l"}
                    },
                    "files": {}
                }
                JSON,
            );

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run(
                    $project->context(),
                    $out,
                    'p/l',
                    true,
                    false,
                    'y',
                ),
                $out->stderrBuffer,
                json_decode(
                    (string) file_get_contents("{$this->tempDir}/composer.json"),
                    true,
                ),
            ],
            [
                0,
                '',
                [
                    'extra' => [
                        'scaffold' => [
                            'allowed-packages' => ['p/l'],
                            'layer' => ['p/l' => 'x'],
                        ],
                    ],
                ],
            ],
            'The layer must leave the selection, and the provider must be read through its recorded path.',
        );
    }

    /**
     * Ensures a provider that is not allowed, or that another allowed provider extends, is not removed.
     */
    #[DataSet(['p/other', 'not allowed'], 'not allowed')]
    #[DataSet(['p/base', 'extended'], 'extended by another provider')]
    public function providerThatCannotBeRemovedIsRejected(string $package, string $case): void
    {
        $project = $this->project();

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run($project->context(), $out, $package, true),
                $out->stderrBuffer,
                $out->stdoutBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
            ],
            [
                1,
                (
                    $case === 'extended'
                        ? ConsoleMessage::REMOVE_EXTENDED->getMessage('p/base', 'p/layer', 'p/layer')
                        : ConsoleMessage::REMOVE_NOT_ALLOWED->getMessage('p/other')
                ) . PHP_EOL,
                '',
                Fixture::json(self::ROOT),
            ],
            'The reason must be the only output and the manifest must stay as it is.',
        );
    }

    /**
     * Ensures a provider whose files cannot be read exactly is removed without a report of contributions, and holds
     * back the removal of another provider, since what it needs is unknown.
     */
    public function providerWhoseContributionsCannotBeReadExactlyHoldsBackTheOthers(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->file(
                'composer.json',
                <<<JSON
                {
                    "extra": {
                        "tools": [{"enabled": true, "name": "lint"}],
                        "scaffold": {
                            "allowed-packages": ["p/a", "p/big"]
                        }
                    }
                }
                JSON,
            )
            ->installed(['p/a' => '1.0.0', 'p/big' => '1.0.0'])
            ->provider('p/a', ['a.txt' => "a\n"])
            ->file(
                'vendor/p/a/composer.json',
                <<<JSON
                {
                    "extra": {
                        "scaffold": {
                            "copy": ["stubs"],
                            "composer": {
                                "extra": {
                                    "tools": [{"name": "lint", "enabled": true}]
                                }
                            }
                        }
                    }
                }
                JSON,
            )
            ->provider('p/big', ['b.txt' => "b\n"])
            ->file(
                'vendor/p/big/composer.json',
                <<<JSON
                {
                    "extra": {
                        "id": 9223372036854775809,
                        "scaffold": {
                            "copy": ["stubs"],
                            "composer": {
                                "extra": {
                                    "tools": [{"name": "lint", "enabled": true}]
                                }
                            }
                        }
                    }
                }
                JSON,
            );

        $ordered = new BufferedOutputWriter();
        $unreadable = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run($project->context(), $ordered, 'p/a'),
                $ordered->stderrBuffer,
                (new RemoveService())->run($project->context(), $unreadable, 'p/big'),
                strstr($unreadable->stdoutBuffer, '--- a/composer.json', true),
            ],
            [
                1,
                ConsoleMessage::CONTRIBUTIONS_PROVIDER_UNREADABLE->getMessage('p/a', 'p/big', 'p/a', 'p/big') . PHP_EOL,
                0,
                '',
            ],
            'The provider that cannot be read exactly must hold back the other and go without a report.',
        );
    }

    /**
     * Ensures a root `composer.json` with a number that cannot be read exactly is never rewritten.
     */
    #[DataSet(['12345678901234567890'], 'integer beyond the native range')]
    #[DataSet(['1e400'], 'float beyond the native range')]
    public function throwRuntimeExceptionWhenTheManifestHoldsANumberThatWouldChange(string $number): void
    {
        $root = <<<JSON
        {"extra": {"id": $number, "scaffold": {"allowed-packages": ["p/a"]}}}
        JSON;

        $project = (new InspectionProject($this->tempDir))
            ->file('composer.json', $root)
            ->installed(['p/a' => '1.0.0'])
            ->provider('p/a', ['a.txt' => "a\n"]);

        $message = null;

        try {
            (new RemoveService())->run($project->context(), new BufferedOutputWriter(), 'p/a', true);
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        Assert::same(
            [$message, file_get_contents("{$this->tempDir}/composer.json")],
            [Message::MERGE_JSON_NUMBER_UNSUPPORTED->getMessage(), $root],
            'The removal must fail and leave the manifest as it is.',
        );
    }

    /**
     * Returns a project that allows `p/base` and the layer `p/layer`, already synced.
     */
    private function project(): InspectionProject
    {
        $project = (new InspectionProject($this->tempDir))
            ->file('composer.json', Fixture::json(self::ROOT))
            ->installed(['p/base' => '1.0.0', 'p/layer' => '1.0.0'])
            ->provider('p/base', ['a.txt' => "base\n"])
            ->provider(
                'p/layer',
                [
                    'a.txt' => "layer\n",
                    'only.txt' => "only\n",
                ],
                extends: ['p/base'],
                composer: [
                    'scripts' => [
                        'build' => 'layer',
                        'test' => 'phpunit',
                        'lint' => ['ecs', 'phpstan'],
                        'fix' => ['rector'],
                        'gone' => 'x',
                    ],
                    'autoload' => ['psr-4' => ['app\\' => 'src/']],
                ],
            );

        (new SyncService())->run($project->context(), new BufferedOutputWriter());

        return $project;
    }
}
