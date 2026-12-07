<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold\ThreeWay;

use PHPForge\Scaffold\Scaffold\ThreeWay\Git;
use PHPForge\Scaffold\Tests\Support\{GitProject, TempDirectoryTrait};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

use function file_put_contents;
use function realpath;
use function scandir;
use function trim;

/**
 * Unit tests for {@see Git} running git commands and returning what they print.
 */
#[Test]
#[Covers(Git::class)]
final class GitTest
{
    use TempDirectoryTrait;

    public function commandThatCannotBeStartedIsReportedAsNull(): void
    {
        Assert::same(
            (new Git("{$this->tempDir}/no-such-git"))->run(['--version'], $this->tempDir),
            null,
            "Missing executable must yield 'null'.",
        );
    }

    public function failingCommandReturnsItsExitCodeWithoutItsDiagnostics(): void
    {
        Assert::same(
            (new Git())->run(['rev-list', 'HEAD'], $this->tempDir),
            ['code' => 128, 'output' => ''],
            'Exit code must be kept and standard error dropped.',
        );
        Assert::same(
            scandir($this->tempDir),
            ['.', '..'],
            'Diagnostics must go to the null device of the system, not to a file in the directory.',
        );
    }

    public function runsInTheGivenDirectoryAndReturnsStandardOutput(): void
    {
        GitProject::init($this->tempDir);

        file_put_contents("{$this->tempDir}/a.txt", "one\n");

        GitProject::commit($this->tempDir);

        $git = new Git();

        $top = $git->run(['rev-parse', '--show-toplevel'], $this->tempDir);

        Assert::same(
            [$top['code'] ?? null, realpath(trim($top['output'] ?? ''))],
            [0, realpath($this->tempDir)],
            'Command must run in the directory.',
        );
        Assert::same(
            $git->run(['show', 'HEAD:a.txt'], $this->tempDir),
            ['code' => 0, 'output' => "one\n"],
            'Standard output must be returned byte for byte.',
        );
    }
}
