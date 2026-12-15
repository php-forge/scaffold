<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use stdClass;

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
use function is_string;
use function json_encode;
use function strcspn;
use function substr;

/**
 * Represents what `add` wrote into the root `composer.json`, as the key `composer` of `scaffold-lock.json` records it,
 * so `remove` takes back what the project has not changed.
 *
 * An entry is a list item the merge appended, or a value it wrote at a key the project lacked, with the providers that
 * contribute it: a package name, or for a layer of a project that takes several layers of one provider, the package and
 * the layer joined by `#`. A list or an object written whole is recorded as its items and the values inside it. The
 * containers the merge created are recorded too, each by its own path: one that taking back leaves empty goes, and one
 * the project had, or added inside a created one, stays.
 *
 * @phpstan-type Entry array{
 *   path: non-empty-list<string>,
 *   item: bool,
 *   value: mixed,
 *   providers: non-empty-list<string>,
 * }
 */
final class ContributionRecord
{
    /**
     * Sections of the root `composer.json` that require packages, each with the other one.
     */
    private const array REQUIREMENTS = [
        'require' => 'require-dev',
        'require-dev' => 'require',
    ];

    /**
     * Creates a record; {@see self::fromLock()} reads the one a lock holds.
     *
     * @param list<non-empty-list<string>> $created Paths of the containers the merge created.
     * @param list<Entry> $entries Values and list items the merge wrote.
     */
    private function __construct(private array $created = [], private array $entries = []) {}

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
     * Returns the record the lock holds; an entry or a path that is not well formed is left out.
     *
     * @param mixed $record Value of the `composer` key of the lock, decoded with objects kept apart from lists.
     *
     * @return self Record of the lock; empty when it has none.
     */
    public static function fromLock(mixed $record): self
    {
        $self = new self();

        $created = JsonMergeStrategy::at($record, 'created');
        $entries = JsonMergeStrategy::at($record, 'entries');

        foreach (is_array($created) ? $created : [] as $path) {
            if (self::isStrings($path)) {
                $self->created[] = $path;
            }
        }

        foreach (is_array($entries) ? $entries : [] as $entry) {
            $fields = $entry instanceof stdClass ? get_object_vars($entry) : [];

            $path = $fields['path'] ?? null;
            $providers = $fields['providers'] ?? null;
            $item = array_key_exists('item', $fields);

            // An entry is a list item or a value, never both, and names the providers that contribute it.
            if (self::isStrings($path) && self::isStrings($providers) && $item !== array_key_exists('value', $fields)) {
                $self->entries[] = [
                    'path' => $path,
                    'item' => $item,
                    'value' => JsonMergeStrategy::at($entry, $item ? 'item' : 'value'),
                    'providers' => $providers,
                ];
            }
        }

        return $self;
    }

    /**
     * Returns the dotted paths of the values `$theirs` contributes that the project still holds and that no entry
     * records: an equal value, or a list with any such item.
     *
     * @param mixed $ours Decoded value of the project.
     * @param mixed $theirs Decoded value the provider contributes.
     * @param list<string> $path Keys of both values; empty for the document.
     *
     * @return list<string> Dotted paths, in the order the provider declares them.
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
     * Merges what a provider contributes into the root `composer.json` as `add` writes it, and records what the merge
     * writes for the part of the provider that contributes it.
     *
     * A package the project already requires in the other section is left out, so a package is required once; a value
     * the project already holds stays.
     *
     * @param string $provider Composer package name of the provider.
     * @param mixed $ours Decoded `composer.json` the merge starts from.
     * @param string $content Content of that `composer.json`.
     * @param stdClass $theirs Decoded contributions of the provider; changed in place.
     * @param array<array-key, stdClass> $parts Contributions of each part of the provider, keyed by the name of a
     * selected layer, or by an empty string for what is recorded for the provider itself; changed in place.
     *
     * @throws \RuntimeException when `$content` cannot be merged.
     *
     * @return array{string, list<array{string, string, string}>} Merged content, and the packages left out as
     * {@see self::elsewhere()} returns them.
     */
    public function merge(string $provider, mixed $ours, string $content, stdClass $theirs, array $parts): array
    {
        $elsewhere = self::elsewhere($ours, $theirs);

        $merged = (new JsonMergeStrategy())->merge(JsonMergeStrategy::encodeLike($theirs, ''), $content)->content;

        foreach ($parts as $layer => $part) {
            self::elsewhere($ours, $part);

            $this->record($layer === '' ? $provider : self::owner($provider, $layer), $ours, $part);
        }

        return [$merged, $elsewhere];
    }

    /**
     * Returns the name under which an entry that a layer contributes is recorded, when the project takes several layers
     * of its provider.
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
     * Takes back what the record holds for a provider, as {@see self::takeBack()} does, then merges and records what it
     * contributes now, as {@see self::merge()} does, so the project ends as a fresh `add` of the provider would leave
     * it: an entry it gives another value now, or no longer contributes, goes, and one it contributes now is written.
     *
     * While a provider in `$remaining` cannot be read nothing is taken back, since it may need anything.
     *
     * @param string $provider Composer package name of the provider.
     * @param stdClass $document Decoded `composer.json` of the project; changed in place.
     * @param string $content Content of that `composer.json`.
     * @param stdClass $theirs Decoded contributions of the provider; changed in place.
     * @param array<array-key, stdClass> $parts Contributions of each part of the provider, as {@see self::merge()}
     * takes them; changed in place.
     * @param array<string, stdClass|null> $remaining Contributions of every other provider the project allows, keyed
     * by name; `null` for one whose contributions cannot be read.
     *
     * @throws \RuntimeException when the content cannot be merged.
     *
     * @return array{string, list<string>, list<array{string, string, string}>} Merged content, dotted paths of the
     * values the project changed that stay, and the packages left out as {@see self::elsewhere()} returns them.
     */
    public function reapply(
        string $provider,
        stdClass $document,
        string $content,
        stdClass $theirs,
        array $parts,
        array $remaining,
    ): array {
        $named = in_array(null, $remaining, true) ? [] : $this->takeBack($provider, $document, $remaining);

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
     * Records for `$provider` what merging `$theirs` into `$ours` writes, as {@see JsonMergeStrategy} merges: the keys
     * the project lacks, and the list items it lacks.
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
     * Takes out of `$document` what the record holds for `$provider` and its layers and the project has not changed,
     * and forgets the provider.
     *
     * An entry that providers in `$remaining`, or their layers, record stays, recorded for them; one that a provider in
     * `$remaining` contributes stays, recorded for the first such provider. A value the project changed stays and is
     * named, and so is every entry the project still holds when a provider in `$remaining` cannot be read, since it may
     * need anything. A container that taking back leaves empty goes when the merge created it.
     *
     * @param string $provider Composer package name of the provider to take back.
     * @param stdClass $document Decoded `composer.json` of the project; changed in place.
     * @param array<string, stdClass|null> $remaining Contributions of every provider the project still allows, keyed
     * by name; `null` for one whose contributions cannot be read.
     *
     * @return list<string> Dotted paths of the values the project still holds, in the order of the record.
     */
    public function takeBack(string $provider, stdClass $document, array $remaining): array
    {
        $apply = !in_array(null, $remaining, true);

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
            } elseif (!$this->undo($document, $entry, $apply)) {
                $named[] = implode('.', $entry['path']);
            }
        }

        $this->keep($entries);

        return $named;
    }

    /**
     * Returns the record as the lock holds it.
     *
     * @return stdClass|null Object with `created` and `entries`; `null` when nothing is recorded.
     */
    public function toLock(): stdClass|null
    {
        if ($this->entries === []) {
            return null;
        }

        $entries = [];

        foreach ($this->entries as $entry) {
            $entries[] = (object) [
                'path' => $entry['path'],
                $entry['item'] ? 'item' : 'value' => $entry['value'],
                'providers' => $entry['providers'],
            ];
        }

        return (object) [
            'created' => $this->created,
            'entries' => $entries,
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
     * Returns whether `$contributions` contribute an entry: the same item in the same list, or any value at the same
     * key. A package is required once, so contributions that ask for it in the other requirement section contribute it
     * too.
     *
     * @param mixed $contributions Decoded contributions, keyed by section; `null` contributes nothing.
     * @param Entry $entry Recorded entry.
     *
     * @return bool `true` when the contributions hold the entry, `false` otherwise.
     */
    private static function contributes(mixed $contributions, array $entry): bool
    {
        $path = $entry['path'];
        $other = self::REQUIREMENTS[$path[0]] ?? null;

        if ($entry['item']) {
            $held = JsonMergeStrategy::at($contributions, ...$path);

            return is_array($held) && in_array(
                JsonMergeStrategy::signature($entry['value']),
                array_map(JsonMergeStrategy::signature(...), $held),
                true,
            );
        }

        return self::exists($contributions, $path)
            || ($other !== null && self::exists($contributions, [$other, ...array_slice($path, 1)]));
    }

    /**
     * Returns the first provider of `$remaining` that contributes an entry.
     *
     * @param Entry $entry Recorded entry.
     * @param array<string, stdClass|null> $remaining Contributions keyed by provider name.
     *
     * @return list<string> Name of that provider; empty when none does.
     */
    private static function contributor(array $entry, array $remaining): array
    {
        foreach ($remaining as $name => $contributions) {
            if (self::contributes($contributions, $entry)) {
                return [$name];
            }
        }

        return [];
    }

    /**
     * Removes the container at `$path` when it is empty and the merge created it, and so on up to the document. A
     * container is taken for created only when its own path is recorded, so one the project added inside a created
     * container stays.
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
     * @return bool `true` when the last key exists in the object the others lead to, `false` otherwise.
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
     * Returns whether `$value` is a list of strings with at least one: a path of keys, or names of providers.
     *
     * @param mixed $value Decoded value.
     *
     * @return bool `true` for a list of strings that is not empty, `false` otherwise.
     *
     * @phpstan-assert-if-true non-empty-list<string> $value
     */
    private static function isStrings(mixed $value): bool
    {
        return is_array($value) && $value !== [] && array_filter($value, is_string(...)) === $value;
    }

    /**
     * Replaces the entries of the record, and forgets the containers that hold none of them anymore.
     *
     * @param list<Entry> $entries Entries that stay recorded.
     */
    private function keep(array $entries): void
    {
        $this->entries = $entries;

        // A container that holds no entry anymore is the project's.
        $this->created = array_values(
            array_filter(
                $this->created,
                static fn(array $container): bool => array_filter(
                    $entries,
                    static fn(array $entry): bool => self::within($entry['path'], $container),
                ) !== [],
            ),
        );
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
     * Returns the providers of `$remaining` that keep an entry: the names it records of them, or else the first one
     * that contributes it.
     *
     * @param Entry $entry Entry of the provider that is taken back.
     * @param array<string, stdClass|null> $remaining Contributions of the providers the project still allows, keyed by
     * name; `null` for one whose contributions cannot be read.
     *
     * @return list<string> Names that keep the entry, as recorded; empty when none does.
     */
    private static function others(array $entry, array $remaining): array
    {
        $recorded = array_values(
            array_filter(
                $entry['providers'],
                static fn(string $name): bool => array_key_exists(self::package($name), $remaining),
            ),
        );

        return $recorded !== []
            ? $recorded
            : self::contributor($entry, $remaining);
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
     * Takes the entry out of `$document` when the project holds it as it was written and `$apply` allows it.
     *
     * @param stdClass $document Decoded `composer.json` of the project; changed in place.
     * @param Entry $entry Entry to take back.
     * @param bool $apply Whether to take the entry back; `false` only tells whether the project holds it.
     *
     * @return bool `false` when the project still holds the value, changed or kept; `true` otherwise.
     */
    private function undo(stdClass $document, array $entry, bool $apply): bool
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

            if ($apply) {
                $parent->{$key} = $left;

                $this->dropEmpty($document, $entry['path']);
            }

            return $apply;
        }

        if ($apply && JsonMergeStrategy::signature($held) === $signature) {
            unset($parent->{$key});

            $this->dropEmpty($document, $path);

            return true;
        }

        return false;
    }

    /**
     * Returns whether `$path` is `$container` or leads through it.
     *
     * @param list<string> $path Keys of a value.
     * @param list<string> $container Keys of a container.
     *
     * @return bool `true` when `$container` starts `$path`, `false` otherwise.
     */
    private static function within(array $path, array $container): bool
    {
        return array_slice($path, 0, count($container)) === $container;
    }

    /**
     * Records a value the merge wrote whole at `$path`: the items of a list, the values inside an object, or the value
     * itself when it is neither or is empty. Every list and object with something in it, at any depth, is recorded as
     * a container the merge created.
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
