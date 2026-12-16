<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Scaffold\Config\ProjectContext;
use PHPForge\Scaffold\Manifest\{ManifestLoader, ProviderManifest};
use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use stdClass;
use Throwable;

use function array_filter;
use function array_key_exists;
use function array_search;
use function get_object_vars;

/**
 * Reads what the allowed providers contribute to the root `composer.json`, so `add` and `remove` keep shared entries.
 */
final class ProviderContributions
{
    /**
     * Returns the packages `$after` requires with another constraint than `$before` in the same section.
     *
     * @param mixed $before Decoded `composer.json` before the change.
     * @param mixed $after Decoded `composer.json` after the change.
     *
     * @return list<string> Package names, `require` before `require-dev`, in the order of `$after`.
     */
    public static function changed(mixed $before, mixed $after): array
    {
        $names = [];

        foreach (['require', 'require-dev'] as $section) {
            $held = JsonMergeStrategy::at($before, $section);
            $next = JsonMergeStrategy::at($after, $section);

            $own = $held instanceof stdClass ? get_object_vars($held) : [];

            foreach ($next instanceof stdClass ? get_object_vars($next) : [] as $name => $constraint) {
                if (
                    array_key_exists($name, $own)
                    && JsonMergeStrategy::signature($own[$name]) !== JsonMergeStrategy::signature($constraint)
                ) {
                    $names[] = (string) $name;
                }
            }
        }

        return $names;
    }

    /**
     * Returns what the provider contributes to the root `composer.json`.
     *
     * @param ManifestLoader $loader Loader of the provider files.
     * @param array{ProviderManifest, string, list<string>}|null $provider Manifest, root and layers, or `null`.
     *
     * @return stdClass|null Contributions by section, `null` when the manifest did not load or cannot be read again.
     */
    public static function contributed(ManifestLoader $loader, array|null $provider): stdClass|null
    {
        try {
            return $provider === null ? null : $loader->contributions(...$provider);
        } catch (Throwable) {
            // A provider file with a number that cannot be read exactly contributes nothing comparable.
            return null;
        }
    }

    /**
     * Returns the manifest and root of every allowed and installed provider that loads.
     *
     * @param ProjectContext $context Project whose providers are loaded.
     * @param ManifestLoader $loader Loader of the provider manifests.
     *
     * @return array<string, array{ProviderManifest, string, list<string>}> Manifest, root and layers by provider name.
     */
    public static function manifests(ProjectContext $context, ManifestLoader $loader): array
    {
        // The paths recorded in the lock find a provider when the installed packages are unknown.
        $recorded = (new LockFile($context->projectRoot))->read()['providers'];

        $manifests = [];

        foreach ($context->providers($recorded)['providers'] as $name => $provider) {
            $root = (string) $provider->installPath;

            try {
                $layers = $context
                    ->config
                    ->layers($name);

                $manifests[$name] = [
                    $loader->manifestFromPath($name, $root, $layers),
                    $root,
                    $layers,
                ];
            } catch (Throwable) {
                // A provider that cannot be read contributes nothing known.
            }
        }

        return $manifests;
    }

    /**
     * Returns the Composer plugins `$after` allows and `$before` does not.
     *
     * @param mixed $before Decoded `composer.json` before the change.
     * @param mixed $after Decoded `composer.json` after the change.
     *
     * @return list<string> Plugin names in the order of `config.allow-plugins` in `$after`.
     */
    public static function plugins(mixed $before, mixed $after): array
    {
        $allowed = JsonMergeStrategy::at($after, 'config', 'allow-plugins');
        $held = JsonMergeStrategy::at($before, 'config', 'allow-plugins');

        $own = $held instanceof stdClass ? get_object_vars($held) : [];

        $plugins = [];

        foreach ($allowed instanceof stdClass ? get_object_vars($allowed) : [] as $plugin => $value) {
            if ($value === true && ($own[$plugin] ?? null) !== true) {
                $plugins[] = (string) $plugin;
            }
        }

        return $plugins;
    }

    /**
     * Returns the contributions of `$remaining`, or the name of the first provider that cannot be read.
     *
     * @param array<string, stdClass|null> $remaining Contributions by provider name, from {@see self::remaining()}.
     *
     * @return array<string, stdClass>|string Contributions by provider name, or the name of an unreadable provider.
     */
    public static function readable(array $remaining): array|string
    {
        $unreadable = array_search(null, $remaining, true);

        // No value is `null` here, and an object is never falsy, so the filter keeps every one.
        return $unreadable === false ? array_filter($remaining) : $unreadable;
    }

    /**
     * Returns what every other allowed provider contributes.
     *
     * @param ProjectContext $context Project whose providers are read.
     * @param ManifestLoader $loader Loader of the provider files.
     * @param array<string, array{ProviderManifest, string, list<string>}> $manifests Manifest, root and layers by name.
     * @param string $package Composer package name of the provider whose contributions are left out.
     *
     * @return array<string, stdClass|null> Contributions by provider name, `null` for one not installed or unreadable.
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
