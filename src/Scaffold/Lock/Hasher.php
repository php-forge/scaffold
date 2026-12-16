<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold\Lock;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use RuntimeException;

use function hash;

/**
 * Computes the `sha256:<hex>` hashes that `scaffold-lock.json` records for scaffolded files.
 *
 * @phpstan-import-type LockEntry from LockFile
 */
final class Hasher
{
    /**
     * Returns a `sha256:<hex>` hash of the given content, as {@see self::hash()} returns for a file that holds it.
     *
     * @param string $content Bytes to hash.
     *
     * @return string Hash in the format `sha256:<hex>`.
     */
    public static function content(string $content): string
    {
        return 'sha256:' . hash('sha256', $content);
    }

    /**
     * Returns a `sha256:<hex>` hash of the file at the given path.
     *
     * @param string $absolutePath Absolute path to the file.
     *
     * @throws RuntimeException when the file cannot be read.
     *
     * @return string Hash in the format `sha256:<hex>`.
     */
    public static function hash(string $absolutePath): string
    {
        return 'sha256:' . Filesystem::hash($absolutePath, Message::LOCK_HASH_FAILED->getMessage($absolutePath));
    }

    /**
     * Returns whether a tracked destination is adopted or differs from its recorded hash; adopted is checked first.
     *
     * @param string $absolutePath Absolute path to the existing destination.
     * @param LockEntry|null $entry Lock entry of the destination, or `null` when it is untracked.
     *
     * @throws RuntimeException when the destination cannot be hashed.
     *
     * @return bool `true` when the tracked destination is adopted or changed since the last apply, `false` otherwise.
     */
    public static function modified(string $absolutePath, array|null $entry): bool
    {
        return $entry !== null && (($entry['adopted'] ?? false) === true || self::hash($absolutePath) !== $entry['hash']);
    }
}
