<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Manifest;

use PHPForge\Scaffold\Manifest\Glob;
use PHPForge\Scaffold\Merge\MergeStrategyKind;
use PHPForge\Scaffold\Tests\Provider\GlobProvider;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * Unit tests for {@see Glob} pattern-to-regex conversion, matching semantics and map lookup.
 *
 * {@see GlobProvider} for test case data providers.
 */
#[Test]
#[Covers(Glob::class)]
final class GlobTest
{
    /**
     * @param array<array-key, MergeStrategyKind> $map Values keyed by glob pattern.
     * @param string $path Relative path to look up.
     * @param MergeStrategyKind|null $expected Value of the winning pattern, or `null` without a match.
     */
    #[DataProvider(GlobProvider::class . '::lookups')]
    public function lookupReturnsTheValueOfTheWinningPattern(
        array $map,
        string $path,
        MergeStrategyKind|null $expected,
    ): void {
        Assert::same(
            Glob::lookup($map, $path),
            $expected,
            "Lookup of '{$path}' must yield the value of the winning pattern.",
        );
    }

    /**
     * @param string $pattern Glob pattern.
     * @param string $path Relative path to match.
     * @param bool $expected Whether the pattern matches the path.
     */
    #[DataProvider(GlobProvider::class . '::matches')]
    public function matchesFollowsTheGlobSemantics(string $pattern, string $path, bool $expected): void
    {
        Assert::same(
            Glob::matches($pattern, $path),
            $expected,
            "Match of '{$pattern}' against '{$path}' must be '" . ($expected ? 'true' : 'false') . "'.",
        );
    }

    /**
     * @param string $pattern Glob pattern.
     * @param string $expected Expected anchored regular expression.
     */
    #[DataProvider(GlobProvider::class . '::regexes')]
    public function toRegexCompilesTheAnchoredRegex(string $pattern, string $expected): void
    {
        Assert::same(
            Glob::toRegex($pattern),
            $expected,
            "Regex of '{$pattern}' must match.",
        );
    }
}
