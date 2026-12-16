<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold\ThreeWay;

use PHPForge\Scaffold\Scaffold\Lock\Hasher;
use RuntimeException;

use function explode;

/**
 * Finds the content scaffold last wrote for a destination, the base of a three-way merge.
 */
final readonly class BaseFinder
{
    /**
     * Creates the finder.
     *
     * @param Git $git Runs the git commands that read the history of the project.
     */
    public function __construct(private Git $git) {}

    /**
     * Returns the content whose hash the lock records for a destination, from the stored copy, history or index.
     *
     * @param string $projectRoot Absolute path to the project root.
     * @param string $destination Destination path relative to the project root.
     * @param string $hash Hash the lock records for the destination, in the format `sha256:<hex>`.
     *
     * @throws RuntimeException when the stored copy cannot be read or hashed.
     *
     * @return string|null Content with that hash, or `null` when no copy, committed or staged version has it.
     */
    public function find(string $projectRoot, string $destination, string $hash): string|null
    {
        $stored = BaseStore::read($projectRoot, $destination, $hash);

        if ($stored !== null) {
            return $stored;
        }

        $revisions = $this->git->run(
            [
                'rev-list',
                'HEAD',
                '--',
                $destination,
            ],
            $projectRoot,
        );

        // The output ends with a line break, so the last entry is empty and git shows the version in the index.
        foreach (explode("\n", $revisions['output'] ?? '') as $revision) {
            // The "./" resolves the path from the project root, which may not be the root of the repository.
            $version = $this->git->run(['show', "{$revision}:./{$destination}"], $projectRoot);

            if (
                $version !== null
                && $version['code'] === 0
                && Hasher::content($version['output']) === $hash
            ) {
                return $version['output'];
            }
        }

        return null;
    }
}
