<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold;

use PHPForge\Scaffold\Manifest\{FileMapping, FileMode};
use PHPForge\Scaffold\Merge\MergeStrategyKind;
use PHPForge\Scaffold\Scaffold\MappingMerger;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * Unit tests for {@see MappingMerger} applying the last-provider-wins rule per destination.
 */
#[Test]
#[Covers(MappingMerger::class)]
final class MappingMergerTest
{
    public function laterMappingReplacesEarlierAndReportsCrossProviderOverrides(): void
    {
        $merged = [];

        $first = new FileMapping('a.txt', 's', FileMode::Replace, 'p/a', '/a');
        $same = new FileMapping('a.txt', 's2', FileMode::Replace, 'p/a', '/a');
        $other = new FileMapping('a.txt', 's', FileMode::Append, 'p/b', '/b');
        $numeric = new FileMapping('123', 's', FileMode::Replace, 'p/b', '/b');

        Assert::same(
            MappingMerger::merge($merged, [$first, $same]),
            [],
            'Same provider must not be an override.',
        );
        Assert::same(
            MappingMerger::merge($merged, [$other, $numeric]),
            [[$other, $same]],
            'Other provider must be reported as an override pair.',
        );
        Assert::same(
            $merged,
            ['a.txt' => $other, '123' => $numeric],
            'Last mapping must win and an integer-like destination must be kept.',
        );
    }

    /**
     * Ensures a provider applied again keeps the mode and merge strategy it inherited in its first turn, without a
     * second override.
     */
    public function mappingAppliedAgainKeepsWhatItInherited(): void
    {
        $merged = [];

        $layer = new FileMapping('a.txt', 'l', FileMode::Replace, 'p/layer', '/layer', null, false);

        MappingMerger::merge(
            $merged,
            [new FileMapping('a.txt', 's', FileMode::Append, 'p/base', '/base', MergeStrategyKind::Ini)],
        );
        MappingMerger::merge($merged, [$layer]);

        $overrides = MappingMerger::merge($merged, [$layer]);

        $kept = $merged['a.txt'] ?? null;

        Assert::same(
            [$overrides, $kept?->mode, $kept?->mergeStrategy, $kept?->providerName],
            [[], FileMode::Append, MergeStrategyKind::Ini, 'p/layer'],
            'The second turn must keep the inherited mode and strategy and report no override.',
        );
    }

    /**
     * Ensures a later mapping of the same provider keeps its own default mode.
     */
    public function mappingOfTheSameProviderDoesNotInheritItsEarlierMode(): void
    {
        $merged = [];

        $later = new FileMapping('a.txt', 's2', FileMode::Replace, 'p/a', '/a', null, false);

        MappingMerger::merge($merged, [new FileMapping('a.txt', 's', FileMode::Preserve, 'p/a', '/a'), $later]);

        Assert::same(
            $merged,
            ['a.txt' => $later],
            'The later mapping must be kept as it is.',
        );
    }

    /**
     * Ensures a mapping without a declared mode takes the mode and merge strategy of the mapping of another provider
     * that it overrides, and keeps what its own manifest declares.
     */
    public function mappingWithoutADeclaredModeInheritsFromTheProviderItOverrides(): void
    {
        $merged = [];

        $base = [
            new FileMapping('a.txt', 's', FileMode::Append, 'p/base', '/base', MergeStrategyKind::Ini),
            new FileMapping('b.txt', 's', FileMode::Preserve, 'p/base', '/base'),
            new FileMapping('c.txt', 's', FileMode::Append, 'p/base', '/base', MergeStrategyKind::Ini),
            new FileMapping('d.txt', 's', FileMode::Preserve, 'p/base', '/base'),
        ];

        MappingMerger::merge($merged, $base);

        $overrides = MappingMerger::merge(
            $merged,
            [
                new FileMapping('a.txt', 'l', FileMode::Replace, 'p/layer', '/layer', null, false),
                new FileMapping('b.txt', 'l', FileMode::Replace, 'p/layer', '/layer', null, true),
                new FileMapping('c.txt', 'l', FileMode::Replace, 'p/layer', '/layer', MergeStrategyKind::Text, false),
                new FileMapping('e.txt', 'l', FileMode::Replace, 'p/layer', '/layer', null, false),
            ],
        );

        // A third provider inherits what the second one inherited.
        MappingMerger::merge($merged, [new FileMapping('a.txt', 't', FileMode::Replace, 'p/top', '/top', null, false)]);

        Assert::equals(
            [$merged, $overrides[0] ?? null],
            [
                [
                    'a.txt' => new FileMapping('a.txt', 't', FileMode::Append, 'p/top', '/top', MergeStrategyKind::Ini, false),
                    'b.txt' => new FileMapping('b.txt', 'l', FileMode::Replace, 'p/layer', '/layer', null, true),
                    'c.txt' => new FileMapping('c.txt', 'l', FileMode::Append, 'p/layer', '/layer', MergeStrategyKind::Text, false),
                    'd.txt' => $base[3],
                    'e.txt' => new FileMapping('e.txt', 'l', FileMode::Replace, 'p/layer', '/layer', null, false),
                ],
                [
                    new FileMapping('a.txt', 'l', FileMode::Append, 'p/layer', '/layer', MergeStrategyKind::Ini, false),
                    $base[0],
                ],
            ],
            'Mode and strategy must be inherited only without a declared mode, and reported as inherited.',
        );
    }

    public function removeTakesAwayEveryDestinationThatMatchesAPattern(): void
    {
        $about = new FileMapping('views/about.php', 's', FileMode::Replace, 'p/base', '/base');
        $home = new FileMapping('views/home.php', 's', FileMode::Replace, 'p/base', '/base');
        $css = new FileMapping('public/css/site.css', 's', FileMode::Replace, 'p/base', '/base');
        $numeric = new FileMapping('123', 's', FileMode::Replace, 'p/base', '/base');

        $merged = ['views/about.php' => $about, 'views/home.php' => $home, 'public/css/site.css' => $css, '123' => $numeric];

        MappingMerger::remove($merged, ['views/about.php', 'public/css/*.css', '123']);

        Assert::same(
            $merged,
            ['views/home.php' => $home],
            'An exact path, a pattern and an integer-like destination must be taken away; the rest must stay.',
        );
    }
}
