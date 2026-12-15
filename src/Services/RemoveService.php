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
use function array_diff_assoc;
use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;

/**
 * Removes a provider from a project: takes it out of `extra.scaffold.allowed-packages` and syncs, so its files change
 * owner or become orphans, and its lines leave the `append` and `prepend` files another provider ships. What `add`
 * wrote for it into the root `composer.json` is taken back when the project has not changed it and no other provider
 * contributes it; what stays is named, and so are the packages it no longer requires: uninstalling them is left to
 * Composer. With a layer, only that layer and what it contributes leave, and the provider stays. The plan is shown
 * first and applied with `--yes`.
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

        $manifests = ProviderContributions::manifests($context, $loader);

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

        $proposed = JsonMergeStrategy::encodeLike($document, $root->content);

        // The project configuration read the package from the list, so the document is an object.
        if ($document instanceof stdClass) {
            $remaining = ProviderContributions::readable(
                ProviderContributions::remaining($context, $loader, $manifests, $package),
            );

            // What a provider that cannot be read needs is unknown, so nothing is taken back until it can be.
            if (is_string($remaining)) {
                $out->writeStderr(
                    Message::CONTRIBUTIONS_PROVIDER_UNREADABLE->getMessage(
                        $package,
                        $remaining,
                        $package,
                        Message::arguments($remaining),
                    ),
                );

                return ExitCode::Error->value;
            }

            if ($dropped === null) {
                $named = [
                    ...$record->takeBack($package, $document, $remaining),
                    ...$record->held($document, ProviderContributions::contributed($loader, $manifests[$package] ?? null)),
                ];

                $proposed = JsonMergeStrategy::encodeLike($document, $root->content);
            } else {
                // What the layer contributes and the project holds unrecorded is named before the record changes.
                $held = $record->held($document, $dropped['contributions']);

                // The provider is taken back and merged again with the layers that stay, as a fresh `add` of them.
                [$proposed, $changed] = $record->reapply(
                    $package,
                    $document,
                    $root->content,
                    $dropped['kept'],
                    $dropped['parts'],
                    $remaining,
                );

                $named = [
                    ...$held,
                    ...$changed,
                ];
            }
        }

        foreach ($named as $path) {
            $out->writeStdout(
                Message::REMOVE_CONTRIBUTION_LEFT->getMessage($path, $package),
            );
        }

        $before = $root->decode();
        $after = json_decode($proposed);

        // A plugin the layers that stay turn on again is named, as `add` names it.
        foreach (ProviderContributions::plugins($before, $after) as $plugin) {
            $out->writeStdout(
                Message::ADD_PLUGIN->getMessage($package, $plugin),
            );
        }

        $requires = self::required($after);

        // A requirement taken back leaves its package installed until Composer updates it; a lock refresh does not.
        $released = array_keys(array_diff_key($required, $requires));

        // A provider the change would break is reported as a sync would report it, and nothing is written.
        [$current, $next] = $root->states($context, $proposed);

        $broken = RootManifest::breaks($current, $next, $package);

        if ($broken !== null) {
            $out->writeStderr(
                $broken,
            );

            return ExitCode::Error->value;
        }

        // The lines the provider, or the dropped layer, added to `append` and `prepend` files that stay go.
        $files = ProviderLines::changes($current, $next, $package, $context->projectRoot);

        // The entries taken back, and the ones of the provider that stay in the project, leave the record. A write the
        // lock cannot follow is undone, or the provider would be unlisted with its entries still recorded and unsynced.
        $recorded = $record->toLock();

        $commit = RootManifest::recorder($lock, $recorded, $files);

        $changed = ProviderContributions::changed($before, $after);

        $updates = $released !== [] || array_diff_assoc($requires, $required) !== [];

        if (!$root->propose($proposed, $confirmed, $out, $decorated, $updates, $commit, $files)) {
            return ExitCode::Ok->value;
        }

        $exitCode = (new SyncService())->run(
            $root->contextAfterWrite($context),
            $out,
        );

        if ($released !== []) {
            $out->writeStderr(
                Message::REMOVE_REQUIREMENTS_RELEASED->getMessage(implode(', ', $released), Message::arguments(...$released)),
            );
        }

        if ($changed !== []) {
            $out->writeStderr(
                Message::ROOT_REQUIREMENTS_CHANGED->getMessage(implode(', ', $changed), Message::arguments(...$changed)),
            );
        }

        return $exitCode;
    }

    /**
     * Returns what dropping one layer of the provider leaves, or why it cannot be dropped.
     *
     * @param ProjectContext $context Project the layer is dropped from.
     * @param ManifestLoader $loader Loader of the provider files.
     * @param string $package Composer package name of the provider.
     * @param string $layer Layer to drop.
     *
     * @return array{
     *   keep: list<string>,
     *   contributions: stdClass,
     *   kept: stdClass,
     *   parts: array<array-key, stdClass>,
     * }|string The layers the project keeps, in declaration order, what the layer contributes to the root
     * `composer.json`, what the provider contributes with the layers that are kept, and that split as `add` records it;
     * or the error that stops the removal.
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
                return Message::REMOVE_LAYER_LAST->getMessage($package, $layer, Message::arguments($package));
            }

            $groups = array_map($catalog->group(...), $keep);

            foreach ($keep as $other) {
                foreach ($catalog->requires[$other] ?? [] as $group) {
                    if (!in_array($group, $groups, true)) {
                        return Message::REMOVE_LAYER_REQUIRED->getMessage(
                            $other,
                            $group,
                            Message::arguments($package),
                            Message::arguments($other),
                        );
                    }
                }
            }

            // Only the selection that stays must load: the one in place may be what the drop repairs, such as two
            // layers that ship one file, so what the layer contributes is read without expanding it.
            $next = $loader->manifestFromPath($package, $root, $keep);

            $kept = $loader->contributions($next, $root, $keep);

            return [
                'keep' => $keep,
                'contributions' => $loader->parts($next, $root, $selected)[$layer] ?? new stdClass(),
                'kept' => $kept,
                // Recorded as `add` records the layers that stay: each one for itself when there are several.
                'parts' => count($keep) > 1 ? $loader->parts($next, $root, $keep) : ['' => $kept],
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
                return Message::REMOVE_EXTENDED->getMessage($package, $name, Message::arguments($name));
            }
        }

        return null;
    }

    /**
     * Returns the packages the document requires, with the constraint of each.
     *
     * @param mixed $document Decoded `composer.json`.
     *
     * @return array<string, string> Signature of the constraint, keyed by package name, `require` first.
     */
    private static function required(mixed $document): array
    {
        $names = [];

        foreach (['require', 'require-dev'] as $section) {
            $requirements = JsonMergeStrategy::at($document, $section);

            foreach ($requirements instanceof stdClass ? get_object_vars($requirements) : [] as $name => $constraint) {
                $names[(string) $name] = JsonMergeStrategy::signature($constraint);
            }
        }

        return $names;
    }
}
