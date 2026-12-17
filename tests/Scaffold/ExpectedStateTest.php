<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Scaffold\ExpectedState;
use PHPForge\Scaffold\Tests\Provider\ExpectedStateProvider;
use PHPForge\Scaffold\Tests\Support\{InspectionProject, PhpMessageHelper, TempDirectoryTrait};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_slice;
use function range;

/**
 * Unit tests for {@see ExpectedState} merging the mappings of the allowed and installed providers.
 *
 * {@see ExpectedStateProvider} for test case data providers.
 */
#[Test]
#[Covers(ExpectedState::class)]
final class ExpectedStateTest
{
    use TempDirectoryTrait;

    public function entryOfAFailedProviderListedAgainAfterTheRemovalIsTakenAway(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/broken', 'p/late', 'p/broken'])
            ->provider('p/broken', ['b.txt' => "b\n"])
            ->provider('p/late', ['l.txt' => "l\n"], remove: ['x.txt'])
            ->file('vendor/p/broken/composer.json', '{broken');

        Assert::same(
            ExpectedState::build($project->context(), [])->shipsUnknown('x.txt', 'p/broken'),
            false,
            'The failed provider counts before the removal, so it cannot ship the destination.',
        );
    }

    public function entryTakenAwayFromAFailedProviderIsAnOrphan(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/early', 'p/broken', 'p/late', 'p/rejected', 'p/last'], ['docs/*.md'])
            ->provider('p/early', ['e.txt' => "e\n"], remove: ['early.txt'])
            ->provider('p/broken', ['b.txt' => "b\n"])
            ->provider('p/late', ['l.txt' => "l\n"], remove: ['late/*.txt'])
            ->provider('p/rejected', ['r.txt' => "r\n"], extends: ['p/missing'], remove: ['rejected.txt'])
            ->provider('p/last', ['z.txt' => "z\n"], remove: ['last.txt'])
            ->file('vendor/p/broken/composer.json', '{broken');

        $state = ExpectedState::build($project->context(), []);

        $entry = [
            'hash' => 'sha256:x',
            'source' => 's',
            'mode' => 'replace',
            'provider' => 'p/broken',
        ];

        Assert::same(
            [
                array_keys(
                    $state->orphans(
                        [
                            'b.txt' => $entry,
                            'docs/b.md' => $entry,
                            'early.txt' => $entry,
                            'late/x.txt' => $entry,
                            'rejected.txt' => $entry,
                            'last.txt' => $entry,
                            123 => $entry,
                        ],
                    ),
                ),
                $state->shipsUnknown('b.txt', 'p/broken'),
                $state->shipsUnknown('late/x.txt', 'p/broken'),
                $state->shipsUnknown('late/x.txt', 'p/rejected'),
                $state->shipsUnknown('gone.txt', 'p/late'),
            ],
            [['docs/b.md', 'late/x.txt', 'last.txt'], true, false, true, false],
            'Only the destinations ignored or removed after the failed provider must be orphans.',
        );
    }

    public function failedManifestIsRecordedWithWarning(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/a'])
            ->provider('p/a', ['a.txt' => "a\n"])
            ->file('vendor/p/a/composer.json', '{broken');

        $state = ExpectedState::build($project->context(), []);

        Assert::same(
            [$state->hasFailed('p/a'), $state->mapping('a.txt'), $state->warnings],
            [true, null, [Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage('p/a', PhpMessageHelper::jsonError('{broken'))]],
            'Failed provider must be marked, contribute no mapping and be reported.',
        );
    }

    public function lastAllowedProviderWinsPerDestination(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/a', 'p/b'])
            ->provider('p/a', ['shared.txt' => "a\n", 'a.txt' => "a\n"])
            ->provider('p/b', ['shared.txt' => "b\n"]);

        $state = ExpectedState::build($project->context(), []);

        Assert::same(
            [
                $state->mapping('shared.txt')?->providerName,
                $state->mapping('a.txt')?->providerName,
                $state->hasFailed('p/a'),
                $state->warnings,
            ],
            ['p/b', 'p/a', false, []],
            'Later provider must win the shared destination without failures or warnings.',
        );
    }

    public function layerListedBeforeItsBaseWinsTheSharedDestination(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/layer', 'p/base'])
            ->provider('p/layer', ['shared.txt' => "layer\n"], extends: ['p/base'])
            ->provider('p/base', ['shared.txt' => "base\n", 'base.txt' => "base\n"]);

        $state = ExpectedState::build($project->context(), []);

        Assert::same(
            [
                $state->mapping('shared.txt')?->providerName,
                $state->mapping('base.txt')?->providerName,
                $state->failedProviders(),
                $state->warnings,
            ],
            ['p/layer', 'p/base', [], []],
            'The base must be applied first whatever the allowed order, without failures or warnings.',
        );
    }

    public function layerTakesAwayTheDestinationsItRemovesFromItsBase(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/base', 'p/layer'])
            ->provider('p/base', ['about.txt' => "about\n", 'home.txt' => "home\n"])
            ->provider('p/layer', ['layer.txt' => "layer\n"], remove: ['about.txt']);

        $state = ExpectedState::build($project->context(), []);

        Assert::same(
            [array_keys($state->all()), $state->warnings],
            [['home.txt', 'layer.txt'], []],
            'The removed destination must not be expected and nothing may be warned.',
        );
    }

    public function notAllowedAndNotInstalledProvidersAreIgnored(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/a', 'p/missing'])
            ->provider('p/a', ['a.txt' => "a\n"])
            ->provider('p/denied', ['d.txt' => "d\n"]);

        $state = ExpectedState::build($project->context(), []);

        Assert::same(
            [$state->mapping('d.txt'), $state->hasFailed('p/missing'), $state->mapping('a.txt')?->providerName],
            [null, false, 'p/a'],
            'Only the allowed and installed provider must contribute.',
        );
    }

    public function orphanReportListsTenOrphansAndCountsTheOthers(): void
    {
        $names = array_map(
            static fn(int $index): string => "f{$index}.txt",
            range(0, 11),
        );

        $lines = (new ExpectedState([]))
            ->orphanReport(
                array_fill_keys(
                    $names,
                    [
                        'hash' => 'sha256:x',
                        'provider' => 'p/a',
                        'source' => 's',
                        'mode' => 'replace',
                    ],
                ),
            );

        Assert::same(
            $lines,
            [
                ConsoleMessage::SCAFFOLD_ORPHAN_HEADER->getMessage(12, ConsoleMessage::FRAGMENT_FILES->getMessage()),
                ...array_map(
                    static fn(string $name): string => ConsoleMessage::SCAFFOLD_ORPHAN_ENTRY->getMessage($name, 'p/a'),
                    array_slice($names, 0, 10),
                ),
                ConsoleMessage::SCAFFOLD_ORPHAN_MORE->getMessage(2),
            ],
            "Header, ten files and the remainder line of '2' expected.",
        );
    }

    public function orphanReportListsTenOrphansWithoutRemainderLine(): void
    {
        $names = array_map(
            static fn(int $index): string => "f{$index}.txt",
            range(0, 9),
        );

        $lines = (new ExpectedState([]))
            ->orphanReport(
                array_fill_keys(
                    $names,
                    [
                        'hash' => 'sha256:x',
                        'provider' => 'p/a',
                        'source' => 's',
                        'mode' => 'replace',
                    ],
                ),
            );

        Assert::same(
            $lines,
            [
                ConsoleMessage::SCAFFOLD_ORPHAN_HEADER->getMessage(10, ConsoleMessage::FRAGMENT_FILES->getMessage()),
                ...array_map(
                    static fn(string $name): string => ConsoleMessage::SCAFFOLD_ORPHAN_ENTRY->getMessage($name, 'p/a'),
                    $names,
                ),
            ],
            'Header and ten files expected, without a remainder line.',
        );
    }

    public function orphansExcludeEjectedShippedAndFailedProviderEntries(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/broken', 'p/a'])
            ->provider('p/a', ['a.txt' => "a\n"])
            ->provider('p/broken', ['b.txt' => "b\n"])
            ->file('vendor/p/broken/composer.json', '{broken');

        $state = ExpectedState::build($project->context(), []);

        $entry = [
            'hash' => 'sha256:x',
            'source' => 's',
            'mode' => 'replace',
        ];

        Assert::same(
            [
                array_keys(
                    $state->orphans(
                        [
                            'a.txt' => [...$entry, 'provider' => 'p/a'],
                            'gone.txt' => [...$entry, 'provider' => 'p/a'],
                            123 => [...$entry, 'provider' => 'p/a'],
                            'ejected.txt' => [...$entry, 'provider' => 'p/a', 'ejected' => true],
                            'b.txt' => [...$entry, 'provider' => 'p/broken'],
                            'old.txt' => [...$entry, 'provider' => 'p/removed'],
                        ],
                    ),
                ),
                $state->failedProviders(),
                array_keys($state->all()),
            ],
            [['gone.txt', 123, 'old.txt'], ['p/broken'], ['a.txt']],
            'Only unshipped, non-ejected entries of loadable providers must be orphans.',
        );
    }

    public function projectIgnoresDestinationsWhateverProviderShipsThem(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/a', 'p/b'], ['docs/*.md', 'b.txt'])
            ->provider('p/a', ['a.txt' => "a\n", 'docs/a.md' => "a\n"])
            ->provider('p/b', ['b.txt' => "b\n", 'docs/b.md' => "b\n"]);

        $state = ExpectedState::build($project->context(), []);

        Assert::same(
            array_keys($state->all()),
            ['a.txt'],
            'Ignored destinations must be expected from no provider.',
        );
    }

    public function providerExtendingAnUnavailableOneFailsLikeABrokenManifest(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/layer', 'p/broken', 'p/a'])
            ->provider('p/layer', ['layer.txt' => "layer\n"], extends: ['p/base'])
            ->provider('p/broken', ['broken.txt' => "broken\n"])
            ->provider('p/a', ['a.txt' => "a\n"])
            ->provider('p/base', ['base.txt' => "base\n"])
            ->file('vendor/p/broken/composer.json', '{broken');

        $state = ExpectedState::build($project->context(), []);

        Assert::same(
            [
                $state->failedProviders(),
                $state->hasFailed('p/layer'),
                $state->mapping('layer.txt'),
                $state->mapping('a.txt')?->providerName,
                $state->warnings,
            ],
            [
                ['p/layer', 'p/broken'],
                true,
                null,
                'p/a',
                [
                    Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
                        'p/broken',
                        PhpMessageHelper::jsonError('{broken'),
                    ),
                    Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
                        'p/layer',
                        Message::MANIFEST_EXTENDS_UNAVAILABLE->getMessage('p/base'),
                    ),
                ],
            ],
            'The layer must be failed in allowed order, contribute nothing and be reported after the load failures.',
        );
    }

    public function providerRootWarningIsCollected(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/a'])
            ->provider('p/a', ['a.txt' => "a\n"]);

        $state = ExpectedState::build(
            $project->context(),
            ['p/a' => ['version' => '1.0.0', 'path' => '/elsewhere/p/a']],
        );

        Assert::same(
            [$state->warnings, $state->mapping('a.txt')?->providerName],
            [[ConsoleMessage::SCAFFOLD_PROVIDER_ROOT_OUTSIDE_VENDOR->getMessage('p/a')], 'p/a'],
            'Root warning must be collected and the default root must still load the manifest.',
        );
    }

    public function repeatedProviderCountsOnceAtItsFirstPosition(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/base', 'p/layer', 'p/base'])
            ->provider('p/base', ['about.txt' => "about\n"])
            ->provider('p/layer', ['layer.txt' => "layer\n"], remove: ['about.txt']);

        $state = ExpectedState::build($project->context(), []);

        Assert::same(
            [$state->mapping('about.txt'), $state->mapping('layer.txt')?->providerName],
            [null, 'p/layer'],
            'The repeated provider must not ship the destination again after the removal.',
        );
    }

    /**
     * @param non-empty-list<string> $layers Layers of `p/c` the project selects.
     * @param string $first `composer` section of the layer `a`, as JSON.
     * @param string $second `composer` section of the layer `b`, as JSON.
     * @param string $third `composer` section of the layer `c`, as JSON.
     * @param array<string, list<string>> $requires Groups each layer requires, keyed by layer name.
     * @param list<string> $expected Expected warnings.
     */
    #[DataProvider(ExpectedStateProvider::class . '::layerConflicts')]
    public function selectedLayersThatConflictAreWarnedAndStillShipTheirFiles(
        array $layers,
        string $first,
        string $second,
        string $third,
        array $requires,
        array $expected,
    ): void {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/c'], layers: ['p/c' => $layers])
            ->layered($first, $second, $requires, $third);

        $state = ExpectedState::build($project->context(), []);

        Assert::same(
            [
                $state->warnings,
                $state->failedProviders(),
                $state->mapping('a.txt')?->providerName,
            ],
            [
                $expected,
                [],
                'p/c',
            ],
            'Warnings must name the conflict and its repair, and the provider must not fail.',
        );
    }
}
