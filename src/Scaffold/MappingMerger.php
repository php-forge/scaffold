<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Manifest\{FileMapping, FileMode, Glob};
use RuntimeException;

use function array_filter;
use function array_slice;

/**
 * Merges provider file mappings by destination, a later provider overriding or stacking on an earlier one.
 */
final class MappingMerger
{
    /**
     * Adds `$mappings` to `$merged`; the same destination is overridden, or stacked in `append` or `prepend` mode.
     *
     * @param array<array-key, FileMapping> $merged Mappings keyed by destination, updated in place.
     * @param list<FileMapping> $mappings Mappings of the next provider, in manifest order.
     *
     * @throws RuntimeException when layers ship one destination in an inherited mode that is not `append` or `prepend`.
     *
     * @return list<array{FileMapping, FileMapping}> Pairs of the new mapping and the one it overrides across providers.
     */
    public static function merge(array &$merged, array $mappings): array
    {
        $overrides = [];

        foreach ($mappings as $mapping) {
            $previous = $merged[$mapping->destination] ?? null;

            $sameProvider = $previous?->providerName === $mapping->providerName;

            // A provider that overrides a destination without naming a mode keeps the mode it finds there.
            if ($previous !== null && !$mapping->modeDeclared && (!$sameProvider || !$previous->modeDeclared)) {
                $mapping = new FileMapping(
                    $mapping->destination,
                    $mapping->source,
                    $previous->mode,
                    $mapping->providerName,
                    $mapping->providerPath,
                    $mapping->mergeStrategy ?? $previous->mergeStrategy,
                    false,
                    $mapping->stack,
                    $mapping->layers,
                );
            }

            // Layers that ship one destination stack only in an inherited `append` or `prepend`.
            if ($mapping->layers !== [] && $mapping->mode !== FileMode::Append && $mapping->mode !== FileMode::Prepend) {
                throw new RuntimeException(
                    Message::MANIFEST_LAYER_COLLISION->getMessage(
                        ...[
                            ...array_slice($mapping->layers, 0, 2),
                            $mapping->destination,
                        ],
                    ),
                );
            }

            $stacks = $previous !== null
                && $previous->mode === $mapping->mode
                && ($mapping->mode === FileMode::Append || $mapping->mode === FileMode::Prepend);

            if ($previous !== null && $stacks) {
                // Both add to the file: the earlier stubs come first, each provider once.
                $mapping = new FileMapping(
                    $mapping->destination,
                    $mapping->source,
                    $mapping->mode,
                    $mapping->providerName,
                    $mapping->providerPath,
                    $mapping->mergeStrategy,
                    $mapping->modeDeclared,
                    [
                        ...array_filter(
                            [...$previous->stack, $previous],
                            static fn(FileMapping $part): bool => $part->providerName !== $mapping->providerName,
                        ),
                        ...$mapping->stack,
                    ],
                );
            } elseif ($previous !== null && !$sameProvider) {
                $overrides[] = [$mapping, $previous];
            }

            $merged[$mapping->destination] = $mapping;
        }

        return $overrides;
    }

    /**
     * Takes away from `$merged` the destinations that match `$patterns`.
     *
     * @param array<array-key, FileMapping> $merged Mappings keyed by destination, updated in place.
     * @param list<string> $patterns Destination paths or glob patterns to take away.
     */
    public static function remove(array &$merged, array $patterns): void
    {
        foreach ($merged as $destination => $_) {
            // PHP turns integer-like destinations ("123") into integer array keys.
            if (Glob::matchesAny($patterns, (string) $destination)) {
                unset($merged[$destination]);
            }
        }
    }
}
