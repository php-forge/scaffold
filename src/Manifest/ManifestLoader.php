<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Manifest;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;
use stdClass;

use function array_column;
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
 * Loads a provider manifest, inline in `extra.scaffold` or in the provider file named by `extra.scaffold.manifest`, and
 * expands it into file mappings.
 */
final readonly class ManifestLoader
{
    /**
     * Creates a loader with its schema validator and mapping expander.
     *
     * @param ManifestSchema $schema Validates the manifest.
     * @param ManifestExpander $expander Expands the validated manifest into file mappings.
     */
    public function __construct(private ManifestSchema $schema, private ManifestExpander $expander) {}

    /**
     * Returns what the provider contributes to the root `composer.json`, read again from its files so every value
     * keeps its JSON type: an object stays an object, also when it is empty or has numeric keys.
     *
     * The sections of the selected layers are merged with the ones of the provider key by key: a layer wins on a key
     * the provider gives too, an object is merged at each level, and any other value, a list included, is replaced.
     * Two selected layers that give one key different values are an error; an empty section adds nothing.
     *
     * @param ProviderManifest $manifest Manifest loaded from the same provider, whose `composer` sections are valid.
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects; empty for none.
     *
     * @throws RuntimeException when a provider file cannot be read, is not valid JSON, or holds a number beyond the
     * native range, when two selected layers contribute different values at one key, or when one selected layer
     * requires a package in `require` and another one in `require-dev`.
     *
     * @return stdClass Contributions keyed by section, for the sections the provider or a selected layer declares with
     * entries.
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
                    throw new RuntimeException(
                        Message::MANIFEST_LAYER_REQUIREMENT_CONFLICT->getMessage(
                            $owner,
                            $other,
                            (string) array_key_first($shared),
                        ),
                    );
                }
            }
        }

        foreach ($split as $section => $values) {
            $layers = null;
            $seen = [];

            foreach ($values as $owner => $value) {
                if ($owner === '') {
                    continue;
                }

                // A key two layers both contribute must hold one value, whichever layer is applied last.
                foreach ($seen as $earlier => $held) {
                    $clash = self::clash($held, $value, [$section]);

                    if ($clash !== null) {
                        throw new RuntimeException(
                            Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage(
                                $earlier,
                                $owner,
                                implode('.', $clash),
                            ),
                        );
                    }
                }

                $layers = $seen === [] ? $value : self::combine($layers, $value);

                $seen[$owner] = $value;
            }

            // The layers win over the provider key by key, as they do over its `modes` and `merge`.
            $base = $values[''] ?? null;

            $contributions->{$section} = $seen === [] ? $base : self::override($base, $layers);
        }

        return $contributions;
    }

    /**
     * Returns the layers the provider declares, from the `composer.json` at the provider root.
     *
     * @param string $packageName Composer package name of the provider.
     * @param string $packagePath Absolute path to the provider root.
     *
     * @throws RuntimeException when the provider `composer.json` or the manifest file is missing, unreadable or
     * invalid, or the layers do not validate.
     * @throws \JsonException when the provider `composer.json` or the external manifest file is not valid JSON.
     *
     * @return ProviderLayers Layers of the provider; none when the package declares no `extra.scaffold` object.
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
     * Loads the provider manifest from the `extra` section of a provider package and expands it into file mappings,
     * without Composer's package classes.
     *
     * @param array<mixed> $extra `extra` section of the provider package.
     * @param string $packageName Composer package name of the provider.
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects; empty for none.
     *
     * @throws RuntimeException when the manifest file is missing or unreadable, the manifest is invalid, the layer
     * does not exist, or a `copy[]` path does not exist.
     * @throws \JsonException when the external manifest file is not valid JSON.
     *
     * @return list<FileMapping> File mappings; empty when `$extra` declares no `scaffold` object.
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
     * Loads the provider manifest from the `composer.json` at the provider root and expands it into file mappings,
     * exactly like {@see self::loadFromExtra()}.
     *
     * @param string $packageName Composer package name of the provider.
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects; empty for none.
     *
     * @throws RuntimeException when the provider `composer.json` or the manifest file is missing, unreadable or
     * invalid, the layer does not exist, or a `copy[]` path does not exist.
     * @throws \JsonException when the provider `composer.json` or the external manifest file is not valid JSON.
     *
     * @return list<FileMapping> File mappings; empty when the package declares no `extra.scaffold` object.
     */
    public function loadFromPath(string $packageName, string $packagePath, array $layers = []): array
    {
        return $this->manifestFromPath($packageName, $packagePath, $layers)->mappings;
    }

    /**
     * Loads the provider manifest from the `extra` section of a provider package: its file mappings and the
     * providers it layers on, without Composer's package classes.
     *
     * @param array<mixed> $extra `extra` section of the provider package.
     * @param string $packageName Composer package name of the provider.
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects; empty for none.
     *
     * @throws RuntimeException when the manifest file is missing or unreadable, the manifest is invalid, the layer
     * does not exist, or a `copy[]` path does not exist.
     * @throws \JsonException when the external manifest file is not valid JSON.
     *
     * @return ProviderManifest Loaded manifest; without mappings when `$extra` declares no `scaffold` object.
     */
    public function manifestFromExtra(
        array $extra,
        string $packageName,
        string $packagePath,
        array $layers = [],
    ): ProviderManifest {
        $found = $this->scaffold($extra, $packageName, $packagePath);

        if ($found === null) {
            // a package that is no provider has no layers either: the selection is a mistake, not something to skip.
            if ($layers !== []) {
                throw new RuntimeException(
                    Message::MANIFEST_LAYER_NONE->getMessage($layers[0]),
                );
            }

            return new ProviderManifest([]);
        }

        $inline = $found['inline'];

        // The provider is one package whatever layers the project selects: the layers only decide what it ships.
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
     * Loads the provider manifest from the `composer.json` at the provider root, exactly like
     * {@see self::manifestFromExtra()}.
     *
     * @param string $packageName Composer package name of the provider.
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects; empty for none.
     *
     * @throws RuntimeException when the provider `composer.json` or the manifest file is missing, unreadable or
     * invalid, the layer does not exist, or a `copy[]` path does not exist.
     * @throws \JsonException when the provider `composer.json` or the external manifest file is not valid JSON.
     *
     * @return ProviderManifest Loaded manifest; without mappings when the package declares no `extra.scaffold` object.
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
     * Returns what the provider contributes to the root `composer.json`, as {@see self::contributions()} reads it,
     * split by the part of the provider that contributes it.
     *
     * @param ProviderManifest $manifest Manifest loaded from the same provider, whose `composer` sections are valid.
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects; empty for none.
     *
     * @throws RuntimeException when a provider file cannot be read, is not valid JSON, or holds a number beyond the
     * native range.
     *
     * @return array<array-key, stdClass> Sections each part contributes, keyed by the name of the selected layer that
     * declares them, or by an empty string for what the provider declares at the keys no selected layer gives.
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
     * @return non-empty-list<array-key>|null Section and keys of the first value that differs, or `null` when two
     * objects hold the same value at every key they share, or the values are equal.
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
     * @return mixed Merged object, or `$ours` itself when `$theirs` is not an object and so equals it.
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
     * Reads a provider JSON file and decodes it with objects kept apart from lists.
     *
     * @param string $absolutePath Absolute path to the file.
     *
     * @throws RuntimeException when the file cannot be read, is not valid JSON, or holds a number beyond the native
     * range.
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
     * Returns `$base` with the values of `$layer` laid over it key by key: two objects are merged, and any other value of
     * the layer, a list and `null` included, replaces the one of the base.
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
     * Reads and decodes the external manifest file named by `extra.scaffold.manifest`.
     *
     * @param mixed $manifestPath Raw `manifest` value, expected to be a non-empty relative path inside the provider.
     * @param string $packageName Provider package name, used in error messages.
     * @param string $packagePath Absolute path to the provider root.
     *
     * @throws RuntimeException when the path is invalid or the file is missing, unreadable, or not a JSON object.
     * @throws \JsonException when the file is not valid JSON.
     *
     * @return array<mixed> Decoded manifest.
     */
    private function readExternal(mixed $manifestPath, string $packageName, string $packagePath): array
    {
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

        return $this->decodeFile("{$packagePath}/{$manifestPath}", $packageName, 'manifest file');
    }

    /**
     * Returns the manifest that the `extra` section of a provider declares, inline or in the file it names.
     *
     * @param array<mixed> $extra `extra` section of the provider package.
     * @param string $packageName Provider package name, used in error messages.
     * @param string $packagePath Absolute path to the provider root.
     *
     * @throws RuntimeException when the manifest file is missing or unreadable, or its path is invalid.
     * @throws \JsonException when the external manifest file is not valid JSON.
     *
     * @return array{manifest: array<mixed>, inline: bool}|null Raw manifest and whether it is the inline block, which
     * may carry the consumer-side keys too; `null` when `$extra` declares no `scaffold` object.
     */
    private function scaffold(array $extra, string $packageName, string $packagePath): array|null
    {
        $scaffold = $extra['scaffold'] ?? null;

        if (!is_array($scaffold)) {
            return null;
        }

        // The inline block may carry consumer-side keys ('manifest', 'allowed-packages', 'auto'); an external manifest
        // body may not.
        $inline = !isset($scaffold['manifest']);

        return [
            'manifest' => $inline ? $scaffold : $this->readExternal($scaffold['manifest'], $packageName, $packagePath),
            'inline' => $inline,
        ];
    }

    /**
     * Returns the values of each `composer` section of the provider, keyed by the part of the provider that
     * contributes them.
     *
     * @param string $packagePath Absolute path to the provider root.
     * @param list<string> $layers Layers of the provider the project selects; empty for none.
     *
     * @throws RuntimeException when a provider file cannot be read, is not valid JSON, or holds a number beyond the
     * native range.
     *
     * @return array<string, non-empty-array<array-key, mixed>> Values of each section the provider or a selected layer
     * declares with entries, keyed by an empty string for the provider, then by the name of each selected layer in
     * declaration order; a section declared only empty is left out.
     */
    private static function split(string $packagePath, array $layers): array
    {
        $scaffold = JsonMergeStrategy::at(self::decodeExact("{$packagePath}/composer.json"), 'extra', 'scaffold');
        $external = JsonMergeStrategy::at($scaffold, 'manifest');

        if (is_string($external)) {
            $scaffold = self::decodeExact("{$packagePath}/{$external}");
        }

        $declared = JsonMergeStrategy::at($scaffold, 'layers');

        $selected = [];

        foreach ($declared instanceof stdClass ? get_object_vars($declared) : [] as $name => $body) {
            if (in_array((string) $name, $layers, true)) {
                $selected[$name] = $body;
            }
        }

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
     * Stacks the destinations that several selected layers ship: each layer is expanded on its own, with the
     * `exclude`, `modes` and `merge` of the whole selection, and a destination that two of them ship takes the stubs of
     * the earlier ones under its own when it is written in the `append` or `prepend` mode. Without a mode in the
     * manifest, the mapping also names the layers, for {@see \PHPForge\Scaffold\Scaffold\MappingMerger::merge()} to
     * check against the mode it inherits.
     *
     * @param list<FileMapping> $mappings Mappings of the whole selection, where the last layer that ships a destination
     * wins it.
     * @param array{manifest: array<mixed>, copies: array<array-key, mixed>} $selection Selection as
     * {@see ManifestSchema::select()} returns it.
     * @param bool $inline Whether the manifest is the inline block.
     * @param string $packagePath Absolute path to the provider root.
     * @param string $packageName Composer package name of the provider.
     *
     * @throws RuntimeException when two selected layers ship a destination for which the manifest names a mode other
     * than `append` and `prepend`; without a named mode the check waits for the mode the mapping inherits.
     *
     * @return list<FileMapping> `$mappings`, with the stubs of the earlier layers stacked under each shared
     * destination.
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

            // A mode the manifest names decides now; one it leaves out is taken from the provider applied before, when
            // the mappings are merged, and decides then.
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
     * Returns what `$base` holds at the keys `$layer` does not give a value, two objects compared key by key; a `null`
     * is a value like any other.
     *
     * @param mixed $base Value the provider contributes.
     * @param mixed $layer Value the selected layers contribute together at the same keys.
     *
     * @return stdClass|null What is left of `$base`; `null` when the layers give a value at every key of it.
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
