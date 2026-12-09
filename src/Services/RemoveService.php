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

use function array_diff;
use function array_filter;
use function array_unique;
use function array_values;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;

/**
 * Removes a provider from a project: takes it out of `extra.scaffold.allowed-packages` and syncs, so its files change
 * owner or become orphans. What `add` wrote for it into the root `composer.json` is taken back when the project has
 * not changed it and no other provider contributes it; what stays is named, and so are the packages it no longer
 * requires: uninstalling them is left to Composer. The plan is shown first and applied with `--yes`.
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
     * @throws RuntimeException when `composer.json` or the lock cannot be read or written.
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

        $lock = new LockFile($context->projectRoot);

        $record = ContributionRecord::fromLock($lock->composer());

        $required = self::required($document);

        $named = [];

        // The project configuration read the package from the list, so the document is an object.
        if ($document instanceof stdClass) {
            $named = [
                ...$record->takeBack($package, $document, self::remaining($context, $loader, $manifests, $package)),
                ...$record->held($document, self::contributed($loader, $manifests[$package] ?? null)),
            ];
        }

        foreach (array_unique($named) as $path) {
            $out->writeStdout(
                Message::REMOVE_CONTRIBUTION_LEFT->getMessage($path, $package),
            );
        }

        // A requirement taken back leaves its package installed until Composer updates it; a lock refresh does not.
        $released = array_diff($required, self::required($document));

        $proposed = JsonMergeStrategy::encodeLike($document, $root->content);

        // The entries taken back, and the ones of the provider that stay in the project, leave the record. A write the
        // lock cannot follow is undone, or the provider would be unlisted with its entries still recorded and unsynced.
        $commit = $lock->composer() === null
            ? null
            : static function () use ($lock, $record): void {
                $lock->write([...$lock->read(), 'composer' => $record->toLock()]);
            };

        if (!$root->propose($proposed, $confirmed, $out, $decorated, $released !== [], $commit)) {
            return ExitCode::Ok->value;
        }

        $exitCode = (new SyncService())->run($root->contextAfterWrite($context), $out);

        if ($released !== []) {
            $out->writeStderr(
                Message::REMOVE_REQUIREMENTS_RELEASED->getMessage(implode(', ', $released), implode(' ', $released)),
            );
        }

        return $exitCode;
    }

    /**
     * Returns what the provider contributes to the root `composer.json`.
     *
     * @param ManifestLoader $loader Loader of the provider files.
     * @param array{ProviderManifest, string, string|null}|null $provider Manifest and root of the provider, or `null` when its
     * manifest did not load.
     *
     * @return stdClass|null Contributions keyed by section; `null` when the manifest did not load or cannot be read
     * again.
     */
    private static function contributed(ManifestLoader $loader, array|null $provider): stdClass|null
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
     * Returns what every other provider the project allows contributes, so the entries they need stay.
     *
     * @param ProjectContext $context Project the provider is removed from.
     * @param ManifestLoader $loader Loader of the provider files.
     * @param array<string, array{ProviderManifest, string, string|null}> $manifests Manifest and root of each provider
     * that loads, keyed by its name.
     * @param string $package Composer package name of the provider that is removed.
     *
     * @return array<string, stdClass|null> Contributions keyed by provider name, in `allowed-packages` order; `null`
     * for a provider that is not installed or cannot be read.
     */
    private static function remaining(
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

    /**
     * Returns the packages the document requires.
     *
     * @param mixed $document Decoded `composer.json`.
     *
     * @return list<string> Package names of `require`, then of `require-dev`.
     */
    private static function required(mixed $document): array
    {
        $names = [];

        foreach (['require', 'require-dev'] as $section) {
            $requirements = JsonMergeStrategy::at($document, $section);

            foreach ($requirements instanceof stdClass ? get_object_vars($requirements) : [] as $name => $_) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }
}
