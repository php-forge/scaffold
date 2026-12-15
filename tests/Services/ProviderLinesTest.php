<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Manifest\{FileMapping, FileMode};
use PHPForge\Scaffold\Scaffold\ExpectedState;
use PHPForge\Scaffold\Services\ProviderLines;
use PHPForge\Scaffold\Tests\Support\{InspectionProject, TempDirectoryTrait};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * Unit tests for {@see ProviderLines} computing the files a provider adds to once its selection of layers changes.
 */
#[Test]
#[Covers(ProviderLines::class)]
final class ProviderLinesTest
{
    use TempDirectoryTrait;

    /**
     * Ensures only the existing, tracked and not ejected `append` and `prepend` files of the provider that it still
     * ships change: its old lines go, what stays is kept, and its stubs of the next state merge again when the mode
     * stays the same.
     */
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
}
