<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold\ThreeWay;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Scaffold\Lock\Hasher;
use PHPForge\Scaffold\Scaffold\PathResolver;
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;

use function array_pop;
use function explode;
use function implode;
use function is_file;
use function is_link;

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
     * @throws RuntimeException when the copy cannot be read, or its path leaves the project through a symbolic link.
     *
     * @return string|null Content of the copy, or `null` when there is none or it has another hash.
     */
    public static function read(string $projectRoot, string $destination, string $hash): string|null
    {
        $path = self::path($projectRoot, $destination);

        if (!is_file($path)) {
            return null;
        }

        // the bytes that are hashed are the bytes that are returned, whatever replaces the copy meanwhile.
        $content = Filesystem::read($path, Message::SERVICE_STUB_UNREADABLE->getMessage($path));

        return Hasher::content($content) === $hash ? $content : null;
    }

    /**
     * Removes the stored copy of a destination, and the directories it leaves empty, up to `.scaffold` itself.
     *
     * Does nothing when the path of the copy passes through a symbolic link: scaffold stores nothing there, and
     * removing through the link could delete a file of the project.
     *
     * @param string $projectRoot Absolute path to the project root.
     * @param string $destination Destination path relative to the project root.
     *
     * @throws RuntimeException when the copy or an empty directory cannot be removed.
     */
    public static function remove(string $projectRoot, string $destination): void
    {
        $relative = self::DIRECTORY . '/' . $destination;
        $path = PathResolver::destination($projectRoot, $relative);

        if (self::throughLink($projectRoot, $relative) || !is_file($path)) {
            return;
        }

        Filesystem::remove($path, Message::BASE_REMOVE_FAILED->getMessage($path));

        // Every parent of the copy, the deepest first; the project root is not one of them and is never removed.
        for ($parents = explode('/', $relative, -1); $parents !== []; array_pop($parents)) {
            $directory = PathResolver::destination($projectRoot, implode('/', $parents));
            $failure = Message::BASE_REMOVE_FAILED->getMessage($directory);

            if (!Filesystem::isEmptyDirectory($directory, $failure)) {
                return;
            }

            Filesystem::removeDirectory($directory, $failure);
        }
    }

    /**
     * Stores the stub a destination was merged with, replacing the previous copy.
     *
     * @param string $projectRoot Absolute path to the project root.
     * @param string $destination Destination path relative to the project root.
     * @param string $content Content of the stub.
     *
     * @throws RuntimeException when the directory cannot be created, the copy cannot be written, or its path leaves
     * the project through a symbolic link.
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
     * @throws RuntimeException when the path leaves the project or passes through a symbolic link.
     *
     * @return string Absolute path under {@see self::DIRECTORY}.
     */
    private static function path(string $projectRoot, string $destination): string
    {
        $relative = self::DIRECTORY . '/' . $destination;

        (new PathValidator())->validateDestination($relative, $projectRoot);

        if (self::throughLink($projectRoot, $relative)) {
            throw new RuntimeException(Message::BASE_THROUGH_LINK->getMessage($relative));
        }

        return PathResolver::destination($projectRoot, $relative);
    }

    /**
     * Returns whether `.scaffold`, `.scaffold/base` or a directory below it, down to the copy itself, is a symbolic
     * link.
     *
     * @param string $projectRoot Absolute path to the project root.
     * @param string $relative Path of the copy relative to the project root.
     *
     * @return bool `true` when a link is on the path, also one that stays inside the project.
     */
    private static function throughLink(string $projectRoot, string $relative): bool
    {
        $path = '';

        foreach (explode('/', $relative) as $segment) {
            $path .= "/{$segment}";

            if (is_link(PathResolver::destination($projectRoot, $path))) {
                return true;
            }
        }

        return false;
    }
}
