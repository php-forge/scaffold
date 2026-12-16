<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Merge;

use PHPForge\Scaffold\Merge\{AbstractLineMergeStrategy, Lines, MergeResult, TextMergeStrategy};
use PHPForge\Scaffold\Tests\Provider\MergeStrategyProvider;
use PHPForge\Scaffold\Tests\Support\MergeAssertionsTrait;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * Unit tests for {@see TextMergeStrategy} line-based fallback merging.
 *
 * {@see MergeStrategyProvider} for test case data providers.
 */
#[Test]
#[Covers(TextMergeStrategy::class)]
#[Covers(AbstractLineMergeStrategy::class)]
#[Covers(Lines::class)]
#[Covers(MergeResult::class)]
final class TextMergeStrategyTest
{
    use MergeAssertionsTrait;

    /**
     * @param string $provider Content of the provider file.
     * @param string $consumer Content of the consumer file.
     * @param string $expected Expected merged content.
     */
    #[DataProvider(MergeStrategyProvider::class . '::textCases')]
    public function mergeYieldsExpectedContent(string $provider, string $consumer, string $expected): void
    {
        self::assertGoldenMerge(
            new TextMergeStrategy(),
            $provider,
            $consumer,
            $expected,
        );
    }

    /**
     * @param string $provider Content of the provider file.
     * @param string $consumer Content of the consumer file.
     * @param list<string> $kept Contents whose lines stay.
     * @param string $expected Expected remaining content.
     */
    #[DataProvider(MergeStrategyProvider::class . '::textRemoveCases')]
    public function removeTakesOutTheLinesOnlyTheProviderShips(
        string $provider,
        string $consumer,
        array $kept,
        string $expected,
    ): void {
        Assert::same(
            (new TextMergeStrategy())->remove($provider, $consumer, $kept),
            $expected,
            'The remaining content must match.',
        );
    }
}
