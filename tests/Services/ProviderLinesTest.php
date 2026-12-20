<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Manifest\{FileMapping, FileMode};
use PHPForge\Scaffold\Scaffold\ExpectedState;
use PHPForge\Scaffold\Services\ProviderLines;
use PHPForge\Scaffold\Tests\Provider\ProviderLinesProvider;
use PHPForge\Scaffold\Tests\Support\{InspectionProject, TempDirectoryTrait};
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\{DataProvider, DataSet};
use Testo\Expect;
use Testo\Test;

use function file_put_contents;
use function symlink;
use function unlink;

/**
 * Unit tests for {@see ProviderLines} computing the files a provider adds to once its selection of layers changes.
 *
 * {@see ProviderLinesProvider} for test case data providers.
 */
#[Test]
#[Covers(ProviderLines::class)]
final class ProviderLinesTest
{
    use TempDirectoryTrait;

    /**
     * @param string $stub Stub the provider ships.
     * @param string $disk Content of the file in the project.
     */
    #[DataProvider(ProviderLinesProvider::class . '::sameJsonValues')]
    public function changesLeaveAJsonFileWhoseValueStaysTheSame(string $stub, string $disk): void
    {
        $root = $this->tempDir;

        (new InspectionProject($root))
            ->file(
                'vendor/p/a/extensions.json',
                $stub,
            )
            ->file(
                '.vscode/extensions.json',
                $disk,
            )
            ->track(
                '.vscode/extensions.json',
                'p/a',
                'append',
            );

        $mapping = new FileMapping(
            '.vscode/extensions.json',
            'extensions.json',
            FileMode::Append,
            'p/a',
            "{$root}/vendor/p/a",
        );

        Assert::same(
            ProviderLines::changes(
                new ExpectedState(['.vscode/extensions.json' => $mapping]),
                new ExpectedState(['.vscode/extensions.json' => $mapping]),
                'p/a',
                $root,
            ),
            [],
            'A JSON file whose value is the same once the stubs merge again must keep its bytes.',
        );
    }

    public function changesOfAJsonFileEndAsOneMergeOfTheStubsThatStay(): void
    {
        $root = $this->tempDir;

        (new InspectionProject($root))
            ->file(
                'vendor/p/a/config.json',
                '{"a": 1, "own": "a"}',
            )
            ->file(
                'vendor/p/b/config.json',
                '{"a": 2}',
            )
            ->file(
                'config.json',
                "{\n    \"a\": 1,\n    \"own\": \"a\"\n}\n",
            )
            ->track(
                'config.json',
                'p/b',
                'append',
            );

        $kept = new FileMapping(
            'config.json',
            'config.json',
            FileMode::Append,
            'p/b',
            "{$root}/vendor/p/b",
        );

        Assert::same(
            ProviderLines::changes(
                new ExpectedState(
                    [
                        'config.json' => new FileMapping(
                            'config.json',
                            'config.json',
                            FileMode::Append,
                            'p/b',
                            "{$root}/vendor/p/b",
                            stack: [
                                new FileMapping(
                                    'config.json',
                                    'config.json',
                                    FileMode::Append,
                                    'p/a',
                                    "{$root}/vendor/p/a",
                                ),
                            ],
                        ),
                    ],
                ),
                new ExpectedState(['config.json' => $kept]),
                'p/a',
                $root,
            ),
            [
                'config.json' => [
                    "{\n    \"a\": 1,\n    \"own\": \"a\"\n}\n",
                    "{\n    \"a\": 2\n}\n",
                ],
            ],
            'The value of the stub that stays must take the place of the value of the provider.',
        );
    }

    public function changesTakeTheOldLinesOutAndMergeTheNewStubsAgain(): void
    {
        $root = $this->tempDir;

        (new InspectionProject($root))
            ->file(
                'vendor/p/a/old.txt',
                "/old/\n",
            )
            ->file(
                'vendor/p/a/new.txt',
                "/new/\n",
            )
            ->file(
                'vendor/p/a/head.txt',
                "// head\n",
            )
            ->file(
                'vendor/p/b/kept.txt',
                "/kept/\n",
            )
            ->file(
                'replace.txt',
                "replace\n",
            )
            ->file(
                'other.txt',
                "/old/\n",
            )
            ->file(
                'orphan.txt',
                "/old/\n",
            )
            ->file(
                '.gitignore',
                "/kept/\n\n/old/\n",
            )
            ->file(
                'mode.txt',
                "/mine/\n\n/old/\n",
            )
            ->file(
                'prepend.txt',
                "// head\n<?php\n",
            )
            ->file(
                'head.php',
                "<?php\necho 1;\n",
            )
            ->file(
                'untracked.txt',
                "/mine/\n\n/old/\n",
            )
            ->file(
                'ejected.txt',
                "/mine/\n\n/old/\n",
            )
            ->track(
                'replace.txt',
                'p/a',
            )
            ->track(
                'other.txt',
                'p/b',
                'append',
            )
            ->track(
                'missing.txt',
                'p/a',
                'append',
            )
            ->track(
                'orphan.txt',
                'p/a',
                'append',
            )
            ->track(
                '.gitignore',
                'p/b',
                'append',
            )
            ->track(
                'mode.txt',
                'p/a',
                'append',
            )
            ->track(
                'prepend.txt',
                'p/a',
                'prepend',
            )
            ->track(
                'head.php',
                'p/a',
                'prepend',
            )
            ->track(
                'ejected.txt',
                'p/a',
                'append',
                ['ejected' => true],
            );

        $own = static fn(
            string $destination,
            FileMode $mode,
            string $source = 'old.txt',
            array $stack = [],
        ): FileMapping => new FileMapping(
            $destination,
            $source,
            $mode,
            'p/a',
            "{$root}/vendor/p/a",
            stack: $stack,
        );

        $kept = new FileMapping(
            '.gitignore',
            'kept.txt',
            FileMode::Append,
            'p/b',
            "{$root}/vendor/p/b",
        );
        $current = new ExpectedState(
            [
                'replace.txt' => $own('replace.txt', FileMode::Replace),
                'other.txt' => new FileMapping(
                    'other.txt',
                    'old.txt',
                    FileMode::Append,
                    'p/b',
                    "{$root}/vendor/p/a",
                ),
                'missing.txt' => $own('missing.txt', FileMode::Append),
                'orphan.txt' => $own('orphan.txt', FileMode::Append),
                '.gitignore' => $own('.gitignore', FileMode::Append, stack: [$kept]),
                'mode.txt' => $own('mode.txt', FileMode::Append),
                'prepend.txt' => $own('prepend.txt', FileMode::Prepend, 'head.txt'),
                'head.php' => $own('head.php', FileMode::Prepend, 'head.txt'),
                'untracked.txt' => $own('untracked.txt', FileMode::Append, stack: [$kept]),
                'ejected.txt' => $own('ejected.txt', FileMode::Append, stack: [$kept]),
            ],
        );
        $next = new ExpectedState(
            [
                'replace.txt' => $own('replace.txt', FileMode::Replace),
                'other.txt' => new FileMapping(
                    'other.txt',
                    'old.txt',
                    FileMode::Append,
                    'p/b',
                    "{$root}/vendor/p/a",
                ),
                '.gitignore' => $own('.gitignore', FileMode::Append, 'new.txt', [$kept]),
                'mode.txt' => $own('mode.txt', FileMode::Replace),
                'prepend.txt' => new FileMapping(
                    'prepend.txt',
                    'kept.txt',
                    FileMode::Append,
                    'p/b',
                    "{$root}/vendor/p/b",
                ),
                'head.php' => $own('head.php', FileMode::Prepend, 'head.txt'),
                'untracked.txt' => $kept,
                'ejected.txt' => $kept,
            ],
        );

        Assert::same(
            ProviderLines::changes($current, $next, 'p/a', $root),
            [
                '.gitignore' => [
                    "/kept/\n\n/old/\n",
                    "/kept/\n\n/new/\n",
                ],
                'mode.txt' => [
                    "/mine/\n\n/old/\n",
                    "/mine/\n",
                ],
                'prepend.txt' => [
                    "// head\n<?php\n",
                    "<?php\n",
                ],
                'head.php' => [
                    "<?php\necho 1;\n",
                    "// head\n<?php\necho 1;\n",
                ],
            ],
            'Only the files the provider adds to and still ships must change, each as the next state leaves it.',
        );
    }

    /**
     * @param string $link Symbolic link replaced by an escape, relative to the project root.
     * @param string $context Path context the exception names, 'Destination' or 'Source'.
     * @param string $path Path the exception names.
     */
    #[DataSet(['.gitignore', 'Destination', '.gitignore'], 'destination')]
    #[DataSet(['vendor/p/a/old.txt', 'Source', 'old.txt'], 'stub of the current state')]
    #[DataSet(['vendor/p/b/kept.txt', 'Source', 'kept.txt'], 'stub of the next state')]
    public function throwRuntimeExceptionWhenAPathEscapesItsRootThroughASymlink(
        string $link,
        string $context,
        string $path,
    ): void {
        $root = "{$this->tempDir}/project";

        (new InspectionProject($root))
            ->file(
                'vendor/p/a/old.txt',
                "/old/\n",
            )
            ->file(
                'vendor/p/b/kept.txt',
                "/kept/\n",
            )
            ->file(
                '.gitignore',
                "/kept/\n\n/old/\n",
            )
            ->track(
                '.gitignore',
                'p/a',
                'append',
            );

        file_put_contents("{$this->tempDir}/outside.txt", "/kept/\n\n/old/\n");
        unlink("{$root}/{$link}");

        if (@symlink("{$this->tempDir}/outside.txt", "{$root}/{$link}") === false) {
            throw new SkipTest('Symbolic links are not available.');
        }

        $kept = new FileMapping(
            '.gitignore',
            'kept.txt',
            FileMode::Append,
            'p/b',
            "{$root}/vendor/p/b",
        );

        Expect::exception(RuntimeException::class)
            ->withMessage(
                Message::PATH_SYMLINK_ESCAPE->getMessage($context, $path),
            );

        ProviderLines::changes(
            new ExpectedState(
                [
                    '.gitignore' => new FileMapping(
                        '.gitignore',
                        'old.txt',
                        FileMode::Append,
                        'p/a',
                        "{$root}/vendor/p/a",
                    ),
                ],
            ),
            new ExpectedState(['.gitignore' => $kept]),
            'p/a',
            $root,
        );
    }
}
