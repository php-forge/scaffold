<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Manifest\{FileMapping, FileMode};
use PHPForge\Scaffold\Merge\{MergeStrategy, StrategyResolver};
use PHPForge\Scaffold\Scaffold\Lock\Hasher;
use PHPForge\Scaffold\Scaffold\Modes\PrependMode;
use RuntimeException;

use function array_map;

/**
 * Reads the provider side of a mapping: one stub, or, for an `append` or `prepend` destination that several providers
 * ship, the stub of each provider in the order they are applied.
 */
final class Stub
{
    /**
     * Returns the content an `append` mapping leaves in its destination: every stub merged into `$current` with the
     * merge strategy of the mapping, the stubs of the stacked providers first.
     *
     * @param FileMapping $mapping Mapping to merge.
     * @param string|null $current Destination content, or `null` when the destination does not exist.
     *
     * @throws RuntimeException when a stub cannot be read, or the merge strategy rejects a document.
     *
     * @return string Destination content after the merge; `$current` itself when it lacks nothing.
     */
    public static function append(FileMapping $mapping, string|null $current): string
    {
        $strategy = self::strategy($mapping);

        $content = $current ?? '';

        foreach (self::read(self::parts($mapping)) as $stub) {
            $content = $strategy->merge($stub, $content)->content;
        }

        return $content;
    }

    /**
     * Returns the hash recorded as `stub-hash`: the hash of the stub, or, for a stacked mapping, the hash of the
     * content its stubs leave in an empty destination.
     *
     * @param FileMapping $mapping Mapping whose stubs are hashed.
     *
     * @throws RuntimeException when a stub cannot be read or hashed, or the merge strategy rejects a document.
     *
     * @return string Hash with the `sha256:` prefix.
     */
    public static function hash(FileMapping $mapping): string
    {
        if ($mapping->stack === []) {
            return Hasher::hash(PathResolver::source($mapping->providerPath, $mapping->source));
        }

        // What the stubs alone leave in a file: it changes with any of them, and a file that holds nothing else has
        // this hash, which is how `prune` tells provider content from a file the project added to.
        return Hasher::content(
            $mapping->mode === FileMode::Prepend ? self::prepend($mapping, null) : self::append($mapping, null),
        );
    }

    /**
     * Returns the mappings whose stubs make up the provider side of `$mapping`, in the order they are applied.
     *
     * @param FileMapping $mapping Mapping to expand.
     *
     * @return non-empty-list<FileMapping> The stacked mappings followed by `$mapping` itself.
     */
    public static function parts(FileMapping $mapping): array
    {
        return [...$mapping->stack, $mapping];
    }

    /**
     * Returns the content a `prepend` mapping leaves in its destination: the block of every stub that `$current`
     * lacks placed above it, the stubs of the stacked providers first, so the last provider ends on top.
     *
     * @param FileMapping $mapping Mapping to prepend.
     * @param string|null $current Destination content, or `null` when the destination does not exist.
     *
     * @throws RuntimeException when a stub cannot be read.
     *
     * @return string Destination content after prepending; `$current` itself when it lacks nothing.
     */
    public static function prepend(FileMapping $mapping, string|null $current): string
    {
        foreach (self::read(self::parts($mapping)) as $stub) {
            $current = PrependMode::prepend($stub, $current) ?? $current;
        }

        return $current ?? '';
    }

    /**
     * Returns the content of the stub of each mapping.
     *
     * @param list<FileMapping> $parts Mappings whose stubs are read.
     *
     * @throws RuntimeException when a stub cannot be read.
     *
     * @return list<string> Stub contents, in the order of `$parts`.
     */
    public static function read(array $parts): array
    {
        return array_map(
            static function (FileMapping $part): string {
                $path = PathResolver::source($part->providerPath, $part->source);

                return Filesystem::read($path, Message::MODE_SOURCE_UNREADABLE->getMessage($path));
            },
            $parts,
        );
    }

    /**
     * Returns the merge strategy of an `append` mapping: the one the manifest names, or the default for its file.
     *
     * @param FileMapping $mapping Mapping in the `append` mode.
     *
     * @return MergeStrategy Strategy that merges its stubs and takes their entries out.
     */
    public static function strategy(FileMapping $mapping): MergeStrategy
    {
        return $mapping->mergeStrategy !== null
            ? StrategyResolver::forKind($mapping->mergeStrategy)
            : StrategyResolver::for($mapping->destination);
    }
}
