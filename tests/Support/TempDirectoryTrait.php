<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Testo\Core\Exception\SkipTest;
use Testo\Lifecycle\{AfterTest, BeforeTest};

use function chmod;
use function dirname;
use function function_exists;
use function is_dir;
use function is_link;
use function mkdir;
use function posix_geteuid;
use function realpath;
use function rmdir;
use function sprintf;
use function symlink;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Provides a temporary directory that {@see self::setUpTempDirectory()} creates before each test and
 * {@see self::tearDownTempDirectory()} removes after it.
 */
trait TempDirectoryTrait
{
    /**
     * Path to the temporary directory for the current test.
     */
    protected string $tempDir = '';

    /**
     * Creates a symbolic link at `$link` whose target is in a directory that does not exist, so writes through the
     * link fail, skipping the test on Windows, where links need extra privileges, so call it from a test body.
     *
     * @param string $link Absolute path of the link to create.
     */
    protected function createDanglingLink(string $link): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            throw new SkipTest('Creating symbolic links needs extra privileges on Windows.');
        }

        $this->ensureTestDirectory(dirname($link));

        symlink("{$this->tempDir}/missing-directory/target", $link);
    }

    /**
     * Recursively creates `$path` if it does not exist, failing the current test when the directory cannot be created.
     *
     * @param string $path Absolute path of the directory to ensure.
     *
     * @throws RuntimeException if the directory cannot be created.
     */
    protected function ensureTestDirectory(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        if (mkdir($path, 0o777, recursive: true) === false && !is_dir($path)) {
            throw new RuntimeException(sprintf('Failed to create test directory "%s".', $path));
        }
    }

    /**
     * Sets the permission bits of the file at `$path`, skipping the current test on Windows and as root, where
     * permission bits do not deny access, so call it from a test body.
     *
     * @param string $path Absolute path of the file whose permissions are restricted.
     * @param int $mode Permission bits to set, such as `0o000` (no access) or `0o444` (read-only).
     */
    protected function restrictFileAccess(string $path, int $mode): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            throw new SkipTest('Permission bits do not deny access on Windows or as root.');
        }

        chmod($path, $mode);
    }

    /**
     * Creates a unique temporary directory for the current test, kept as its canonical path as `realpath()` returns it.
     *
     * @throws RuntimeException if the temporary directory cannot be created or resolved.
     */
    #[BeforeTest]
    protected function setUpTempDirectory(): void
    {
        $path = sys_get_temp_dir() . '/scaffold-test-' . uniqid('', true);

        if (mkdir($path, 0o777, recursive: true) === false) {
            throw new RuntimeException(sprintf('Could not create temp directory "%s".', $path));
        }

        $real = realpath($path);

        if ($real === false) {
            throw new RuntimeException(sprintf('Could not resolve temp directory "%s".', $path));
        }

        $this->tempDir = $real;
    }

    /**
     * Recursively removes the temporary directory and all its contents, leaf first.
     */
    #[AfterTest]
    protected function tearDownTempDirectory(): void
    {
        if ($this->tempDir === '' || !is_dir($this->tempDir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            $path = $entry->getPathname();

            if ($entry->isDir()) {
                if (is_link($path)) {
                    // POSIX 'unlink()' removes any symlink type; Windows rejects directory symlinks under
                    // 'DeleteFile' and requires 'rmdir()' instead.
                    @unlink($path) || @rmdir($path);

                    continue;
                }

                @rmdir($path);

                continue;
            }

            @unlink($path);
        }

        @rmdir($this->tempDir);
    }
}
