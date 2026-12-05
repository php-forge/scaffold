<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Manifest;

/**
 * Represents the loaded manifest of one provider: the files it ships and the providers it layers on.
 */
final readonly class ProviderManifest
{
    /**
     * Creates the loaded manifest of a provider.
     *
     * @param list<FileMapping> $mappings File mappings the provider ships; empty when it declares no manifest.
     * @param list<non-empty-string> $extends Package names of the providers this provider layers on, which must be
     * applied before it.
     */
    public function __construct(public array $mappings, public array $extends = []) {}
}
