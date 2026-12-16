<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Manifest;

use BackedEnum;
use PHPForge\Scaffold\Exception\{LayerSelectionException, Message};
use PHPForge\Scaffold\Merge\MergeStrategyKind;
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;

use function array_column;
use function array_diff;
use function array_diff_assoc;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_string;
use function sort;

/**
 * Validates a provider manifest and normalises it into typed `copy`, `exclude`, `modes`, `merge`, `extends` and
 * `remove` entries.
 *
 * @phpstan-type CopyEntry array{from: string, to: string}
 * @phpstan-type ValidatedManifest array{
 *   copy: list<CopyEntry>,
 *   exclude: list<string>,
 *   modes: array<array-key, FileMode>,
 *   merge: array<array-key, MergeStrategyKind>,
 *   extends: list<non-empty-string>,
 *   remove: list<string>,
 * }
 */
final class ManifestSchema
{
    /**
     * Sections of the root `composer.json` that the manifest `composer` key may contribute to.
     */
    private const array COMPOSER_SECTIONS = [
        'autoload',
        'autoload-dev',
        'config',
        'extra',
        'require',
        'require-dev',
        'scripts',
    ];
    /**
     * Consumer-side keys that may share the inline `extra.scaffold` block with the manifest body.
     */
    private const array CONSUMER_KEYS = [
        'allowed-packages',
        'auto',
        'ignore',
        'layer',
        'manifest',
    ];

    /**
     * Keys of a layer that describe it to whoever offers the choice, and take no part in what it ships.
     */
    private const array LAYER_KEYS = [
        'group',
        'recommended',
        'requires-groups',
        'requires-tools',
        'summary',
    ];

    /**
     * Keys whose values a layer adds to the ones of its provider, in that order.
     */
    private const array LIST_KEYS = [
        'copy',
        'exclude',
        'extends',
        'remove',
    ];
    /**
     * Keys of a manifest body.
     */
    private const array MANIFEST_KEYS = [
        'composer',
        'copy',
        'exclude',
        'extends',
        'merge',
        'modes',
        'remove',
    ];

    /**
     * Returns the layers a provider declares, after validating every one of them.
     *
     * @param array<mixed> $raw Raw manifest array.
     * @param bool $inline Whether the consumer-side keys may share the block, as in {@see self::validate()}.
     *
     * @throws RuntimeException when `layers` or a layer is malformed, a layer does not validate, a group recommends
     * more than one layer, or a layer requires a group that no layer declares.
     *
     * @return ProviderLayers Group of each layer, the groups each one requires, and whether the provider ships files
     * only through its layers.
     */
    public function layers(array $raw, bool $inline = false): ProviderLayers
    {
        return $this->check($raw, $inline)['layers'];
    }

    /**
     * Returns the manifest a project gets from a provider: the body of the provider with its selected layers laid
     * over it in declaration order, and without the `layers` key.
     *
     * The lists of a layer (`copy`, `exclude`, `extends`, `remove`) follow the ones laid before it; an entry of its
     * maps (`modes`, `merge`, a `composer` section) replaces the entry with the same name, a `modes` or `merge` entry
     * whatever the spelling of its pattern, where the first spelling a body declares counts. Two selected layers that
     * declare one pattern of `modes` or `merge` must give it the same value. The shape of every layer is validated,
     * selected or not; whether the paths of a layer exist is checked only when the selection is expanded.
     *
     * @param array<mixed> $raw Raw manifest array.
     * @param list<string> $layers Layers the project selects, in any order; empty for none.
     * @param bool $inline Whether the consumer-side keys may share the block, as in {@see self::validate()}.
     *
     * @throws RuntimeException when the layers do not validate as in {@see self::layers()}, a selected layer does not
     * exist, two selected layers share a group or give one pattern of `modes` or `merge` different values, a selected
     * layer requires a group of which none is selected, or no layer is selected and the provider ships files only
     * through its layers.
     *
     * @return array<mixed> Raw manifest to pass to {@see self::validate()}.
     */
    public function resolve(array $raw, array $layers, bool $inline = false): array
    {
        return $this->select($raw, $layers, $inline)['manifest'];
    }

    /**
     * Returns the manifest a project gets from a provider, as {@see self::resolve()} does, with the `copy` list of each
     * selected layer that ships files of its own.
     *
     * @param array<mixed> $raw Raw manifest array.
     * @param list<string> $layers Layers the project selects, in any order; empty for none.
     * @param bool $inline Whether the consumer-side keys may share the block, as in {@see self::validate()}.
     *
     * @throws RuntimeException in the cases {@see self::resolve()} lists.
     *
     * @return array{manifest: array<mixed>, copies: array<array-key, mixed>} Raw manifest to pass to
     * {@see self::validate()}, and the raw `copy` list of each selected layer with a non-empty one, keyed by layer name
     * in declaration order.
     */
    public function select(array $raw, array $layers, bool $inline = false): array
    {
        $checked = $this->check($raw, $inline);

        $bodies = $checked['bodies'];
        $catalog = $checked['layers'];

        unset($raw['layers']);

        if ($layers === []) {
            if ($catalog->required) {
                throw new RuntimeException(
                    Message::MANIFEST_LAYER_REQUIRED->getMessage(implode(', ', array_keys($bodies))),
                );
            }

            return ['manifest' => $raw, 'copies' => []];
        }

        if ($bodies === []) {
            throw new RuntimeException(
                Message::MANIFEST_LAYER_NONE->getMessage($layers[0]),
            );
        }

        foreach ($layers as $layer) {
            if (!array_key_exists($layer, $bodies)) {
                throw new LayerSelectionException(
                    Message::MANIFEST_LAYER_UNKNOWN->getMessage($layer, implode(', ', array_keys($bodies))),
                    $layer,
                    self::replacements($catalog, $layers, array_map(strval(...), array_keys($bodies))),
                    // Without the layer the rest may lack a group it requires: `remove` refuses, `add` completes.
                    self::completions($catalog, $layers),
                );
            }
        }

        // The layers are laid in the order the provider declares them, whatever the order of the selection.
        $selected = array_intersect_key($bodies, array_flip($layers));
        $taken = [];

        foreach ($selected as $layer => $_) {
            $group = $catalog->groups[$layer] ?? '';
            $other = $taken[$group] ?? null;

            if ($other !== null) {
                throw new LayerSelectionException(
                    $group === ''
                        ? Message::MANIFEST_LAYER_UNGROUPED_MANY->getMessage($other, $layer)
                        : Message::MANIFEST_LAYER_GROUP_MANY->getMessage($other, $layer, $group),
                    "{$layer}",
                );
            }

            $taken[$group] = $layer;
        }

        $copies = [];
        $declared = [];

        foreach ($selected as $layer => $body) {
            foreach ($catalog->requires[$layer] ?? [] as $group) {
                if (!array_key_exists($group, $taken)) {
                    throw new LayerSelectionException(
                        Message::MANIFEST_LAYER_GROUP_MISSING->getMessage(
                            $layer,
                            $group,
                            implode(', ', $catalog->members($group)),
                        ),
                        "{$layer}",
                        groups: self::completions($catalog, $layers),
                    );
                }
            }

            $declared = self::agree($declared, $layer, $body);
            $raw = self::overlay($raw, $body);

            if (($body['copy'] ?? []) !== []) {
                $copies[$layer] = $body['copy'];
            }
        }

        return [
            'manifest' => $raw,
            'copies' => $copies,
        ];
    }

    /**
     * Validates a raw decoded manifest array and returns the typed structure.
     *
     * @param array<mixed> $raw Decoded JSON content of the manifest (or the inline `extra.scaffold` array).
     * @param bool $inline `true` when `$raw` is the inline `extra.scaffold` block, which may also carry the
     * consumer-side keys `manifest`, `allowed-packages` and `auto`.
     *
     * @throws RuntimeException when the manifest structure is invalid or contains an unknown key.
     *
     * @return array{
     *   copy: list<array{from: string, to: string}>,
     *   exclude: list<string>,
     *   modes: array<array-key, FileMode>,
     *   merge: array<array-key, MergeStrategyKind>,
     *   extends: list<non-empty-string>,
     *   remove: list<string>,
     *   composer: array<string, array<array-key, mixed>>,
     * }
     * Typed manifest with `copy[]` entries normalised to `{from, to}` form, `modes` values resolved to
     * {@see FileMode} cases, `merge` values resolved to {@see MergeStrategyKind} cases and `extends` as the provider
     * names this provider layers on, without duplicates, and `remove` as the destination patterns it takes away from
     * the providers applied before it.
     */
    public function validate(array $raw, bool $inline = false): array
    {
        $this->validateKeys($raw, $inline);

        return [
            'copy' => $this->validateCopy($raw),
            'exclude' => $this->validateExclude($raw),
            'modes' => $this->validateEnumMap($raw, 'modes', FileMode::class, 'mode', false),
            'merge' => $this->validateEnumMap($raw, 'merge', MergeStrategyKind::class, 'strategy', true),
            'extends' => $this->validateExtends($raw),
            'remove' => $this->validateRemove($raw),
            'composer' => $this->validateComposer($raw),
        ];
    }

    /**
     * Records the `modes` and `merge` entries of a selected layer, after checking that every layer selected before it
     * declares each of them with the same value.
     *
     * Only the layers are compared: a layer still replaces an entry of the body of its provider. Two spellings of one
     * pattern in a layer are one entry, whose value is the first one declared, as in {@see self::validateEnumMap()}.
     *
     * @param array<string, array<array-key, array{array-key, string}>> $declared Layer that first declares each entry
     * and its value, keyed by map and normalised pattern.
     * @param array-key $layer Name of the selected layer.
     * @param array<mixed> $body Raw body of the layer, validated with the body of its provider.
     *
     * @throws RuntimeException when a layer selected before this one declares an entry with another value.
     *
     * @return array<string, array<array-key, array{array-key, string}>> `$declared` with the entries of the layer.
     */
    private static function agree(array $declared, int|string $layer, array $body): array
    {
        foreach (['modes', 'merge'] as $key) {
            /** @var array<array-key, string> $map Validated with the body of the provider, so its values are strings. */
            $map = $body[$key] ?? [];
            $own = [];

            foreach ($map as $pattern => $value) {
                $own[PathValidator::normalize((string) $pattern)] ??= $value;
            }

            foreach ($own as $pattern => $value) {
                $declared[$key][$pattern] ??= [$layer, $value];

                [$earlier, $held] = $declared[$key][$pattern];

                if ($held !== $value) {
                    throw new RuntimeException(
                        Message::MANIFEST_LAYER_MAP_CONFLICT->getMessage($earlier, $layer, $pattern, $key),
                    );
                }
            }
        }

        return $declared;
    }

    /**
     * Rejects a key outside `$accepted`, with an error that names the keys valid at that position.
     *
     * @param array<mixed> $raw Raw manifest or layer body.
     * @param list<string> $accepted Keys `$raw` may hold.
     * @param list<string> $valid Keys valid at that position, named in the error.
     * @param string|null $layer Name of the layer `$raw` is the body of; `null` for the manifest itself.
     *
     * @throws RuntimeException when a key is not accepted.
     */
    private static function assertKeys(array $raw, array $accepted, array $valid, string|null $layer = null): void
    {
        sort($valid);

        foreach ($raw as $key => $_) {
            $key = (string) $key;

            if (!in_array($key, $accepted, true)) {
                throw new RuntimeException(
                    $layer === null
                        ? Message::MANIFEST_KEY_UNKNOWN->getMessage($key, implode(', ', $valid))
                        : Message::MANIFEST_LAYER_KEY_UNKNOWN->getMessage($layer, $key, implode(', ', $valid)),
                );
            }
        }
    }

    /**
     * Asserts that `$path` is a non-empty relative string without traversal segments or absolute prefixes.
     *
     * @param mixed $path Candidate path (validated to be string).
     * @param string $key Name of the manifest key being validated (for error messages).
     *
     * @throws RuntimeException when the path fails any of the safety checks.
     *
     * @phpstan-assert non-empty-string $path
     */
    private function assertSafeRelativePath(mixed $path, string $key): void
    {
        if (!is_string($path) || $path === '') {
            throw new RuntimeException(
                Message::MANIFEST_ENTRY_EMPTY->getMessage($key),
            );
        }

        if (PathValidator::isAbsolute($path)) {
            throw new RuntimeException(
                Message::MANIFEST_ENTRY_ABSOLUTE->getMessage($key, $path),
            );
        }

        if (PathValidator::hasTraversal($path)) {
            throw new RuntimeException(
                Message::MANIFEST_ENTRY_TRAVERSAL->getMessage($key, $path),
            );
        }
    }

    /**
     * Validates the `layers` key and every layer in it.
     *
     * @param array<mixed> $raw Raw manifest array, with or without `layers`.
     * @param bool $inline Whether the consumer-side keys may share the block, as in {@see self::validate()}.
     *
     * @throws RuntimeException in the cases {@see self::layers()} lists.
     *
     * @return array{bodies: array<array-key, array<mixed>>, layers: ProviderLayers} Raw body of each layer without the
     * keys that only describe it, keyed by layer name in declaration order, and what describes the layers.
     */
    private function check(array $raw, bool $inline): array
    {
        $layers = $raw['layers'] ?? [];

        unset($raw['layers']);

        if (!is_array($layers) || ($layers !== [] && array_is_list($layers))) {
            throw new RuntimeException(
                Message::MANIFEST_LAYERS_NOT_OBJECT->getMessage(),
            );
        }

        $bodies = [];
        $groups = [];
        $requires = [];
        $recommended = [];

        foreach ($layers as $name => $body) {
            if (!is_array($body) || ($body !== [] && array_is_list($body))) {
                throw new RuntimeException(
                    Message::MANIFEST_LAYER_INVALID->getMessage($name),
                );
            }

            if (array_key_exists('summary', $body) && !is_string($body['summary'])) {
                throw new RuntimeException(
                    Message::MANIFEST_LAYER_SUMMARY_INVALID->getMessage($name),
                );
            }

            // an explicit `null` is a value of the wrong type, not an absent key.
            $recommends = array_key_exists('recommended', $body) ? $body['recommended'] : false;

            if (!is_bool($recommends)) {
                throw new RuntimeException(
                    Message::MANIFEST_LAYER_RECOMMENDED_INVALID->getMessage($name),
                );
            }

            if (!self::isNames($body['requires-tools'] ?? [])) {
                throw new RuntimeException(
                    Message::MANIFEST_LAYER_TOOLS_INVALID->getMessage($name),
                );
            }

            // A layer without `group` is in the group without a name; a group named by an empty string is a mistake.
            $group = array_key_exists('group', $body) ? $body['group'] : '';

            if (!is_string($group) || ($group === '' && array_key_exists('group', $body))) {
                throw new RuntimeException(
                    Message::MANIFEST_LAYER_GROUP_INVALID->getMessage($name),
                );
            }

            $needs = $body['requires-groups'] ?? [];

            if (!self::isNames($needs)) {
                throw new RuntimeException(
                    Message::MANIFEST_LAYER_REQUIRES_INVALID->getMessage($name),
                );
            }

            // A layer is always in its own group, so requiring it would require nothing.
            if (in_array($group, $needs, true)) {
                throw new RuntimeException(
                    Message::MANIFEST_LAYER_REQUIRES_OWN_GROUP->getMessage($name, $group),
                );
            }

            if ($recommends) {
                $recommended[$group][] = $name;
            }

            if ($needs !== []) {
                $requires[$name] = $needs;
            }

            $groups[$name] = $group;
            $bodies[$name] = array_diff_key($body, array_flip(self::LAYER_KEYS));

            self::assertKeys($bodies[$name], self::MANIFEST_KEYS, [...self::LAYER_KEYS, ...self::MANIFEST_KEYS], "{$name}");

            $this->validate(self::overlay($raw, $bodies[$name]), $inline);
        }

        // The recommended layer is what a chooser offers already selected, so a group names at most one.
        foreach ($recommended as $group => $names) {
            if (count($names) > 1) {
                throw new RuntimeException(
                    $group === ''
                        ? Message::MANIFEST_LAYER_RECOMMENDED_MANY->getMessage(implode(', ', $names))
                        : Message::MANIFEST_LAYER_RECOMMENDED_MANY_GROUP->getMessage($group, implode(', ', $names)),
                );
            }
        }

        foreach ($requires as $name => $needs) {
            foreach ($needs as $group) {
                if (!in_array($group, $groups, true)) {
                    throw new RuntimeException(
                        Message::MANIFEST_LAYER_GROUP_UNKNOWN->getMessage($name, $group),
                    );
                }
            }
        }

        return [
            'bodies' => $bodies,
            'layers' => new ProviderLayers($groups, $requires, $bodies !== [] && !array_key_exists('copy', $raw)),
        ];
    }

    /**
     * Lays a map of a layer over the one of its provider key by key: two objects are merged at each level, and any
     * other value of the layer, a list included, replaces the one of the provider.
     *
     * @param array<mixed> $base Map of the provider.
     * @param array<mixed> $layer Map of the layer.
     *
     * @return array<mixed> Merged map; a name PHP stores as an integer key keeps it.
     */
    private static function combine(array $base, array $layer): array
    {
        foreach ($layer as $key => $value) {
            $own = $base[$key] ?? null;

            $base[$key] = is_array($own) && is_array($value) && !self::isList($own) && !self::isList($value)
                ? self::combine($own, $value)
                : $value;
        }

        return $base;
    }

    /**
     * Returns the groups a selection lacks and its layers require, or holds two layers of, each with the layers that
     * complete it: those whose own required groups the selection holds or gains.
     *
     * @param ProviderLayers $catalog Layers the provider declares.
     * @param list<string> $layers Layers the project selects.
     *
     * @return array<string, list<string>> Layers of each missing group, in declaration order; empty when a missing group
     * offers no such layer, so no one command completes the selection.
     */
    private static function completions(ProviderLayers $catalog, array $layers): array
    {
        $taken = array_map($catalog->group(...), $layers);
        $missing = [];

        foreach ($layers as $layer) {
            foreach ($catalog->requires[$layer] ?? [] as $group) {
                if (!in_array($group, $taken, true)) {
                    // Kept as a value too: PHP turns a group named with digits into an integer key.
                    $missing[$group] = $group;
                }
            }
        }

        // A group that holds two selected layers takes one again; the layers without a group are left as they are.
        foreach (array_diff(array_diff_assoc($taken, array_unique($taken)), ['']) as $group) {
            $missing[$group] = $group;
        }

        $groups = [
            ...$taken,
            ...$missing,
        ];

        $completions = [];

        foreach ($missing as $group) {
            $completions[$group] = array_values(
                array_filter(
                    $catalog->members($group),
                    static fn(string $layer): bool => array_diff($catalog->requires[$layer] ?? [], $groups) === [],
                ),
            );

            if ($completions[$group] === []) {
                return [];
            }
        }

        return $completions;
    }

    /**
     * Returns whether `$value` is a list with items, which a layer replaces whole.
     *
     * @param array<mixed> $value Decoded value.
     *
     * @return bool `true` for a non-empty list; `false` for an object or an empty value.
     */
    private static function isList(array $value): bool
    {
        return $value !== [] && array_is_list($value);
    }

    /**
     * Returns whether `$value` is a list of non-empty strings, such as the names in `requires-tools` and
     * `requires-groups`.
     *
     * @param mixed $value Raw value.
     *
     * @return bool `true` for a list, possibly empty, whose entries are non-empty strings; `false` otherwise.
     *
     * @phpstan-assert-if-true list<non-empty-string> $value
     */
    private static function isNames(mixed $value): bool
    {
        return is_array($value)
            && array_is_list($value)
            && array_filter($value, static fn(mixed $name): bool => !is_string($name) || $name === '') === [];
    }

    /**
     * Lays the body of a layer over the body of its provider.
     *
     * A value that is not of the kind its key holds is kept as it is, for {@see self::validate()} to reject.
     *
     * @param array<mixed> $base Raw body of the provider, without `layers`.
     * @param array<mixed> $layer Raw body of the layer, without the keys that only describe it.
     *
     * @return array<mixed> Raw body of the provider with the layer laid over it.
     */
    private static function overlay(array $base, array $layer): array
    {
        foreach ($layer as $key => $value) {
            $own = $base[$key] ?? null;

            $base[$key] = match (true) {
                !is_array($own) || !is_array($value) => $value,
                in_array($key, self::LIST_KEYS, true) => [...$own, ...$value],
                $key === 'modes' || $key === 'merge' => self::replace($own, $value),
                // The `composer` sections are merged key by key, the layer winning on a key both give.
                default => self::combine($own, $value),
            };
        }

        return $base;
    }

    /**
     * Lays the `modes` or `merge` map of a layer over the one built so far, by pattern whatever its spelling, as
     * {@see self::validateEnumMap()} reads them.
     *
     * The first spelling the layer declares replaces every entry with the same pattern, where the first of them stands,
     * so a glob keeps its place among the others; a later spelling in the layer follows it, so it does not count. Every
     * key is kept as written, for {@see self::validate()} to check.
     *
     * @param array<mixed> $base Map built so far.
     * @param array<mixed> $layer Map of the layer.
     *
     * @return array<mixed> Map with the entries of the layer.
     */
    private static function replace(array $base, array $layer): array
    {
        $declared = [];

        foreach ($layer as $pattern => $value) {
            // PHP turns integer-like patterns ("123") into integer array keys.
            $name = PathValidator::normalize((string) $pattern);

            if (in_array($name, $declared, true)) {
                $base[$pattern] = $value;

                continue;
            }

            $declared[] = $name;
            $composed = [];

            foreach ($base as $held => $entry) {
                if (PathValidator::normalize((string) $held) !== $name) {
                    $composed[$held] = $entry;
                } elseif (!array_key_exists($pattern, $composed)) {
                    $composed[$pattern] = $value;
                }
            }

            $base = $composed + [$pattern => $value];
        }

        return $base;
    }

    /**
     * Returns the layers of `$candidates` that can each replace the only selected layer of a provider that ships its
     * files only through layers.
     *
     * @param ProviderLayers $catalog Layers the provider declares.
     * @param list<string> $layers Layers the project selects.
     * @param list<string> $candidates Layers that could take the place of the selected one, in declaration order.
     *
     * @return list<string> Those layers, in declaration order; empty when the selection keeps another layer, or the
     * provider ships files of its own.
     */
    private static function replacements(ProviderLayers $catalog, array $layers, array $candidates): array
    {
        if (count($layers) !== 1 || !$catalog->required) {
            return [];
        }

        return array_values(
            array_filter(
                $candidates,
                static fn(string $layer): bool => ($catalog->requires[$layer] ?? []) === [],
            ),
        );
    }

    /**
     * Validates the optional `composer` key: the sections of the root `composer.json` this provider contributes to
     * when the project adds it with `scaffold add`.
     *
     * @param array<mixed> $raw Raw manifest array.
     *
     * @throws RuntimeException when `composer` is not an object, names a section a provider cannot contribute, holds a
     * section that is not an object, contributes `extra.scaffold`, or requires a package without a version constraint.
     *
     * @return array<string, array<array-key, mixed>> Contributions keyed by section, without the empty sections.
     */
    private function validateComposer(array $raw): array
    {
        if (!array_key_exists('composer', $raw)) {
            return [];
        }

        $composer = $raw['composer'];

        if (!is_array($composer) || ($composer !== [] && array_is_list($composer))) {
            throw new RuntimeException(
                Message::MANIFEST_COMPOSER_NOT_OBJECT->getMessage(),
            );
        }

        $sections = [];

        foreach ($composer as $section => $values) {
            if (!in_array($section, self::COMPOSER_SECTIONS, true)) {
                throw new RuntimeException(
                    Message::MANIFEST_COMPOSER_SECTION_UNKNOWN->getMessage(
                        $section,
                        implode(', ', self::COMPOSER_SECTIONS),
                    ),
                );
            }

            if (!is_array($values) || ($values !== [] && array_is_list($values))) {
                throw new RuntimeException(
                    Message::MANIFEST_COMPOSER_SECTION_NOT_OBJECT->getMessage($section),
                );
            }

            // Which providers may write is the one thing a provider can never grant, to itself or to another.
            if ($section === 'extra' && array_key_exists('scaffold', $values)) {
                throw new RuntimeException(
                    Message::MANIFEST_COMPOSER_SCAFFOLD_FORBIDDEN->getMessage(),
                );
            }

            if ($section === 'require' || $section === 'require-dev') {
                foreach ($values as $name => $constraint) {
                    if (!is_string($constraint) || $constraint === '') {
                        throw new RuntimeException(
                            Message::MANIFEST_COMPOSER_REQUIREMENT_INVALID->getMessage($section, (string) $name),
                        );
                    }
                }
            }

            if ($values !== []) {
                $sections[$section] = $values;
            }
        }

        return $sections;
    }

    /**
     * Validates the required `copy` list, normalising string entries to `{from, to}` pairs with the same path, and
     * every path to forward slashes without empty or `.` segments.
     *
     * @param array<mixed> $raw Raw manifest array.
     *
     * @throws RuntimeException when `copy` is missing, empty, not a list, or holds an invalid entry.
     *
     * @return list<array{from: string, to: string}> List of normalised entries; both fields are non-empty, relative,
     * non-traversal canonical paths with forward slashes.
     */
    private function validateCopy(array $raw): array
    {
        if (!array_key_exists('copy', $raw) || !is_array($raw['copy'])) {
            throw new RuntimeException(
                Message::MANIFEST_COPY_MISSING->getMessage(),
            );
        }

        if ($raw['copy'] !== [] && !array_is_list($raw['copy'])) {
            throw new RuntimeException(
                Message::MANIFEST_COPY_NOT_LIST->getMessage(),
            );
        }

        if ($raw['copy'] === []) {
            throw new RuntimeException(
                Message::MANIFEST_COPY_EMPTY->getMessage(),
            );
        }

        $entries = [];

        foreach ($raw['copy'] as $entry) {
            if (is_string($entry)) {
                $this->assertSafeRelativePath($entry, 'copy');

                $path = PathValidator::normalize($entry);

                $entries[] = ['from' => $path, 'to' => $path];

                continue;
            }

            if (is_array($entry) && isset($entry['from'], $entry['to'])) {
                $this->assertSafeRelativePath($entry['from'], 'copy.from');
                $this->assertSafeRelativePath($entry['to'], 'copy.to');

                $entries[] = [
                    'from' => PathValidator::normalize($entry['from']),
                    'to' => PathValidator::normalize($entry['to']),
                ];

                continue;
            }

            throw new RuntimeException(
                Message::MANIFEST_COPY_ENTRY_INVALID->getMessage(),
            );
        }

        return $entries;
    }

    /**
     * Validates the optional `modes` or `merge` key: an object that maps safe patterns to values of `$enum`.
     *
     * @template TEnum of BackedEnum
     *
     * @param array<mixed> $raw Raw manifest array.
     * @param string $key Manifest key to validate (`modes` or `merge`).
     * @param class-string<TEnum> $enum Enum whose backing values the map may use.
     * @param string $label Name of one value in the error messages (`mode` or `strategy`).
     * @param bool $rejectList Whether a non-empty list is rejected as not an object.
     *
     * @throws RuntimeException when the key is not an object or holds an unsafe pattern or unknown value.
     *
     * @return array<array-key, TEnum> Values keyed by pattern; integer-like patterns become integer keys.
     */
    private function validateEnumMap(array $raw, string $key, string $enum, string $label, bool $rejectList): array
    {
        if (!array_key_exists($key, $raw)) {
            return [];
        }

        $map = $raw[$key];

        if (!is_array($map) || ($rejectList && $map !== [] && array_is_list($map))) {
            throw new RuntimeException(
                Message::MANIFEST_MAP_NOT_OBJECT->getMessage($key),
            );
        }

        $resolved = [];

        foreach ($map as $pattern => $value) {
            // PHP turns integer-like patterns ("123") into integer array keys.
            $pattern = (string) $pattern;

            $this->assertSafeRelativePath($pattern, $key);

            if (!is_string($value)) {
                throw new RuntimeException(
                    Message::MANIFEST_MAP_VALUE_NOT_STRING->getMessage($key, $pattern),
                );
            }

            // Two spellings of one pattern (`*.txt`, `./*.txt`) are one rule: the first one declared wins.
            $resolved[PathValidator::normalize($pattern)] ??= $enum::tryFrom($value) ?? throw new RuntimeException(
                Message::MANIFEST_MAP_VALUE_INVALID->getMessage(
                    $key,
                    $pattern,
                    $label,
                    $value,
                    implode(', ', array_column($enum::cases(), 'value')),
                ),
            );
        }

        return $resolved;
    }

    /**
     * Validates the optional `exclude` key.
     *
     * @param array<mixed> $raw Raw manifest array.
     *
     * @throws RuntimeException when `exclude` is not an array or holds an unsafe pattern.
     *
     * @return list<string> List of non-empty, relative, non-traversal patterns.
     */
    private function validateExclude(array $raw): array
    {
        if (!array_key_exists('exclude', $raw)) {
            return [];
        }

        if (!is_array($raw['exclude'])) {
            throw new RuntimeException(
                Message::MANIFEST_EXCLUDE_NOT_ARRAY->getMessage(),
            );
        }

        $patterns = [];

        foreach ($raw['exclude'] as $pattern) {
            $this->assertSafeRelativePath($pattern, 'exclude');

            $patterns[] = PathValidator::normalize($pattern);
        }

        return $patterns;
    }

    /**
     * Validates the optional `extends` key: the provider package names this provider layers on.
     *
     * @param array<mixed> $raw Raw manifest array.
     *
     * @throws RuntimeException when `extends` is not a list or holds an entry that is not a non-empty string.
     *
     * @return list<non-empty-string> Provider names in declaration order, without duplicates.
     */
    private function validateExtends(array $raw): array
    {
        if (!array_key_exists('extends', $raw)) {
            return [];
        }

        $extends = $raw['extends'];

        if (!is_array($extends) || !array_is_list($extends)) {
            throw new RuntimeException(
                Message::MANIFEST_EXTENDS_NOT_LIST->getMessage(),
            );
        }

        $names = [];

        foreach ($extends as $name) {
            if (!is_string($name) || $name === '') {
                throw new RuntimeException(
                    Message::MANIFEST_ENTRY_EMPTY->getMessage('extends'),
                );
            }

            if (!in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Rejects top-level keys outside the allowed set.
     *
     * @param array<mixed> $raw Raw manifest array.
     * @param bool $inline Whether the consumer-side keys are allowed too.
     *
     * @throws RuntimeException when a key is not allowed.
     */
    private function validateKeys(array $raw, bool $inline): void
    {
        $allowed = $inline ? [...self::MANIFEST_KEYS, ...self::CONSUMER_KEYS] : self::MANIFEST_KEYS;

        self::assertKeys($raw, $allowed, [...$allowed, 'layers']);
    }

    /**
     * Validates the optional `remove` key: destinations this provider takes away from the providers applied before it.
     *
     * @param array<mixed> $raw Raw manifest array.
     *
     * @throws RuntimeException when `remove` is not a list or holds an unsafe pattern.
     *
     * @return list<string> Non-empty, relative, non-traversal destination paths or patterns with forward slashes.
     */
    private function validateRemove(array $raw): array
    {
        if (!array_key_exists('remove', $raw)) {
            return [];
        }

        $remove = $raw['remove'];

        if (!is_array($remove) || !array_is_list($remove)) {
            throw new RuntimeException(
                Message::MANIFEST_REMOVE_NOT_LIST->getMessage(),
            );
        }

        $patterns = [];

        foreach ($remove as $pattern) {
            $this->assertSafeRelativePath($pattern, 'remove');

            $patterns[] = PathValidator::normalize($pattern);
        }

        return $patterns;
    }
}
