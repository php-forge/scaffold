<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use PHPForge\Scaffold\Services\ContributionRecord;
use PHPForge\Scaffold\Tests\Provider\ContributionRecordProvider;
use stdClass;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

use function array_map;
use function json_decode;
use function json_encode;

/**
 * Unit tests for {@see ContributionRecord} recording what `add` writes into the root `composer.json` and taking it
 * back.
 *
 * {@see ContributionRecordProvider} for test case data providers.
 */
#[Test]
#[Covers(ContributionRecord::class)]
final class ContributionRecordTest
{
    /**
     * Ensures a record the lock holds is read with every value kept as it is written: an object stays an object, also
     * when it is empty or has numeric keys, and a float keeps its fraction.
     */
    public function fromLockKeepsEveryEntryAsItIsWritten(): void
    {
        $lock = <<<JSON
        {
            "created": [["extra", "labels"], ["scripts"]],
            "entries": [
                {"path": ["scripts", "a"], "item": {"name": "x"}, "providers": ["p/a", "p/b"]},
                {"path": ["extra", "options"], "value": {}, "providers": ["p/a"]},
                {"path": ["extra", "labels"], "value": {"0": "first"}, "providers": ["p/a"]},
                {"path": ["extra", "count"], "value": 1.0, "providers": ["p/a"]},
                {"path": ["extra", "none"], "value": null, "providers": ["p/a"]},
                {"path": ["scripts", "b"], "item": null, "providers": ["p/a"]}
            ]
        }
        JSON;

        Assert::same(
            self::encode(ContributionRecord::fromLock(self::decode($lock))->toLock()),
            self::normalize($lock),
            'Every entry and path must be read and written back unchanged.',
        );
    }

    /**
     * Ensures a path or an entry that is not well formed is left out of the record.
     */
    #[DataProvider(ContributionRecordProvider::class . '::malformed')]
    public function fromLockLeavesOutWhatIsNotWellFormed(string $lock, string|null $expected): void
    {
        Assert::same(
            self::encode(ContributionRecord::fromLock(self::decode($lock))->toLock()),
            $expected === null ? 'null' : self::normalize($expected),
            'Only well-formed paths and entries may be kept.',
        );
    }

    /**
     * Ensures the values the project still holds as the provider contributes them are named, unless the record holds
     * them, whatever the kind of the entry that has the same path and value.
     *
     * @param list<string> $expected Dotted paths expected to be named.
     */
    #[DataProvider(ContributionRecordProvider::class . '::held')]
    public function heldNamesWhatTheRecordDoesNotHold(string $lock, array $expected): void
    {
        $document = <<<JSON
        {
            "scripts": {"a": ["x", "own"], "b": ["y"], "c": ["n"], "s": "cmd", "r": "rec", "d": "mine"}
        }
        JSON;
        $contributions = <<<JSON
        {
            "scripts": {"a": ["x"], "b": ["y"], "c": ["m"], "s": "cmd", "r": "rec", "d": "theirs", "missing": "z"},
            "extra": {"e": 1}
        }
        JSON;

        $record = ContributionRecord::fromLock(self::decode($lock));

        Assert::same(
            [
                $record->held(self::decode($document), self::decode($contributions)),
                $record->held('same', 'same'),
            ],
            [
                $expected,
                [],
            ],
            'Only unrecorded values the project holds may be named, and never the document itself.',
        );
    }

    /**
     * Ensures the record holds what the merge writes: the values at keys the project lacks, as the values inside them,
     * the list items the project lacks, and the containers the merge creates.
     */
    #[DataProvider(ContributionRecordProvider::class . '::recorded')]
    public function recordHoldsWhatTheMergeWrites(string $ours, string $theirs, string|null $expected): void
    {
        $record = ContributionRecord::fromLock(null);

        $contributions = self::decode($theirs);

        if ($contributions instanceof stdClass) {
            $record->record('p/a', self::decode($ours), $contributions);
        }

        Assert::same(
            self::encode($record->toLock()),
            $expected === null ? 'null' : self::normalize($expected),
            'Only what the merge writes may be recorded.',
        );
    }

    /**
     * Ensures a contribution recorded again adds only a provider the entry lacks, and a created container once.
     */
    public function recordingAgainAddsOnlyAProviderTheEntryLacks(): void
    {
        $theirs = self::decode('{"scripts": {"a": ["x"], "b": "y"}}');

        $record = ContributionRecord::fromLock(null);

        if ($theirs instanceof stdClass) {
            $record->record('p/a', self::decode('{}'), $theirs);
            $record->record('p/a', self::decode('{}'), $theirs);
            $record->record('p/b', self::decode('{}'), $theirs);
        }

        Assert::same(
            self::encode($record->toLock()),
            self::normalize(
                <<<JSON
                {
                    "created": [["scripts"], ["scripts", "a"]],
                    "entries": [
                        {"path": ["scripts", "a"], "item": "x", "providers": ["p/a", "p/b"]},
                        {"path": ["scripts", "b"], "value": "y", "providers": ["p/a", "p/b"]}
                    ]
                }
                JSON,
            ),
            'Each entry and container must be recorded once, with each provider once.',
        );
    }

    /**
     * Ensures taking back follows what the project changed and what the other providers record or contribute.
     *
     * @param array<string, string|null> $remaining Contributions of the remaining providers as JSON, keyed by name.
     * @param list<string> $named Dotted paths expected to be named.
     */
    #[DataProvider(ContributionRecordProvider::class . '::takenBack')]
    public function takeBackFollowsTheProjectAndTheOtherProviders(
        string $lock,
        string $document,
        array $remaining,
        string $expected,
        array $named,
        string|null $left,
    ): void {
        $record = ContributionRecord::fromLock(self::decode($lock));

        $current = self::decode($document);

        $result = null;

        if ($current instanceof stdClass) {
            $result = $record->takeBack(
                'p/a',
                $current,
                array_map(
                    static function (string|null $json): stdClass|null {
                        $contributions = $json === null ? null : self::decode($json);

                        return $contributions instanceof stdClass ? $contributions : null;
                    },
                    $remaining,
                ),
            );
        }

        Assert::same(
            [
                self::encode($current),
                $result,
                self::encode($record->toLock()),
            ],
            [
                self::normalize($expected),
                $named,
                $left === null ? 'null' : self::normalize($left),
            ],
            'The document, the named values and what stays recorded must match.',
        );
    }

    /**
     * Ensures taking back one layer drops the entries recorded for it, and the entries recorded for its provider that
     * the provider with the kept layers no longer contributes, keeping what other names record or other contributions
     * hold, and naming a value the project changed.
     *
     * @param array<string, string|null> $remaining Contributions of the provider with the kept layers and of the other
     * providers as JSON, keyed by name.
     * @param list<string> $named Dotted paths expected to be named.
     */
    #[DataProvider(ContributionRecordProvider::class . '::takenBackLayer')]
    public function takeBackLayerFollowsTheLayerAndWhatStays(
        string $lock,
        string $document,
        string $kept,
        array $remaining,
        string $expected,
        array $named,
        string|null $left,
    ): void {
        $record = ContributionRecord::fromLock(self::decode($lock));

        $current = self::decode($document);
        $provider = self::decode($kept);

        $result = null;

        if ($current instanceof stdClass && $provider instanceof stdClass) {
            $result = $record->takeBackLayer(
                'p/a',
                'x',
                $current,
                $provider,
                array_map(
                    static function (string|null $json): stdClass|null {
                        $decoded = $json === null ? null : self::decode($json);

                        return $decoded instanceof stdClass ? $decoded : null;
                    },
                    $remaining,
                ),
            );
        }

        Assert::same(
            [
                self::encode($current),
                $result,
                self::encode($record->toLock()),
                ContributionRecord::owner('p/a', 8),
            ],
            [
                self::normalize($expected),
                $named,
                $left === null ? 'null' : self::normalize($left),
                'p/a#8',
            ],
            'The document, the named values and what stays recorded must match.',
        );
    }

    /**
     * Ensures taking back what was recorded for a merge, with nothing changed since, gives the project back the
     * document it had before the merge, and leaves nothing recorded.
     */
    #[DataProvider(ContributionRecordProvider::class . '::roundTrips')]
    public function takeBackRestoresTheDocumentTheProjectHadBeforeTheMerge(string $ours, string $theirs): void
    {
        $merged = self::decode((new JsonMergeStrategy())->merge($theirs, $ours)->content);
        $contributions = self::decode($theirs);

        $record = ContributionRecord::fromLock(null);

        $named = null;

        if ($merged instanceof stdClass && $contributions instanceof stdClass) {
            $record->record('p/a', self::decode($ours), $contributions);

            $named = $record->takeBack('p/a', $merged, []);
        }

        Assert::same(
            [
                self::encode($merged),
                $named,
                $record->toLock(),
            ],
            [
                self::normalize($ours),
                [],
                null,
            ],
            'The document must be the one before the merge, nothing named and nothing left recorded.',
        );
    }

    /**
     * Returns a JSON document decoded with objects kept apart from lists.
     */
    private static function decode(string $json): mixed
    {
        return json_decode($json, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Returns a decoded value encoded on one line, with slashes and fractions as written.
     */
    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * Returns a JSON document encoded on one line, to compare it with {@see self::encode()}.
     */
    private static function normalize(string $json): string
    {
        return self::encode(self::decode($json));
    }
}
