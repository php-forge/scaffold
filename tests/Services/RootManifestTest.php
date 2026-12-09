<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Services\RootManifest;
use PHPForge\Scaffold\Tests\Support\{BufferedOutputWriter, TempDirectoryTrait};
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

use function file_get_contents;
use function file_put_contents;
use function glob;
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
