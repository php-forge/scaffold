<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Scaffold\Config\ProjectContext;
use PHPForge\Scaffold\Manifest\{ManifestLoader, ProviderManifest};
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use stdClass;
use Throwable;

/**
 * Reads what the providers a project allows contribute to the root `composer.json`, so `add` and `remove` keep the
 * entries another provider still needs.
 */
final class ProviderContributions
{
    /**
     * Returns what the provider contributes to the root `composer.json`.
     *
     * @param ManifestLoader $loader Loader of the provider files.
     * @param array{ProviderManifest, string, list<string>}|null $provider Manifest, root and selected layers of the
     * provider, or `null` when its manifest did not load.
     *
     * @return stdClass|null Contributions keyed by section; `null` when the manifest did not load or cannot be read
     * again.
     */
    public static function contributed(ManifestLoader $loader, array|null $provider): stdClass|null
    {
        try {
            return $provider === null ? null : $loader->contributions(...$provider);
        } catch (Throwable) {
            // A provider file with a number that cannot be read exactly contributes nothing that can be compared.
            return null;
        }
    }

    /**
     * Returns the manifest and the root of every allowed and installed provider that loads; one that does not load is
     * left out.
     *
     * @param ProjectContext $context Project whose providers are loaded.
     * @param ManifestLoader $loader Loader of the provider manifests.
     *
     * @return array<string, array{ProviderManifest, string, list<string>}> Manifest, root and selected layers of each
     * provider, keyed by its name.
     */
    public static function manifests(ProjectContext $context, ManifestLoader $loader): array
    {
        // The paths recorded in the lock find a provider when the installed packages are unknown.
        $recorded = (new LockFile($context->projectRoot))->read()['providers'];

        $manifests = [];

        foreach ($context->providers($recorded)['providers'] as $name => $provider) {
            $root = (string) $provider->installPath;

            try {
                $layers = $context->config->selection($name);

                $manifests[$name] = [
                    $loader->manifestFromPath($name, $root, $layers),
                    $root,
                    $layers,
                ];
            } catch (Throwable) {
                // A provider that cannot be read extends nothing that can be checked, and contributes nothing known.
            }
        }

        return $manifests;
    }

    /**
     * Returns what every other provider the project allows contributes, so the entries they need stay.
     *
     * @param ProjectContext $context Project whose providers are read.
     * @param ManifestLoader $loader Loader of the provider files.
     * @param array<string, array{ProviderManifest, string, list<string>}> $manifests Manifest and root of each provider
     * that loads, keyed by its name.
     * @param string $package Composer package name of the provider whose contributions are left out.
     *
     * @return array<string, stdClass|null> Contributions keyed by provider name, in `allowed-packages` order; `null`
     * for a provider that is not installed or cannot be read.
     */
    public static function remaining(
        ProjectContext $context,
        ManifestLoader $loader,
        array $manifests,
        string $package,
    ): array {
        $remaining = [];

        foreach ($context->config->allowedPackages as $name) {
            if ($name !== $package) {
                $remaining[$name] = self::contributed($loader, $manifests[$name] ?? null);
            }
        }

        return $remaining;
    }
}
