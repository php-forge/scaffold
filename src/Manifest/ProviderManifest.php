<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Manifest;

/**
 * Represents the loaded manifest of one provider: its files, the providers it extends and the files it takes away.
 */
final readonly class ProviderManifest
{
    /**
     * Creates the loaded manifest of a provider.
     *
     * @param list<FileMapping> $mappings File mappings the provider ships.
     * @param list<non-empty-string> $extends Package names of the providers applied before this one.
     * @param list<string> $remove Destination paths or glob patterns taken away from the earlier providers.
     * @param array<string, array<array-key, mixed>> $composer Contributions to the root `composer.json` by section.
     */
    public function __construct(
        public array $mappings,
        public array $extends = [],
        public array $remove = [],
        public array $composer = [],
    ) {}
}
