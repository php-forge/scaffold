<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Scaffold\Config\ProjectContext;
use PHPForge\Scaffold\Console\{ExitCode, Message, OutputWriter};
use PHPForge\Scaffold\Exception\Message as ExceptionMessage;
use PHPForge\Scaffold\Manifest\{ManifestExpander, ManifestLoader, ManifestSchema, ProviderLayers};
use PHPForge\Scaffold\Merge\{JsonMergeStrategy, MergeResult};
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use RuntimeException;
use stdClass;
use Throwable;

use function array_diff;
use function array_filter;
use function array_key_exists;
use function array_map;
use function count;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function sort;

/**
 * Adds an installed provider to a project: lists it in `extra.scaffold.allowed-packages`, merges what its manifest
 * contributes to the root `composer.json`, and scaffolds its files. The plan is shown first and applied with `--yes`.
 * Packages the provider requires are written to `composer.json` and named; installing them is left to Composer. What
 * the merge writes is recorded in `scaffold-lock.json`, so `remove` can take it back.
 */
final class AddService
{
    /**
     * Sections of the root `composer.json` that require packages, each with the other one.
     */
    private const array REQUIREMENTS = [
        'require' => 'require-dev',
        'require-dev' => 'require',
    ];

    /**
     * Shows what adding `$package` changes in the root `composer.json`, and with `$confirmed` writes it and syncs the
     * project.
     *
     * @param ProjectContext $context Project the provider is added to.
     * @param OutputWriter $out Output sink.
     * @param string $package Composer package name of the provider.
     * @param bool $confirmed Whether to write `composer.json` and sync; `false` only shows the plan.
     * @param bool $decorated Whether to wrap the diff lines in ANSI color escape codes.
     * @param list<string> $layers Layers of the provider to take, added to the ones the project already selects and
     * recorded in `extra.scaffold.layer`; empty names are ignored, and none keeps the selection of the project.
     *
     * @throws RuntimeException when `composer.json` cannot be read, merged or written, or the lock cannot be read or
     * written.
     *
     * @return int `1` when the package is not installed, the project already takes another layer of the group of a
     * layer asked for, the package is not a provider, has an invalid manifest, no such layer or a selection it cannot
     * honour, extends a provider that is not allowed, cannot be listed, or the sync fails; `0` otherwise, also for a
     * plan.
     */
    public function run(
        ProjectContext $context,
        OutputWriter $out,
        string $package,
        bool $confirmed = false,
        bool $decorated = false,
        array $layers = [],
    ): int {
        if (!$context->isInstalled($package)) {
            $out->writeStderr(
                Message::ADD_NOT_INSTALLED->getMessage($package, $package),
            );

            return ExitCode::Error->value;
        }

        $layers = array_filter($layers, static fn(string $layer): bool => $layer !== '');
        $selected = $context->config->layers($package);

        // A selection left behind for a provider that is not allowed is in use by nothing, and `remove` refuses a
        // provider that is not allowed, so it gives way to the layers asked for.
        $allowed = $context->config->isAllowed($package);

        $loader = new ManifestLoader(new ManifestSchema(), new ManifestExpander());

        try {
            $providerRoot = $context->providerRoot($package)['root'];
            $catalog = $loader->layersFromPath($package, $providerRoot);
        } catch (Throwable $e) {
            $out->writeStderr(
                ExceptionMessage::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage($package, $e->getMessage()),
            );

            return ExitCode::Error->value;
        }

        // One layer of a group at a time: taking another one means dropping the one the project takes first, which
        // shows what the old layer leaves behind.
        $taken = self::taken($package, $catalog, $allowed ? $selected : [], $layers);

        if ($taken !== null) {
            $out->writeStderr(
                $taken,
            );

            return ExitCode::Error->value;
        }

        $selection = $catalog->order($layers === [] ? $selected : [...($allowed ? $selected : []), ...$layers]);

        try {
            $manifest = $loader->manifestFromPath($package, $providerRoot, $selection);
            $theirs = $loader->contributions($manifest, $providerRoot, $selection);

            // With several layers, what each one contributes is recorded for it, so dropping it takes back only that.
            $parts = count($selection) > 1 ? $loader->parts($manifest, $providerRoot, $selection) : ['' => $theirs];
        } catch (Throwable $e) {
            $out->writeStderr(
                ExceptionMessage::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage($package, $e->getMessage()),
            );

            return ExitCode::Error->value;
        }

        if ($manifest->mappings === [] && $manifest->remove === [] && $manifest->composer === []) {
            $out->writeStderr(
                Message::ADD_NOT_A_PROVIDER->getMessage($package),
            );

            return ExitCode::Error->value;
        }

        foreach ($manifest->extends as $base) {
            if ($base !== $package && !$context->config->isAllowed($base)) {
                $out->writeStderr(
                    Message::ADD_EXTENDS_NOT_ALLOWED->getMessage($package, $base, $base),
                );

                return ExitCode::Error->value;
            }
        }

        $root = RootManifest::read($context->projectRoot);

        $ours = $root->decode();

        $lock = new LockFile($context->projectRoot);

        // Read before `composer.json` is written, so a lock that cannot be read stops the add first.
        $record = ContributionRecord::fromLock($lock->composer());

        // A package is required once: the section the project chose for it stays, and the provider's is left out.
        $elsewhere = self::elsewhere($ours, $theirs);

        $strategy = new JsonMergeStrategy();

        $contributed = $strategy->merge(JsonMergeStrategy::encodeLike($theirs, ''), $root->content);

        // The package is one more list item, so the merge that adds the contributions also lists the provider.
        $listed = $strategy->merge(
            (string) json_encode(['extra' => ['scaffold' => ['allowed-packages' => [$package]]]]),
            $contributed->content,
        );

        $content = $listed->content;

        $document = json_decode($content);

        $scaffold = JsonMergeStrategy::at($document, 'extra', 'scaffold');

        // The selection is written, not merged: a merge keeps what the project holds, and an empty or malformed
        // selection there selects nothing, so it must not survive an explicit choice.
        if (
            $selection !== []
            && $scaffold instanceof stdClass
            // a selection of these very layers is left as it is written, order and formatting included.
            && !self::selects(JsonMergeStrategy::at($scaffold, 'layer', $package), $selection)
        ) {
            $written = JsonMergeStrategy::at($scaffold, 'layer');

            $written = $written instanceof stdClass ? $written : new stdClass();

            // One layer is written as its name, several as a list.
            $written->{$package} = count($selection) === 1 ? $selection[0] : $selection;

            $scaffold->layer = $written;

            $content = JsonMergeStrategy::encodeLike($document, $content);
        }

        $proposed = new MergeResult($content, $content !== $root->content);

        if (!self::lists(json_decode($proposed->content), $package)) {
            $out->writeStderr(
                Message::ADD_ALLOWED_NOT_LIST->getMessage($package),
            );

            return ExitCode::Error->value;
        }

        if (!$proposed->changed) {
            $out->writeStdout(
                Message::ADD_NOTHING_TO_ADD->getMessage($package),
            );

            return ExitCode::Ok->value;
        }

        foreach ($elsewhere as [$name, $held, $asked]) {
            $out->writeStdout(
                Message::ADD_REQUIREMENT_ELSEWHERE->getMessage($name, $held, $package, $asked),
            );
        }

        foreach (self::plugins($ours, $theirs) as $plugin) {
            $out->writeStdout(
                Message::ADD_PLUGIN->getMessage($package, $plugin),
            );
        }

        foreach (self::kept($ours, $theirs, '') as $path) {
            $out->writeStdout(
                Message::ADD_VALUE_KEPT->getMessage($path, $package),
            );
        }

        $required = self::required($ours, $document);

        // What the merge writes is recorded, so `remove` can take back what the project leaves unchanged; a write the
        // lock cannot record is undone, or a later `add` would find nothing to add and the record would stay lost.
        foreach ($parts as $layer => $part) {
            self::elsewhere($ours, $part);

            $record->record($layer === '' ? $package : ContributionRecord::owner($package, $layer), $ours, $part);
        }

        $recorded = $record->toLock();

        $commit = $recorded === null
            ? null
            : static function () use ($lock, $recorded): void {
                $lock->write(
                    [
                        ...$lock->read(),
                        'composer' => $recorded,
                    ],
                );
            };

        if (!$root->propose($proposed->content, $confirmed, $out, $decorated, $required !== [], $commit)) {
            return ExitCode::Ok->value;
        }

        $exitCode = (new SyncService())
            ->run($root
            ->contextAfterWrite($context), $out);

        // `add` never runs Composer, so the packages it has just required are not installed yet.
        if ($required !== []) {
            $out->writeStdout(
                Message::ADD_REQUIREMENTS_ADDED->getMessage(implode(', ', $required)),
            );
        }

        return $exitCode;
    }

    /**
     * Returns whether `remove --layer` can leave the project with `$keep`, by the rules it checks.
     *
     * @param ProviderLayers $catalog Layers of the provider.
     * @param list<string> $keep Layers the project would keep.
     *
     * @return bool `false` when no layer is kept of a provider that ships files only through its layers, or a kept
     * layer requires a group of which no layer is kept; `true` otherwise.
     */
    private static function droppable(ProviderLayers $catalog, array $keep): bool
    {
        if ($keep === []) {
            return !$catalog->required;
        }

        $groups = array_map($catalog->group(...), $keep);

        foreach ($keep as $layer) {
            foreach ($catalog->requires[$layer] ?? [] as $group) {
                if (!in_array($group, $groups, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Takes out of the contributions every package the project already requires in the other section, and a section
     * left empty by that.
     *
     * @param mixed $ours Decoded `composer.json` of the project.
     * @param stdClass $theirs Decoded contributions of the provider; changed in place.
     *
     * @return list<array{string, string, string}> Package name, section of the project that holds it and section the
     * provider asks for, in the order the provider declares them.
     */
    private static function elsewhere(mixed $ours, stdClass $theirs): array
    {
        $found = [];

        foreach (self::REQUIREMENTS as $section => $other) {
            $asked = JsonMergeStrategy::at($theirs, $section);
            $held = JsonMergeStrategy::at($ours, $other);

            if (!$asked instanceof stdClass || !$held instanceof stdClass) {
                continue;
            }

            $own = get_object_vars($held);

            foreach (get_object_vars($asked) as $name => $_) {
                if (array_key_exists($name, $own)) {
                    $found[] = [(string) $name, $other, $section];

                    unset($asked->{$name});
                }
            }

            if (get_object_vars($asked) === []) {
                unset($theirs->{$section});
            }
        }

        return $found;
    }

    /**
     * Returns the paths where the project already holds a value other than the one the provider contributes, so the
     * project value stays.
     *
     * @param mixed $ours Decoded value of the project.
     * @param mixed $theirs Decoded value the provider contributes.
     * @param string $path Dotted path of both values; empty for the document.
     *
     * @return list<string> Dotted paths, in the order the provider declares them.
     */
    private static function kept(mixed $ours, mixed $theirs, string $path): array
    {
        if ($ours instanceof stdClass && $theirs instanceof stdClass) {
            $own = get_object_vars($ours);
            $paths = [];

            foreach (get_object_vars($theirs) as $key => $value) {
                if (array_key_exists($key, $own)) {
                    $paths = [
                        ...$paths,
                        ...self::kept($own[$key], $value, $path === '' ? (string) $key : "{$path}.{$key}"),
                    ];
                }
            }

            return $paths;
        }

        // Two lists are merged, so nothing of the provider is left out.
        if (is_array($ours) && is_array($theirs)) {
            return [];
        }

        return json_encode($ours) === json_encode($theirs) ? [] : [$path];
    }

    /**
     * Returns whether `extra.scaffold.allowed-packages` of the decoded document is a list that holds `$package`.
     *
     * @param mixed $document Decoded `composer.json`.
     * @param string $package Composer package name of the provider.
     *
     * @return bool `true` when the provider is listed, `false` otherwise.
     */
    private static function lists(mixed $document, string $package): bool
    {
        $allowed = JsonMergeStrategy::at($document, 'extra', 'scaffold', 'allowed-packages');

        return is_array($allowed) && in_array($package, $allowed, true);
    }

    /**
     * Returns the Composer plugins the provider asks to allow that the project does not list yet.
     *
     * @param mixed $ours Decoded `composer.json` of the project.
     * @param mixed $theirs Decoded contributions of the provider.
     *
     * @return list<string> Plugin package names or patterns, in the order the provider declares them.
     */
    private static function plugins(mixed $ours, mixed $theirs): array
    {
        $asked = JsonMergeStrategy::at($theirs, 'config', 'allow-plugins');
        $listed = JsonMergeStrategy::at($ours, 'config', 'allow-plugins') ?? new stdClass();

        if (!$asked instanceof stdClass || !$listed instanceof stdClass) {
            return [];
        }

        $plugins = [];

        foreach (get_object_vars($asked) as $plugin => $allowed) {
            if ($allowed === true && !array_key_exists($plugin, get_object_vars($listed))) {
                $plugins[] = (string) $plugin;
            }
        }

        return $plugins;
    }

    /**
     * Returns the packages the proposed document requires that the project did not require in the same section.
     *
     * @param mixed $ours Decoded `composer.json` of the project.
     * @param mixed $proposed Decoded `composer.json` with the contributions of the provider.
     *
     * @return list<string> Package names, `require` before `require-dev`, in the order of the document.
     */
    private static function required(mixed $ours, mixed $proposed): array
    {
        $names = [];

        foreach (self::REQUIREMENTS as $section => $_) {
            $next = JsonMergeStrategy::at($proposed, $section);

            if (!$next instanceof stdClass) {
                continue;
            }

            $held = JsonMergeStrategy::at($ours, $section);
            $own = $held instanceof stdClass ? get_object_vars($held) : [];

            foreach (get_object_vars($next) as $name => $_) {
                if (!array_key_exists($name, $own)) {
                    $names[] = (string) $name;
                }
            }
        }

        return $names;
    }

    /**
     * Returns whether a selection, as `extra.scaffold.layer` holds it, selects exactly `$layers`.
     *
     * @param mixed $written Decoded selection of the provider: a name, a list of names, or anything else.
     * @param list<string> $layers Layer names.
     *
     * @return bool `true` when the selection names the same layers, in any order; `false` otherwise.
     */
    private static function selects(mixed $written, array $layers): bool
    {
        $names = is_string($written) ? [$written] : $written;

        if (!is_array($names)) {
            return false;
        }

        sort($names);
        sort($layers);

        return $names === $layers;
    }

    /**
     * Returns the error for the first layer asked for whose group the project already takes with another layer.
     *
     * The command it names is one that succeeds: `remove --layer` when the layer the project takes can be dropped
     * alone, and otherwise the removal of the provider followed by one `add` of the whole selection the project asks
     * for.
     *
     * @param string $package Composer package name of the provider.
     * @param ProviderLayers $catalog Layers of the provider.
     * @param list<string> $selected Layers the project selects of the provider.
     * @param array<string> $layers Layers asked for.
     *
     * @return string|null Error that names the layer the project takes and the commands that replace it, or `null`
     * when every layer asked for is in a group the project does not take otherwise.
     */
    private static function taken(string $package, ProviderLayers $catalog, array $selected, array $layers): string|null
    {
        foreach ($layers as $layer) {
            $group = $catalog->group($layer);

            foreach ($selected as $taken) {
                if ($taken === $layer || $catalog->group($taken) !== $group) {
                    continue;
                }

                if ($group === '') {
                    return Message::ADD_LAYER_TAKEN->getMessage($package, $taken, $package, $layer);
                }

                if (self::droppable($catalog, $catalog->order(array_diff($selected, [$taken])))) {
                    return Message::ADD_LAYER_GROUP_TAKEN->getMessage(
                        $package,
                        $taken,
                        $group,
                        $package,
                        $taken,
                        $layer,
                    );
                }

                // The layers asked for take the place of the ones the project takes in their groups.
                $groups = array_map($catalog->group(...), $layers);
                $kept = array_filter(
                    $selected,
                    static fn(string $other): bool => !in_array($catalog->group($other), $groups, true),
                );

                return Message::ADD_LAYER_GROUP_TAKEN_PROVIDER->getMessage(
                    $package,
                    $taken,
                    $group,
                    $package,
                    $package,
                    implode(
                        ' ',
                        array_map(
                            static fn(string $name): string => "--layer={$name}",
                            $catalog->order([...$kept, ...$layers]),
                        ),
                    ),
                    $layer,
                );
            }
        }

        return null;
    }
}
