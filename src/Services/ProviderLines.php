<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Manifest\{FileMapping, FileMode};
use PHPForge\Scaffold\Scaffold\{ExpectedState, PathResolver, Stub};
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use PHPForge\Scaffold\Scaffold\Modes\PrependMode;
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;

use function array_filter;
use function array_values;
use function is_file;
use function realpath;

/**
 * Computes what the files a provider adds to in the `append` or `prepend` mode hold once its selection of layers
 * changes or the provider goes: the lines of its stubs that nothing that stays ships go, and the stubs that stay merge
 * again in the order they are applied, as if the project had taken the new selection in one step.
 */
final class ProviderLines
{
    /**
     * Returns the content of each file the provider adds to now, after its lines are taken out and its stubs of the
     * next state are merged again.
     *
     * A line that another provider ships stays where it is; a line the project wrote itself stays too, unless it is a
     * line of the stubs of the provider, which cannot be told apart.
     *
     * @param ExpectedState $current Mappings the project expects now.
     * @param ExpectedState $next Mappings the project expects after the change.
     * @param string $provider Composer package name of the provider whose selection changes, or that goes.
     * @param string $projectRoot Absolute path to the project root.
     * @param array<string, string> $pending Content the same change writes into a file before this one is written,
     * keyed by the canonical absolute path of that file; read instead of the content on disk, so both writes end in one
     * document.
     *
     * @throws RuntimeException when a file or a stub cannot be read, fails path validation, or a merge strategy rejects
     * a document.
     *
     * @return array<array-key, array{string, string}> Content now and content after the change, keyed by the
     * destination of each file that changes, as `scaffold-lock.json` records it.
     */
    public static function changes(
        ExpectedState $current,
        ExpectedState $next,
        string $provider,
        string $projectRoot,
        array $pending = [],
    ): array {
        $changes = [];
        $tracked = (new LockFile($projectRoot))->read()['files'];
        $validator = new PathValidator();

        foreach ($current->all() as $destination => $mapping) {
            $own = array_values(
                array_filter(
                    Stub::parts($mapping),
                    static fn(FileMapping $part): bool => $part->providerName === $provider,
                ),
            );

            $path = PathResolver::destination($projectRoot, (string) $destination);

            $entry = $tracked[$destination] ?? null;

            // Scaffold wrote the lines of a file it tracks and manages; an ejected or untracked file holds the project's.
            $skipped = $own === []
                || ($mapping->mode !== FileMode::Append && $mapping->mode !== FileMode::Prepend)
                || $entry === null
                || ($entry['ejected'] ?? false) === true
                || !is_file($path);

            if ($skipped) {
                continue;
            }

            $after = $next->mapping((string) $destination);

            // A file no provider ships anymore is an orphan, which `prune` deletes whole when it holds nothing else.
            if ($after === null) {
                continue;
            }

            // Nothing is read or written through a path that escapes its root, as a run would not.
            $validator->validateDestination((string) $destination, $projectRoot);
            $validator->validateStubs($mapping);
            $validator->validateStubs($after);

            $kept = Stub::read(
                array_values(
                    array_filter(
                        Stub::parts($after),
                        static fn(FileMapping $part): bool => $part->providerName !== $provider,
                    ),
                ),
            );

            $before = $pending[(string) realpath($path)]
                ?? Filesystem::read($path, Message::MODE_DESTINATION_UNREADABLE->getMessage($path));

            $content = $before;

            foreach (Stub::read($own) as $stub) {
                $content = $mapping->mode === FileMode::Prepend
                    ? PrependMode::retract($stub, $content, $kept)
                    : Stub::strategy($mapping)->remove($stub, $content, $kept);
            }

            // The stubs of the next state merge again in the order they are applied.
            if ($after->mode === $mapping->mode) {
                $content = $after->mode === FileMode::Prepend
                    ? Stub::prepend($after, $content)
                    : Stub::append($after, $content);
            }

            if ($content !== $before) {
                $changes[$destination] = [$before, $content];
            }
        }

        return $changes;
    }
}
