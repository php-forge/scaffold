<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use PHPForge\Scaffold\Services\RootManifest;
use PHPForge\Scaffold\Tests\Support\{BufferedOutputWriter, TempDirectoryTrait};
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

use function clearstatcache;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function glob;
use function hash;
use function ltrim;
use function mkdir;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function unlink;

/**
 * Unit tests for {@see RootManifest} writing the root `composer.json` together with what must go with the change.
 */
#[Test]
#[Covers(RootManifest::class)]
final class RootManifestTest
{
    use TempDirectoryTrait;

    /**
     * Content of the root `composer.json` before the change.
     */
    private const string BEFORE = "{\n    \"name\": \"acme/app\"\n}\n";
    /**
     * Content of the root `composer.json` the change proposes.
     */
    private const string PROPOSED = "{\n    \"name\": \"acme/app\",\n    \"type\": \"project\"\n}\n";

    public function commitRunsAfterTheWriteAndBeforeItIsReported(): void
    {
        $root = $this->root();

        $out = new BufferedOutputWriter();

        $seen = null;

        $written = $root->propose(
            self::PROPOSED,
            true,
            $out,
            false,
            false,
            static function () use ($root, $out, &$seen): void {
                $seen = [
                    file_get_contents($root->path),
                    str_contains($out->stdoutBuffer, 'Updated'),
                ];
            },
        );

        Assert::same(
            [
                $written,
                $seen,
                str_ends_with($out->stdoutBuffer, ConsoleMessage::ROOT_UPDATED->getMessage('composer.json') . PHP_EOL),
            ],
            [
                true,
                [
                    self::PROPOSED,
                    false,
                ],
                true,
            ],
            'The work must see the written file and no report, and the report must follow it.',
        );
    }

    public function otherFilesKeepTheirPermissionsWhenWrittenAndWrittenBack(): void
    {
        $root = $this->root();

        $file = "{$this->tempDir}/.gitignore";

        file_put_contents($file, "/vendor/\n/old/\n");

        $this->restrictFileAccess($file, 0o751);

        $written = null;
        $failed = null;

        try {
            $root->propose(
                self::PROPOSED,
                true,
                new BufferedOutputWriter(),
                false,
                false,
                static function () use ($file, &$written): void {
                    clearstatcache();

                    $written = fileperms($file) & 0o777;

                    throw new RuntimeException('Could not record.');
                },
                ['.gitignore' => ["/vendor/\n/old/\n", "/vendor/\n"]],
            );
        } catch (RuntimeException $e) {
            $failed = $e->getPrevious()?->getMessage();
        }

        clearstatcache();

        Assert::same(
            [$written, $failed, fileperms($file) & 0o777],
            [0o751, 'Could not record.', 0o751],
            'The file must keep its permissions when written and when written back.',
        );
    }

    public function otherFilesShowTheirDiffAndAreWrittenBackWhenTheCommitFails(): void
    {
        $root = $this->root();

        mkdir("{$this->tempDir}/config");

        $file = "{$this->tempDir}/config/.gitignore";

        file_put_contents($file, "/vendor/\n/old/\n");

        $plan = new BufferedOutputWriter();
        $files = ['config/.gitignore' => ["/vendor/\n/old/\n", "/vendor/\n"]];

        $root->propose(self::PROPOSED, false, $plan, false, false, null, $files);

        $caught = null;

        try {
            $root->propose(
                self::PROPOSED,
                true,
                new BufferedOutputWriter(),
                false,
                false,
                static function () use ($file): void {
                    throw new RuntimeException((string) file_get_contents($file));
                },
                $files,
            );
        } catch (RuntimeException $e) {
            $caught = $e->getPrevious()?->getMessage();
        }

        Assert::same(
            [
                str_contains($plan->stdoutBuffer, "--- a/config/.gitignore\n+++ b/config/.gitignore"),
                str_contains($plan->stdoutBuffer, '-/old/'),
                $caught,
                file_get_contents($file),
                file_get_contents($root->path),
            ],
            [
                true,
                true,
                "/vendor/\n",
                "/vendor/\n/old/\n",
                self::BEFORE,
            ],
            'The plan must show the other file, written before the work and written back on failure.',
        );
    }

    public function recorderRecordsTheContributionsAndTheHashOfEachRewrittenFile(): void
    {
        $this->root();

        file_put_contents(
            "{$this->tempDir}/scaffold-lock.json",
            '{"providers": {}, "files": {".gitignore": {"hash": "sha256:old", "provider": "p/a", "source": "s", "mode": '
            . '"append", "stub-hash": "sha256:stub"}}}',
        );

        $lock = new LockFile($this->tempDir);

        $none = RootManifest::recorder(new LockFile("{$this->tempDir}/missing"), null, []);
        $commit = RootManifest::recorder(
            $lock,
            null,
            [
                '.gitignore' => ['old', "/vendor/\n"],
                'untracked.txt' => ['old', 'new'],
            ],
        );

        if ($commit !== null) {
            $commit();
        }

        Assert::same(
            [
                $none,
                (new LockFile($this->tempDir))->read()['files']['.gitignore']['hash'] ?? null,
            ],
            [
                null,
                'sha256:' . hash('sha256', "/vendor/\n"),
            ],
            'Nothing must be recorded for an empty change, and a rewritten tracked file must take its new hash.',
        );
    }

    public function throwRuntimeExceptionWhenTheCommitFailsAfterTheManifestIsWrittenBack(): void
    {
        $root = $this->root();

        $out = new BufferedOutputWriter();
        $failure = new RuntimeException('Could not record.');

        $caught = null;

        try {
            $root->propose(
                self::PROPOSED,
                true,
                $out,
                false,
                false,
                static function () use ($failure): void {
                    throw $failure;
                },
            );
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        Assert::same(
            [
                $caught?->getMessage(),
                $caught?->getPrevious(),
                file_get_contents($root->path),
                str_contains($out->stdoutBuffer, 'Updated'),
            ],
            [
                Message::ROOT_MANIFEST_RESTORED->getMessage('Could not record.', $root->path),
                $failure,
                self::BEFORE,
                false,
            ],
            'The file must be back as it was, with the failure reported and no update claimed.',
        );
    }

    public function throwRuntimeExceptionWhenTheManifestCannotBeWrittenBackEither(): void
    {
        $root = $this->root();

        $out = new BufferedOutputWriter();

        $message = null;

        try {
            $root->propose(
                self::PROPOSED,
                true,
                $out,
                false,
                false,
                static function () use ($root): void {
                    // A non-empty directory in place of the file makes writing it back fail.
                    unlink($root->path);
                    mkdir("{$root->path}/entry", 0o777, true);

                    throw new RuntimeException('Could not record.');
                },
            );
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        Assert::same(
            [
                str_starts_with(
                    (string) $message,
                    'Could not record. ' . Message::ROOT_MANIFEST_UNWRITABLE->getMessage($root->path) . ' Reason: rename(',
                ),
                str_ends_with((string) $message, ltrim(Message::ROOT_MANIFEST_NOT_RESTORED->getMessage('', ''))),
                glob("{$root->path}*"),
                str_contains($out->stdoutBuffer, 'Updated'),
            ],
            [
                true,
                true,
                [$root->path],
                false,
            ],
            'Both failures must be reported, no temporary file may remain, and no update may be claimed.',
        );
    }

    private function root(): RootManifest
    {
        file_put_contents("{$this->tempDir}/composer.json", self::BEFORE);

        return RootManifest::read($this->tempDir);
    }
}
