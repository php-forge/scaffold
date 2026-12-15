<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Scaffold\Config\ProjectContext;
use PHPForge\Scaffold\Console\{ExitCode, Message, OutputWriter};
use PHPForge\Scaffold\Exception\Message as ExceptionMessage;
use PHPForge\Scaffold\Manifest\{ManifestExpander, ManifestLoader, ManifestSchema, ProviderManifest};
use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use RuntimeException;
use stdClass;
use Throwable;

use function array_diff;
use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function is_string;

/**
 * Removes a provider from a project: takes it out of `extra.scaffold.allowed-packages` and syncs, so its files change
 * owner or become orphans. What `add` wrote for it into the root `composer.json` is taken back when the project has not
 * changed it and no other provider contributes it; what stays is named, and so are the packages it no longer requires:
 * uninstalling them is left to Composer. With a layer, only that layer and what it contributes leave, and the provider
 * stays. The plan is shown first and applied with `--yes`.
 */
final class RemoveService
{
    /**
     * Shows what removing `$package`, or one of its layers, changes in the root `composer.json`, and with `$confirmed`
     * writes it and syncs the project.
     *
     * @param ProjectContext $context Project the provider is removed from.
     * @param OutputWriter $out Output sink.
     * @param string $package Composer package name of the provider.
     * @param bool $confirmed Whether to write `composer.json` and sync; `false` only shows the plan.
     * @param bool $decorated Whether to wrap the diff lines in ANSI color escape codes.
     * @param string $layer Layer of the provider to drop, keeping the provider and its other layers; an empty string
     * removes the provider.
     *
     * @throws RuntimeException when `composer.json` or the lock cannot be read or written.
     *
     * @return int `1` when the package is not allowed, another allowed provider extends it, the project does not take
     * the layer, another layer it takes requires the group of the layer, the layer is the only one of a provider that
     * ships files only through its layers, the provider cannot be loaded with the layers that stay, or the sync fails;
     * `0` otherwise, also for a plan.
     */
    public function run(
        ProjectContext $context,
        OutputWriter $out,
        string $package,
        bool $confirmed = false,
        bool $decorated = false,
        string $layer = '',
    ): int {
        if (!$context->config->isAllowed($package)) {
            $out->writeStderr(
                Message::REMOVE_NOT_ALLOWED->getMessage($package),
            );

            return ExitCode::Error->value;
        }

        $loader = new ManifestLoader(new ManifestSchema(), new ManifestExpander());

        $manifests = self::manifests($context, $loader);

        // What a dropped layer leaves, or `null` when the provider goes; an error stops either.
        $dropped = $layer === ''
            ? self::extended($manifests, $package)
            : self::dropped($context, $loader, $package, $layer);

        if (is_string($dropped)) {
            $out->writeStderr(
                $dropped,
            );

            return ExitCode::Error->value;
        }

        $root = RootManifest::read($context->projectRoot);

        $document = $root->decode();

        $scaffold = JsonMergeStrategy::at($document, 'extra', 'scaffold');
        $allowed = JsonMergeStrategy::at($scaffold, 'allowed-packages');

        // The project configuration read the package from this list, so the object and the list exist.
        if ($dropped === null && $scaffold instanceof stdClass && is_array($allowed)) {
            $scaffold->{'allowed-packages'} = array_values(
                array_filter($allowed, static fn(mixed $name): bool => $name !== $package),
            );
        }

        $layers = JsonMergeStrategy::at($scaffold, 'layer');

        $keep = $dropped['keep'] ?? [];

        // The layers the project took of the provider go with it, and so does a selection left empty; a dropped layer
        // leaves the others, one written as its name and several as a list.
        if ($scaffold instanceof stdClass && $layers instanceof stdClass) {
            if ($keep === []) {
                unset($layers->{$package});
            } else {
                $layers->{$package} = count($keep) === 1 ? $keep[0] : $keep;
            }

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
            $remaining = self::remaining($context, $loader, $manifests, $package);

            $named = $dropped === null
                ? [
                    ...$record->takeBack($package, $document, $remaining),
                    ...$record->held($document, self::contributed($loader, $manifests[$package] ?? null)),
                ]
                : [
                    ...$record->takeBackLayer(
                        $package,
                        $layer,
                        $document,
                        $dropped['contributions'],
                        [
                            $package => $dropped['kept'],
                            ...$remaining,
                        ],
                    ),
                    ...$record->held($document, $dropped['contributions']),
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

        $exitCode = (new SyncService())->run(
            $root->contextAfterWrite($context),
            $out,
        );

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
     * @param array{ProviderManifest, string, list<string>}|null $provider Manifest, root and selected layers of the
     * provider, or `null` when its manifest did not load.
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
     * Returns what dropping one layer of the provider leaves, or why it cannot be dropped.
     *
     * @param ProjectContext $context Project the layer is dropped from.
     * @param ManifestLoader $loader Loader of the provider files.
     * @param string $package Composer package name of the provider.
     * @param string $layer Layer to drop.
     *
     * @return array{keep: list<string>, contributions: stdClass, kept: stdClass}|string The layers the project keeps,
     * in declaration order, what the layer contributes to the root `composer.json`, and what the provider contributes
     * with the layers that are kept; or the error that stops the removal.
     */
    private static function dropped(
        ProjectContext $context,
        ManifestLoader $loader,
        string $package,
        string $layer,
    ): array|string {
        $selected = $context->config->layers($package);

        if (!in_array($layer, $selected, true)) {
            return Message::REMOVE_LAYER_NOT_SELECTED->getMessage($layer, $package);
        }

        try {
            // The path the lock records finds the provider when the installed packages are unknown, as in `manifests()`.
            $recorded = (new LockFile($context->projectRoot))->read()['providers'][$package] ?? null;

            $root = $context->providerRoot($package, $recorded)['root'];
            $catalog = $loader->layersFromPath($package, $root);
            $keep = $catalog->order(array_diff($selected, [$layer]));

            if ($keep === [] && $catalog->required) {
                return Message::REMOVE_LAYER_LAST->getMessage($package, $layer, $package);
            }

            $groups = array_map($catalog->group(...), $keep);

            foreach ($keep as $other) {
                foreach ($catalog->requires[$other] ?? [] as $group) {
                    if (!in_array($group, $groups, true)) {
                        return Message::REMOVE_LAYER_REQUIRED->getMessage($other, $group, $package, $other);
                    }
                }
            }

            // Only the selection that stays must load: the one in place may be what the drop repairs, such as two
            // layers that ship one file, so what the layer contributes is read without expanding it.
            $next = $loader->manifestFromPath($package, $root, $keep);

            return [
                'keep' => $keep,
                'contributions' => $loader->parts($next, $root, $selected)[$layer] ?? new stdClass(),
                'kept' => $loader->contributions($next, $root, $keep),
            ];
        } catch (Throwable $e) {
            return ExceptionMessage::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage($package, $e->getMessage());
        }
    }

    /**
     * Returns the error for another allowed provider that extends the provider to remove.
     *
     * @param array<string, array{ProviderManifest, string, list<string>}> $manifests Manifest and root of each provider
     * that loads, keyed by its name.
     * @param string $package Composer package name of the provider to remove.
     *
     * @return string|null Error that names the first such provider, or `null` when none extends it.
     */
    private static function extended(array $manifests, string $package): string|null
    {
        foreach ($manifests as $name => [$manifest]) {
            if ($name !== $package && in_array($package, $manifest->extends, true)) {
                return Message::REMOVE_EXTENDED->getMessage($package, $name, $name);
            }
        }

        return null;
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
    private static function manifests(ProjectContext $context, ManifestLoader $loader): array
    {
        // The paths recorded in the lock find a provider when the installed packages are unknown.
        $recorded = (new LockFile($context->projectRoot))->read()['providers'];

        $manifests = [];

        foreach ($context->providers($recorded)['providers'] as $name => $provider) {
            $root = (string) $provider->installPath;

            try {
                $layers = $context->config->layers($name);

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
     * @param ProjectContext $context Project the provider is removed from.
     * @param ManifestLoader $loader Loader of the provider files.
     * @param array<string, array{ProviderManifest, string, list<string>}> $manifests Manifest and root of each provider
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
