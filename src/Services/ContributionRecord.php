<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use stdClass;

use function array_diff_key;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_pop;
use function array_slice;
use function array_values;
use function count;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function json_decode;
use function json_encode;
use function preg_match;
use function preg_replace;
use function property_exists;
use function strcspn;
use function strnatcmp;
use function substr;
use function uksort;

/**
 * Represents what `add` wrote into the root `composer.json`, as the lock records it, so `remove` takes back what the
 * project has not changed.
 *
 * @phpstan-type Entry array{
 *   path: non-empty-list<string>,
 *   item: bool,
 *   value: mixed,
 *   providers: non-empty-list<string>,
 * }
 * @phpstan-import-type LockRecord from LockFile
 */
final class ContributionRecord
{
    /**
     * Platform packages, as Composer's `PlatformRepository::PLATFORM_PACKAGE_REGEX` matches them.
     */
    private const string PLATFORM = '{^(?:php(?:-64bit|-ipv6|-zts|-debug)?|hhvm|'
        . '(?:ext|lib)-[a-z0-9](?:[_.-]?[a-z0-9]+)*|composer(?:-(?:plugin|runtime)-api)?)$}iD';

    /**
     * Sections of the root `composer.json` that require packages, each with the other.
     */
    private const array REQUIREMENTS = [
        'require' => 'require-dev',
        'require-dev' => 'require',
    ];

    /**
     * Creates a record.
     *
     * @param list<non-empty-list<string>> $created Paths of the containers the merge created.
     * @param list<Entry> $entries Values and list items the merge wrote.
     */
    private function __construct(private array $created = [], private array $entries = []) {}

    /**
     * Takes out of the contributions every package the project already requires in the other section.
     *
     * @param mixed $ours Decoded `composer.json` of the project.
     * @param stdClass $theirs Decoded contributions of the provider; changed in place.
     *
     * @return list<array{string, string, string}> Package name, section that holds it and section asked for.
     */
    public static function elsewhere(mixed $ours, stdClass $theirs): array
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
     * Returns the record the lock holds.
     *
     * @param LockRecord|null $record Value of the lock `composer` key, as {@see LockFile::composer()} returns it.
     *
     * @return self Record of the lock; empty when it has none.
     */
    public static function fromLock(mixed $record): self
    {
        if ($record === null) {
            return new self();
        }

        return new self(
            $record->created,
            array_map(
                static function (object $entry): array {
                    $item = property_exists($entry, 'item');

                    return [
                        'path' => $entry->path,
                        'item' => $item,
                        'value' => JsonMergeStrategy::at($entry, $item ? 'item' : 'value'),
                        'providers' => $entry->providers,
                    ];
                },
                $record->entries,
            ),
        );
    }

    /**
     * Returns the dotted paths of the contributed values the project holds and no entry records.
     *
     * @param mixed $ours Decoded value of the project.
     * @param mixed $theirs Decoded value the provider contributes.
     * @param list<string> $path Keys of both values, empty for the document.
     *
     * @return list<string> Dotted paths in the order the provider declares them.
     */
    public function held(mixed $ours, mixed $theirs, array $path = []): array
    {
        if (is_array($ours) && is_array($theirs)) {
            $own = array_map(JsonMergeStrategy::signature(...), $ours);

            foreach ($theirs as $item) {
                if (in_array(JsonMergeStrategy::signature($item), $own, true) && !$this->records($path, true, $item)) {
                    return [implode('.', $path)];
                }
            }

            return [];
        }

        if (!$ours instanceof stdClass || !$theirs instanceof stdClass) {
            // Another value is the project's own, not the contribution.
            return $path !== [] && json_encode($ours) === json_encode($theirs) && !$this->records($path, false, $theirs)
                ? [implode('.', $path)]
                : [];
        }

        $own = get_object_vars($ours);

        $paths = [];

        foreach (get_object_vars($theirs) as $key => $value) {
            if (array_key_exists($key, $own)) {
                $paths = [
                    ...$paths,
                    ...$this->held(
                        $own[$key],
                        $value,
                        [
                            ...$path,
                            (string) $key,
                        ],
                    ),
                ];
            }
        }

        return $paths;
    }

    /**
     * Merges what a provider contributes into the root `composer.json` and records what the merge writes.
     *
     * @param string $provider Composer package name of the provider.
     * @param mixed $ours Decoded `composer.json` the merge starts from.
     * @param string $content Content of that `composer.json`.
     * @param stdClass $theirs Decoded contributions of the provider; changed in place.
     * @param array<array-key, stdClass> $parts Contributions by layer name, `''` for the provider; changed in place.
     *
     * @throws \RuntimeException when `$content` cannot be merged.
     *
     * @return array{string, list<array{string, string, string}>} Merged content and the packages left out.
     */
    public function merge(string $provider, mixed $ours, string $content, stdClass $theirs, array $parts): array
    {
        $elsewhere = self::elsewhere($ours, $theirs);

        $merged = (new JsonMergeStrategy())->merge(JsonMergeStrategy::encodeLike($theirs, ''), $content)->content;

        foreach ($parts as $layer => $part) {
            self::elsewhere($ours, $part);

            $this->record($layer === '' ? $provider : self::owner($provider, $layer), $ours, $part);
        }

        return [self::sorted($ours, $merged), $elsewhere];
    }

    /**
     * Returns the name under which an entry a layer contributes is recorded.
     *
     * @param string $provider Composer package name of the provider.
     * @param int|string $layer Layer name.
     *
     * @return string Package name and layer name joined by `#`.
     */
    public static function owner(string $provider, int|string $layer): string
    {
        return "{$provider}#{$layer}";
    }

    /**
     * Takes back what the record holds for a provider, then merges and records what it contributes now.
     *
     * @param string $provider Composer package name of the provider.
     * @param stdClass $document Decoded `composer.json` of the project; changed in place.
     * @param string $content Content of that `composer.json`.
     * @param stdClass $theirs Decoded contributions of the provider; changed in place.
     * @param array<array-key, stdClass> $parts Contributions by part; changed in place.
     * @param array<string, stdClass> $remaining Contributions of every other allowed provider, by name.
     *
     * @throws \RuntimeException when the content cannot be merged.
     *
     * @return array{string, list<string>, list<array{string, string, string}>} Merged content, kept paths and packages.
     */
    public function reapply(
        string $provider,
        stdClass $document,
        string $content,
        stdClass $theirs,
        array $parts,
        array $remaining,
    ): array {
        $named = $this->takeBack($provider, $document, $remaining);

        [$merged, $elsewhere] = $this->merge(
            $provider,
            $document,
            JsonMergeStrategy::encodeLike($document, $content),
            $theirs,
            $parts,
        );

        return [$merged, $named, $elsewhere];
    }

    /**
     * Records for `$provider` what merging `$theirs` into `$ours` writes: the keys and list items the project lacks.
     *
     * @param string $provider Composer package name of the provider.
     * @param mixed $ours Decoded `composer.json` of the project before the merge.
     * @param stdClass $theirs Decoded contributions of the provider that the merge wrote.
     */
    public function record(string $provider, mixed $ours, stdClass $theirs): void
    {
        $this->merged($provider, $ours, $theirs, []);
    }

    /**
     * Takes out of `$document` what the record holds for `$provider` and the project has not changed, and forgets it.
     *
     * @param string $provider Composer package name of the provider to take back.
     * @param stdClass $document Decoded `composer.json` of the project; changed in place.
     * @param array<string, stdClass> $remaining Contributions of every provider still allowed, by name.
     *
     * @return list<string> Dotted paths of the values the project still holds, in the order of the record.
     */
    public function takeBack(string $provider, stdClass $document, array $remaining): array
    {
        $entries = [];
        $named = [];

        foreach ($this->entries as $entry) {
            // An entry of one of its layers is the provider's too.
            if (!in_array($provider, array_map(self::package(...), $entry['providers']), true)) {
                $entries[] = $entry;

                continue;
            }

            $others = self::others($entry, $remaining);

            if ($others !== []) {
                $entries[] = [...$entry, 'providers' => $others];
            } elseif (!$this->undo($document, $entry)) {
                $named[] = implode('.', $entry['path']);
            }
        }

        $this->entries = $entries;

        // A container that holds no entry anymore is the project's.
        $this->created = array_values(
            array_filter(
                $this->created,
                static fn(array $container): bool => array_filter(
                    $entries,
                    static fn(array $entry): bool => array_slice($entry['path'], 0, count($container)) === $container,
                ) !== [],
            ),
        );

        return $named;
    }

    /**
     * Returns the record as the lock holds it.
     *
     * @return LockRecord|null Object with `created` and `entries`, `null` when nothing is recorded.
     */
    public function toLock(): stdClass|null
    {
        if ($this->entries === []) {
            return null;
        }

        return (object) [
            'created' => $this->created,
            'entries' => array_map(
                static fn(array $entry): stdClass => (object) [
                    'path' => $entry['path'],
                    $entry['item'] ? 'item' : 'value' => $entry['value'],
                    'providers' => $entry['providers'],
                ],
                $this->entries,
            ),
        ];
    }

    /**
     * Adds `$provider` to the entry of `$value` at `$path`, or records a new entry.
     *
     * @param string $provider Composer package name of the provider.
     * @param non-empty-list<string> $path Keys of the value, or of the list that holds the item.
     * @param bool $item Whether `$value` is an item of the list at `$path`.
     * @param mixed $value Decoded value or item.
     */
    private function add(string $provider, array $path, bool $item, mixed $value): void
    {
        foreach ($this->entries as $index => $entry) {
            if (self::matches($entry, $path, $item, $value)) {
                if (!in_array($provider, $entry['providers'], true)) {
                    $this->entries[$index]['providers'][] = $provider;
                }

                return;
            }
        }

        $this->entries[] = [
            'path' => $path,
            'item' => $item,
            'value' => $value,
            'providers' => [$provider],
        ];
    }

    /**
     * Removes the container at `$path`, and then its parents, while each is empty and was created by the merge.
     *
     * @param stdClass $document Decoded `composer.json` of the project; changed in place.
     * @param list<string> $path Keys of the container.
     */
    private function dropEmpty(stdClass $document, array $path): void
    {
        while (
            $path !== []
            && !self::isFilled(JsonMergeStrategy::at($document, ...$path))
            && in_array($path, $this->created, true)
        ) {
            $key = array_pop($path);
            $parent = JsonMergeStrategy::at($document, ...$path);

            // The container was found through its parent, so the parent is an object.
            if ($parent instanceof stdClass) {
                unset($parent->{$key});
            }
        }
    }

    /**
     * Returns whether `$document` has the key at `$path`, whatever its value.
     *
     * @param mixed $document Decoded document.
     * @param non-empty-list<string> $path Keys to follow.
     *
     * @return bool `true` when the last key exists in the object the others lead to.
     */
    private static function exists(mixed $document, array $path): bool
    {
        $key = array_pop($path);
        $parent = JsonMergeStrategy::at($document, ...$path);

        return $parent instanceof stdClass && array_key_exists($key, get_object_vars($parent));
    }

    /**
     * Returns whether `$value` is a list or an object with something in it.
     *
     * @param mixed $value Decoded value.
     *
     * @return bool `true` for a list or an object that is not empty, `false` otherwise.
     */
    private static function isFilled(mixed $value): bool
    {
        return $value instanceof stdClass ? get_object_vars($value) !== [] : is_array($value) && $value !== [];
    }

    /**
     * Returns whether the entry records `$value` at `$path`.
     *
     * @param Entry $entry Recorded entry.
     * @param list<string> $path Keys of the value, or of the list that holds the item.
     * @param bool $item Whether `$value` is an item of the list at `$path`.
     * @param mixed $value Decoded value or item.
     *
     * @return bool `true` when the entry has the same path, kind and value, `false` otherwise.
     */
    private static function matches(array $entry, array $path, bool $item, mixed $value): bool
    {
        return $entry['path'] === $path
            && $entry['item'] === $item
            && JsonMergeStrategy::signature($entry['value']) === JsonMergeStrategy::signature($value);
    }

    /**
     * Records what merging `$theirs` into `$ours`, two values at `$path`, writes.
     *
     * @param string $provider Composer package name of the provider.
     * @param mixed $ours Decoded value of the project.
     * @param mixed $theirs Decoded value the provider contributes.
     * @param list<string> $path Keys of both values; empty for the document.
     */
    private function merged(string $provider, mixed $ours, mixed $theirs, array $path): void
    {
        // Any other value of the project stays, so nothing of the provider is written there.
        if ($ours instanceof stdClass && $theirs instanceof stdClass) {
            $own = get_object_vars($ours);

            foreach (get_object_vars($theirs) as $key => $value) {
                $at = [...$path, (string) $key];

                if (!array_key_exists($key, $own)) {
                    $this->written($provider, $value, $at);
                } elseif (is_array($own[$key]) && is_array($value)) {
                    $present = array_map(JsonMergeStrategy::signature(...), $own[$key]);

                    foreach ($value as $item) {
                        if (!in_array(JsonMergeStrategy::signature($item), $present, true)) {
                            $this->add($provider, $at, true, $item);
                        }
                    }
                } else {
                    $this->merged($provider, $own[$key], $value, $at);
                }
            }
        }
    }

    /**
     * Returns the providers of `$remaining` that keep an entry.
     *
     * @param Entry $entry Entry of the provider that is taken back.
     * @param array<string, stdClass> $remaining Contributions of the providers still allowed, by name.
     *
     * @return list<string> Names that keep the entry, empty when none does.
     */
    private static function others(array $entry, array $remaining): array
    {
        $recorded = array_values(
            array_filter(
                $entry['providers'],
                static fn(string $name): bool => array_key_exists(self::package($name), $remaining),
            ),
        );

        if ($recorded !== []) {
            return $recorded;
        }

        $path = $entry['path'];

        $other = self::REQUIREMENTS[$path[0]] ?? null;

        $signature = JsonMergeStrategy::signature($entry['value']);

        foreach ($remaining as $name => $contributions) {
            $held = JsonMergeStrategy::at($contributions, ...$path);

            // A package is required once, so contributions that ask for it in the other requirement section hold it.
            $found = $entry['item']
                ? is_array($held) && in_array($signature, array_map(JsonMergeStrategy::signature(...), $held), true)
                : self::exists($contributions, $path)
                    || ($other !== null && self::exists($contributions, [$other, ...array_slice($path, 1)]));

            if ($found) {
                return [$name];
            }
        }

        return [];
    }

    /**
     * Returns the package name of a name an entry records.
     *
     * @param string $name Package name, or package name and layer name joined by `#`.
     *
     * @return string Package name.
     */
    private static function package(string $name): string
    {
        return substr($name, 0, strcspn($name, '#'));
    }

    /**
     * Returns the key Composer sorts a required package by: platform packages first, by kind, then the others.
     *
     * @param string $name Package name.
     *
     * @return string Package name after the digit of its rank.
     */
    private static function rank(string $name): string
    {
        return preg_match(self::PLATFORM, $name) === 1
            ? (string) preg_replace(
                ['/^php/', '/^hhvm/', '/^ext/', '/^lib/', '/^\D/'],
                ['0-$0', '1-$0', '2-$0', '3-$0', '4-$0'],
                $name,
            )
            : "5-{$name}";
    }

    /**
     * Returns whether an entry records `$value` at `$path`.
     *
     * @param list<string> $path Keys of the value, or of the list that holds the item.
     * @param bool $item Whether `$value` is an item of the list at `$path`.
     * @param mixed $value Decoded value or item.
     *
     * @return bool `true` when an entry has the same path, kind and value, `false` otherwise.
     */
    private function records(array $path, bool $item, mixed $value): bool
    {
        foreach ($this->entries as $entry) {
            if (self::matches($entry, $path, $item, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns `$merged` with the requirement sections it adds packages to sorted, when it sets `config.sort-packages`.
     *
     * @param mixed $ours Decoded `composer.json` the merge starts from.
     * @param string $merged Content of that `composer.json` after the merge.
     *
     * @return string Content with those sections in the order of Composer, `$merged` itself when none is sorted.
     */
    private static function sorted(mixed $ours, string $merged): string
    {
        $document = json_decode($merged);

        if (JsonMergeStrategy::at($document, 'config', 'sort-packages') !== true) {
            return $merged;
        }

        $sorted = false;

        foreach (self::REQUIREMENTS as $section => $_) {
            $names = (array) JsonMergeStrategy::at($document, $section);

            // Composer sorts the whole section it requires a package in; a section left alone keeps its order.
            if (array_diff_key($names, (array) JsonMergeStrategy::at($ours, $section)) !== []) {
                uksort(
                    $names,
                    static fn(int|string $a, int|string $b): int => strnatcmp(self::rank("{$a}"), self::rank("{$b}")),
                );

                /** @var stdClass $document The section was found in it. */
                $document->{$section} = $names;

                $sorted = true;
            }
        }

        return $sorted ? JsonMergeStrategy::encodeLike($document, $merged) : $merged;
    }

    /**
     * Takes the entry out of `$document` when the project holds it as it was written.
     *
     * @param stdClass $document Decoded `composer.json` of the project; changed in place.
     * @param Entry $entry Entry to take back.
     *
     * @return bool `false` when the project still holds the value, changed or kept; `true` otherwise.
     */
    private function undo(stdClass $document, array $entry): bool
    {
        $path = $entry['path'];

        $key = array_pop($path);

        $parent = JsonMergeStrategy::at($document, ...$path);

        // The project took the value out itself, or the object that held it.
        if (!$parent instanceof stdClass) {
            return true;
        }

        $fields = get_object_vars($parent);

        if (!array_key_exists($key, $fields)) {
            return true;
        }

        $held = $fields[$key];
        $signature = JsonMergeStrategy::signature($entry['value']);

        if ($entry['item']) {
            // Every copy of the item goes; a list the project replaced with another value holds none.
            $left = is_array($held)
                ? array_values(
                    array_filter(
                        $held,
                        static fn(mixed $item): bool => JsonMergeStrategy::signature($item) !== $signature,
                    ),
                )
                : $held;

            if ($left === $held) {
                return true;
            }

            $parent->{$key} = $left;

            $this->dropEmpty($document, $entry['path']);

            return true;
        }

        if (JsonMergeStrategy::signature($held) === $signature) {
            unset($parent->{$key});

            $this->dropEmpty($document, $path);

            return true;
        }

        return false;
    }

    /**
     * Records a value the merge wrote whole at `$path`, as its items, its inner values or itself.
     *
     * @param string $provider Composer package name of the provider.
     * @param mixed $value Decoded value.
     * @param non-empty-list<string> $path Keys of the value.
     */
    private function written(string $provider, mixed $value, array $path): void
    {
        $fields = $value instanceof stdClass ? get_object_vars($value) : [];

        if (self::isFilled($value) && !in_array($path, $this->created, true)) {
            $this->created[] = $path;
        }

        if (is_array($value) && $value !== []) {
            foreach ($value as $item) {
                $this->add($provider, $path, true, $item);
            }
        } elseif ($fields === []) {
            $this->add($provider, $path, false, $value);
        } else {
            foreach ($fields as $key => $child) {
                $this->written($provider, $child, [...$path, (string) $key]);
            }
        }
    }
}
