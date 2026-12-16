<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Merge;

use PHPForge\Scaffold\Merge\{AbstractLineMergeStrategy, IniMergeStrategy, Lines, MergeResult};
use PHPForge\Scaffold\Tests\Provider\MergeStrategyProvider;
use PHPForge\Scaffold\Tests\Support\MergeAssertionsTrait;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * Unit tests for {@see IniMergeStrategy} section-aware merging of EditorConfig and INI files.
 *
 * {@see MergeStrategyProvider} for test case data providers.
 */
#[Test]
#[Covers(IniMergeStrategy::class)]
#[Covers(AbstractLineMergeStrategy::class)]
#[Covers(Lines::class)]
#[Covers(MergeResult::class)]
final class IniMergeStrategyTest
{
    use MergeAssertionsTrait;

    /**
     * @param string $provider Content of the provider file.
     * @param string $consumer Content of the consumer file.
     * @param string $expected Expected merged content.
     */
    #[DataProvider(MergeStrategyProvider::class . '::iniCases')]
    public function mergeYieldsExpectedContent(string $provider, string $consumer, string $expected): void
    {
        self::assertGoldenMerge(
            new IniMergeStrategy(),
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
    #[DataProvider(MergeStrategyProvider::class . '::iniRemoveCases')]
    public function removeTakesOutTheLinesOnlyTheProviderShips(
        string $provider,
        string $consumer,
        array $kept,
        string $expected,
    ): void {
        Assert::same(
            (new IniMergeStrategy())->remove($provider, $consumer, $kept),
            $expected,
            'The remaining content must match.',
        );
    }
}
