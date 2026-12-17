<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use Closure;
use PHPForge\Scaffold\Config\ProjectContext;
use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Services\StatusService;
use PHPForge\Scaffold\Tests\Provider\StatusServiceProvider;
use PHPForge\Scaffold\Tests\Support\{BufferedOutputWriter, FileAssert, InspectionProject, TempDirectoryTrait};
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

use function array_keys;
use function array_map;
use function implode;
use function is_array;
use function json_decode;
use function preg_match;
use function str_repeat;
use function symlink;
use function unlink;

/**
 * Unit tests for {@see StatusService} covering the state model per mode, provider drift, the JSON report and the exit
 * codes.
 *
 * {@see StatusServiceProvider} for test case data providers.
 */
#[Test]
#[Covers(StatusService::class)]
final class StatusServiceTest
{
    use TempDirectoryTrait;

    public function driftLineReportsLockAndInstalledVersions(): void
    {
        $project = $this->project()
            ->provider('p/a', ['a.txt' => "a\n"])
            ->file('a.txt', "a\n")
            ->track('a.txt', 'p/a', version: '0.2.0')
            ->installed(['p/a' => '0.3.0']);

        $out = new BufferedOutputWriter();

        (new StatusService())
            ->run($project->context(), $out);

        Assert::same(
            $out->stderrBuffer,
            ConsoleMessage::STATUS_PROVIDER_DRIFT->getMessage('p/a', '0.2.0', '0.3.0') . PHP_EOL,
            'Drift must be the only stderr line.',
        );
    }

    public function ejectedEntryOfProviderNoLongerAllowedProducesNoNotice(): void
    {
        $this->project()
            ->file('e.txt', "mine\n")
            ->track('e.txt', 'p/denied', extra: ['ejected' => true]);

        $out = new BufferedOutputWriter();

        (new StatusService())
            ->run(ProjectContext::create($this->tempDir), $out);

        Assert::same(
            $out->stderrBuffer,
            '',
            'Ejected entries belong to the user.',
        );
    }

    public function entryWithUnreadableDestinationIsError(): void
    {
        $project = $this->project()
            ->provider('p/a', ['a.txt' => "a\n"])
            ->file('a.txt', "a\n")
            ->track('a.txt', 'p/a');

        $this->restrictFileAccess("{$this->tempDir}/a.txt", 0o000);

        Assert::same(
            $this->states($project),
            ['a.txt' => 'error'],
            "Unreadable destination must be in the 'error' state.",
        );
    }

    public function expectedFilesWithoutLockEntryArePending(): void
    {
        $project = $this->project()
            ->provider('p/a', ['a.txt' => "a\n", 'new.txt' => "new\n"])
            ->file('a.txt', "a\n")
            ->track('a.txt', 'p/a');

        $out = new BufferedOutputWriter();

        Assert::same(
            (new StatusService())->run($project->context(), $out, false, true),
            1,
            "Exit code must be '1' for pending files with '--exit-code'.",
        );
        Assert::same(
            $out->stdoutBuffer,
            'File     Provider  Mode     Status' . PHP_EOL
            . str_repeat('-', 35) . PHP_EOL
            . 'a.txt    p/a       replace  synced' . PHP_EOL
            . 'new.txt  p/a       replace  pending' . PHP_EOL
            . self::summary(2, ['synced' => 1, 'pending' => 1]) . PHP_EOL,
            'Untracked provider file must be listed as pending and counted.',
        );
    }

    public function fileOfAFailedProviderNamesNoNextProvider(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/other', 'p/broken'])
            ->provider('p/other', ['a.txt' => "a\n"])
            ->provider('p/broken', ['a.txt' => "a\n"])
            ->file('a.txt', "a\n")
            ->track('a.txt', 'p/broken')
            ->file('vendor/p/broken/composer.json', '{broken');

        $out = new BufferedOutputWriter();

        (new StatusService())->run($project->context(), $out, true);

        Assert::same(
            self::files($out->stdoutBuffer),
            ['a.txt' => ['provider' => 'p/broken', 'mode' => 'replace', 'status' => 'synced']],
            'The file must keep its recorded provider without a next one.',
        );
    }

    public function fileThatChangesOwnerNamesTheNextProvider(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/base', 'p/layer'])
            ->provider('p/base', ['a.txt' => "base\n", 'b.txt' => "b\n", 'c.txt' => "c\n"])
            ->provider('p/layer', ['a.txt' => "layer\n", 'c.txt' => "layer\n"])
            ->file('a.txt', "base\n")
            ->file('b.txt', "b\n")
            ->file('c.txt', "c\n")
            ->track('a.txt', 'p/base')
            ->track('b.txt', 'p/base')
            ->track('c.txt', 'p/base', extra: ['ejected' => true]);

        $table = new BufferedOutputWriter();
        $json = new BufferedOutputWriter();

        (new StatusService())->run($project->context(), $table);
        (new StatusService())->run($project->context(), $json, true);

        Assert::same(
            [$table->stdoutBuffer, self::files($json->stdoutBuffer)],
            [
                'File   Provider           Mode     Status' . PHP_EOL
                . str_repeat('-', 43) . PHP_EOL
                . 'a.txt  p/base -> p/layer  replace  outdated' . PHP_EOL
                . 'b.txt  p/base             replace  synced' . PHP_EOL
                . 'c.txt  p/base             replace  ejected' . PHP_EOL
                . self::summary(3, ['synced' => 1, 'outdated' => 1, 'ejected' => 1]) . PHP_EOL,
                [
                    'a.txt' => [
                        'provider' => 'p/base',
                        'mode' => 'replace',
                        'status' => 'outdated',
                        'next-provider' => 'p/layer',
                    ],
                    'b.txt' => ['provider' => 'p/base', 'mode' => 'replace', 'status' => 'synced'],
                    'c.txt' => ['provider' => 'p/base', 'mode' => 'replace', 'status' => 'ejected'],
                ],
            ],
            'Only the file another provider writes on the next run must name its next provider.',
        );
    }

    public function ignoredEntryOfAFailedProviderIsAnOrphan(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/a'], ['a.txt'])
            ->provider('p/a', ['a.txt' => "a\n", 'b.txt' => "b\n"])
            ->file('a.txt', "a\n")
            ->file('b.txt', "b\n")
            ->track('a.txt', 'p/a')
            ->track('b.txt', 'p/a')
            ->file('vendor/p/a/composer.json', '{broken');

        $out = new BufferedOutputWriter();

        (new StatusService())->run($project->context(), $out, true);

        Assert::same(
            array_column(self::files($out->stdoutBuffer), 'status'),
            ['orphan', 'error'],
            'The ignored file must be an orphan and the other one an error.',
        );
    }

    public function jsonReportContainsFilesProvidersAndSummaryOnly(): void
    {
        $project = $this->project()
            ->provider('p/a', ['a.txt' => "a\n", 'b.txt' => "b\n"])
            ->file('a.txt', "a\n")
            ->file('b.txt', "b\n")
            ->track('a.txt', 'p/a', version: '0.2.0')
            ->track('b.txt', 'p/a', version: '0.2.0')
            ->file('b.txt', "mine\n")
            ->installed(['p/a' => '0.3.0']);

        $out = new BufferedOutputWriter();

        Assert::same(
            (new StatusService())->run($project->context(), $out, true),
            0,
            "Exit code must be '0': JSON output alone does not fail.",
        );
        Assert::same(
            json_decode($out->stdoutBuffer, true, flags: JSON_THROW_ON_ERROR),
            [
                'files' => [
                    'a.txt' => ['provider' => 'p/a', 'mode' => 'replace', 'status' => 'synced'],
                    'b.txt' => ['provider' => 'p/a', 'mode' => 'replace', 'status' => 'modified'],
                ],
                'providers' => ['p/a' => ['lock' => '0.2.0', 'installed' => '0.3.0']],
                'summary' => [
                    'total' => 2,
                    'synced' => 1,
                    'pending' => 0,
                    'outdated' => 0,
                    'modified' => 1,
                    'conflict' => 0,
                    'missing' => 0,
                    'orphan' => 0,
                    'ejected' => 0,
                    'error' => 0,
                ],
            ],
            'Stdout must hold only the JSON document.',
        );
        Assert::same(
            $out->stderrBuffer,
            '',
            'Drift is part of the JSON document, not a stderr line.',
        );
    }

    public function jsonReportOfEmptyLockUsesObjects(): void
    {
        $out = new BufferedOutputWriter();

        (new StatusService())
            ->run($this->project()->context(), $out, true);

        Assert::same(
            $out->stdoutBuffer,
            <<<JSON
            {
                "files": {},
                "providers": {},
                "summary": {
                    "total": 0,
                    "synced": 0,
                    "pending": 0,
                    "outdated": 0,
                    "modified": 0,
                    "conflict": 0,
                    "missing": 0,
                    "orphan": 0,
                    "ejected": 0,
                    "error": 0
                }
            }
            JSON . PHP_EOL,
            "Empty 'files' and 'providers' must encode as objects.",
        );
    }

    /**
     * @param non-empty-list<string> $layers Layers of `p/c` the project selects.
     * @param string $first `composer` section of the layer `a` after the release, as JSON.
     * @param string $second `composer` section of the layer `b` after the release, as JSON.
     * @param string $third `composer` section of the layer `c` after the release, as JSON.
     * @param array<string, list<string>> $requires Groups each layer requires, keyed by layer name.
     * @param string $conflict Conflict the notice names.
     * @param string $layer Layer the notice names to take out.
     */
    #[DataProvider(StatusServiceProvider::class . '::layerConflicts')]
    public function layerConflictIsANoticeUntilTheRemoveItNamesRepairsIt(
        array $layers,
        string $first,
        string $second,
        string $third,
        array $requires,
        string $conflict,
        string $layer,
    ): void {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/c'], layers: ['p/c' => $layers])
            ->layered('{"config": {"ka": true}}', '{"config": {"kb": true}}', $requires, '{"config": {"kc": true}}');

        $project->change(new BufferedOutputWriter(), 'add', 'p/c');
        // A release of the provider makes the selected layers give `config.foo` different values.
        $project->layered($first, $second, $requires, $third);

        $before = new BufferedOutputWriter();
        $after = new BufferedOutputWriter();

        $exitCode = (new StatusService())->run($project->context(), $before, exitCode: true);

        preg_match('/--layer=(\S+) --yes/', $before->stderrBuffer, $named);

        Assert::same(
            [
                $exitCode,
                $before->stderrBuffer,
                $project->change(new BufferedOutputWriter(), 'remove', 'p/c', [$named[1] ?? '']),
                (new StatusService())->run($project->context(), $after),
                $after->stderrBuffer,
            ],
            [
                0,
                ConsoleMessage::SCAFFOLD_LAYER_CONFLICT->getMessage('p/c', $conflict) . PHP_EOL
                . ConsoleMessage::SCAFFOLD_SELECTION_REPAIR->getMessage('p/c', $layer, $layer, 'p/c') . PHP_EOL,
                0,
                0,
                '',
            ],
            "Exit codes must stay '0' and the remove the notice names must leave no notice.",
        );
    }

    public function notAllowedProviderIsReported(): void
    {
        $project = $this->project()
            ->provider('p/denied', ['d.txt' => "d\n"])
            ->file('d.txt', "d\n")
            ->track('d.txt', 'p/denied');

        $out = new BufferedOutputWriter();

        (new StatusService())
            ->run($project->context(), $out);

        Assert::same(
            $out->stderrBuffer,
            ConsoleMessage::COMMAND_PROVIDER_NOT_ALLOWED->getMessage('d.txt', 'p/denied') . PHP_EOL,
            'Allowlist rejection must be the only stderr line.',
        );
    }

    public function noticeIsPrintedOnceForEntriesWithoutStubHash(): void
    {
        $project = $this->project()
            ->provider('p/a', ['a.txt' => "a\n", 'b.txt' => "b\n"])
            ->file('a.txt', "a\n")
            ->file('b.txt', "b\n")
            ->track('a.txt', 'p/a', extra: ['stub-hash' => null])
            ->track('b.txt', 'p/a', extra: ['stub-hash' => null]);

        $out = new BufferedOutputWriter();

        (new StatusService())
            ->run($project->context(), $out);

        Assert::same(
            $out->stderrBuffer,
            ConsoleMessage::STATUS_STUB_HASH_MISSING->getMessage(
                2,
                ConsoleMessage::FRAGMENT_ENTRIES_LACK->getMessage(),
            ) . PHP_EOL,
            'One notice must cover every legacy entry.',
        );
        Assert::same(
            $this->states($project),
            ['a.txt' => 'synced', 'b.txt' => 'synced'],
            "Legacy entries identical to their stubs must be 'synced'.",
        );
    }

    public function pendingFilesAreListedWithoutLock(): void
    {
        $project = $this->project()->provider('p/a', ['a.txt' => "a\n"]);

        $out = new BufferedOutputWriter();

        Assert::same(
            (new StatusService())->run($project->context(), $out),
            0,
            "Exit code must be '0': pending alone is not an error.",
        );
        Assert::same(
            $out->stdoutBuffer,
            'File   Provider  Mode     Status' . PHP_EOL
            . str_repeat('-', 33) . PHP_EOL
            . 'a.txt  p/a       replace  pending' . PHP_EOL
            . self::summary(1, ['pending' => 1]) . PHP_EOL,
            'Pending row must be listed.',
        );
        FileAssert::fileDoesNotExist(
            "{$this->tempDir}/scaffold-lock.json",
            'Status must not create the lock.',
        );
    }

    /**
     * @param Closure(InspectionProject): void $arrange Arranges the project.
     * @param array<string, string> $expected Expected states keyed by destination.
     * @param int $exitCode Expected exit code with `--exit-code`.
     */
    #[DataProvider(StatusServiceProvider::class . '::states')]
    public function reportsTheStateOfEveryFile(Closure $arrange, array $expected, int $exitCode): void
    {
        $project = $this->project();

        $arrange($project);

        Assert::same(
            $this->states($project),
            $expected,
            'States of the files must match.',
        );
        Assert::same(
            (new StatusService())->run($project->context(), new BufferedOutputWriter(), exitCode: true),
            $exitCode,
            "Exit code with '--exit-code' must follow the states.",
        );
    }

    public function runPadsTheStatusColumnToItsMinimumWidth(): void
    {
        $this->project()->track('composer.json', 'p/a');

        $out = new BufferedOutputWriter();

        (new StatusService())
            ->run(ProjectContext::create($this->tempDir), $out);

        Assert::same(
            $out->stdoutBuffer,
            'File           Provider  Mode     Status' . PHP_EOL
            . str_repeat('-', 40) . PHP_EOL
            . 'composer.json  p/a       replace  error' . PHP_EOL
            . self::summary(1, ['error' => 1]) . PHP_EOL,
            'Status column must be at least six characters wide.',
        );
    }

    public function runPrintsEmptyMessageWhenNoFilesTracked(): void
    {
        $this->project();

        $out = new BufferedOutputWriter();

        Assert::same(
            (new StatusService())->run(ProjectContext::create($this->tempDir), $out, false, true),
            0,
            "Exit code must be '0': an empty lock is clean.",
        );
        Assert::same(
            $out->stdoutBuffer,
            ConsoleMessage::STATUS_NO_FILES->getMessage() . PHP_EOL,
            'Empty message must be the only output.',
        );
    }

    public function runPrintsTableAndSummaryLine(): void
    {
        $this->project()
            ->provider('p/a', ['a' => "a\n", 'b' => "b\n", 'c' => "c\n"])
            ->file('a', "a\n")
            ->file('b', "b\n")
            ->file('c', "c\n")
            ->track('a', 'p/a')
            ->track('b', 'p/a')
            ->track('c', 'p/a')
            ->file('b', "mine\n")
            ->stub('p/a', 'c', "c2\n");

        $out = new BufferedOutputWriter();

        Assert::same(
            (new StatusService())->run(ProjectContext::create($this->tempDir), $out),
            0,
            "Exit code must be '0': drift does not fail without '--exit-code'.",
        );
        Assert::same(
            $out->stdoutBuffer,
            'File  Provider  Mode     Status' . PHP_EOL
            . str_repeat('-', 33) . PHP_EOL
            . 'a     p/a       replace  synced' . PHP_EOL
            . 'b     p/a       replace  modified' . PHP_EOL
            . 'c     p/a       replace  outdated' . PHP_EOL
            . self::summary(3, ['synced' => 1, 'outdated' => 1, 'modified' => 1]) . PHP_EOL,
            'Table rows and summary must match.',
        );
    }

    public function runReturnsErrorWhenAnyEntryIsInErrorState(): void
    {
        $this
            ->project()
            ->provider('p/a', ['a.txt' => "a\n"])
            ->file('a.txt', "a\n")
            ->track('a.txt', 'p/a')
            ->track('composer.json', 'p/a');

        Assert::same(
            (new StatusService())->run(ProjectContext::create($this->tempDir), new BufferedOutputWriter()),
            1,
            "Exit code must be '1' for an 'error' state.",
        );
    }

    public function runSizesTheStatusColumnByItsLongestValue(): void
    {
        $this
            ->project()
            ->provider('p/a', ['a' => "a\n"])
            ->file('a', "a\n")
            ->track('a', 'p/a');

        $out = new BufferedOutputWriter();

        (new StatusService())
            ->run(ProjectContext::create($this->tempDir), $out);

        Assert::same(
            $out->stdoutBuffer,
            'File  Provider  Mode     Status' . PHP_EOL
            . str_repeat('-', 31) . PHP_EOL
            . 'a     p/a       replace  synced' . PHP_EOL
            . self::summary(1, ['synced' => 1]) . PHP_EOL,
            'Separator must cover a six-character status column.',
        );
    }

    public function stackedFileFollowsTheStubOfEveryProvider(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/base', 'p/layer'])
            ->provider('p/base', ['list.txt' => "base\n"], ['list.txt' => 'append'])
            ->provider('p/layer', ['list.txt' => "layer\n"])
            ->file('list.txt', "base\nlayer\n")
            ->track('list.txt', 'p/layer', 'append')
            ->file('outside.txt', "a\n");

        $synced = $this->states($project);

        $project->stub('p/base', 'list.txt', "base\nmore\n");

        $outdated = $this->states($project);

        unlink("{$this->tempDir}/vendor/p/base/stubs/list.txt");

        if (@symlink("{$this->tempDir}/outside.txt", "{$this->tempDir}/vendor/p/base/stubs/list.txt") === false) {
            throw new SkipTest('Symbolic links are not available.');
        }

        Assert::same(
            [$synced, $outdated, $this->states($project)],
            [['list.txt' => 'synced'], ['list.txt' => 'outdated'], ['list.txt' => 'error']],
            'The state must follow the stub of the provider the file stacks on.',
        );
    }

    public function stubSymlinkEscapingTheProviderIsError(): void
    {
        $project = $this->project()
            ->provider('p/a', ['a.txt' => "a\n"])
            ->file('a.txt', "a\n")
            ->track('a.txt', 'p/a')
            ->file('outside.txt', "a\n");

        unlink("{$this->tempDir}/vendor/p/a/stubs/a.txt");

        if (@symlink("{$this->tempDir}/outside.txt", "{$this->tempDir}/vendor/p/a/stubs/a.txt") === false) {
            throw new SkipTest('Symbolic links are not available.');
        }

        Assert::same(
            $this->states($project),
            ['a.txt' => 'error'],
            "Escaping stub must be in the 'error' state.",
        );
    }

    public function throwRuntimeExceptionWhenJsonReportCannotBeEncoded(): void
    {
        $project = $this
            ->project()
            ->provider('p/a', ['a.txt' => "a\n"])
            ->file('a.txt', "a\n")
            ->track('a.txt', 'p/a')
            ->installed(['p/a' => "\xB1"]);

        Expect::exception(RuntimeException::class)
            ->withMessage(
                Message::SERVICE_STATUS_ENCODE_FAILED->getMessage(
                    'Malformed UTF-8 characters, possibly incorrectly encoded',
                ),
            )
            ->withCode(0);

        (new StatusService())->run($project->context(), new BufferedOutputWriter(), true);
    }

    public function throwRuntimeExceptionWhenProjectManifestIsMissing(): void
    {
        Expect::exception(RuntimeException::class)
            ->withMessage(
                Message::CONFIG_MANIFEST_NOT_FOUND->getMessage("{$this->tempDir}/vendor/composer.json"),
            );

        (new StatusService())->run(ProjectContext::create("{$this->tempDir}/vendor"), new BufferedOutputWriter());
    }

    public function unloadableProviderManifestIsReported(): void
    {
        $project = $this->project()
            ->provider('p/a', ['a.txt' => "a\n"])
            ->file('a.txt', "a\n")
            ->track('a.txt', 'p/a')
            ->file('vendor/p/a/composer.json', '{"extra": {"scaffold": {"copy": "nope"}}}');

        $out = new BufferedOutputWriter();

        (new StatusService())
            ->run($project->context(), $out);

        Assert::same(
            $out->stderrBuffer,
            Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage('p/a', Message::MANIFEST_COPY_MISSING->getMessage())
            . PHP_EOL,
            'Manifest failure must be the only stderr line.',
        );
    }

    /**
     * Returns the `files` section of a JSON status report.
     *
     * @param string $json JSON status report.
     *
     * @return array<array-key, mixed> Decoded `files` section, or an empty array when it is missing.
     */
    private static function files(string $json): array
    {
        $document = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return is_array($document) && is_array($document['files'] ?? null) ? $document['files'] : [];
    }

    /**
     * Returns the builder of the temporary project, with `p/a` and `other/pkg` allowed.
     *
     * @return InspectionProject Builder of the temporary project.
     */
    private function project(): InspectionProject
    {
        return (new InspectionProject($this->tempDir))->composer(['p/a', 'other/pkg']);
    }

    /**
     * Returns the state of every file of the JSON status report, keyed by destination.
     *
     * @param InspectionProject $project Project to report on.
     *
     * @return array<string, string> States keyed by destination.
     */
    private function states(InspectionProject $project): array
    {
        $out = new BufferedOutputWriter();

        (new StatusService())->run($project->context(), $out, true);

        /** @var array{files: array<string, array{status: string}>} $report */
        $report = json_decode($out->stdoutBuffer, true, flags: JSON_THROW_ON_ERROR);

        return array_map(static fn(array $info): string => $info['status'], $report['files']);
    }

    /**
     * Returns the status summary line for `$total` files and the non-zero counts of `$counts`.
     *
     * @param int $total Number of files in the table.
     * @param array<string, int> $counts Non-zero counts keyed by state, in summary order.
     *
     * @return string Summary line without the trailing newline.
     */
    private static function summary(int $total, array $counts): string
    {
        return ConsoleMessage::STATUS_SUMMARY->getMessage(
            $total,
            $total === 1 ? ConsoleMessage::FRAGMENT_FILE->getMessage() : ConsoleMessage::FRAGMENT_FILES->getMessage(),
            implode(
                ', ',
                array_map(
                    static fn(string $state, int $count): string => ConsoleMessage::FRAGMENT_COUNT->getMessage(
                        $count,
                        $state,
                    ),
                    array_keys($counts),
                    $counts,
                ),
            ),
        );
    }
}
