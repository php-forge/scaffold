<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold\Modes;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Manifest\{FileMapping, FileMode};
use PHPForge\Scaffold\Scaffold\Modes\{ApplyOutcome, ReplaceMode};
use PHPForge\Scaffold\Tests\Provider\ModeProvider;
use PHPForge\Scaffold\Tests\Support\{InspectionProject, TempDirectoryTrait};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataProvider;
use Testo\Test;

use function file_exists;
use function file_get_contents;
use function function_exists;
use function posix_geteuid;
use function symlink;

/**
 * Unit tests for {@see ReplaceMode} overwriting an existing destination unless the user modified it.
 *
 * {@see ModeProvider} for test case data providers.
 */
#[Test]
#[Covers(ReplaceMode::class)]
final class ReplaceModeTest
{
    use TempDirectoryTrait;

    /**
     * @param string|null $lockHash Hash recorded in the lock, or `null` when none is.
     * @param string $existing Content of the destination.
     * @param string $stub Content of the stub.
     * @param ApplyOutcome $outcome Expected outcome.
     * @param string $content Expected content of the destination.
     * @param string $newHash Expected hash of the stub.
     * @param string|null $warning Expected warning, or `null` when there is none.
     */
    #[DataProvider(ModeProvider::class . '::replaceDecisions')]
    public function appliesExistingDestinationAgainstLockHash(
        string|null $lockHash,
        string $existing,
        string $stub,
        ApplyOutcome $outcome,
        string $content,
        string $newHash,
        string|null $warning,
    ): void {
        (new InspectionProject($this->tempDir))
            ->stub('p/a', 'output.txt', $stub)
            ->file('output.txt', $existing);

        $result = (new ReplaceMode())->apply(
            new FileMapping(
                'output.txt',
                'stubs/output.txt',
                FileMode::Replace,
                'p/a',
                "{$this->tempDir}/vendor/p/a",
            ),
            $this->tempDir,
            $lockHash,
        );

        Assert::same(
            [$result->outcome, file_get_contents("{$this->tempDir}/output.txt"), $result->newHash, $result->warning],
            [$outcome, $content, $newHash, $warning],
            'Outcome, content, new hash and warning must match the decision.',
        );
    }

    public function permissionFailureIsAppendedToTheOverwriteWarning(): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() === 0 || !file_exists('/dev/null')) {
            throw new SkipTest('Needs a non-root POSIX process and a device it does not own.');
        }

        (new InspectionProject($this->tempDir))->stub('p/a', 'output.txt', "stub\n");

        // The copy into the device succeeds, but its permission bits belong to another user.
        symlink('/dev/null', "{$this->tempDir}/output.txt");

        $result = (new ReplaceMode())->apply(
            new FileMapping(
                'output.txt',
                'stubs/output.txt',
                FileMode::Replace,
                'p/a',
                "{$this->tempDir}/vendor/p/a",
            ),
            $this->tempDir,
            null,
        );

        $stub = "{$this->tempDir}/vendor/p/a/stubs/output.txt";

        Assert::same(
            [$result->outcome, $result->warning],
            [
                ApplyOutcome::Written,
                ConsoleMessage::SCAFFOLD_UNTRACKED_OVERWRITTEN->getMessage('output.txt', 'output.txt') . ' '
                . Message::FILESYSTEM_FAILED->getMessage(
                    ConsoleMessage::SCAFFOLD_PERMISSIONS_COPY_FAILED->getMessage($stub, "{$this->tempDir}/output.txt"),
                    'chmod(): Operation not permitted',
                ),
            ],
            'Write must succeed and report both the overwrite and the permission failure.',
        );
    }

    public function untrackedFileIsNamedAsOneArgumentOfTheEjectCommand(): void
    {
        (new InspectionProject($this->tempDir))
            ->stub('p/a', 'my file.txt', "stub\n")
            ->file('my file.txt', "mine\n");

        $result = (new ReplaceMode())->apply(
            new FileMapping(
                'my file.txt',
                'stubs/my file.txt',
                FileMode::Replace,
                'p/a',
                "{$this->tempDir}/vendor/p/a",
            ),
            $this->tempDir,
            null,
        );

        Assert::same(
            $result->warning,
            'Overwrote untracked existing file "my file.txt"; review it with git diff or run "scaffold eject '
            . "'my file.txt' --yes\" to keep your version.",
            'The command must take the file as one argument.',
        );
    }
}
