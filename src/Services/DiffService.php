<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Diff\UnifiedDiffRenderer;
use PHPForge\Scaffold\Config\ProjectContext;
use PHPForge\Scaffold\Console\{DiffColorizer, ExitCode, Message, OutputWriter};
use PHPForge\Scaffold\Scaffold\ExpectedState;
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;

/**
 * Renders Git-compatible unified diffs of what applying the provider would change in tracked files.
 *
 * @phpstan-import-type LockEntry from LockFile
 */
final class DiffService
{
    /**
     * Writes the header and diff of one preview, or the notice that nothing changes.
     *
     * @param ApplyPreview $preview Preview of the destination to render.
     * @param OutputWriter $out Output sink.
     * @param bool $decorated Whether to color the diff lines.
     *
     * @return bool `true` when applying the mapping would create or change the destination, `false` otherwise.
     */
    public function renderPreview(ApplyPreview $preview, OutputWriter $out, bool $decorated = false): bool
    {
        $file = $preview->mapping->destination;

        if (!$preview->changes()) {
            $out->writeStdout(
                Message::DIFF_NO_CHANGES->getMessage($file),
            );

            return false;
        }

        if ($preview->differsOnlyInLineEndings()) {
            $out->writeStdout(
                Message::DIFF_LINE_ENDINGS_ONLY->getMessage($file),
            );

            return true;
        }

        $suffix = match (true) {
            $preview->userModified => Message::FRAGMENT_USER_MODIFIED_PREVIEW->getMessage(),
            $preview->informational => Message::FRAGMENT_PRESERVE_PREVIEW->getMessage(),
            default => '',
        };

        $out->writeStdout(
            Message::DIFF_PREVIEW_HEADER->getMessage(
                $file,
                $preview->mapping->mode->value,
                $preview->mapping->providerName,
                $suffix,
            ),
        );

        $diff = (new UnifiedDiffRenderer())
            ->render($preview->current, $preview->proposed, 'a/' . $file, 'b/' . $file);

        if ($diff === '') {
            $out->writeStdout(
                Message::DIFF_CREATED_EMPTY->getMessage($file),
            );

            return true;
        }

        $out->writeStdout(
            $decorated ? (new DiffColorizer())->colorize($diff) : $diff,
        );

        return true;
    }

    /**
     * Renders what applying the provider would change in `$file`, or in every tracked, non-ejected file.
     *
     * @param ProjectContext $context Project to inspect.
     * @param OutputWriter $out Output sink.
     * @param string|null $file Destination path as recorded in `scaffold-lock.json`, `null` for every file.
     * @param bool $decorated Whether to color the diff lines.
     * @param bool $exitCode Whether to return `1` when a file is one `status --exit-code` counts.
     *
     * @throws RuntimeException when the lock file cannot be read.
     *
     * @return int `1` on an untracked file, an unsafe entry, a disallowed provider, a read error or `$exitCode`.
     */
    public function run(
        ProjectContext $context,
        OutputWriter $out,
        string|null $file = null,
        bool $decorated = false,
        bool $exitCode = false,
    ): int {
        $data = (new LockFile($context->projectRoot))->read();

        if ($file !== null && !isset($data['files'][$file])) {
            $out->writeStderr(
                Message::COMMAND_FILE_NOT_TRACKED->getMessage($file),
            );

            return ExitCode::Error->value;
        }

        $expected = ExpectedState::build($context, $data['providers']);

        foreach ($expected->warnings as $warning) {
            $out->writeStderr($warning);
        }

        // A named file is tracked, so it is the only entry to inspect.
        $entries = $file === null ? $data['files'] : [$file => $data['files'][$file]];

        // The exit code follows `status --exit-code`, so a file the project owns counts only as `status` counts it.
        $drifted = $exitCode ? (new StatusService())->drifted($context, $data, $expected) : [];

        $errors = 0;
        $counted = 0;

        foreach ($entries as $destination => $entry) {
            // PHP turns integer-like destinations ("123") into integer array keys.
            $failed = $this->diffEntry(
                (string) $destination,
                $entry,
                $context,
                $expected,
                $out,
                $file !== null,
                $decorated,
            );

            if ($failed) {
                $errors++;
            } elseif (isset($drifted[$destination])) {
                $counted++;
            }
        }

        return $errors > 0 || $counted > 0 ? ExitCode::Error->value : ExitCode::Ok->value;
    }

    /**
     * Renders what applying the provider would change in one tracked file, or reports why it cannot.
     *
     * @param string $destination Destination path as recorded in `scaffold-lock.json`.
     * @param LockEntry $entry Lock entry of the destination.
     * @param ProjectContext $context Project the entry belongs to.
     * @param ExpectedState $expected Expected mappings of the allowed and installed providers.
     * @param OutputWriter $out Output sink.
     * @param bool $named Whether the file was named on the command line, which reports an ejected file.
     * @param bool $decorated Whether to color the diff lines.
     *
     * @return bool `true` when the entry is unsafe, its provider is disallowed or failed, or a file is unreadable.
     */
    private function diffEntry(
        string $destination,
        array $entry,
        ProjectContext $context,
        ExpectedState $expected,
        OutputWriter $out,
        bool $named,
        bool $decorated,
    ): bool {
        if (($entry['ejected'] ?? false) === true) {
            if ($named) {
                $out->writeStdout(
                    Message::DIFF_EJECTED->getMessage($destination),
                );
            }

            return false;
        }

        $validator = new PathValidator();

        try {
            $validator->validateDestination($destination, $context->projectRoot);

            $mapping = $expected->mapping($destination);

            if ($mapping === null) {
                return $this->reportUnmapped($destination, $entry['provider'], $context, $expected, $out);
            }

            $validator->validateStubs($mapping);
        } catch (RuntimeException $e) {
            $out->writeStderr(
                Message::COMMAND_UNSAFE_ENTRY->getMessage($destination, $e->getMessage()),
            );

            return true;
        }

        try {
            $preview = (new ApplyPreviewer())->preview($mapping, $context->projectRoot, $entry);
        } catch (RuntimeException $e) {
            $out->writeStderr(
                Message::COMMAND_FILE_ERROR->getMessage($destination, $e->getMessage()),
            );

            return true;
        }

        $this->renderPreview($preview, $out, $decorated);

        return false;
    }

    /**
     * Reports a tracked file that no allowed and installed provider ships.
     *
     * @param string $destination Destination path as recorded in `scaffold-lock.json`.
     * @param string $provider Provider recorded in the lock entry.
     * @param ProjectContext $context Project the entry belongs to.
     * @param ExpectedState $expected Expected mappings of the allowed and installed providers.
     * @param OutputWriter $out Output sink.
     *
     * @return bool `true` when the provider is not allowed or failed to load, `false` for an orphan.
     */
    private function reportUnmapped(
        string $destination,
        string $provider,
        ProjectContext $context,
        ExpectedState $expected,
        OutputWriter $out,
    ): bool {
        if (!$context->config->isAllowed($provider)) {
            $out->writeStderr(
                Message::COMMAND_PROVIDER_NOT_ALLOWED->getMessage($destination, $provider),
            );

            return true;
        }

        if ($expected->hasFailed($provider)) {
            $out->writeStderr(
                Message::DIFF_MANIFEST_NOT_LOADED->getMessage($destination, $provider),
            );

            return true;
        }

        $out->writeStdout(
            Message::DIFF_ORPHAN->getMessage($destination),
        );

        return false;
    }
}
