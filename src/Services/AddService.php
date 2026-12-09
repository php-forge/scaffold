<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Scaffold\Config\ProjectContext;
use PHPForge\Scaffold\Console\{ExitCode, Message, OutputWriter};
use PHPForge\Scaffold\Exception\Message as ExceptionMessage;
use PHPForge\Scaffold\Manifest\{ManifestExpander, ManifestLoader, ManifestSchema};
use PHPForge\Scaffold\Merge\{JsonMergeStrategy, MergeResult};
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use RuntimeException;
use stdClass;
use Throwable;

use function array_key_exists;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function json_decode;
use function json_encode;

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
     * @param string $layer Layer of the provider to take, recorded in `extra.scaffold.layer`; an empty string keeps
     * the layer the project already selects, or none.
     *
     * @throws RuntimeException when `composer.json` cannot be read, merged or written, or the lock cannot be read or
     * written.
     *
     * @return int `1` when the package is not installed, is already added with another layer, is not a provider, has
     * an invalid manifest or no such layer, extends a
     * provider that is not allowed, cannot be listed, or the sync fails; `0` otherwise, also for a plan.
     */
    public function run(
        ProjectContext $context,
        OutputWriter $out,
        string $package,
        bool $confirmed = false,
        bool $decorated = false,
        string $layer = '',
    ): int {
        if (!$context->isInstalled($package)) {
            $out->writeStderr(
                Message::ADD_NOT_INSTALLED->getMessage($package, $package),
            );

            return ExitCode::Error->value;
        }

        $selected = $context->config->layer($package);

        // One layer of a provider at a time: taking another one means removing the provider first, which shows what
        // the old layer leaves behind. A selection left behind for a provider that is not allowed is in use by nothing,
        // and `remove` refuses a provider that is not allowed, so it gives way to the layer asked for.
        if ($layer !== '' && $selected !== null && $selected !== $layer && $context->config->isAllowed($package)) {
            $out->writeStderr(
                Message::ADD_LAYER_TAKEN->getMessage($package, $selected, $package, $layer),
            );

            return ExitCode::Error->value;
        }

        $layer = $layer === '' ? $selected : $layer;

        try {
            $loader = new ManifestLoader(new ManifestSchema(), new ManifestExpander());

            $providerRoot = $context->providerRoot($package)['root'];
            $manifest = $loader->manifestFromPath($package, $providerRoot, $layer);
            $theirs = $loader->contributions($manifest, $providerRoot, $layer);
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

        // The layer is written, not merged: a merge keeps what the project holds, and an empty or malformed selection
        // there selects nothing, so it must not survive an explicit choice.
        if (
            $layer !== null
            && $scaffold instanceof stdClass
            // a selection that is already the layer asked for is left as it is written, formatting included.
            && JsonMergeStrategy::at($scaffold, 'layer', $package) !== $layer
        ) {
            $layers = JsonMergeStrategy::at($scaffold, 'layer');

            $layers = $layers instanceof stdClass ? $layers : new stdClass();

            $layers->{$package} = $layer;
            $scaffold->layer = $layers;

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
        $record->record($package, $ours, $theirs);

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

        $exitCode = (new SyncService())->run($root->contextAfterWrite($context), $out);

        // `add` never runs Composer, so the packages it has just required are not installed yet.
        if ($required !== []) {
            $out->writeStdout(
                Message::ADD_REQUIREMENTS_ADDED->getMessage(implode(', ', $required)),
            );
        }

        return $exitCode;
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
}
