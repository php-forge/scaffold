<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Manifest;

use PHPForge\Scaffold\Exception\{LayerSelectionException, Message};
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;
use stdClass;

use function array_column;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_key_first;
use function array_map;
use function array_slice;
use function count;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;

/**
 * Loads a provider manifest, inline or in the file `extra.scaffold.manifest` names, and expands it into file mappings.
 */
final readonly class ManifestLoader
{
    /**
     * Creates the loader.
     *
     * @param ManifestSchema $schema Validates the manifest.
     * @param ManifestExpander $expander Expands the validated manifest into file mappings.
     */
    public function __construct(private ManifestSchema $schema, private ManifestExpander $expander) {}

    /**
     * Returns what the provider contributes to the root `composer.json`, a selected layer winning key by key.
     *
     * @param ProviderManifest $manifest Manifest loaded from the same provider, whose `composer` sections are valid.
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects, empty for none.
     *
     * @throws LayerSelectionException when two selected layers conflict and `remove --layer` can drop one of them.
     * @throws RuntimeException when a provider file is unreadable or invalid, or two layers conflict that neither drops.
     *
     * @return stdClass Contributions keyed by section, for the sections declared with entries.
     */
    public function contributions(ProviderManifest $manifest, string $packagePath, array $layers = []): stdClass
    {
        $contributions = new stdClass();

        $split = self::split($packagePath, $layers);

        // A package one layer requires and another one requires for development would be written in both sections.
        foreach ($split['require'] ?? [] as $owner => $production) {
            foreach ($split['require-dev'] ?? [] as $other => $development) {
                /**
                 * @var stdClass $production
                 * @var stdClass $development A non-empty requirement section is an object.
                 */
                $shared = array_intersect_key(get_object_vars($production), get_object_vars($development));

                if ($owner !== '' && $other !== '' && $owner !== $other && $shared !== []) {
                    throw self::conflict(
                        Message::MANIFEST_LAYER_REQUIREMENT_CONFLICT->getMessage(
                            $owner,
                            $other,
                            (string) array_key_first($shared),
                        ),
                        $packagePath,
                        $layers,
                        "{$owner}",
                        "{$other}",
                    );
                }
            }
        }

        foreach ($split as $section => $values) {
            $layered = null;
            $seen = [];

            foreach ($values as $owner => $value) {
                if ($owner === '') {
                    continue;
                }

                // A key two layers both contribute must hold one value, whichever layer is applied last.
                foreach ($seen as $earlier => $held) {
                    $clash = self::clash($held, $value, [$section]);

                    if ($clash !== null) {
                        throw self::conflict(
                            Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage(
                                $earlier,
                                $owner,
                                implode('.', $clash),
                            ),
                            $packagePath,
                            $layers,
                            "{$earlier}",
                            "{$owner}",
                        );
                    }
                }

                $layered = $seen === [] ? $value : self::combine($layered, $value);

                $seen[$owner] = $value;
            }

            // The layers win over the provider key by key, as they do over its `modes` and `merge`.
            $base = $values[''] ?? null;

            $contributions->{$section} = $seen === [] ? $base : self::override($base, $layered);
        }

        return $contributions;
    }

    /**
     * Returns the layers the provider declares, from the `composer.json` at the provider root.
     *
     * @param string $packageName Composer package name of the provider.
     * @param string $packagePath Absolute path to the provider root.
     *
     * @throws RuntimeException when the provider `composer.json` or the manifest file is missing or invalid.
     * @throws \JsonException when the provider `composer.json` or the external manifest file is not valid JSON.
     *
     * @return ProviderLayers Layers of the provider, none when the package declares no `extra.scaffold` object.
     */
    public function layersFromPath(string $packageName, string $packagePath): ProviderLayers
    {
        $composerJson = $this->decodeFile(
            "{$packagePath}/composer.json",
            $packageName,
            'composer.json',
        );

        $extra = $composerJson['extra'] ?? null;
        $found = $this->scaffold(is_array($extra) ? $extra : [], $packageName, $packagePath);

        return $found === null
            ? new ProviderLayers()
            : $this->schema->layers($found['manifest'], $found['inline']);
    }

    /**
     * Loads the provider manifest from the `extra` section of a provider package into file mappings.
     *
     * @param array<mixed> $extra `extra` section of the provider package.
     * @param string $packageName Composer package name of the provider.
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects; empty for none.
     *
     * @throws RuntimeException when the manifest is invalid, a layer does not exist or a `copy[]` path is missing.
     * @throws \JsonException when the external manifest file is not valid JSON.
     *
     * @return list<FileMapping> File mappings, empty when `$extra` declares no `scaffold` object.
     */
    public function loadFromExtra(
        array $extra,
        string $packageName,
        string $packagePath,
        array $layers = [],
    ): array {
        return $this->manifestFromExtra($extra, $packageName, $packagePath, $layers)->mappings;
    }

    /**
     * Loads the provider manifest from the `composer.json` at the provider root, as {@see self::loadFromExtra()}.
     *
     * @param string $packageName Composer package name of the provider.
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects; empty for none.
     *
     * @throws RuntimeException when a file is missing or invalid, a layer does not exist or a `copy[]` path is missing.
     * @throws \JsonException when the provider `composer.json` or the external manifest file is not valid JSON.
     *
     * @return list<FileMapping> File mappings, empty when the package declares no `extra.scaffold` object.
     */
    public function loadFromPath(string $packageName, string $packagePath, array $layers = []): array
    {
        return $this->manifestFromPath($packageName, $packagePath, $layers)->mappings;
    }

    /**
     * Loads the provider manifest from the `extra` section of a provider package.
     *
     * @param array<mixed> $extra `extra` section of the provider package.
     * @param string $packageName Composer package name of the provider.
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects; empty for none.
     *
     * @throws RuntimeException when the manifest is invalid, a layer does not exist or a `copy[]` path is missing.
     * @throws \JsonException when the external manifest file is not valid JSON.
     *
     * @return ProviderManifest Loaded manifest, without mappings when `$extra` declares no `scaffold` object.
     */
    public function manifestFromExtra(
        array $extra,
        string $packageName,
        string $packagePath,
        array $layers = [],
    ): ProviderManifest {
        $found = $this->scaffold($extra, $packageName, $packagePath);

        if ($found === null) {
            // A package that is no provider has no layers either, so the selection is a mistake.
            if ($layers !== []) {
                throw new RuntimeException(
                    Message::MANIFEST_LAYER_NONE->getMessage($layers[0]),
                );
            }

            return new ProviderManifest([]);
        }

        $inline = $found['inline'];

        // The provider is one package whatever layers are selected; the layers only decide what it ships.
        $selection = $this->schema->select($found['manifest'], $layers, $inline);
        $validated = $this->schema->validate($selection['manifest'], $inline);

        return new ProviderManifest(
            $this->stack(
                $this->expander->expand($validated, $packagePath, $packageName),
                $selection,
                $inline,
                $packagePath,
                $packageName,
            ),
            $validated['extends'],
            $validated['remove'],
            $validated['composer'],
        );
    }

    /**
     * Loads the provider manifest from the `composer.json` at the provider root, as {@see self::manifestFromExtra()}.
     *
     * @param string $packageName Composer package name of the provider.
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects; empty for none.
     *
     * @throws RuntimeException when a file is missing or invalid, a layer does not exist or a `copy[]` path is missing.
     * @throws \JsonException when the provider `composer.json` or the external manifest file is not valid JSON.
     *
     * @return ProviderManifest Loaded manifest, without mappings when the package declares no `extra.scaffold`.
     */
    public function manifestFromPath(
        string $packageName,
        string $packagePath,
        array $layers = [],
    ): ProviderManifest {
        $composerJson = $this->decodeFile(
            $packagePath . '/composer.json',
            $packageName,
            'composer.json',
        );

        $extra = $composerJson['extra'] ?? [];

        return $this->manifestFromExtra(is_array($extra) ? $extra : [], $packageName, $packagePath, $layers);
    }

    /**
     * Returns what the provider contributes to the root `composer.json`, split by the part that contributes it.
     *
     * @param ProviderManifest $manifest Manifest loaded from the same provider, whose `composer` sections are valid.
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects; empty for none.
     *
     * @throws RuntimeException when a provider file is unreadable or invalid.
     *
     * @return array<array-key, stdClass> Sections by selected layer name, or by an empty string for the provider.
     */
    public function parts(ProviderManifest $manifest, string $packagePath, array $layers = []): array
    {
        $parts = [];

        foreach (self::split($packagePath, $layers) as $section => $values) {
            $layered = null;

            foreach ($values as $owner => $value) {
                if ($owner !== '') {
                    $layered = $layered === null ? $value : self::combine($layered, $value);
                }
            }

            foreach ($values as $owner => $value) {
                // The provider contributes only what no selected layer gives another value.
                $value = $owner === '' && $layered !== null ? self::without($value, $layered) : $value;

                if ($value !== null) {
                    $parts[$owner] ??= new stdClass();
                    $parts[$owner]->{$section} = $value;
                }
            }
        }

        return $parts;
    }

    /**
     * Returns the keys of the first value that `$ours` and `$theirs` hold differently.
     *
     * @param mixed $ours Value one layer contributes.
     * @param mixed $theirs Value another layer contributes at the same keys.
     * @param non-empty-list<array-key> $path Section and keys of both values.
     *
     * @return non-empty-list<array-key>|null Section and keys of the first value that differs, `null` when none does.
     */
    private static function clash(mixed $ours, mixed $theirs, array $path): array|null
    {
        if ($ours instanceof stdClass && $theirs instanceof stdClass) {
            $own = get_object_vars($ours);

            foreach (get_object_vars($theirs) as $key => $value) {
                $clash = array_key_exists($key, $own) ? self::clash($own[$key], $value, [...$path, $key]) : null;

                if ($clash !== null) {
                    return $clash;
                }
            }

            return null;
        }

        return JsonMergeStrategy::signature($ours) === JsonMergeStrategy::signature($theirs)
            ? null
            : $path;
    }

    /**
     * Returns `$ours` with the keys of `$theirs` that it lacks, two objects merged key by key.
     *
     * @param mixed $ours Value merged so far, which does not {@see self::clash()} with `$theirs`.
     * @param mixed $theirs Value another layer contributes at the same keys.
     *
     * @return mixed Merged object, or `$ours` when `$theirs` is not an object.
     */
    private static function combine(mixed $ours, mixed $theirs): mixed
    {
        if (!$theirs instanceof stdClass) {
            return $ours;
        }

        /** @var stdClass $ours An object meets an object, or the two values clash. */
        $merged = get_object_vars($ours);

        foreach (get_object_vars($theirs) as $key => $value) {
            $merged[$key] = array_key_exists($key, $merged) ? self::combine($merged[$key], $value) : $value;
        }

        return (object) $merged;
    }

    /**
     * Returns the error for two conflicting layers, naming the one `remove --layer` can drop, the second preferred.
     *
     * @param string $message Error message that names both layers.
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects.
     * @param string $first Layer the message names first.
     * @param string $second Layer the message names second.
     *
     * @throws RuntimeException when a provider file is unreadable or invalid.
     *
     * @return RuntimeException {@see LayerSelectionException} with the layer to drop, or a plain error when neither is.
     */
    private static function conflict(
        string $message,
        string $packagePath,
        array $layers,
        string $first,
        string $second,
    ): RuntimeException {
        $declared = JsonMergeStrategy::at(self::exactManifest($packagePath), 'layers');

        foreach ([$second, $first] as $layer) {
            $group = JsonMergeStrategy::at($declared, $layer, 'group');

            // `remove --layer` refuses to drop a layer whose group another selected layer requires.
            $requiring = array_filter(
                $layers,
                static fn(string $other): bool => in_array(
                    $group,
                    (array) JsonMergeStrategy::at($declared, $other, 'requires-groups'),
                    true,
                ),
            );

            if ($requiring === []) {
                return new LayerSelectionException($message, $layer);
            }
        }

        return new RuntimeException($message);
    }

    /**
     * Reads a provider JSON file and decodes it with objects kept apart from lists.
     *
     * @param string $absolutePath Absolute path to the file.
     *
     * @throws RuntimeException when the file is unreadable, not valid JSON or holds a number beyond the native range.
     *
     * @return mixed Decoded document.
     */
    private static function decodeExact(string $absolutePath): mixed
    {
        return JsonMergeStrategy::decode(
            Filesystem::read($absolutePath, Message::CONFIG_MANIFEST_UNREADABLE->getMessage($absolutePath)),
            Message::MERGE_JSON_PROVIDER_INVALID,
        );
    }

    /**
     * Reads and decodes a provider JSON file that must contain an object.
     *
     * @param string $absolutePath Absolute path to the file.
     * @param string $packageName Provider package name, used in error messages.
     * @param string $label File description used in error messages.
     *
     * @throws RuntimeException when the file is missing, unreadable, or not a JSON object.
     * @throws \JsonException when the file is not valid JSON.
     *
     * @return array<mixed> Decoded object.
     */
    private function decodeFile(string $absolutePath, string $packageName, string $label): array
    {
        if (!is_file($absolutePath)) {
            throw new RuntimeException(
                Message::MANIFEST_PROVIDER_FILE_NOT_FOUND->getMessage($packageName, $label, $absolutePath),
            );
        }

        $content = Filesystem::read(
            $absolutePath,
            Message::MANIFEST_PROVIDER_FILE_UNREADABLE->getMessage($packageName, $label, $absolutePath),
        );

        $raw = json_decode($content, associative: true, flags: JSON_THROW_ON_ERROR);

        if (!is_array($raw)) {
            throw new RuntimeException(
                Message::MANIFEST_PROVIDER_FILE_NOT_OBJECT->getMessage($packageName, $label, $absolutePath),
            );
        }

        return $raw;
    }

    /**
     * Returns the manifest of the provider, inline in its `composer.json` or in the file it names, decoded exactly.
     *
     * @param string $packagePath Absolute path to the provider root.
     *
     * @throws RuntimeException when a provider file is unreadable or invalid.
     *
     * @return mixed Decoded manifest, with objects as `stdClass`.
     */
    private static function exactManifest(string $packagePath): mixed
    {
        $scaffold = JsonMergeStrategy::at(self::decodeExact("{$packagePath}/composer.json"), 'extra', 'scaffold');
        $external = JsonMergeStrategy::at($scaffold, 'manifest');

        return is_string($external) ? self::decodeExact("{$packagePath}/{$external}") : $scaffold;
    }

    /**
     * Returns `$base` with the values of `$layer` laid over it key by key, a non-object value replacing the base.
     *
     * @param mixed $base Value the provider contributes at the keys the layers give a value.
     * @param mixed $layer Value the selected layers contribute together.
     *
     * @return mixed Merged value.
     */
    private static function override(mixed $base, mixed $layer): mixed
    {
        if (!$base instanceof stdClass || !$layer instanceof stdClass) {
            return $layer;
        }

        $merged = get_object_vars($base);

        foreach (get_object_vars($layer) as $key => $value) {
            $merged[$key] = array_key_exists($key, $merged) ? self::override($merged[$key], $value) : $value;
        }

        return (object) $merged;
    }

    /**
     * Returns the manifest the `extra` section of a provider declares, inline or in the file it names.
     *
     * @param array<mixed> $extra `extra` section of the provider package.
     * @param string $packageName Provider package name, used in error messages.
     * @param string $packagePath Absolute path to the provider root.
     *
     * @throws RuntimeException when the manifest path is empty or not relative, or its file is missing or invalid.
     * @throws \JsonException when the external manifest file is not valid JSON.
     *
     * @return array{manifest: array<mixed>, inline: bool}|null Raw manifest and whether it is inline, `null` if absent.
     */
    private function scaffold(array $extra, string $packageName, string $packagePath): array|null
    {
        $scaffold = $extra['scaffold'] ?? null;

        if (!is_array($scaffold)) {
            return null;
        }

        // The inline block may carry consumer-side keys such as 'allowed-packages'; an external manifest may not.
        if (!isset($scaffold['manifest'])) {
            return ['manifest' => $scaffold, 'inline' => true];
        }

        $manifestPath = $scaffold['manifest'];

        if (!is_string($manifestPath) || $manifestPath === '') {
            throw new RuntimeException(
                Message::MANIFEST_REFERENCE_EMPTY->getMessage($packageName),
            );
        }

        if (PathValidator::isAbsolute($manifestPath) || PathValidator::hasTraversal($manifestPath)) {
            throw new RuntimeException(
                Message::MANIFEST_REFERENCE_NOT_RELATIVE->getMessage($packageName),
            );
        }

        return [
            'manifest' => $this->decodeFile("{$packagePath}/{$manifestPath}", $packageName, 'manifest file'),
            'inline' => false,
        ];
    }

    /**
     * Returns the values of each `composer` section of the provider, by the part that contributes them.
     *
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects; empty for none.
     *
     * @throws RuntimeException when a provider file is unreadable or invalid.
     *
     * @return array<string, non-empty-array<array-key, mixed>> Values by section and by part.
     */
    private static function split(string $packagePath, array $layers): array
    {
        $scaffold = self::exactManifest($packagePath);

        $declared = JsonMergeStrategy::at($scaffold, 'layers');
        $fields = $declared instanceof stdClass ? get_object_vars($declared) : [];

        $selected = array_intersect_key($fields, array_flip($layers));

        $sections = [];

        foreach ([$scaffold, ...$selected] as $body) {
            $composer = JsonMergeStrategy::at($body, 'composer');

            foreach ($composer instanceof stdClass ? get_object_vars($composer) : [] as $section => $_) {
                if (!in_array((string) $section, $sections, true)) {
                    $sections[] = (string) $section;
                }
            }
        }

        $split = [];

        foreach ($sections as $section) {
            $values = [];

            foreach (['' => $scaffold, ...$selected] as $name => $body) {
                $value = JsonMergeStrategy::at($body, 'composer', $section);

                // An empty section adds nothing, and takes nothing away from the provider or the other layers.
                if ($value !== null && $value !== [] && !($value instanceof stdClass && get_object_vars($value) === [])) {
                    $values[$name] = $value;
                }
            }

            if ($values !== []) {
                $split[$section] = $values;
            }
        }

        return $split;
    }

    /**
     * Stacks the stubs of the earlier layers under each destination that several selected layers ship.
     *
     * @param list<FileMapping> $mappings Mappings of the whole selection, the last layer winning a destination.
     * @param array{manifest: array<mixed>, copies: array<array-key, mixed>} $selection Layer selection.
     * @param bool $inline Whether the manifest is the inline block.
     * @param string $packagePath Absolute path to the provider root.
     * @param string $packageName Composer package name of the provider.
     *
     * @throws RuntimeException when layers ship a destination whose named mode is not `append` or `prepend`.
     *
     * @return list<FileMapping> `$mappings` with the stubs of the earlier layers stacked.
     */
    private function stack(
        array $mappings,
        array $selection,
        bool $inline,
        string $packagePath,
        string $packageName,
    ): array {
        $shipped = [];

        foreach ($selection['copies'] as $layer => $copy) {
            $own = $this->schema->validate(['copy' => $copy] + $selection['manifest'], $inline);

            foreach ($this->expander->expand($own, $packagePath, $packageName) as $mapping) {
                $shipped[$mapping->destination][] = [$layer, $mapping];
            }
        }

        foreach ($mappings as $index => $mapping) {
            $layers = $shipped[$mapping->destination] ?? [];

            if (count($layers) < 2) {
                continue;
            }

            // A named mode decides now; an unnamed one is inherited when the mappings are merged.
            if (
                $mapping->modeDeclared
                && $mapping->mode !== FileMode::Append
                && $mapping->mode !== FileMode::Prepend
            ) {
                throw new RuntimeException(
                    Message::MANIFEST_LAYER_COLLISION->getMessage($layers[0][0], $layers[1][0], $mapping->destination),
                );
            }

            // The last layer wins the destination: the stubs of the ones before it are merged first.
            $mappings[$index] = new FileMapping(
                $mapping->destination,
                $mapping->source,
                $mapping->mode,
                $mapping->providerName,
                $mapping->providerPath,
                $mapping->mergeStrategy,
                $mapping->modeDeclared,
                array_column(array_slice($layers, 0, -1), 1),
                $mapping->modeDeclared
                    ? []
                    : array_map(static fn(int|string $layer): string => (string) $layer, array_column($layers, 0)),
            );
        }

        return $mappings;
    }

    /**
     * Returns what `$base` holds at the keys `$layer` gives no value, compared key by key.
     *
     * @param mixed $base Value the provider contributes.
     * @param mixed $layer Value the selected layers contribute together at the same keys.
     *
     * @return stdClass|null What is left of `$base`, `null` when the layers give a value at every key.
     */
    private static function without(mixed $base, mixed $layer): stdClass|null
    {
        if (!$base instanceof stdClass || !$layer instanceof stdClass) {
            return null;
        }

        $left = get_object_vars($base);

        foreach (get_object_vars($layer) as $key => $value) {
            if (!array_key_exists($key, $left)) {
                continue;
            }

            $rest = self::without($left[$key], $value);

            if ($rest === null) {
                unset($left[$key]);
            } else {
                $left[$key] = $rest;
            }
        }

        return $left === []
            ? null
            : (object) $left;
    }
}
