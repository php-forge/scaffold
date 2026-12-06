<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Manifest;

/**
 * Represents the loaded manifest of one provider: the files it ships, the providers it layers on and the files it
 * takes away from them.
 */
final readonly class ProviderManifest
{
    /**
     * Creates the loaded manifest of a provider.
     *
     * @param list<FileMapping> $mappings File mappings the provider ships; empty when it declares no manifest.
     * @param list<non-empty-string> $extends Package names of the providers this provider layers on, which must be
     * applied before it.
     * @param list<string> $remove Destination paths or glob patterns this provider takes away from the
     * providers applied before it.
     * @param array<string, array<array-key, mixed>> $composer Contributions to the root `composer.json`, keyed by
     * section; only `scaffold add` applies them.
     */
    public function __construct(
        public array $mappings,
        public array $extends = [],
        public array $remove = [],
        public array $composer = [],
    ) {}
}
