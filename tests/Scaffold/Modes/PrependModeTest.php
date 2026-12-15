<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold\Modes;

use PHPForge\Scaffold\Manifest\{FileMapping, FileMode};
use PHPForge\Scaffold\Scaffold\Lock\Hasher;
use PHPForge\Scaffold\Scaffold\Modes\{ApplyOutcome, PrependMode};
use PHPForge\Scaffold\Tests\Provider\ModeProvider;
use PHPForge\Scaffold\Tests\Support\{InspectionProject, TempDirectoryTrait};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataProvider;
use Testo\Test;

use function chmod;
use function file_get_contents;
use function fileperms;
use function umask;

/**
 * Unit tests for {@see PrependMode} placing the stub block before the destination content once.
 *
 * The shared mode behavior lives in {@see ModeContractTest}.
 *
 * {@see ModeProvider} for test case data providers.
 */
#[Test]
#[Covers(PrependMode::class)]
final class PrependModeTest
{
    use TempDirectoryTrait;

    /**
     * Ensures a fresh mode ignores what the destination holds and writes only the blocks the providers ship, the last
     * provider on top, and skips a destination that already is exactly that.
     */
    public function freshModeWritesOnlyWhatTheProvidersShip(): void
    {
        (new InspectionProject($this->tempDir))
            ->stub('p/base', 'output.txt', "# base\n")
            ->stub('p/a', 'output.txt', "# header\n")
            ->file('output.txt', "mine\n");

        $mapping = new FileMapping(
            'output.txt',
            'stubs/output.txt',
            FileMode::Prepend,
            'p/a',
            "{$this->tempDir}/vendor/p/a",
            stack: [
                new FileMapping(
                    'output.txt',
                    'stubs/output.txt',
                    FileMode::Prepend,
                    'p/base',
                    "{$this->tempDir}/vendor/p/base",
                ),
            ],
        );

        $path = "{$this->tempDir}/output.txt";

        $merged = (new PrependMode())->apply($mapping, $this->tempDir, null);

        $afterMerge = file_get_contents($path);

        $fresh = (new PrependMode(true))->apply($mapping, $this->tempDir, null);

        $afterFresh = file_get_contents($path);

        $again = (new PrependMode(true))->apply($mapping, $this->tempDir, null);

        Assert::same(
            [$merged->outcome, $afterMerge, $fresh->outcome, $afterFresh, $again->outcome, $again->newHash],
            [
                ApplyOutcome::Written,
                "# header\n# base\nmine\n",
                ApplyOutcome::Written,
                "# header\n# base\n",
                ApplyOutcome::Skipped,
                Hasher::hash($path),
            ],
            'The merge must keep the user line, and the fresh write must hold only the blocks, the last one on top.',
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
            $merged = (new PrependMode())->apply($this->mapping(), $this->tempDir, null);
            $afterMerge = fileperms($path) & 0o777;
            $fresh = (new PrependMode(true))->apply($this->mapping(), $this->tempDir, null);
        } finally {
            umask($oldUmask);
        }

        Assert::same(
            [$merged->outcome, $afterMerge, $fresh->outcome, fileperms($path) & 0o777, $fresh->warning],
            [ApplyOutcome::Written, 0o644, ApplyOutcome::Written, 0o755, null],
            'The merge must keep the destination mode and the fresh write must take the stub mode.',
        );
    }

    #[DataProvider(ModeProvider::class . '::prependBlocks')]
    public function prependReturnsContentOrNullWhenBlockIsPresent(
        string $source,
        string|null $existing,
        string|null $expected,
    ): void {
        Assert::same(
            PrependMode::prepend($source, $existing),
            $expected,
            'Prepended content must match.',
        );
    }

    public function prependsStubToExistingDestination(): void
    {
        (new InspectionProject($this->tempDir))
            ->stub('p/a', 'output.txt', "# header\n")
            ->file('output.txt', 'EXISTING');

        $result = (new PrependMode())
            ->apply($this->mapping(), $this->tempDir, null);

        $path = "{$this->tempDir}/output.txt";

        Assert::same(
            [$result->outcome, file_get_contents($path), $result->newHash, $result->warning],
            [ApplyOutcome::Written, "# header\nEXISTING", Hasher::hash($path), null],
            "Destination must be 'Written' with the block before the existing content.",
        );
    }

    /**
     * Ensures retracting takes the block of the stub out of the destination, unless a stub that stays prepends it.
     *
     * @param list<string> $kept Stubs that stay.
     */
    #[DataProvider(ModeProvider::class . '::prependRetractions')]
    public function retractTakesTheBlockOutUnlessAStubThatStaysPrependsIt(
        string $source,
        string $existing,
        array $kept,
        string $expected,
    ): void {
        Assert::same(
            PrependMode::retract($source, $existing, $kept),
            $expected,
            'The remaining content must match.',
        );
    }

    public function skipsDestinationHoldingTheBlock(): void
    {
        (new InspectionProject($this->tempDir))
            ->stub('p/a', 'output.txt', "# header\n")
            ->file('output.txt', "intro\n# header\nbody\n");

        $result = (new PrependMode())
            ->apply($this->mapping(), $this->tempDir, null);

        $path = "{$this->tempDir}/output.txt";

        Assert::same(
            [$result->outcome, file_get_contents($path), $result->newHash, $result->warning],
            [ApplyOutcome::Skipped, "intro\n# header\nbody\n", Hasher::hash($path), null],
            "Destination holding the block must be 'Skipped', untouched, with its current hash.",
        );
    }

    /**
     * Returns the prepend mapping of `output.txt` to the stub of the same name in the `p/a` provider.
     *
     * @return FileMapping Mapping of the destination.
     */
    private function mapping(): FileMapping
    {
        return new FileMapping(
            'output.txt',
            'stubs/output.txt',
            FileMode::Prepend,
            'p/a',
            "{$this->tempDir}/vendor/p/a",
        );
    }
}
