<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Services;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Services\{RemoveService, RootManifest, SyncService};
use PHPForge\Scaffold\Tests\Support\{BufferedOutputWriter, ExpectedSummary, InspectionProject, TempDirectoryTrait};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

use function file_get_contents;
use function str_contains;

/**
 * Unit tests for {@see RemoveService} taking a provider out of the root `composer.json` and syncing the project.
 */
#[Test]
#[Covers(RemoveService::class)]
#[Covers(RootManifest::class)]
final class RemoveServiceTest
{
    use TempDirectoryTrait;

    /**
     * Diff of {@see self::ROOT} after `p/layer` is removed.
     */
    private const string DIFF = "--- a/composer.json\n+++ b/composer.json\n@@ -13,9 +13,7 @@\n   \"extra\": {\n"
        . "     \"scaffold\": {\n       \"allowed-packages\": [\n-        \"p/layer\",\n-        \"p/base\",\n"
        . "-        \"p/layer\"\n+        \"p/base\"\n       ],\n       \"ignore\": [\n         \"x.txt\"";

    /**
     * Root `composer.json` that allows `p/base` and `p/layer`, listed twice, and holds values `p/layer` contributes.
     */
    private const string ROOT = "{\n  \"scripts\": {\n    \"build\": \"mine\",\n    \"test\": \"phpunit\",\n"
        . "    \"lint\": [\n      \"own\",\n      \"ecs\"\n    ],\n    \"fix\": [\n      \"own\"\n    ]\n  },\n"
        . "  \"extra\": {\n    \"scaffold\": {\n      \"allowed-packages\": [\n        \"p/layer\",\n        \"p/base\",\n"
        . "        \"p/layer\"\n      ],\n      \"ignore\": [\n        \"x.txt\"\n      ]\n    }\n  }\n}";

    /**
     * Ensures a confirmed removal takes every occurrence of the provider out of the list, keeps the rest of the
     * manifest and its formatting, and syncs: the shared file goes back to the base and the layer file is an orphan.
     */
    public function confirmedRemovalWritesTheManifestAndSyncs(): void
    {
        $project = $this->project();

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run($project->context(), $out, 'p/layer', true),
                $out->stdoutBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
                file_get_contents("{$this->tempDir}/a.txt"),
                file_get_contents("{$this->tempDir}/only.txt"),
            ],
            [
                0,
                ConsoleMessage::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.test', 'p/layer') . PHP_EOL
                . ConsoleMessage::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.lint', 'p/layer') . PHP_EOL
                . self::DIFF . PHP_EOL
                . ConsoleMessage::ROOT_UPDATED->getMessage('composer.json') . PHP_EOL
                . ExpectedSummary::withCommand('sync', 1, 0, '1 orphan') . PHP_EOL,
                "{\n  \"scripts\": {\n    \"build\": \"mine\",\n    \"test\": \"phpunit\",\n    \"lint\": [\n"
                . "      \"own\",\n      \"ecs\"\n    ],\n    \"fix\": [\n      \"own\"\n    ]\n  },\n  \"extra\": {\n"
                . "    \"scaffold\": {\n      \"allowed-packages\": [\n        \"p/base\"\n      ],\n      \"ignore\": [\n"
                . "        \"x.txt\"\n      ]\n    }\n  }\n}",
                "base\n",
                "only\n",
            ],
            'Only the list of allowed providers may change, and the shared file must go back to the base.',
        );
    }

    /**
     * Ensures a provider is removed although its manifest cannot be loaded, without a report of contributions, and
     * although it extends itself, which holds back no removal; the empty list that is left has nothing to sync.
     */
    #[DataSet(['p/broken', false], 'manifest that cannot be loaded')]
    #[DataSet(['p/self', true], 'provider that extends itself')]
    public function onlyProviderIsRemovedWhateverItsManifest(string $package, bool $reported): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer([$package])
            ->file(
                'composer.json',
                "{\"scripts\": {\"a\": \"b\"}, \"extra\": {\"scaffold\": {\"allowed-packages\": [\"$package\"]}}}",
            )
            ->installed(['p/self' => '1.0.0', 'p/broken' => '1.0.0'])
            ->provider('p/self', ['s.txt' => "s\n"], extends: ['p/self'], composer: ['scripts' => ['a' => 'b']])
            ->file('vendor/p/broken/composer.json', '{broken');

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run($project->context(), $out, $package, true),
                $out->stderrBuffer,
                str_contains(
                    $out->stdoutBuffer,
                    ConsoleMessage::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.a', $package) . PHP_EOL,
                ),
                str_contains($out->stdoutBuffer, ConsoleMessage::SYNC_NO_ALLOWED_PACKAGES->getMessage() . PHP_EOL),
                file_get_contents("{$this->tempDir}/composer.json"),
            ],
            [
                0,
                '',
                $reported,
                true,
                "{\n    \"scripts\": {\n        \"a\": \"b\"\n    },\n    \"extra\": {\n        \"scaffold\": {\n"
                . "            \"allowed-packages\": []\n        }\n    }\n}",
            ],
            'The provider must be removed, leaving an empty list that has nothing to sync.',
        );
    }

    /**
     * Ensures the diff of the plan is colored only when the output is decorated.
     */
    #[DataSet([true], 'decorated')]
    #[DataSet([false], 'not decorated')]
    public function planDiffFollowsTheOutputDecoration(bool $decorated): void
    {
        $out = new BufferedOutputWriter();

        (new RemoveService())->run($this->project()->context(), $out, 'p/layer', decorated: $decorated);

        Assert::same(
            str_contains($out->stdoutBuffer, "\e["),
            $decorated,
            'Output must hold ANSI codes only when decorated.',
        );
    }

    /**
     * Ensures the plan names the values the provider contributes that the project still holds with the same value,
     * shows the diff of `composer.json`, and writes nothing without confirmation.
     */
    public function planShowsTheChangeAndWritesNothing(): void
    {
        $project = $this->project();

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run($project->context(), $out, 'p/layer'),
                $out->stdoutBuffer,
                $out->stderrBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
                file_get_contents("{$this->tempDir}/a.txt"),
            ],
            [
                0,
                ConsoleMessage::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.test', 'p/layer') . PHP_EOL
                . ConsoleMessage::REMOVE_CONTRIBUTION_LEFT->getMessage('scripts.lint', 'p/layer') . PHP_EOL
                . self::DIFF . PHP_EOL
                . ConsoleMessage::ROOT_CONFIRMATION_REQUIRED->getMessage() . PHP_EOL,
                '',
                self::ROOT,
                "layer\n",
            ],
            'The plan must be complete and nothing may be written.',
        );
    }

    /**
     * Ensures the provider that extends the one to remove is found wherever the project lists it.
     */
    public function providerExtendedByALaterProviderIsNotRemoved(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->composer(['p/other', 'p/base', 'p/layer'])
            ->installed(['p/other' => '1.0.0', 'p/base' => '1.0.0', 'p/layer' => '1.0.0'])
            ->provider('p/other', ['o.txt' => "o\n"])
            ->provider('p/base', ['a.txt' => "base\n"])
            ->provider('p/layer', ['a.txt' => "layer\n"], extends: ['p/base']);

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run($project->context(), $out, 'p/base', true),
                $out->stderrBuffer,
            ],
            [
                1,
                ConsoleMessage::REMOVE_EXTENDED->getMessage('p/base', 'p/layer', 'p/layer') . PHP_EOL,
            ],
            'The removal must be refused because of the provider listed last.',
        );
    }

    /**
     * Ensures a provider that is not allowed, or that another allowed provider extends, is not removed.
     */
    #[DataSet(['p/other', 'not allowed'], 'not allowed')]
    #[DataSet(['p/base', 'extended'], 'extended by another provider')]
    public function providerThatCannotBeRemovedIsRejected(string $package, string $case): void
    {
        $project = $this->project();

        $out = new BufferedOutputWriter();

        Assert::same(
            [
                (new RemoveService())->run($project->context(), $out, $package, true),
                $out->stderrBuffer,
                $out->stdoutBuffer,
                file_get_contents("{$this->tempDir}/composer.json"),
            ],
            [
                1,
                (
                    $case === 'extended'
                        ? ConsoleMessage::REMOVE_EXTENDED->getMessage('p/base', 'p/layer', 'p/layer')
                        : ConsoleMessage::REMOVE_NOT_ALLOWED->getMessage('p/other')
                ) . PHP_EOL,
                '',
                self::ROOT,
            ],
            'The reason must be the only output and the manifest must stay as it is.',
        );
    }

    /**
     * Returns a project that allows `p/base` and the layer `p/layer`, already synced.
     */
    private function project(): InspectionProject
    {
        $project = (new InspectionProject($this->tempDir))
            ->file('composer.json', self::ROOT)
            ->installed(['p/base' => '1.0.0', 'p/layer' => '1.0.0'])
            ->provider('p/base', ['a.txt' => "base\n"])
            ->provider(
                'p/layer',
                [
                    'a.txt' => "layer\n",
                    'only.txt' => "only\n",
                ],
                extends: ['p/base'],
                composer: [
                    'scripts' => [
                        'build' => 'layer',
                        'test' => 'phpunit',
                        'lint' => ['ecs', 'phpstan'],
                        'fix' => ['rector'],
                        'gone' => 'x',
                    ],
                    'autoload' => ['psr-4' => ['app\\' => 'src/']],
                ],
            );

        (new SyncService())->run($project->context(), new BufferedOutputWriter());

        return $project;
    }
}
