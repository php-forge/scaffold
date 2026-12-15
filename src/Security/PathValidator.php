<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Security;

use PHPForge\Scaffold\Config\VendorDirResolver;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Manifest\FileMapping;
use PHPForge\Scaffold\Scaffold\Stub;
use RuntimeException;

/**
 * Rejects source and destination paths that are absolute, contain `..` segments, escape their root through a symlink,
 * or address a reserved file: `scaffold-lock.json` or the root manifest of the project.
 */
final class PathValidator
{
    /**
     * Destination reserved for the lock file written by the plugin.
     */
    private const string LOCK_DESTINATION = 'scaffold-lock.json';
    /**
     * Maximum number of symlink hops followed when resolving a dangling symlink leaf, as the `ELOOP` limit of Linux.
     */
    private const int MAX_SYMLINK_HOPS = 40;

    /**
     * Returns the forward-slash `$path` without empty or `.` segments, so every spelling of one relative path
     * (`./a.txt`, `a//b.txt`, `a/./b.txt`) is the same string; a path that only names the root becomes `.`.
     *
     * A backslash is kept: on POSIX it is a valid character of a file name, so a recorded destination that holds one
     * is not rewritten. An absolute path is returned unchanged, to be rejected by the checks that follow.
     *
     * @param string $path Path or glob pattern with forward slashes.
     *
     * @return string Canonical relative path, `.` for the root, or `$path` when it is absolute.
     */
    public static function canonical(string $path): string
    {
        if (self::isAbsolute($path)) {
            return $path;
        }

        $segments = array_filter(
            explode('/', $path),
            static fn(string $segment): bool => $segment !== '' && $segment !== '.',
        );

        return $segments === []
            ? '.'
            : implode('/', $segments);
    }

    /**
     * Returns whether `$path` contains a `..` segment, splitting on forward slashes and backslashes.
     *
     * @param string $path Path to check.
     *
     * @return bool `true` when a segment is `..`, `false` otherwise.
     */
    public static function hasTraversal(string $path): bool
    {
        return in_array('..', explode('/', str_replace('\\', '/', $path)), true);
    }

    /**
     * Returns whether `$path` starts with a directory separator or a Windows drive letter.
     *
     * @param string $path Path to check.
     *
     * @return bool `true` when the path is absolute or drive-qualified, `false` otherwise.
     */
    public static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:/', $path) === 1;
    }

    /**
     * Returns the canonical form of a path or pattern as written in a manifest or in `composer.json`, where a
     * backslash is a separator: {@see self::canonical()} after converting backslashes to forward slashes.
     *
     * @param string $path Path or glob pattern with either separator.
     *
     * @return string Canonical relative path, `.` for the root, or the converted path when it is absolute.
     */
    public static function normalize(string $path): string
    {
        return self::canonical(str_replace('\\', '/', $path));
    }

    /**
     * Validates that a destination path does not escape the project root.
     *
     * @param string $destination Relative destination path declared in the manifest.
     * @param string $projectRoot Absolute path to the project root directory.
     *
     * @throws RuntimeException when the project root does not exist, or the destination is absolute, contains `..`,
     * escapes the root through a symlink, or is reserved.
     *
     * @return string Canonical absolute path of the project root.
     */
    public function validateDestination(string $destination, string $projectRoot): string
    {
        $this->assertRelative($destination, 'destination');
        $this->assertNoTraversal($destination, 'destination');
        $this->assertNotReserved($destination, $projectRoot);

        $realRoot = realpath($projectRoot);

        if ($realRoot === false) {
            throw new RuntimeException(
                Message::PATH_PROJECT_ROOT_INACCESSIBLE->getMessage($projectRoot),
            );
        }

        // A relative path without '..' segments stays under $realRoot; only symlinks can make it escape.
        $normalized = $this->normalizePath($realRoot, $destination);

        $this->assertNoSymlinkEscape($normalized, $realRoot, 'destination', $destination);

        return $realRoot;
    }

    /**
     * Validates that no destination of a provider is a reserved file, so a manifest that maps one fails to load.
     *
     * @param list<FileMapping> $mappings File mappings of the provider.
     * @param string $projectRoot Absolute path to the project root directory.
     *
     * @throws RuntimeException when a destination is reserved.
     */
    public function validateMappings(array $mappings, string $projectRoot): void
    {
        foreach ($mappings as $mapping) {
            $this->assertNotReserved($mapping->destination, $projectRoot);
        }
    }

    /**
     * Validates that a source path does not escape the provider root.
     *
     * @param string $source Relative source path declared in the manifest.
     * @param string $providerRoot Absolute path to the provider root inside vendor.
     *
     * @throws RuntimeException when the provider root does not exist, or the source is absolute, contains `..` or
     * escapes the root through a symlink.
     *
     * @return string Canonical absolute path of the provider root.
     */
    public function validateSource(string $source, string $providerRoot): string
    {
        $this->assertRelative($source, 'source');
        $this->assertNoTraversal($source, 'source');

        $realRoot = realpath($providerRoot);

        if ($realRoot === false) {
            throw new RuntimeException(
                Message::PATH_PROVIDER_ROOT_INACCESSIBLE->getMessage($providerRoot),
            );
        }

        // A relative path without '..' segments stays under $realRoot; only symlinks can make it escape.
        $normalized = $this->normalizePath($realRoot, $source);

        $this->assertNoSymlinkEscape($normalized, $realRoot, 'source', $source);

        return $realRoot;
    }

    /**
     * Validates the source of every stub a mapping reads: its own and the one of each provider it stacks on, each
     * against the root of its provider.
     *
     * @param FileMapping $mapping Mapping whose stubs are validated.
     *
     * @throws RuntimeException when a provider root does not exist, or a source is absolute, contains `..` or escapes
     * its root through a symlink.
     */
    public function validateStubs(FileMapping $mapping): void
    {
        foreach (Stub::parts($mapping) as $part) {
            $this->validateSource($part->source, $part->providerPath);
        }
    }

    /**
     * Rejects `$normalized` when it starts a symlink chain that exceeds `MAX_SYMLINK_HOPS` hops, or in which a target
     * parent directory cannot be resolved or lies outside `$realRoot`.
     *
     * @param string $normalized Absolute, traversal-free path whose `realpath()` failed.
     * @param string $realRoot Resolved root boundary (output of `realpath()`).
     * @param string $context Human-readable label for error messages (`'source'` or `'destination'`).
     * @param string $originalPath Original user-supplied path, used only in the exception message.
     *
     * @throws RuntimeException when the symlink target escapes `$realRoot` or cannot be resolved.
     */
    private function assertDanglingSymlinkContained(
        string $normalized,
        string $realRoot,
        string $context,
        string $originalPath,
    ): void {
        $current = $normalized;
        $hops = 0;

        while (is_link($current)) {
            $target = Filesystem::readLink(
                $current,
                Message::PATH_SYMLINK_UNRESOLVABLE->getMessage(ucfirst($context), $originalPath),
            );

            if (++$hops > self::MAX_SYMLINK_HOPS) {
                throw new RuntimeException(
                    Message::PATH_SYMLINK_UNRESOLVABLE->getMessage(ucfirst($context), $originalPath),
                );
            }

            if (!self::isAbsolute($target)) {
                $target = dirname($current) . DIRECTORY_SEPARATOR . $target;
            }

            $parent = realpath(dirname($target));

            if ($parent === false) {
                throw new RuntimeException(
                    Message::PATH_SYMLINK_UNRESOLVABLE->getMessage(ucfirst($context), $originalPath),
                );
            }

            if (!str_starts_with($parent . DIRECTORY_SEPARATOR, $realRoot . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException(
                    Message::PATH_SYMLINK_ESCAPE->getMessage(ucfirst($context), $originalPath),
                );
            }

            $current = $parent . DIRECTORY_SEPARATOR . basename($target);
        }
    }

    /**
     * Rejects `$normalized` when the path itself, the target of a dangling symlink leaf, or any existing ancestor
     * resolves outside `$realRoot`.
     *
     * @param string $normalized Absolute, traversal-free path to validate.
     * @param string $realRoot Resolved root boundary (output of `realpath()`).
     * @param string $context Human-readable label for error messages (`'source'` or `'destination'`).
     * @param string $originalPath Original user-supplied path, used only in the exception message.
     *
     * @throws RuntimeException when the path escapes `$realRoot` through a symlink or a symlink cannot be resolved.
     */
    private function assertNoSymlinkEscape(
        string $normalized,
        string $realRoot,
        string $context,
        string $originalPath,
    ): void {
        $resolved = realpath($normalized);

        if ($resolved !== false) {
            if (!str_starts_with($resolved . DIRECTORY_SEPARATOR, $realRoot . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException(
                    Message::PATH_SYMLINK_ESCAPE->getMessage(ucfirst($context), $originalPath),
                );
            }

            return;
        }

        $this->assertDanglingSymlinkContained($normalized, $realRoot, $context, $originalPath);

        $dir = dirname($normalized);

        while ($dir !== $realRoot && $dir !== dirname($dir)) {
            $resolved = realpath($dir);

            if (
                $resolved !== false
                && !str_starts_with($resolved . DIRECTORY_SEPARATOR, $realRoot . DIRECTORY_SEPARATOR)
            ) {
                throw new RuntimeException(
                    Message::PATH_SYMLINK_ESCAPE->getMessage(ucfirst($context), $originalPath),
                );
            }

            $dir = dirname($dir);
        }
    }

    /**
     * Asserts that no path segment is `..`, preventing directory traversal.
     *
     * @param string $path Path to validate.
     * @param string $context Contextual name for error messages.
     *
     * @throws RuntimeException when a traversal segment is detected.
     */
    private function assertNoTraversal(string $path, string $context): void
    {
        if (self::hasTraversal($path)) {
            throw new RuntimeException(
                Message::PATH_TRAVERSAL->getMessage($context, $path),
            );
        }
    }

    /**
     * Asserts that `$destination` addresses no reserved file, nor a path below one, ignoring case so that
     * case-insensitive filesystems cannot bypass the check.
     *
     * The reserved files are `scaffold-lock.json` and the root manifest of the project, `composer.json` or the file
     * `COMPOSER` names, when that file is inside the project root.
     *
     * @param string $destination Relative destination path declared in the manifest.
     * @param string $projectRoot Absolute path to the project root directory.
     *
     * @throws RuntimeException when the destination is reserved.
     */
    private function assertNotReserved(string $destination, string $projectRoot): void
    {
        $reserved = [self::LOCK_DESTINATION => Message::PATH_RESERVED];

        $manifest = self::relative(VendorDirResolver::manifestName(), $projectRoot);

        if ($manifest !== null) {
            $reserved[$manifest] = Message::PATH_RESERVED_MANIFEST;
        }

        $path = self::normalize($destination) . '/';

        foreach ($reserved as $file => $message) {
            if (strncasecmp($path, "{$file}/", strlen($file) + 1) === 0) {
                throw new RuntimeException(
                    $message->getMessage($destination),
                );
            }
        }
    }

    /**
     * Asserts that a path is relative (does not start with a directory separator or drive letter).
     *
     * @param string $path Path to check.
     * @param string $context Path kind named in the error message (`destination` or `source`).
     *
     * @throws RuntimeException when an absolute path is detected.
     */
    private function assertRelative(string $path, string $context): void
    {
        if (self::isAbsolute($path)) {
            throw new RuntimeException(
                Message::PATH_ABSOLUTE->getMessage($context, $path),
            );
        }
    }

    /**
     * Joins an absolute base and a relative path already checked for `..` segments, without touching the filesystem.
     *
     * @param string $base Absolute base path.
     * @param string $relative Relative path to combine with the base.
     *
     * @return string Absolute path without trailing separator.
     */
    private function normalizePath(string $base, string $relative): string
    {
        return rtrim($base . DIRECTORY_SEPARATOR . $relative, DIRECTORY_SEPARATOR);
    }

    /**
     * Returns `$path` relative to the project root in canonical form, when it names a file inside it.
     *
     * @param string $path Relative or absolute path, as the `COMPOSER` environment variable gives it.
     * @param string $projectRoot Absolute path to the project root directory.
     *
     * @return string|null Canonical relative path; `null` when the path is outside the root or holds a `..` segment.
     */
    private static function relative(string $path, string $projectRoot): string|null
    {
        $path = str_replace('\\', '/', $path);
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/') . '/';

        if (self::isAbsolute($path)) {
            $path = strncasecmp($path, $root, strlen($root)) === 0 ? substr($path, strlen($root)) : '..';
        }

        return self::hasTraversal($path) ? null : self::canonical($path);
    }
}
