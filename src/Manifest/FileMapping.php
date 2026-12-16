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
     * @param MergeStrategyKind|null $mergeStrategy Strategy of the manifest `merge` map, `null` to resolve it by name.
     * @param bool $modeDeclared Whether the manifest names a mode, else the mapping takes the mode it overrides.
     * @param list<self> $stack Earlier mappings of the same destination and mode, whose stubs merge before this one.
     * @param list<string> $layers Selected layers that ship the destination without naming a mode.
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
