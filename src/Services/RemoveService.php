<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Scaffold\Config\ProjectContext;
use PHPForge\Scaffold\Console\{ExitCode, Message, OutputWriter};
use PHPForge\Scaffold\Manifest\{ManifestExpander, ManifestLoader, ManifestSchema, ProviderManifest};
use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use RuntimeException;
use stdClass;
use Throwable;

use function array_filter;
use function array_intersect;
use function array_key_exists;
use function array_map;
use function array_values;
use function get_object_vars;
use function in_array;
use function is_array;
use function json_encode;

/**
 * Removes a provider from a project: takes it out of `extra.scaffold.allowed-packages` and syncs, so its files change
 * owner or become orphans. What it contributed to the root `composer.json` is reported, never edited. The plan is
 * shown first and applied with `--yes`.
 */
final class RemoveService
{
    /**
     * Shows what removing `$package` changes in the root `composer.json`, and with `$confirmed` writes it and syncs
     * the project.
     *
     * @param ProjectContext $context Project the provider is removed from.
     * @param OutputWriter $out Output sink.
     * @param string $package Composer package name of the provider.
     * @param bool $confirmed Whether to write `composer.json` and sync; `false` only shows the plan.
     * @param bool $decorated Whether to wrap the diff lines in ANSI color escape codes.
     *
     * @throws RuntimeException when `composer.json` cannot be read or written, or the lock cannot be read.
     *
     * @return int `1` when the package is not allowed, another allowed provider extends it, or the sync fails; `0`
     * otherwise, also for a plan.
     */
    public function run(
        ProjectContext $context,
        OutputWriter $out,
        string $package,
        bool $confirmed = false,
        bool $decorated = false,
    ): int {
        if (!$context->config->isAllowed($package)) {
            $out->writeStderr(
                Message::REMOVE_NOT_ALLOWED->getMessage($package),
            );

            return ExitCode::Error->value;
        }

        $loader = new ManifestLoader(new ManifestSchema(), new ManifestExpander());

        $manifests = self::manifests($context, $loader);

        foreach ($manifests as $name => [$manifest]) {
            if ($name !== $package && in_array($package, $manifest->extends, true)) {
                $out->writeStderr(
                    Message::REMOVE_EXTENDED->getMessage($package, $name, $name),
                );

                return ExitCode::Error->value;
            }
        }

        $root = RootManifest::read($context->projectRoot);

        $document = $root->decode();

        $scaffold = JsonMergeStrategy::at($document, 'extra', 'scaffold');
        $allowed = JsonMergeStrategy::at($scaffold, 'allowed-packages');

        // The project configuration read the package from this list, so the object and the list exist.
        if ($scaffold instanceof stdClass && is_array($allowed)) {
            $scaffold->{'allowed-packages'} = array_values(
                array_filter($allowed, static fn(mixed $name): bool => $name !== $package),
            );
        }

        $layers = JsonMergeStrategy::at($scaffold, 'layer');

        // The layer the project took of the provider goes with it, and so does a selection left empty.
        if ($scaffold instanceof stdClass && $layers instanceof stdClass) {
            unset($layers->{$package});

            if ((array) $layers === []) {
                unset($scaffold->layer);
            }
        }

        foreach (self::present($document, self::contributed($loader, $manifests[$package] ?? null), '') as $path) {
            $out->writeStdout(
                Message::REMOVE_CONTRIBUTION_LEFT->getMessage($path, $package),
            );
        }

        if (!$root->propose(JsonMergeStrategy::encodeLike($document, $root->content), $confirmed, $out, $decorated)) {
            return ExitCode::Ok->value;
        }

        return (new SyncService())->run($root->contextAfterWrite($context), $out);
    }

    /**
     * Returns what the provider contributes to the root `composer.json`, or nothing when its files cannot be read.
     *
     * @param ManifestLoader $loader Loader of the provider files.
     * @param array{ProviderManifest, string, string|null}|null $provider Manifest and root of the provider, or `null` when its
     * manifest did not load.
     *
     * @return stdClass Contributions keyed by section; empty when the manifest did not load or cannot be read again.
     */
    private static function contributed(ManifestLoader $loader, array|null $provider): stdClass
    {
        try {
            return $provider === null ? new stdClass() : $loader->contributions(...$provider);
        } catch (Throwable) {
            // A provider file with a number that cannot be read exactly contributes nothing that can be compared.
            return new stdClass();
        }
    }

    /**
     * Returns the manifest and the root of every allowed and installed provider that loads; one that does not load is
     * left out.
     *
     * @param ProjectContext $context Project whose providers are loaded.
     * @param ManifestLoader $loader Loader of the provider manifests.
     *
     * @return array<string, array{ProviderManifest, string, string|null}> Manifest and root of each provider, keyed by its name.
     */
    private static function manifests(ProjectContext $context, ManifestLoader $loader): array
    {
        // The paths recorded in the lock find a provider when the installed packages are unknown.
        $recorded = (new LockFile($context->projectRoot))->read()['providers'];

        $manifests = [];

        foreach ($context->providers($recorded)['providers'] as $name => $provider) {
            $root = (string) $provider->installPath;

            try {
                $layer = $context->config->layer($name);

                $manifests[$name] = [
                    $loader->manifestFromPath($name, $root, $layer),
                    $root,
                    $layer,
                ];
            } catch (Throwable) {
                // A provider that cannot be read extends nothing that can be checked, and contributes nothing known.
            }
        }

        return $manifests;
    }

    /**
     * Returns the paths of the values the provider contributes that the project still holds: an equal value, or a
     * list with any of the contributed items.
     *
     * @param mixed $ours Decoded value of the project.
     * @param mixed $theirs Decoded value the provider contributes.
     * @param string $path Dotted path of both values; empty for the document.
     *
     * @return list<string> Dotted paths of the contributed values, in the order the provider declares them.
     */
    private static function present(mixed $ours, mixed $theirs, string $path): array
    {
        if (is_array($ours) && is_array($theirs)) {
            $own = array_map(JsonMergeStrategy::signature(...), $ours);

            // A list is reported when it holds any item the provider contributes, whatever the order of its keys.
            return array_intersect($own, array_map(JsonMergeStrategy::signature(...), $theirs)) === []
                ? []
                : [$path];
        }

        if (!$ours instanceof stdClass || !$theirs instanceof stdClass) {
            // Another value is the project's own, not the contribution.
            return $path !== '' && json_encode($ours) === json_encode($theirs) ? [$path] : [];
        }

        $own = get_object_vars($ours);

        $paths = [];

        foreach (get_object_vars($theirs) as $key => $value) {
            if (array_key_exists($key, $own)) {
                $paths = [
                    ...$paths,
                    ...self::present($own[$key], $value, $path === '' ? (string) $key : "{$path}.{$key}"),
                ];
            }
        }

        return $paths;
    }
}
