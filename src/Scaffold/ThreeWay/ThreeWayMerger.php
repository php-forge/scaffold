<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold\ThreeWay;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use RuntimeException;

use function dirname;
use function sprintf;
use function sys_get_temp_dir;
use function uniqid;

/**
 * Merges a provider update into a file the project edited, with `git merge-file`.
 */
final readonly class ThreeWayMerger
{
    /**
     * Highest exit code with which `git merge-file` reports a number of conflicts; above it, it reports an error.
     */
    private const int MAX_CONFLICTS = 127;

    /**
     * Creates the merger.
     *
     * @param Git $git Runs `git merge-file`, which needs no repository.
     */
    public function __construct(private Git $git) {}

    /**
     * Merges what changed between the base and the stub into the current content of a destination.
     *
     * @param string $destination Destination path relative to the project root, used to label the conflict markers.
     * @param string $currentPath Absolute path to the destination as the project edited it.
     * @param string $base Content scaffold last wrote for the destination.
     * @param string $stubPath Absolute path to the provider stub.
     *
     * @throws RuntimeException when the base cannot be written to a temporary file or that file cannot be removed.
     *
     * @return array{content: string, conflicts: int}|null Merged content, with conflict markers where both sides
     * changed the same lines, and the number of conflicts; `null` when git could not be started or refused the files,
     * for example because one is binary.
     */
    public function merge(string $destination, string $currentPath, string $base, string $stubPath): array|null
    {
        $basePath = sprintf('%s/scaffold-base-%s', sys_get_temp_dir(), uniqid('', true));

        Filesystem::write($basePath, $base, Message::MODE_WRITE_FAILED->getMessage($basePath));

        $result = $this->git->run(
            [
                'merge-file',
                '-p',
                '-L',
                "{$destination} (project)",
                '-L',
                "{$destination} (scaffolded)",
                '-L',
                "{$destination} (provider)",
                $currentPath,
                $basePath,
                $stubPath,
            ],
            dirname($currentPath),
        );

        Filesystem::remove($basePath, Message::MODE_WRITE_FAILED->getMessage($basePath));

        if ($result === null || $result['code'] < 0 || $result['code'] > self::MAX_CONFLICTS) {
            return null;
        }

        return [
            'content' => $result['output'],
            'conflicts' => $result['code'],
        ];
    }
}
