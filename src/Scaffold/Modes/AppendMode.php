<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold\Modes;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Manifest\FileMapping;
use PHPForge\Scaffold\Scaffold\Lock\Hasher;
use PHPForge\Scaffold\Scaffold\{PathResolver, Stub};
use RuntimeException;

/**
 * Applies a file by merging the provider entries that the destination lacks, or by writing the source when the
 * destination is missing.
 */
final readonly class AppendMode implements ModeInterface
{
    /**
     * Creates the mode.
     *
     * @param bool $fresh Whether to ignore what the destination holds and write only what the providers ship, as a
     * forced reapply does.
     */
    public function __construct(private bool $fresh = false) {}

    /**
     * Merges the source into the destination with the mapping's merge strategy, or the default strategy for the
     * destination name, and writes only when the content changes.
     *
     * @param FileMapping $mapping File mapping to apply.
     * @param string $projectRoot Absolute path to the project root.
     * @param string|null $hashAtScaffold Hash recorded in the lock file, or `null` when the destination is untracked;
     * this mode ignores it.
     *
     * @throws RuntimeException when a file cannot be read, written or hashed, or a directory cannot be created.
     *
     * @return ApplyResult `Written` with the new hash when the destination is missing or the merge changes it,
     * `Skipped` with the current hash otherwise.
     */
    public function apply(
        FileMapping $mapping,
        string $projectRoot,
        string|null $hashAtScaffold,
    ): ApplyResult {
        $destination = PathResolver::destination($projectRoot, $mapping->destination);

        $consumerContent = file_exists($destination)
            ? Filesystem::read($destination, Message::MODE_DESTINATION_UNREADABLE->getMessage($destination))
            : null;

        $content = Stub::append($mapping, $this->fresh ? null : $consumerContent);

        if ($content === $consumerContent) {
            return new ApplyResult(ApplyOutcome::Skipped, Hasher::hash($destination), null);
        }

        PathResolver::ensureDirectory($destination);
        Filesystem::write($destination, $content, Message::MODE_WRITE_FAILED->getMessage($destination));

        // A fresh write stands for a copy of the stub, so it takes the permissions of the stub as a copy does.
        $warning = $this->fresh
            ? PathResolver::syncPermissions(
                PathResolver::source($mapping->providerPath, $mapping->source),
                $destination,
            )
            : null;

        return new ApplyResult(ApplyOutcome::Written, Hasher::hash($destination), $warning);
    }
}
