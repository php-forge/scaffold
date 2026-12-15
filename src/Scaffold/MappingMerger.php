<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Manifest\{FileMapping, FileMode, Glob};
use RuntimeException;

use function array_filter;
use function array_slice;

/**
 * Merges provider file mappings by destination: a later provider overrides an earlier one for the same destination, or
 * stacks on it when both ship the destination in the same `append` or `prepend` mode.
 */
final class MappingMerger
{
    /**
     * Adds `$mappings` to `$merged`, replacing the mapping already recorded for the same destination.
     *
     * @param array<array-key, FileMapping> $merged Mappings keyed by destination, updated in place; integer-like
     * destinations (`"123"`) become integer keys.
     * @param list<FileMapping> $mappings Mappings of the next provider, in manifest order.
     *
     * @throws RuntimeException when selected layers of the provider ship one destination without naming its mode, and
     * the mode it inherits is neither `append` nor `prepend`.
     *
     * @return list<array{FileMapping, FileMapping}> Overrides across providers, as pairs of the new mapping and the
     * mapping it replaced; a mapping that stacks on the earlier one overrides nothing.
     */
    public static function merge(array &$merged, array $mappings): array
    {
        $overrides = [];

        foreach ($mappings as $mapping) {
            $previous = $merged[$mapping->destination] ?? null;

            $sameProvider = $previous?->providerName === $mapping->providerName;

            // A provider that overrides a destination without naming a mode keeps the mode it finds there; applied
            // again, as a name repeated in `allowed-packages` is, it keeps the mode it inherited the first time.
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

            // Selected layers that ship one destination without naming its mode stack only on an inherited `append` or
            // `prepend`; in any other mode the last one would hide the others.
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
                // Both providers add to the file: the earlier stubs are merged first, each provider once, and the
                // stubs of the earlier layers of this provider just before its own.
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
     * Takes away from `$merged` the destinations that match `$patterns`, so the provider applied next can drop files
     * of the providers applied before it.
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
