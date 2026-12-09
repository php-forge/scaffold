<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Diff\UnifiedDiffRenderer;
use PHPForge\Scaffold\Config\{ProjectConfig, ProjectContext, VendorDirResolver};
use PHPForge\Scaffold\Console\{DiffColorizer, Message, OutputWriter};
use PHPForge\Scaffold\Exception\Message as ExceptionMessage;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use RuntimeException;

use function basename;

/**
 * Represents the root `composer.json` of a project as the `add` and `remove` commands edit it: its content is shown
 * as a diff before anything is written, and written only when the change is confirmed.
 */
final readonly class RootManifest
{
    /**
     * Creates the manifest from its location and content.
     *
     * @param string $path Absolute path to the root `composer.json`.
     * @param string $content Content of the file.
     */
    private function __construct(public string $path, public string $content) {}

    /**
     * Returns the context to sync with after this file was written: the configuration as it is on disk now, with the
     * vendor directory and the installed packages of `$context`, because Composer has not run since the write.
     *
     * @param ProjectContext $context Context the command started with.
     *
     * @throws RuntimeException when the file cannot be read or is not a valid project manifest.
     *
     * @return ProjectContext Context with the new configuration and the current installation.
     */
    public function contextAfterWrite(ProjectContext $context): ProjectContext
    {
        return new ProjectContext(
            $context->projectRoot,
            $context->vendorDir,
            ProjectConfig::fromComposerJson($this->path),
            $context->installed,
        );
    }

    /**
     * Returns the decoded content, with objects kept apart from lists.
     *
     * @throws RuntimeException when the document is not valid JSON, or holds a number beyond the native range, which
     * could not be written back unchanged.
     *
     * @return mixed Decoded document; an object for a valid project manifest.
     */
    public function decode(): mixed
    {
        return JsonMergeStrategy::decode($this->content, ExceptionMessage::MERGE_JSON_CONSUMER_INVALID);
    }

    /**
     * Prints the diff between the content on disk and `$proposed`, then writes `$proposed` when `$confirmed`, or
     * tells how to confirm.
     *
     * @param string $proposed Content the file would have.
     * @param bool $confirmed Whether to write the file; `false` only shows the plan.
     * @param OutputWriter $out Output sink.
     * @param bool $decorated Whether to wrap the diff lines in ANSI color escape codes.
     * @param bool $requires Whether `$proposed` requires packages that are not installed yet, or no longer requires
     * packages that are, so the notice of the write does not ask for a lock refresh, which would install or uninstall
     * nothing.
     *
     * @throws RuntimeException when the file cannot be written.
     *
     * @return bool `true` when the file was written, `false` when the change was only shown.
     */
    public function propose(
        string $proposed,
        bool $confirmed,
        OutputWriter $out,
        bool $decorated,
        bool $requires = false,
    ): bool {
        $name = basename($this->path);

        $diff = (new UnifiedDiffRenderer())->render($this->content, $proposed, "a/{$name}", "b/{$name}");

        $out->writeStdout(
            $decorated ? (new DiffColorizer())->colorize($diff) : $diff,
        );

        if (!$confirmed) {
            $out->writeStdout(
                Message::ROOT_CONFIRMATION_REQUIRED->getMessage(),
            );

            return false;
        }

        Filesystem::writeAtomic(
            $this->path,
            $proposed,
            ExceptionMessage::ROOT_MANIFEST_UNWRITABLE->getMessage($this->path),
        );

        $out->writeStdout(
            ($requires ? Message::ROOT_UPDATED_WITH_REQUIREMENTS : Message::ROOT_UPDATED)->getMessage($name),
        );

        return true;
    }

    /**
     * Reads the root `composer.json` of the project.
     *
     * @param string $projectRoot Absolute path to the project root.
     *
     * @throws RuntimeException when the file cannot be read.
     *
     * @return self Manifest with the content on disk.
     */
    public static function read(string $projectRoot): self
    {
        $path = VendorDirResolver::manifestPath($projectRoot);

        return new self(
            $path,
            Filesystem::read($path, ExceptionMessage::CONFIG_MANIFEST_UNREADABLE->getMessage($path)),
        );
    }
}
