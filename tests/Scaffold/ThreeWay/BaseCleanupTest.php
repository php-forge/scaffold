<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold\ThreeWay;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Scaffold\ScaffoldRunner;
use PHPForge\Scaffold\Scaffold\ThreeWay\BaseStore;
use PHPForge\Scaffold\Services\{EjectService, PruneService, ReapplyService, SyncService};
use PHPForge\Scaffold\Tests\Support\{BufferedOutputWriter, FileAssert, InspectionProject, TempDirectoryTrait};
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Test;

use function chmod;
use function function_exists;
use function posix_geteuid;
use function str_contains;

use const DIRECTORY_SEPARATOR;

/**
 * Unit tests for the removal of the stored merge base by {@see ScaffoldRunner}, {@see ReapplyService},
 * {@see EjectService} and {@see PruneService} once its file is no longer a merged one.
 */
#[Test]
#[Covers(EjectService::class)]
#[Covers(PruneService::class)]
#[Covers(ReapplyService::class)]
#[Covers(ScaffoldRunner::class)]
final class BaseCleanupTest
{
    use TempDirectoryTrait;

    public function ejectRetryRemovesTheBaseOfAnEntryThatIsAlreadyEjected(): void
    {
        $this->project()->track('config.yml', 'p/a', extra: ['ejected' => true]);

        (new EjectService())->run($this->tempDir, new BufferedOutputWriter(), 'config.yml');

        FileAssert::fileExists(
            "{$this->tempDir}/.scaffold/base/config.yml",
            'Preview must keep the base.',
        );

        (new EjectService())->run($this->tempDir, new BufferedOutputWriter(), 'config.yml', true);

        FileAssert::directoryDoesNotExist(
            "{$this->tempDir}/.scaffold",
            'Confirmed retry must remove the base.',
        );
    }

    public function forcedReapplyKeepsTheBaseWhenTheLockCannotBeWritten(): void
    {
        self::skipWithoutPermissions();

        // The stub changed since the lock was written, so the rewrite has a new hash to record.
        $project = $this->project()->stub('p/a', 'config.yml', "newer\n");

        chmod($this->tempDir, 0o555);

        try {
            $failure = null;

            try {
                (new ReapplyService())->run($project->context(), new BufferedOutputWriter(), force: true);
            } catch (RuntimeException $e) {
                $failure = $e::class;
            }
        } finally {
            chmod($this->tempDir, 0o755);
        }

        Assert::same(
            $failure,
            RuntimeException::class,
            'Lock write failure must surface.',
        );
        FileAssert::fileExists(
            "{$this->tempDir}/.scaffold/base/config.yml",
            'Base must stay while the lock records the hash it has.',
        );
    }

    public function forcedReapplyReportsABaseItCannotRemoveAsAnError(): void
    {
        self::skipWithoutPermissions();

        $project = $this->project();
        $out = new BufferedOutputWriter();

        chmod("{$this->tempDir}/.scaffold/base", 0o555);

        try {
            $exitCode = (new ReapplyService())->run($project->context(), $out, force: true);
        } finally {
            chmod("{$this->tempDir}/.scaffold/base", 0o755);
        }

        Assert::same(
            $exitCode,
            1,
            "Exit code must be '1'.",
        );
        Assert::same(
            $this->baseFailureReported($out),
            true,
            'Failure must name the file and the copy.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/config.yml",
            "stub\n",
            'File must still be rewritten.',
        );
        Assert::same(
            $project->lock()->read()['files']['config.yml']['hash'] ?? null,
            'sha256:' . hash('sha256', "stub\n"),
            'Lock must record the rewrite.',
        );
    }

    public function pruneKeepsTheEntryOfABaseItCannotRemoveAndGoesOn(): void
    {
        self::skipWithoutPermissions();

        $project = $this->project()
            ->file('other.yml', "other\n")
            ->track('other.yml', 'p/a')
            ->composer([]);

        $out = new BufferedOutputWriter();

        chmod("{$this->tempDir}/.scaffold/base", 0o555);

        try {
            $exitCode = (new PruneService())->run($project->context(), $out, force: true, deleteModified: true);
        } finally {
            chmod("{$this->tempDir}/.scaffold/base", 0o755);
        }

        Assert::same(
            [$exitCode, array_keys($project->lock()->read()['files'])],
            [1, ['config.yml']],
            'Entry whose base stays must stay in the lock, and the other entry must go.',
        );
        Assert::same(
            $this->baseFailureReported($out),
            true,
            'Failure must be reported.',
        );
        Assert::string($out->stdoutBuffer)->endsWith(
            ConsoleMessage::PRUNE_SUMMARY->getMessage(1, 0, 1, 'error') . PHP_EOL,
            'Summary must still be printed, with the error counted.',
        );
        FileAssert::fileExists(
            "{$this->tempDir}/config.yml",
            'File of the kept entry must not be deleted.',
        );
        FileAssert::fileDoesNotExist(
            "{$this->tempDir}/other.yml",
            'Other orphan must be deleted.',
        );
    }

    public function runThatRewritesTheFileRemovesItsBaseAndOnlyWarnsWhenItCannot(): void
    {
        self::skipWithoutPermissions();

        $project = $this->project();

        $failed = new BufferedOutputWriter();

        chmod("{$this->tempDir}/.scaffold/base", 0o555);

        try {
            $failedCode = (new SyncService())->run($project->context(), $failed, force: true);
        } finally {
            chmod("{$this->tempDir}/.scaffold/base", 0o755);
        }

        Assert::same(
            $failedCode,
            0,
            'A base that cannot be removed must not fail the run.',
        );
        Assert::same(
            $this->baseFailureReported($failed),
            true,
            'Failure must be reported.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/config.yml",
            "stub\n",
            'File must be rewritten.',
        );

        $project->file('config.yml', "mine\n");

        (new SyncService())->run($project->context(), new BufferedOutputWriter());

        FileAssert::fileExists(
            "{$this->tempDir}/.scaffold/base/config.yml",
            'Skipped file must keep its base.',
        );

        (new SyncService())->run($project->context(), new BufferedOutputWriter(), force: true);

        FileAssert::directoryDoesNotExist(
            "{$this->tempDir}/.scaffold",
            'Rewritten file must lose its base.',
        );
    }

    /**
     * Returns whether stderr holds the report of the base of `config.yml` that could not be removed.
     *
     * @param BufferedOutputWriter $out Output sink of the run.
     *
     * @return bool Whether the report is present.
     */
    private function baseFailureReported(BufferedOutputWriter $out): bool
    {
        return str_contains(
            $out->stderrBuffer,
            ConsoleMessage::SCAFFOLD_BASE_NOT_REMOVED->getMessage(
                'config.yml',
                Message::BASE_REMOVE_FAILED->getMessage("{$this->tempDir}/.scaffold/base/config.yml"),
            ),
        );
    }

    /**
     * Returns a project whose `config.yml` is user-modified and has a stored base, as after a merge.
     *
     * @return InspectionProject Project on disk.
     */
    private function project(): InspectionProject
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/a'])
            ->provider('p/a', ['config.yml' => "stub\n"])
            ->file('config.yml', "stub\n")
            ->track('config.yml', 'p/a')
            ->file('config.yml', "mine\n");

        BaseStore::write($this->tempDir, 'config.yml', "stub\n");

        return $project;
    }

    /**
     * Skips the test when the process can write to a read-only directory.
     */
    private static function skipWithoutPermissions(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            throw new SkipTest(
                'Needs a directory the process cannot write to.',
            );
        }
    }
}
