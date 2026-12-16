<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Scaffold\ThreeWay\{BaseStore, Git};
use PHPForge\Scaffold\Services\{EjectService, PruneService, ReapplyService};
use PHPForge\Scaffold\Tests\Support\{
    BufferedOutputWriter,
    ExpectedSummary,
    FileAssert,
    GitProject,
    InspectionProject,
    TempDirectoryTrait,
};
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Test;

use function chmod;
use function fileperms;
use function function_exists;
use function hash;
use function posix_geteuid;

use const DIRECTORY_SEPARATOR;
use const PHP_EOL;

/**
 * Unit tests for {@see ReapplyService} merging a provider update into a user-modified file on request.
 */
#[Test]
#[Covers(ReapplyService::class)]
final class ReapplyThreeWayTest
{
    use TempDirectoryTrait;

    private const string BASE = "name: app\ndebug: off\ncache: file\nmail: smtp\n";
    private const string EDITED = "name: shop\ndebug: off\ncache: file\nmail: smtp\n";
    private const string UPDATED = "name: app\ndebug: off\ncache: file\nmail: smtp\nqueue: sync\n";

    public function adoptedFileIsSkippedAndForceWinsOverTheMerge(): void
    {
        $project = $this
            ->project()
            ->track('config.yml', 'p/a', extra: ['adopted' => true]);

        $out = new BufferedOutputWriter();

        $exitCode = (new ReapplyService())->run($project->context(), $out, threeWay: true);

        Assert::same(
            [
                $exitCode,
                $out->stderrBuffer,
            ],
            [
                0,
                ConsoleMessage::REAPPLY_USER_MODIFIED->getMessage('config.yml') . PHP_EOL,
            ],
            'Adopted file must be skipped as user-modified.',
        );

        FileAssert::contentSame("{$this->tempDir}/config.yml", self::EDITED, 'Adopted content must be kept.');

        (new ReapplyService())->run($project->context(), new BufferedOutputWriter(), force: true, threeWay: true);

        FileAssert::contentSame(
            "{$this->tempDir}/config.yml",
            self::UPDATED,
            'Force must copy the stub.',
        );
        FileAssert::directoryDoesNotExist(
            "{$this->tempDir}/.scaffold",
            'Force must not store a base.',
        );
    }

    public function baseIsRemovedOnceTheFileIsRewrittenEjectedOrPruned(): void
    {
        $merged = function (string $root): InspectionProject {
            $project = (new InspectionProject($root))
                ->composer(['p/a'])
                ->provider('p/a', ['config.yml' => self::BASE])
                ->file('config.yml', self::BASE)
                ->track('config.yml', 'p/a')
                ->file('config.yml', self::EDITED)
                ->stub('p/a', 'config.yml', self::UPDATED);

            BaseStore::write($root, 'config.yml', self::BASE);

            (new ReapplyService())->run($project->context(), new BufferedOutputWriter(), threeWay: true);

            FileAssert::fileExists(
                "{$root}/.scaffold/base/config.yml",
                'Merge must store the base.',
            );

            return $project;
        };

        $forced = $merged("{$this->tempDir}/forced");
        $ejected = $merged("{$this->tempDir}/ejected");
        $pruned = $merged("{$this->tempDir}/pruned");

        (new ReapplyService())->run($forced->context(), new BufferedOutputWriter(), force: true);
        (new EjectService())->run($ejected->root, new BufferedOutputWriter(), 'config.yml', true);

        $pruned->composer([]);

        (new PruneService())->run($pruned->context(), new BufferedOutputWriter(), force: true);

        FileAssert::directoryDoesNotExist(
            "{$this->tempDir}/forced/.scaffold",
            'Rewrite from the stub must drop the base.',
        );
        FileAssert::directoryDoesNotExist(
            "{$this->tempDir}/ejected/.scaffold",
            'Eject must drop the base.',
        );
        FileAssert::directoryDoesNotExist(
            "{$this->tempDir}/pruned/.scaffold",
            'Prune must drop the base.',
        );
    }

    public function baseThatIsNotFoundLeavesTheFileSkipped(): void
    {
        $project = $this->project(repository: false);

        $out = new BufferedOutputWriter();

        $exitCode = (new ReapplyService())->run($project->context(), $out, threeWay: true);

        Assert::same(
            [
                $exitCode,
                $out->stderrBuffer,
                $out->stdoutBuffer,
            ],
            [
                0,
                ConsoleMessage::REAPPLY_MERGE_NO_BASE->getMessage('config.yml') . PHP_EOL,
                ExpectedSummary::reapply(0, 0, 1, 0, 'user-modified') . PHP_EOL,
            ],
            'Missing base must be reported and counted as a user-modified skip.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/config.yml",
            self::EDITED,
            'File must be kept.',
        );
    }

    public function cleanMergeKeepsBothChangesAndTheNextMergeStartsFromTheStoredStub(): void
    {
        $project = $this->project();

        $out = new BufferedOutputWriter();

        $exitCode = (new ReapplyService())->run($project->context(), $out, threeWay: true);

        Assert::same(
            [$exitCode, $out->stderrBuffer, $out->stdoutBuffer],
            [
                0,
                '',
                ConsoleMessage::REAPPLY_MERGED->getMessage('config.yml') . PHP_EOL
                . ExpectedSummary::reapply(1, 0, 0, 0) . PHP_EOL,
            ],
            'Clean merge must be reported as one written file.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/config.yml",
            "name: shop\ndebug: off\ncache: file\nmail: smtp\nqueue: sync\n",
            'Edit and provider update must both be in the file.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/.scaffold/base/config.yml",
            self::UPDATED,
            'Stub must be stored as the next base.',
        );
        Assert::same(
            $project->lock()->read()['files']['config.yml'] ?? null,
            self::entry(self::UPDATED),
            'Lock must record the stub, so the file stays user-modified.',
        );

        $project->stub('p/a', 'config.yml', "name: app\ndebug: off\ncache: file\nmail: sendmail\nqueue: sync\n");

        (new ReapplyService())->run($project->context(), new BufferedOutputWriter(), threeWay: true);

        FileAssert::contentSame(
            "{$this->tempDir}/config.yml",
            "name: shop\ndebug: off\ncache: file\nmail: sendmail\nqueue: sync\n",
            'Second update must merge from the stored stub, which no commit holds.',
        );
    }

    public function conflictIsWrittenWithMarkersAndReported(): void
    {
        $project = $this->project(updated: "name: starter\ndebug: off\ncache: file\nmail: smtp\n");

        $out = new BufferedOutputWriter();

        $exitCode = (new ReapplyService())->run($project->context(), $out, threeWay: true);

        Assert::same(
            [$exitCode, $out->stderrBuffer, $out->stdoutBuffer],
            [
                0,
                ConsoleMessage::REAPPLY_MERGED_WITH_CONFLICTS->getMessage('config.yml', 1, 'conflict') . PHP_EOL,
                ExpectedSummary::reapply(1, 0, 0, 0) . PHP_EOL,
            ],
            'Conflict must be reported once, on stderr, and the file counted as written.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/config.yml",
            "<<<<<<< config.yml (project)\nname: shop\n=======\nname: starter\n>>>>>>> config.yml (provider)\n"
            . "debug: off\ncache: file\nmail: smtp\n",
            'Both versions of the line must be between the markers.',
        );
    }

    public function dryRunCountsAFileTheMergeLeavesAsItIsAsUnchanged(): void
    {
        $project = $this->project(edited: self::UPDATED);

        $out = new BufferedOutputWriter();

        $exitCode = (new ReapplyService())->run($project->context(), $out, dryRun: true, exitCode: true, threeWay: true);

        Assert::same(
            [$exitCode, $out->stdoutBuffer],
            [
                0,
                ConsoleMessage::DIFF_NO_CHANGES->getMessage('config.yml') . PHP_EOL
                . ExpectedSummary::reapplyDryRun(0, 1, 0, 0) . PHP_EOL,
            ],
            'A file that already holds the update must be unchanged.',
        );
    }

    public function dryRunReportsTheConflictsTheMergeWouldLeave(): void
    {
        $project = $this->project(updated: "name: starter\ndebug: off\ncache: file\nmail: smtp\n");
        $out = new BufferedOutputWriter();

        (new ReapplyService())->run($project->context(), $out, dryRun: true, threeWay: true);

        Assert::same(
            $out->stderrBuffer,
            ConsoleMessage::REAPPLY_MERGE_WOULD_CONFLICT->getMessage('config.yml', 1, 'conflict') . PHP_EOL,
            'Dry run must say what the merge would leave, not that it merged.',
        );
        FileAssert::contentSame("{$this->tempDir}/config.yml", self::EDITED, 'File must be kept.');
    }

    public function dryRunShowsTheMergeAndWritesNothing(): void
    {
        $project = $this->project();

        $before = $project->lock()->read();

        $out = new BufferedOutputWriter();

        $exitCode = (new ReapplyService())->run($project->context(), $out, dryRun: true, exitCode: true, threeWay: true);

        Assert::same(
            $exitCode,
            1,
            "A merge that would change the file must exit with '1' under '--exit-code'.",
        );
        Assert::string($out->stdoutBuffer)
            ->contains(
                // the addition is the last line of the diff, which the writer ends with the line break of the system.
                '+queue: sync' . PHP_EOL,
                'Diff must show the provider addition.',
            );
        Assert::string($out->stdoutBuffer)
            ->notContains(
                '-name: shop',
                'Diff must not remove the edit of the project.',
            );
        Assert::string($out->stdoutBuffer)
            ->endsWith(
                ExpectedSummary::reapplyDryRun(1, 0, 0, 0) . PHP_EOL,
                'Summary must count the file as one that would be written.',
            );
        FileAssert::contentSame(
            "{$this->tempDir}/config.yml",
            self::EDITED,
            'File must be kept.',
        );
        FileAssert::directoryDoesNotExist(
            "{$this->tempDir}/.scaffold",
            'Dry run must not store a base.',
        );
        Assert::same(
            $project->lock()->read(),
            $before,
            'Lock must be kept.',
        );
    }

    public function entryWithoutAStubHashComparesTheStubWithTheRecordedContent(): void
    {
        $same = (new InspectionProject("{$this->tempDir}/same"))
            ->composer(['p/a'])
            ->provider('p/a', ['config.yml' => self::BASE])
            ->file('config.yml', self::BASE)
            ->track('config.yml', 'p/a', extra: ['stub-hash' => null])
            ->file('config.yml', self::EDITED);
        $changed = (new InspectionProject("{$this->tempDir}/changed"))
            ->composer(['p/a'])
            ->provider('p/a', ['config.yml' => self::BASE])
            ->file('config.yml', self::BASE)
            ->track('config.yml', 'p/a', extra: ['stub-hash' => null])
            ->file('config.yml', self::EDITED)
            ->stub('p/a', 'config.yml', self::UPDATED);

        $sameOut = new BufferedOutputWriter();
        $changedOut = new BufferedOutputWriter();

        (new ReapplyService())->run($same->context(), $sameOut, threeWay: true);
        (new ReapplyService())->run($changed->context(), $changedOut, threeWay: true);

        Assert::same(
            [
                $sameOut->stdoutBuffer,
                $changedOut->stderrBuffer,
            ],
            [
                ConsoleMessage::REAPPLY_MERGE_NOTHING->getMessage('config.yml') . PHP_EOL
                . ExpectedSummary::reapply(0, 1, 0, 0) . PHP_EOL,
                ConsoleMessage::REAPPLY_MERGE_NO_BASE->getMessage('config.yml') . PHP_EOL,
            ],
            'Without a stub hash, the recorded content must decide whether the stub changed.',
        );
    }

    public function gitThatCannotMergeIsAnError(): void
    {
        $project = $this->project(repository: false);

        BaseStore::write($this->tempDir, 'config.yml', self::BASE);

        $out = new BufferedOutputWriter();

        $exitCode = (new ReapplyService(new Git("{$this->tempDir}/no-such-git")))
            ->run($project->context(), $out, threeWay: true);

        Assert::same(
            [
                $exitCode,
                $out->stderrBuffer,
                $out->stdoutBuffer,
            ],
            [
                1,
                ConsoleMessage::REAPPLY_MERGE_FAILED->getMessage('config.yml') . PHP_EOL,
                ExpectedSummary::reapply(0, 0, 0, 1) . PHP_EOL,
            ],
            'A base without git must be reported as an error.',
        );
        FileAssert::contentSame("{$this->tempDir}/config.yml", self::EDITED, 'File must be kept.');
    }

    public function lockThatCannotBeWrittenKeepsTheStoredBaseOfTheRecordedStub(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            throw new SkipTest('Needs a directory the process cannot write to.');
        }

        $project = $this->project(repository: false);

        BaseStore::write($this->tempDir, 'config.yml', self::BASE);
        chmod($this->tempDir, 0o555);

        try {
            $failure = null;

            try {
                (new ReapplyService())->run($project->context(), new BufferedOutputWriter(), threeWay: true);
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
        FileAssert::contentSame(
            "{$this->tempDir}/.scaffold/base/config.yml",
            self::BASE,
            'Stored base must still be the stub the lock records, so the next run can merge again.',
        );

        (new ReapplyService())->run($project->context(), new BufferedOutputWriter(), threeWay: true);

        FileAssert::contentSame(
            "{$this->tempDir}/config.yml",
            "name: shop\ndebug: off\ncache: file\nmail: smtp\nqueue: sync\n",
            'Retry must give the same merge, without repeating the provider update.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/.scaffold/base/config.yml",
            self::UPDATED,
            'Retry must store the new base.',
        );
    }

    public function mergedFileKeepsItsPermissions(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            throw new SkipTest('POSIX permissions do not apply to NTFS, where Windows always reports 0777.');
        }

        $project = $this->project();

        chmod("{$this->tempDir}/config.yml", 0o750);

        (new ReapplyService())->run($project->context(), new BufferedOutputWriter(), threeWay: true);

        Assert::same(
            fileperms("{$this->tempDir}/config.yml") & 0o777,
            0o750,
            'Merge must not reset the mode of the file.',
        );
    }

    public function stubThatDidNotChangeLeavesNothingToMerge(): void
    {
        $recorded = $this->project(updated: self::BASE);

        $out = new BufferedOutputWriter();

        $exitCode = (new ReapplyService())->run($recorded->context(), $out, threeWay: true);

        Assert::same(
            [
                $exitCode,
                $out->stderrBuffer,
                $out->stdoutBuffer,
            ],
            [
                0,
                '',
                ConsoleMessage::REAPPLY_MERGE_NOTHING->getMessage('config.yml') . PHP_EOL
                . ExpectedSummary::reapply(0, 1, 0, 0) . PHP_EOL,
            ],
            'Unchanged stub must be reported and counted as unchanged.',
        );
    }

    /**
     * Returns the lock entry recorded after `config.yml` was merged with a stub with `$stub`.
     *
     * @param string $stub Content of the stub.
     *
     * @return array<string, string> Expected `replace` lock entry.
     */
    private static function entry(string $stub): array
    {
        $hash = 'sha256:' . hash('sha256', $stub);

        return [
            'hash' => $hash,
            'provider' => 'p/a',
            'source' => 'stubs/config.yml',
            'mode' => 'replace',
            'stub-hash' => $hash,
        ];
    }

    /**
     * Returns a project whose `config.yml` was scaffolded and committed, then edited, while its stub was updated.
     *
     * @param string $edited Content of the edited `config.yml`.
     * @param string $updated Content of the updated stub.
     * @param bool $repository Whether the project is a Git repository with the scaffolded file committed.
     *
     * @return InspectionProject Project with the edited file and the updated stub.
     */
    private function project(
        string $edited = self::EDITED,
        string $updated = self::UPDATED,
        bool $repository = true,
    ): InspectionProject {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/a'])
            ->provider('p/a', ['config.yml' => self::BASE])
            ->file('config.yml', self::BASE)
            ->track('config.yml', 'p/a');

        if ($repository) {
            GitProject::init($this->tempDir);
            GitProject::commit($this->tempDir);
        }

        return $project->file('config.yml', $edited)->stub('p/a', 'config.yml', $updated);
    }
}
