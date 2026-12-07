<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold\ThreeWay;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Scaffold\Lock\Hasher;
use PHPForge\Scaffold\Scaffold\PathResolver;
use RuntimeException;

use function is_file;

/**
 * Keeps, inside the project, the provider stub a merged file was last merged with, so the next merge has its base.
 *
 * A merged file holds the edits of the project and the stub together, so the stub alone is in no commit of the
 * project. The copy lives in `.scaffold/base/<destination>` and belongs under version control.
 */
final class BaseStore
{
    /**
     * Directory of the copies, relative to the project root.
     */
    public const string DIRECTORY = '.scaffold/base';

    /**
     * Returns the stored copy of a destination when it is the content the lock recorded.
     *
     * @param string $projectRoot Absolute path to the project root.
     * @param string $destination Destination path relative to the project root.
     * @param string $hash Hash the lock records for the destination, in the format `sha256:<hex>`.
     *
     * @throws RuntimeException when the copy cannot be read or hashed.
     *
     * @return string|null Content of the copy, or `null` when there is none or it has another hash.
     */
    public static function read(string $projectRoot, string $destination, string $hash): string|null
    {
        $path = self::path($projectRoot, $destination);

        if (!is_file($path) || Hasher::hash($path) !== $hash) {
            return null;
        }

        return Filesystem::read($path, Message::SERVICE_STUB_UNREADABLE->getMessage($path));
    }

    /**
     * Stores the stub a destination was merged with, replacing the previous copy.
     *
     * @param string $projectRoot Absolute path to the project root.
     * @param string $destination Destination path relative to the project root.
     * @param string $content Content of the stub.
     *
     * @throws RuntimeException when the directory cannot be created or the copy cannot be written.
     */
    public static function write(string $projectRoot, string $destination, string $content): void
    {
        $path = self::path($projectRoot, $destination);

        PathResolver::ensureDirectory($path);
        Filesystem::writeAtomic($path, $content, Message::MODE_WRITE_FAILED->getMessage($path));
    }

    /**
     * Returns the absolute path of the copy of a destination.
     *
     * @param string $projectRoot Absolute path to the project root.
     * @param string $destination Destination path relative to the project root.
     *
     * @return string Absolute path under {@see self::DIRECTORY}.
     */
    private static function path(string $projectRoot, string $destination): string
    {
        return PathResolver::destination($projectRoot, self::DIRECTORY . '/' . $destination);
    }
}
