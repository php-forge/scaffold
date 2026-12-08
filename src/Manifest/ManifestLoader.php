<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Manifest;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;
use stdClass;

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
     * @param ProviderManifest $manifest Manifest loaded from the same provider, whose `composer` sections are valid.
     * @param string $packagePath Absolute path to the provider root.
     * @param string|null $layer Layer of the provider the project selects, or `null` for none.
     *
     * @throws RuntimeException when a provider file cannot be read, is not valid JSON, or holds a number beyond the
     * native range.
     *
     * @return stdClass Contributions keyed by section, only for the sections of `$manifest`.
     */
    public function contributions(ProviderManifest $manifest, string $packagePath, string|null $layer = null): stdClass
    {
        $scaffold = JsonMergeStrategy::at(self::decodeExact("{$packagePath}/composer.json"), 'extra', 'scaffold');
        $external = JsonMergeStrategy::at($scaffold, 'manifest');

        if (is_string($external)) {
            $scaffold = self::decodeExact("{$packagePath}/{$external}");
        }

        $contributions = new stdClass();

        foreach ($manifest->composer as $section => $_) {
            // a section of the selected layer replaces the section of the provider with the same name.
            $contributions->{$section} = ($layer === null
                ? null
                : JsonMergeStrategy::at($scaffold, 'layers', $layer, 'composer', $section))
                ?? JsonMergeStrategy::at($scaffold, 'composer', $section);
        }

        return $contributions;
    }

    /**
     * Loads the provider manifest from the `extra` section of a provider package and expands it into file mappings,
     * without Composer's package classes.
     *
     * @param array<mixed> $extra `extra` section of the provider package.
     * @param string $packageName Composer package name of the provider.
     * @param string $packagePath Absolute path to the provider root.
     * @param string|null $layer Layer of the provider the project selects, or `null` for none.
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
        string|null $layer = null,
    ): array {
        return $this->manifestFromExtra($extra, $packageName, $packagePath, $layer)->mappings;
    }

    /**
     * Loads the provider manifest from the `composer.json` at the provider root and expands it into file mappings,
     * exactly like {@see self::loadFromExtra()}.
     *
     * @param string $packageName Composer package name of the provider.
     * @param string $packagePath Absolute path to the provider root.
     * @param string|null $layer Layer of the provider the project selects, or `null` for none.
     *
     * @throws RuntimeException when the provider `composer.json` or the manifest file is missing, unreadable or
     * invalid, the layer does not exist, or a `copy[]` path does not exist.
     * @throws \JsonException when the provider `composer.json` or the external manifest file is not valid JSON.
     *
     * @return list<FileMapping> File mappings; empty when the package declares no `extra.scaffold` object.
     */
    public function loadFromPath(string $packageName, string $packagePath, string|null $layer = null): array
    {
        return $this->manifestFromPath($packageName, $packagePath, $layer)->mappings;
    }

    /**
     * Loads the provider manifest from the `extra` section of a provider package: its file mappings and the
     * providers it layers on, without Composer's package classes.
     *
     * @param array<mixed> $extra `extra` section of the provider package.
     * @param string $packageName Composer package name of the provider.
     * @param string $packagePath Absolute path to the provider root.
     * @param string|null $layer Layer of the provider the project selects, or `null` for none.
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
        string|null $layer = null,
    ): ProviderManifest {
        $scaffold = $extra['scaffold'] ?? null;

        if (!is_array($scaffold)) {
            // a package that is no provider has no layers either: the selection is a mistake, not something to skip.
            if ($layer !== null) {
                throw new RuntimeException(
                    Message::MANIFEST_LAYER_NONE->getMessage($layer),
                );
            }

            return new ProviderManifest([]);
        }

        // The inline block may carry consumer-side keys ('manifest', 'allowed-packages', 'auto'); an external manifest
        // body may not.
        $inline = !isset($scaffold['manifest']);

        $raw = $inline ? $scaffold : $this->readExternal($scaffold['manifest'], $packageName, $packagePath);

        // The provider is one package whatever layer the project selects: the layer only decides what it ships.
        $validated = $this->schema->validate($this->schema->resolve($raw, $layer, $inline), $inline);

        return new ProviderManifest(
            $this->expander->expand($validated, $packagePath, $packageName),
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
     * @param string|null $layer Layer of the provider the project selects, or `null` for none.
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
        string|null $layer = null,
    ): ProviderManifest {
        $composerJson = $this->decodeFile(
            $packagePath . '/composer.json',
            $packageName,
            'composer.json',
        );

        $extra = $composerJson['extra'] ?? [];

        return $this->manifestFromExtra(is_array($extra) ? $extra : [], $packageName, $packagePath, $layer);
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

        return $this->decodeFile($packagePath . '/' . $manifestPath, $packageName, 'manifest file');
    }
}
