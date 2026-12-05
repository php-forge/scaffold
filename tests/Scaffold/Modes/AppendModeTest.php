<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold\Modes;

use PHPForge\Scaffold\Manifest\{FileMapping, FileMode};
use PHPForge\Scaffold\Merge\MergeStrategyKind;
use PHPForge\Scaffold\Scaffold\Lock\Hasher;
use PHPForge\Scaffold\Scaffold\Modes\{AppendMode, ApplyOutcome};
use PHPForge\Scaffold\Tests\Support\{InspectionProject, TempDirectoryTrait};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Test;

use function chmod;
use function file_get_contents;
use function fileperms;
use function umask;

/**
 * Unit tests for {@see AppendMode} merging the stub into an existing destination with its merge strategy.
 *
 * The strategies own the merge rules; the shared mode behavior lives in {@see ModeContractTest}.
 */
#[Test]
#[Covers(AppendMode::class)]
final class AppendModeTest
{
    use TempDirectoryTrait;

    /**
     * Ensures a fresh mode ignores what the destination holds and writes only what the providers ship, and skips a
     * destination that already is exactly that.
     */
    public function freshModeWritesOnlyWhatTheProvidersShip(): void
    {
        (new InspectionProject($this->tempDir))
            ->stub('p/base', 'output.txt', "base\n")
            ->stub('p/a', 'output.txt', "alpha\n")
            ->file('output.txt', "mine\nalpha\n");

        $mapping = new FileMapping(
            'output.txt',
            'stubs/output.txt',
            FileMode::Append,
            'p/a',
            "{$this->tempDir}/vendor/p/a",
            stack: [
                new FileMapping(
                    'output.txt',
                    'stubs/output.txt',
                    FileMode::Append,
                    'p/base',
                    "{$this->tempDir}/vendor/p/base",
                ),
            ],
        );

        $path = "{$this->tempDir}/output.txt";

        $merged = (new AppendMode())->apply($mapping, $this->tempDir, null);
        $afterMerge = file_get_contents($path);
        $fresh = (new AppendMode(true))->apply($mapping, $this->tempDir, null);
        $afterFresh = file_get_contents($path);
        $again = (new AppendMode(true))->apply($mapping, $this->tempDir, null);

        Assert::same(
            [$merged->outcome, $afterMerge, $fresh->outcome, $afterFresh, $again->outcome, $again->newHash],
            [
                ApplyOutcome::Written,
                "mine\nalpha\n\nbase\n",
                ApplyOutcome::Written,
                "base\n\nalpha\n",
                ApplyOutcome::Skipped,
                Hasher::hash($path),
            ],
            'The merge must keep the user line, and the fresh write must hold only the stubs, base first.',
        );
    }

    public function mergesMissingLinesIntoExistingDestination(): void
    {
        (new InspectionProject($this->tempDir))
            ->stub('p/a', 'output.txt', "alpha\nbeta\ngamma\n")
            ->file('output.txt', "alpha\nbeta\n");

        $result = (new AppendMode())
            ->apply($this->mapping('output.txt'), $this->tempDir, 'sha256:some-recorded-hash');

        $path = "{$this->tempDir}/output.txt";

        Assert::same(
            [$result->outcome, file_get_contents($path), $result->newHash, $result->warning],
            [ApplyOutcome::Written, "alpha\nbeta\n\ngamma\n", Hasher::hash($path), null],
            "Merged destination must be 'Written' with the missing line after a blank separator.",
        );
    }

    /**
     * Ensures only a fresh write takes the permissions of the stub, as a copy of the stub does; a merge leaves the
     * permissions of the destination alone.
     */
    public function onlyAFreshWriteSyncsTheExecutableBit(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            throw new SkipTest('POSIX permissions do not apply to NTFS, where Windows always reports 0777.');
        }

        (new InspectionProject($this->tempDir))
            ->stub('p/a', 'output.txt', "alpha\n")
            ->file('output.txt', "mine\n");

        $path = "{$this->tempDir}/output.txt";

        chmod("{$this->tempDir}/vendor/p/a/stubs/output.txt", 0o755);
        chmod($path, 0o644);

        $oldUmask = umask(0o022);

        try {
            $merged = (new AppendMode())->apply($this->mapping('output.txt'), $this->tempDir, null);
            $afterMerge = fileperms($path) & 0o777;
            $fresh = (new AppendMode(true))->apply($this->mapping('output.txt'), $this->tempDir, null);
        } finally {
            umask($oldUmask);
        }

        Assert::same(
            [$merged->outcome, $afterMerge, $fresh->outcome, fileperms($path) & 0o777, $fresh->warning],
            [ApplyOutcome::Written, 0o644, ApplyOutcome::Written, 0o755, null],
            'The merge must keep the destination mode and the fresh write must take the stub mode.',
        );
    }

    public function skipsDestinationHoldingEveryProviderLine(): void
    {
        (new InspectionProject($this->tempDir))
            ->stub('p/a', 'output.txt', "alpha\nbeta\n")
            ->file('output.txt', "beta\nalpha\n");

        $result = (new AppendMode())
            ->apply($this->mapping('output.txt'), $this->tempDir, null);

        $path = "{$this->tempDir}/output.txt";

        Assert::same(
            [$result->outcome, file_get_contents($path), $result->newHash, $result->warning],
            [ApplyOutcome::Skipped, "beta\nalpha\n", Hasher::hash($path), null],
            "Complete destination must be 'Skipped', byte-identical, with its current hash.",
        );
    }

    public function usesManifestMergeStrategyOverBasenameDefault(): void
    {
        (new InspectionProject($this->tempDir))
            ->stub('p/a', '.gitignore', "# b\nx\n")
            ->file('.gitignore', "# a\nx\n");

        $result = (new AppendMode())->apply(
            $this->mapping('.gitignore', MergeStrategyKind::Text),
            $this->tempDir,
            null,
        );

        Assert::same(
            [$result->outcome, file_get_contents("{$this->tempDir}/.gitignore")],
            [ApplyOutcome::Written, "# a\nx\n\n# b\n"],
            "Strategy 'text' must replace the 'list' default and treat the comment as content.",
        );
    }

    /**
     * Returns the append mapping of `$destination` to the stub of the same name in the `p/a` provider.
     *
     * @param string $destination Destination path relative to the project root.
     * @param MergeStrategyKind|null $mergeStrategy Manifest merge strategy, or `null` for the basename default.
     *
     * @return FileMapping Mapping of the destination.
     */
    private function mapping(string $destination, MergeStrategyKind|null $mergeStrategy = null): FileMapping
    {
        return new FileMapping(
            $destination,
            "stubs/{$destination}",
            FileMode::Append,
            'p/a',
            "{$this->tempDir}/vendor/p/a",
            $mergeStrategy,
        );
    }
}
