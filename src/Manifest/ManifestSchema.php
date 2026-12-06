<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Manifest;

use BackedEnum;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Merge\MergeStrategyKind;
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;

use function array_column;
use function array_is_list;
use function array_key_exists;
use function implode;
use function in_array;
use function is_array;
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
        'scripts',
    ];
    /**
     * Consumer-side keys that may share the inline `extra.scaffold` block with the manifest body.
     */
    private const array CONSUMER_KEYS = [
        'allowed-packages',
        'auto',
        'ignore',
        'manifest',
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
     * Validates the optional `composer` key: the sections of the root `composer.json` this provider contributes to
     * when the project adds it with `scaffold add`.
     *
     * @param array<mixed> $raw Raw manifest array.
     *
     * @throws RuntimeException when `composer` is not an object, names a section a provider cannot contribute, holds a
     * section that is not an object, or contributes `extra.scaffold`.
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

            throw new RuntimeException(Message::MANIFEST_COPY_ENTRY_INVALID->getMessage());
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

        sort($allowed);

        foreach ($raw as $key => $_) {
            $key = (string) $key;

            if (!in_array($key, $allowed, true)) {
                throw new RuntimeException(
                    Message::MANIFEST_KEY_UNKNOWN->getMessage($key, implode(', ', $allowed)),
                );
            }
        }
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
