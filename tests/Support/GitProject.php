<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Support;

use PHPForge\Scaffold\Scaffold\ThreeWay\Git;
use RuntimeException;

use function implode;

/**
 * Turns a test directory into a git repository and commits what it holds.
 */
final class GitProject
{
    /**
     * Stages and commits everything under `$directory`.
     *
     * @param string $directory Absolute path of the repository.
     * @param string $message Commit message.
     *
     * @throws RuntimeException when git fails.
     */
    public static function commit(string $directory, string $message = 'commit'): void
    {
        self::stage($directory);
        self::git(
            [
                '-c',
                'user.name=Test',
                '-c',
                'user.email=test@example.invalid',
                '-c', 'commit.gpgsign=false',
                'commit',
                '--quiet',
                '--message',
                $message,
            ],
            $directory,
        );
    }

    /**
     * Creates an empty repository in `$directory` that keeps the bytes of its files as they are.
     *
     * @param string $directory Absolute path of the repository.
     *
     * @throws RuntimeException when git fails.
     */
    public static function init(string $directory): void
    {
        self::git(
            [
                'init',
                '--quiet',
            ],
            $directory,
        );
        self::git(
            [
                'config',
                'core.autocrlf',
                'false',
            ],
            $directory,
        );
    }

    /**
     * Stages everything under `$directory` without committing it.
     *
     * @param string $directory Absolute path of the repository.
     *
     * @throws RuntimeException when git fails.
     */
    public static function stage(string $directory): void
    {
        self::git(
            [
                'add',
                '--all',
            ],
            $directory,
        );
    }

    /**
     * Runs a git command that must succeed.
     *
     * @param list<string> $arguments Arguments after the executable.
     * @param string $directory Absolute path of the repository.
     *
     * @throws RuntimeException when git cannot be started or ends with an error.
     */
    private static function git(array $arguments, string $directory): void
    {
        $result = (new Git())->run($arguments, $directory);

        if ($result === null || $result['code'] !== 0) {
            throw new RuntimeException(
                'Git command failed: ' . implode(' ', $arguments),
            );
        }
    }
}
