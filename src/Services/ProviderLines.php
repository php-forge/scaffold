<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Manifest\{FileMapping, FileMode};
use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use PHPForge\Scaffold\Scaffold\{ExpectedState, PathResolver, Stub};
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use PHPForge\Scaffold\Scaffold\Modes\PrependMode;
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;

use function array_filter;
use function array_values;
use function is_file;
use function json_validate;

/**
 * Computes what the `append` and `prepend` files of a provider hold once its layer selection changes or it goes.
 */
final class ProviderLines
{
    /**
     * Returns the content of each file the provider adds to, after its lines are taken out and the next stubs merged.
     *
     * @param ExpectedState $current Mappings the project expects now.
     * @param ExpectedState $next Mappings the project expects after the change.
     * @param string $provider Composer package name of the provider whose selection changes or that goes.
     * @param string $projectRoot Absolute path to the project root.
     *
     * @throws RuntimeException when a file or stub is unreadable or invalid, or a merge strategy rejects a document.
     *
     * @return array<array-key, array{string, string}> Content before and after the change, by destination.
     */
    public static function changes(
        ExpectedState $current,
        ExpectedState $next,
        string $provider,
        string $projectRoot,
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

            // Scaffold wrote the lines of a tracked, managed file; an ejected or untracked one holds the project's.
            $skipped = $own === []
                || ($mapping->mode !== FileMode::Append && $mapping->mode !== FileMode::Prepend)
                || $entry === null
                || ($entry['ejected'] ?? false) === true
                || !is_file($path);

            if ($skipped) {
                continue;
            }

            $after = $next->mapping((string) $destination);

            // A file no provider ships anymore is an orphan, left to `prune`.
            if ($after === null) {
                continue;
            }

            // No path that escapes its root is read or written, as in a run.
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

            $before = Filesystem::read($path, Message::MODE_DESTINATION_UNREADABLE->getMessage($path));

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
                    : self::append($after, $content, $before);
            }

            if ($content !== $before) {
                $changes[$destination] = [$before, $content];
            }
        }

        return $changes;
    }

    /**
     * Merges the stubs of an `append` mapping again into a file its provider's lines were taken out of.
     *
     * @param FileMapping $mapping Mapping of the next state.
     * @param string $content File content without the provider's lines.
     * @param string $before File content before the change.
     *
     * @throws RuntimeException when a stub cannot be read, or the merge strategy rejects a document.
     *
     * @return string Merged content, `$before` itself when it is a JSON document with the same value.
     */
    private static function append(FileMapping $mapping, string $content, string $before): string
    {
        $merged = Stub::append($mapping, $content);

        $value = static fn(string $json): string => JsonMergeStrategy::signature(
            JsonMergeStrategy::decode($json, Message::MERGE_JSON_CONSUMER_INVALID),
        );

        // A file that was not JSON, as before a layer that changes its strategy, has no value to compare.
        if (!Stub::strategy($mapping) instanceof JsonMergeStrategy || !json_validate($before)) {
            return $merged;
        }

        // The merge writes JSON in a format of its own, so a document whose value stays keeps its bytes.
        return $value($merged) === $value($before)
            ? $before
            : $merged;
    }
}
