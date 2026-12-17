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
 * Validates a provider manifest, resolves its layers and normalises it into typed entries.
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
     * Sections of the root `composer.json` the manifest `composer` key may contribute to.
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
     * Consumer-side keys that may share the inline `extra.scaffold` block.
     */
    private const array CONSUMER_KEYS = [
        'allowed-packages',
        'auto',
        'ignore',
        'layer',
        'manifest',
    ];

    /**
     * Keys of a layer that only describe it.
     */
    private const array LAYER_KEYS = [
        'group',
        'recommended',
        'requires-groups',
        'requires-tools',
        'summary',
    ];

    /**
     * Keys whose values a layer adds to those of its provider.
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
     * @param bool $inline Whether the consumer-side keys may share the block.
     *
     * @throws RuntimeException when `layers` or a layer is malformed, or a layer requires a group no layer declares.
     *
     * @return ProviderLayers Groups of the layers, the groups they require and whether the provider needs one.
     */
    public function layers(array $raw, bool $inline = false): ProviderLayers
    {
        return $this->check($raw, $inline)['layers'];
    }

    /**
     * Returns the manifest a project gets from a provider: its body with the selected layers laid over it in order.
     *
     * @param array<mixed> $raw Raw manifest array.
     * @param list<string> $layers Layers the project selects, in any order, empty for none.
     * @param bool $inline Whether the consumer-side keys may share the block.
     *
     * @throws RuntimeException when the layers are invalid, or the selection is unknown, conflicting or incomplete.
     *
     * @return array<mixed> Raw manifest to pass to {@see self::validate()}.
     */
    public function resolve(array $raw, array $layers, bool $inline = false): array
    {
        return $this->select($raw, $layers, $inline)['manifest'];
    }

    /**
     * Returns the manifest of {@see self::resolve()} with the `copy` list of each selected layer that ships files.
     *
     * @param array<mixed> $raw Raw manifest array.
     * @param list<string> $layers Layers the project selects, in any order, empty for none.
     * @param bool $inline Whether the consumer-side keys may share the block.
     *
     * @throws RuntimeException in the cases {@see self::resolve()} lists.
     *
     * @return array{manifest: array<mixed>, copies: array<array-key, mixed>} Raw manifest and `copy` by layer.
     */
    public function select(array $raw, array $layers, bool $inline = false): array
    {
        $checked = $this->check($raw, $inline);

        $bodies = $checked['bodies'];
        $catalog = $checked['layers'];

        unset($raw['layers'], $raw['groups']);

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

            if ($other !== null && !in_array($group, $catalog->multiple, true)) {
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
     * @param array<mixed> $raw Decoded JSON content of the manifest, or the inline `extra.scaffold` array.
     * @param bool $inline `true` when `$raw` is the inline `extra.scaffold` block, which may carry consumer-side keys.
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
     * Typed manifest.
     */
    public function validate(array $raw, bool $inline = false): array
    {
        $this->validateKeys($raw, $inline);

        return [
            'copy' => $this->validateCopy($raw),
            'exclude' => $this->validatePatterns($raw, 'exclude', Message::MANIFEST_EXCLUDE_NOT_ARRAY, false),
            'modes' => $this->validateEnumMap($raw, 'modes', FileMode::class, 'mode', false),
            'merge' => $this->validateEnumMap($raw, 'merge', MergeStrategyKind::class, 'strategy', true),
            'extends' => $this->validateExtends($raw),
            'remove' => $this->validatePatterns($raw, 'remove', Message::MANIFEST_REMOVE_NOT_LIST, true),
            'composer' => $this->validateComposer($raw),
        ];
    }

    /**
     * Records the `modes` and `merge` entries of a selected layer, checking them against the earlier selected layers.
     *
     * @param array<string, array<array-key, array{array-key, string}>> $declared First layer and value of each entry.
     * @param array-key $layer Name of the selected layer.
     * @param array<mixed> $body Raw body of the layer, validated with the body of its provider.
     *
     * @throws RuntimeException when a layer selected before this one declares an entry with another value.
     *
     * @return array<string, array<array-key, array{array-key, string}>> `$declared` with the layer entries.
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
     * Rejects a key outside `$accepted`, naming the keys valid at that position.
     *
     * @param array<mixed> $raw Raw manifest or layer body.
     * @param list<string> $accepted Keys `$raw` may hold.
     * @param list<string> $valid Keys valid at that position, named in the error.
     * @param string|null $layer Name of the layer `$raw` is the body of, `null` for the manifest.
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
     * Asserts that `$path` is a non-empty relative string without `..` segments.
     *
     * @param mixed $path Candidate path.
     * @param string $key Name of the manifest key being validated.
     *
     * @throws RuntimeException when the path is empty, absolute or holds a `..` segment.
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
     * @param bool $inline Whether the consumer-side keys may share the block.
     *
     * @throws RuntimeException in the cases {@see self::layers()} lists.
     *
     * @return array{bodies: array<array-key, array<mixed>>, layers: ProviderLayers} Layer bodies by name, and layers.
     */
    private function check(array $raw, bool $inline): array
    {
        $layers = $raw['layers'] ?? [];
        $declared = $raw['groups'] ?? [];

        unset($raw['layers'], $raw['groups']);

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

            // An explicit `null` is a value of the wrong type, not an absent key.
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

            // A layer without `group` is in the unnamed group; an empty group name is a mistake.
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

        $multiple = self::validateGroups($declared, $groups);

        // A chooser preselects the recommended layer, so a group names at most one unless it takes several.
        foreach ($recommended as $group => $names) {
            // Compared as keys: PHP turns a group named with digits into an integer key on both sides.
            if (count($names) > 1 && !array_key_exists($group, array_flip($multiple))) {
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
            'layers' => new ProviderLayers(
                $groups,
                $requires,
                $bodies !== [] && !array_key_exists('copy', $raw),
                $multiple,
            ),
        ];
    }

    /**
     * Lays a map of a layer over the one of its provider key by key, a list or scalar replacing the provider value.
     *
     * @param array<mixed> $base Map of the provider.
     * @param array<mixed> $layer Map of the layer.
     *
     * @return array<mixed> Merged map.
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
     * Returns the groups a selection lacks or holds two layers of, each with the layers that complete it.
     *
     * @param ProviderLayers $catalog Layers the provider declares.
     * @param list<string> $layers Layers the project selects.
     *
     * @return array<string, list<string>> Layers of each missing group, empty when a group has none.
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

        // A group that holds two selected layers takes one again, unless it takes several; the layers without a group
        // are left as they are.
        foreach (array_diff(array_diff_assoc($taken, array_unique($taken)), ['', ...$catalog->multiple]) as $group) {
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
     * Returns whether `$value` is a non-empty list, which a layer replaces whole.
     *
     * @param array<mixed> $value Decoded value.
     *
     * @return bool `true` for a non-empty list, `false` for an object or an empty value.
     */
    private static function isList(array $value): bool
    {
        return $value !== [] && array_is_list($value);
    }

    /**
     * Returns whether `$value` is a list of non-empty strings.
     *
     * @param mixed $value Raw value.
     *
     * @return bool `true` for a possibly empty list of non-empty strings, `false` otherwise.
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
     * Lays the body of a layer over the body of its provider, leaving a value of the wrong kind for validation.
     *
     * @param array<mixed> $base Raw body of the provider, without `layers`.
     * @param array<mixed> $layer Raw body of the layer, without its descriptive keys.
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
                // The `composer` sections merge key by key, the layer winning.
                default => self::combine($own, $value),
            };
        }

        return $base;
    }

    /**
     * Lays the `modes` or `merge` map of a layer over the one built so far, matching patterns whatever their spelling.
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
     * Returns the layers of `$candidates` that can replace the only selected layer of a layers-only provider.
     *
     * @param ProviderLayers $catalog Layers the provider declares.
     * @param list<string> $layers Layers the project selects.
     * @param list<string> $candidates Layers that could replace the selected one, in declaration order.
     *
     * @return list<string> Those layers, empty when the selection holds several layers or the provider ships files.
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
     * Validates the optional `composer` key, the sections of the root `composer.json` the provider contributes to.
     *
     * @param array<mixed> $raw Raw manifest array.
     *
     * @throws RuntimeException when `composer` or a section is malformed, forbidden or lacks a version constraint.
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

            // A provider can never grant which providers may write.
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
     * Validates the required `copy` list, normalising every entry to a `{from, to}` pair.
     *
     * @param array<mixed> $raw Raw manifest array.
     *
     * @throws RuntimeException when `copy` is missing, empty, not a list, or holds an invalid entry.
     *
     * @return list<array{from: string, to: string}> Entries with canonical relative paths.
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
     * Validates the optional `modes` or `merge` key, an object that maps safe patterns to values of `$enum`.
     *
     * @template TEnum of BackedEnum
     *
     * @param array<mixed> $raw Raw manifest array.
     * @param string $key Manifest key to validate, `modes` or `merge`.
     * @param class-string<TEnum> $enum Enum whose backing values the map may use.
     * @param string $label Name of one value in the error messages.
     * @param bool $rejectList Whether a non-empty list is rejected as not an object.
     *
     * @throws RuntimeException when the key is not an object or holds an unsafe pattern or unknown value.
     *
     * @return array<array-key, TEnum> Values keyed by pattern.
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

            // Two spellings of one pattern are one rule: the first declared wins.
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
     * Validates the optional `extends` key, the names of the providers this one extends.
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
     * Validates the `groups` key against the groups the layers declare.
     *
     * @param mixed $raw Raw value of `groups`.
     * @param array<array-key, string> $groups Group by layer name, empty for no group.
     *
     * @throws RuntimeException when `groups` or a group is malformed, or names a group no layer declares.
     *
     * @return list<string> Groups a project may select several layers of.
     */
    private static function validateGroups(mixed $raw, array $groups): array
    {
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            throw new RuntimeException(
                Message::MANIFEST_GROUPS_NOT_OBJECT->getMessage(),
            );
        }

        $multiple = [];

        foreach ($raw as $name => $settings) {
            // PHP turns a group named with digits into an integer key.
            $name = (string) $name;

            if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
                throw new RuntimeException(
                    Message::MANIFEST_GROUP_INVALID->getMessage($name),
                );
            }

            foreach ($settings as $key => $_) {
                if (!in_array($key, ['multiple', 'summary'], true)) {
                    throw new RuntimeException(
                        Message::MANIFEST_GROUP_KEY_UNKNOWN->getMessage($name, $key),
                    );
                }
            }

            // An explicit `null` is a value of the wrong type, not an absent key.
            $many = array_key_exists('multiple', $settings) ? $settings['multiple'] : false;

            if (!is_bool($many)) {
                throw new RuntimeException(
                    Message::MANIFEST_GROUP_MULTIPLE_INVALID->getMessage($name),
                );
            }

            if (array_key_exists('summary', $settings) && (!is_string($settings['summary']) || $settings['summary'] === '')) {
                throw new RuntimeException(
                    Message::MANIFEST_GROUP_SUMMARY_INVALID->getMessage($name),
                );
            }

            // The layers without `group` form the unnamed group, which cannot be declared.
            if ($name === '' || !in_array($name, $groups, true)) {
                throw new RuntimeException(
                    Message::MANIFEST_GROUP_UNDECLARED->getMessage($name),
                );
            }

            if ($many) {
                $multiple[] = $name;
            }
        }

        return $multiple;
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

        self::assertKeys($raw, $allowed, [...$allowed, 'groups', 'layers']);
    }

    /**
     * Validates the optional `exclude` or `remove` key, a list of safe patterns.
     *
     * @param array<mixed> $raw Raw manifest array.
     * @param string $key Manifest key to validate, `exclude` or `remove`.
     * @param Message $invalid Error when the key is not an array, or is not a list with `$list`.
     * @param bool $list Whether the key must be a list.
     *
     * @throws RuntimeException when the key is not an array or list, or holds an unsafe pattern.
     *
     * @return list<string> Canonical relative paths or patterns.
     */
    private function validatePatterns(array $raw, string $key, Message $invalid, bool $list): array
    {
        if (!array_key_exists($key, $raw)) {
            return [];
        }

        $patterns = $raw[$key];

        if (!is_array($patterns) || ($list && !array_is_list($patterns))) {
            throw new RuntimeException(
                $invalid->getMessage(),
            );
        }

        $normalized = [];

        foreach ($patterns as $pattern) {
            $this->assertSafeRelativePath($pattern, $key);

            $normalized[] = PathValidator::normalize($pattern);
        }

        return $normalized;
    }
}
