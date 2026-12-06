<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Diff\UnifiedDiffRenderer;
use PHPForge\Scaffold\Config\VendorDirResolver;
use PHPForge\Scaffold\Console\{DiffColorizer, Message, OutputWriter};
use PHPForge\Scaffold\Exception\Message as ExceptionMessage;
use PHPForge\Scaffold\Filesystem;
use RuntimeException;
use stdClass;

use function basename;
use function get_object_vars;
use function json_decode;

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
     * Returns the value under a path of object keys in a decoded document.
     *
     * @param mixed $document Decoded JSON value, with objects as `stdClass`.
     * @param string ...$keys Object keys to follow, outermost first.
     *
     * @return mixed Value at the path, or `null` when a step is not an object or lacks the key.
     */
    public static function at(mixed $document, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $properties = $document instanceof stdClass ? get_object_vars($document) : [];

            $document = $properties[$key] ?? null;
        }

        return $document;
    }

    /**
     * Returns the decoded content, with objects kept apart from lists.
     *
     * @return mixed Decoded document; an object for a valid project manifest.
     */
    public function decode(): mixed
    {
        return json_decode($this->content);
    }

    /**
     * Prints the diff between the content on disk and `$proposed`, then writes `$proposed` when `$confirmed`, or
     * tells how to confirm.
     *
     * @param string $proposed Content the file would have.
     * @param bool $confirmed Whether to write the file; `false` only shows the plan.
     * @param OutputWriter $out Output sink.
     * @param bool $decorated Whether to wrap the diff lines in ANSI color escape codes.
     *
     * @throws RuntimeException when the file cannot be written.
     *
     * @return bool `true` when the file was written, `false` when the change was only shown.
     */
    public function propose(string $proposed, bool $confirmed, OutputWriter $out, bool $decorated): bool
    {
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
            Message::ROOT_UPDATED->getMessage($name),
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
