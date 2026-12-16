<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold\Lock;

use JsonException;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Manifest\FileMode;
use PHPForge\Scaffold\Merge\MergeStrategyKind;
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;
use stdClass;

use function array_column;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_key_exists;
use function array_map;
use function array_search;
use function count;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_bool;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function preg_match;
use function property_exists;
use function rtrim;

/**
 * Reads and writes `scaffold-lock.json`, which records the provider and hashes of every scaffolded file, and under
 * `composer` what `add` wrote into the root `composer.json`.
 *
 * @phpstan-type LockEntry array{
 *   hash: string,
 *   provider: string,
 *   source: string,
 *   mode: string,
 *   stub-hash?: string,
 *   merge?: string,
 *   ejected?: bool,
 *   adopted?: bool,
 * }
 * @phpstan-type LockProvider array{version: string, path: string}
 * @phpstan-type LockRecord stdClass&object{
 *   created: list<non-empty-list<string>>,
 *   entries: non-empty-list<stdClass&object{
 *     path: non-empty-list<string>,
 *     item?: mixed,
 *     value?: mixed,
 *     providers: non-empty-list<string>,
 *   }>,
 * }
 */
final class LockFile
{
    /**
     * What each entry key that this class manages must hold; {@see self::write()} carries other entry keys over from
     * disk.
     */
    private const array ENTRY = [
        'adopted' => 'true or false',
        'ejected' => 'true or false',
        'hash' => 'a string',
        'merge' => 'ini, json, list or text',
        'mode' => 'append, prepend, preserve or replace',
        'provider' => 'a string',
        'source' => self::RELATIVE,
        'stub-hash' => 'a string',
    ];
    /**
     * Top-level keys that this class manages; {@see self::write()} carries the other ones over from disk.
     */
    private const array KEYS = [
        'composer',
        'files',
        'providers',
    ];
    /**
     * What a destination and a source must be: the canonical form scaffold writes, which never leaves its root.
     */
    private const string RELATIVE = 'a relative path without empty, "." or ".." segments';

    /**
     * @var array{
     *   providers: array<string, LockProvider>,
     *   files: array<array-key, LockEntry>,
     * }|null Cached lock data to avoid redundant file reads. Set to `null` when the cache is invalidated.
     */
    private array|null $cache = null;
    /**
     * @var LockRecord|null Value of the top-level `composer` key, decoded with objects kept apart from lists so it is
     * written back unchanged, or `null` when the lock has none.
     */
    private object|null $composer = null;
    /**
     * @var array<array-key, array<array-key, mixed>> Entry keys outside {@see self::ENTRY} found in the lock on disk,
     * keyed by destination.
     */
    private array $unknownEntryKeys = [];
    /**
     * @var array<array-key, mixed>|null Top-level keys other than `providers`, `files` and `composer` found in the lock
     * on disk, or `null` when the lock has not been read yet.
     */
    private array|null $unknownKeys = null;

    /**
     * Creates a lock-file store for a project.
     *
     * @param string $projectRoot Absolute path to the project root that holds `scaffold-lock.json`.
     */
    public function __construct(private readonly string $projectRoot) {}

    /**
     * Returns the record of what `add` wrote into the root `composer.json`, as the top-level `composer` key holds it.
     *
     * @throws RuntimeException when the file exists but cannot be read, is not a JSON object, or is not valid.
     *
     * @return LockRecord|null Value of the key with objects kept apart from lists; `null` when the lock or the key is
     * absent.
     */
    public function composer(): mixed
    {
        $this->read();

        return $this->composer;
    }

    /**
     * Returns `true` when `scaffold-lock.json` exists on disk.
     *
     * @return bool `true` when the lock file exists, `false` otherwise.
     */
    public function exists(): bool
    {
        return is_file($this->getPath());
    }

    /**
     * Returns the absolute path to `scaffold-lock.json`.
     *
     * @return string Absolute path to the lock file under the project root.
     */
    public function getPath(): string
    {
        return rtrim($this->projectRoot, '/\\') . DIRECTORY_SEPARATOR . 'scaffold-lock.json';
    }

    /**
     * Reads and returns the lock data, or a default empty structure when the file does not exist.
     *
     * @throws RuntimeException when the file exists but cannot be read or decoded as a JSON object, or a key does not
     * hold what scaffold writes there; the message names the file and the JSON error or the key, and reports Git
     * conflict markers when present.
     *
     * @return array{
     *   providers: array<string, LockProvider>,
     *   files: array<array-key, LockEntry>,
     * } Lock data; integer-like destinations (`"123"`) come back as integer `files` keys.
     */
    public function read(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $path = $this->getPath();

        if (!is_file($path)) {
            $this->unknownKeys = [];
            $this->unknownEntryKeys = [];
            $this->cache = ['providers' => [], 'files' => []];

            return $this->cache;
        }

        $content = Filesystem::read($path, Message::LOCK_UNREADABLE->getMessage($path));

        try {
            // Objects are kept apart from lists, so the `composer` record is written back as it is.
            $exact = json_decode($content, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(
                self::decodeErrorMessage($path, $content, $e),
                0,
                $e,
            );
        }

        if (!$exact instanceof stdClass) {
            throw new RuntimeException(
                Message::LOCK_NOT_OBJECT->getMessage($path),
            );
        }

        /** @var array<mixed> $decoded */
        $decoded = json_decode($content, associative: true);

        $problem = self::problem($decoded);
        $composer = get_object_vars($exact)['composer'] ?? null;

        if ($composer !== null && !self::isRecord($composer)) {
            $problem = ['composer', 'the record of what add wrote into composer.json'];
        }

        if ($problem !== null) {
            throw new RuntimeException(
                Message::LOCK_INVALID->getMessage($path, ...$problem),
            );
        }

        $this->composer = $composer;
        $this->unknownKeys = array_diff_key($decoded, array_flip(self::KEYS));

        /**
         * @var array{
         *   providers: array<string, LockProvider>,
         *   files: array<array-key, LockEntry>,
         * } $normalized */
        $normalized = ['providers' => $decoded['providers'] ?? [], 'files' => $decoded['files'] ?? []];

        $this->unknownEntryKeys = array_filter(
            array_map(static fn(array $entry): array => array_diff_key($entry, self::ENTRY), $normalized['files']),
        );
        $this->cache = $normalized;

        return $this->cache;
    }

    /**
     * Writes lock data atomically with `providers` and `files` as objects sorted by key, carrying over unknown
     * top-level keys, the unknown keys of entries still present in `$data`, and the `composer` record unless `$data`
     * gives one. A lock that would record nothing is deleted instead.
     *
     * @param array{
     *   providers: array<string, LockProvider>,
     *   files: array<array-key, LockEntry>,
     *   composer?: LockRecord|null,
     * } $data Lock data to persist; a `composer` key replaces the record, and `null` there takes it away.
     *
     * @throws RuntimeException when the data cannot be encoded, the existing lock cannot be read, or the file cannot
     * be written or deleted.
     */
    public function write(array $data): void
    {
        if ($this->unknownKeys === null) {
            // Load the keys to preserve from the lock on disk before replacing it.
            $this->read();
        }

        $this->cache = null;

        $path = $this->getPath();

        $files = $data['files'];

        foreach ($this->unknownEntryKeys as $destination => $extra) {
            if (isset($files[$destination])) {
                $files[$destination] += $extra;
            }
        }

        $composer = array_key_exists('composer', $data) ? $data['composer'] : $this->composer;

        $payload = [
            'providers' => self::sortedMap($data['providers']),
            'files' => self::sortedMap($files),
        ];

        if ($composer !== null) {
            $payload['composer'] = $composer;
        }

        $payload += $this->unknownKeys ?? [];

        // A lock that records nothing stands for no lock, as in a project that never added a provider.
        if (count($payload) === 2 && $data['providers'] === [] && $files === []) {
            if (is_file($path)) {
                Filesystem::remove($path, Message::LOCK_UNWRITABLE->getMessage($path));
            }
        } else {
            try {
                $json = json_encode(
                    $payload,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
                ) . "\n";
            } catch (JsonException $e) {
                throw new RuntimeException(
                    Message::LOCK_ENCODE_FAILED->getMessage($path, $e->getMessage()),
                    0,
                    $e,
                );
            }

            Filesystem::writeAtomic($path, $json, Message::LOCK_UNWRITABLE->getMessage($path));
        }

        // A later write of this instance carries the record it has just written, not the one it read.
        $this->composer = $composer;
    }

    /**
     * Builds the error message for a lock file that is not valid JSON, pointing out Git conflict markers when present.
     *
     * @param string $path Absolute path to the lock file.
     * @param string $content Raw content of the lock file.
     * @param JsonException $error Decoding error raised for the content.
     *
     * @return string Error message that names the file and the JSON error.
     */
    private static function decodeErrorMessage(string $path, string $content, JsonException $error): string
    {
        if (preg_match('/^(?:<{7}|={7}|>{7})/m', $content) === 1) {
            return Message::LOCK_CONFLICT_MARKERS->getMessage($path, $error->getMessage());
        }

        return Message::LOCK_INVALID_JSON->getMessage($path, $error->getMessage());
    }

    /**
     * Returns whether `$record` is the `composer` record as `ContributionRecord::toLock()` writes it.
     *
     * @param mixed $record Value of the `composer` key, decoded with objects kept apart from lists.
     *
     * @return bool `true` for an object with `created` paths and a non-empty list of `entries`, each with a path, an
     * item or a value, and providers; `false` otherwise.
     *
     * @phpstan-assert-if-true LockRecord $record
     */
    private static function isRecord(mixed $record): bool
    {
        // A path of keys, or the names of the providers: a list of strings with at least one.
        $strings = static fn(mixed $value): bool => is_array($value)
            && $value !== []
            && array_filter($value, is_string(...)) === $value;

        return $record instanceof stdClass
            && is_array($record->created ?? null)
            && array_filter($record->created, static fn(mixed $path): bool => !$strings($path)) === []
            && is_array($record->entries ?? null)
            && $record->entries !== []
            && array_filter(
                $record->entries,
                static fn(mixed $entry): bool => !$entry instanceof stdClass
                    || !$strings($entry->path ?? null)
                    || !$strings($entry->providers ?? null)
                    || property_exists($entry, 'item') === property_exists($entry, 'value'),
            ) === [];
    }

    /**
     * Returns whether `$path` is a relative path in the canonical form scaffold writes, which stays below its root.
     *
     * @param string $path Destination or source as the lock records it.
     *
     * @return bool `true` for a relative path without empty, `.` or `..` segments, `false` otherwise.
     */
    private static function isRelative(string $path): bool
    {
        return $path !== '.'
            && !PathValidator::isAbsolute($path)
            && !PathValidator::hasTraversal($path)
            && PathValidator::canonical($path) === $path;
    }

    /**
     * Returns the first key of `providers` or `files` that does not hold what scaffold writes there.
     *
     * @param array<mixed> $lock Decoded lock.
     *
     * @return array{string, string}|null Key path, such as `files."a.txt".mode`, and what the key must hold; `null`
     * when both maps are valid.
     */
    private static function problem(array $lock): array|null
    {
        $providers = $lock['providers'] ?? [];
        $files = $lock['files'] ?? [];

        if (!is_array($providers)) {
            return ['providers', 'an object keyed by package name'];
        }

        foreach ($providers as $name => $provider) {
            $valid = is_string($name)
                && is_array($provider)
                && is_string($provider['version'] ?? null)
                && is_string($provider['path'] ?? null);

            if (!$valid) {
                return ["providers.{$name}", 'an object with a string version and path'];
            }
        }

        if (!is_array($files)) {
            return ['files', 'an object keyed by destination'];
        }

        foreach ($files as $destination => $entry) {
            // PHP turns integer-like destinations ("123") into integer array keys.
            if (!self::isRelative((string) $destination)) {
                return ["files.\"{$destination}\"", self::RELATIVE];
            }

            if (!is_array($entry)) {
                return ["files.\"{$destination}\"", 'an object'];
            }

            // An optional key that is absent is valid.
            $entry += ['adopted' => false, 'ejected' => false, 'merge' => 'text', 'stub-hash' => ''];

            $valid = [
                'adopted' => is_bool($entry['adopted']),
                'ejected' => is_bool($entry['ejected']),
                'hash' => is_string($entry['hash'] ?? null),
                'merge' => in_array($entry['merge'], array_column(MergeStrategyKind::cases(), 'value'), true),
                'mode' => in_array($entry['mode'] ?? null, array_column(FileMode::cases(), 'value'), true),
                'provider' => is_string($entry['provider'] ?? null),
                'source' => is_string($entry['source'] ?? null) && self::isRelative($entry['source']),
                'stub-hash' => is_string($entry['stub-hash']),
            ];

            $key = array_search(false, $valid, true);

            if ($key !== false) {
                return ["files.\"{$destination}\".{$key}", self::ENTRY[$key]];
            }
        }

        return null;
    }

    /**
     * Returns `$map` sorted by key in byte order as an object, so empty maps encode as `{}` and integer-like keys never
     * turn the map into a JSON list.
     *
     * @param array<array-key, mixed> $map Map to normalise.
     *
     * @return object Key-sorted object.
     */
    private static function sortedMap(array $map): object
    {
        ksort($map, SORT_STRING);

        return (object) $map;
    }
}
