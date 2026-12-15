<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Manifest;

use PHPForge\Scaffold\Merge\MergeStrategyKind;

/**
 * Represents one provider file to apply: its source, destination, write mode and merge strategy.
 */
final readonly class FileMapping
{
    /**
     * Creates a provider file mapping.
     *
     * @param string $destination Destination path relative to the project root, using forward slashes.
     * @param string $source Source path relative to the provider root, using forward slashes.
     * @param FileMode $mode Write mode applied to the destination.
     * @param string $providerName Composer package name of the provider.
     * @param string $providerPath Absolute path to the provider root on disk.
     * @param MergeStrategyKind|null $mergeStrategy Merge strategy declared by the manifest `merge` map for the
     * `append` mode, or `null` to resolve it from the destination basename.
     * @param bool $modeDeclared Whether the manifest `modes` map names a mode for the destination; when it does not,
     * `$mode` is the default and the mapping takes the mode of the mapping of another provider that it overrides.
     * @param list<self> $stack Mappings of the providers applied before this one, and of the selected layers of this
     * provider declared before the one that ships this mapping, that ship the same destination in the same `append` or
     * `prepend` mode; their stubs are merged before the stub of this mapping.
     * @param list<string> $layers Selected layers of this provider that ship the destination, in declaration order,
     * when more than one does and the manifest names no mode for it: they stack only when the mode the mapping takes
     * from the provider applied before it is `append` or `prepend`, which
     * {@see \PHPForge\Scaffold\Scaffold\MappingMerger::merge()} checks.
     */
    public function __construct(
        public string $destination,
        public string $source,
        public FileMode $mode,
        public string $providerName,
        public string $providerPath,
        public MergeStrategyKind|null $mergeStrategy = null,
        public bool $modeDeclared = true,
        public array $stack = [],
        public array $layers = [],
    ) {}
}
