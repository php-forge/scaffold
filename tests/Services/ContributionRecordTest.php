<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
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
 *
 * @phpstan-import-type LockRecord from LockFile
 */
#[Test]
#[Covers(ContributionRecord::class)]
final class ContributionRecordTest
{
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
            self::encode(ContributionRecord::fromLock(self::record($lock))->toLock()),
            self::normalize($lock),
            'Every entry and path must be read and written back unchanged.',
        );
    }

    /**
     * @param string $lock Recorded contributions of the lock as JSON.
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

        $record = ContributionRecord::fromLock(self::record($lock));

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
     * @param string $ours Document of the project as JSON.
     * @param string $theirs Contributions of the provider as JSON.
     * @param string $expected Expected content after the merge.
     */
    #[DataProvider(ContributionRecordProvider::class . '::sortedPackages')]
    public function mergeSortsTheRequirementSectionsItAddsPackagesToAsComposerDoes(
        string $ours,
        string $theirs,
        string $expected,
    ): void {
        $contributions = self::decode($theirs);

        $merged = null;

        if ($contributions instanceof stdClass) {
            [$merged] = ContributionRecord::fromLock(null)->merge(
                'p/a',
                self::decode($ours),
                $ours,
                $contributions,
                ['' => $contributions],
            );
        }

        Assert::same(
            $merged,
            $expected,
            'Only a section that gains a package under sort-packages may be sorted, in the order of Composer.',
        );
    }

    /**
     * @param string $ours Document of the project as JSON.
     * @param string $theirs Contributions of the provider as JSON.
     * @param string|null $expected Expected record as JSON, or `null` when nothing is recorded.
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
     * @param string $lock Recorded contributions of the lock as JSON.
     * @param string $document Document of the project as JSON.
     * @param array<string, string> $remaining Contributions of the remaining providers as JSON, keyed by name.
     * @param string $expected Expected document as JSON.
     * @param list<string> $named Dotted paths expected to be named.
     * @param string|null $left Expected record as JSON, or `null` when nothing stays recorded.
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
        $record = ContributionRecord::fromLock(self::record($lock));

        $current = self::decode($document);

        $result = null;

        if ($current instanceof stdClass) {
            $result = $record->takeBack(
                'p/a',
                $current,
                array_map(
                    static function (string $json): stdClass {
                        $contributions = self::decode($json);

                        return $contributions instanceof stdClass ? $contributions : new stdClass();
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
     * @param string $ours Document of the project as JSON.
     * @param string $theirs Contributions of the provider as JSON.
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
     *
     * @param string $json JSON document.
     *
     * @return mixed Decoded document.
     */
    private static function decode(string $json): mixed
    {
        return json_decode($json, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Returns a decoded value encoded on one line, with slashes and fractions as written.
     *
     * @param mixed $value Decoded value.
     *
     * @return string Encoded value.
     */
    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * Returns a JSON document encoded on one line, to compare it with {@see self::encode()}.
     *
     * @param string $json JSON document.
     *
     * @return string Normalized document.
     */
    private static function normalize(string $json): string
    {
        return self::encode(self::decode($json));
    }

    /**
     * Returns the `composer` record of a lock, decoded as {@see LockFile::composer()} returns it.
     *
     * @param string $json Record as JSON.
     *
     * @return LockRecord|null
     */
    private static function record(string $json): stdClass|null
    {
        /** @var LockRecord|null */
        return self::decode($json);
    }
}
