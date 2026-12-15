<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Config;

use PHPForge\Scaffold\Config\ProjectConfig;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Tests\Support\PhpMessageHelper;
use PHPForge\Scaffold\Tests\Support\TempDirectoryTrait;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

use function file_put_contents;

/**
 * Unit tests for {@see ProjectConfig} reading `extra.scaffold` from the root package and the project `composer.json`.
 */
#[Test]
#[Covers(ProjectConfig::class)]
final class ProjectConfigTest
{
    use TempDirectoryTrait;

    /**
     * Ensures only an explicit `false` disables automatic scaffolding.
     *
     * @param array<string, mixed> $extra Root package `extra` block.
     */
    #[DataSet([[], true], 'missing block')]
    #[DataSet([['scaffold' => ['auto' => 0]], true], 'integer zero')]
    #[DataSet([['scaffold' => ['auto' => false]], false], 'explicit false')]
    public function autoIsDisabledOnlyByExplicitFalse(array $extra, bool $expected): void
    {
        Assert::same(
            ProjectConfig::fromExtra($extra)->auto,
            $expected,
            "Only 'false' may disable auto.",
        );
    }

    /**
     * Ensures the allowed packages are read from `composer.json` in their declared order.
     */
    public function fromComposerJsonReadsAllowedPackages(): void
    {
        file_put_contents(
            "{$this->tempDir}/composer.json",
            '{"extra": {"scaffold": {"allowed-packages": ["p/a", "p/b"]}}}',
        );

        $config = ProjectConfig::fromComposerJson("{$this->tempDir}/composer.json");

        Assert::same(
            $config->allowedPackages,
            ['p/a', 'p/b'],
            'Allowed packages must keep their order.',
        );
        Assert::true(
            $config->isAllowed('p/b'),
            'Listed package must be allowed.',
        );
        Assert::false(
            $config->isAllowed('p/c'),
            'Unlisted package must not be allowed.',
        );
    }

    /**
     * Ensures only a non-empty string `config.vendor-dir` is kept as written.
     */
    #[DataSet(['{"config": {"vendor-dir": "lib/vendor"}}', 'lib/vendor'], 'non-empty string')]
    #[DataSet(['{"config": {"vendor-dir": ""}}', null], 'empty string')]
    #[DataSet(['{"config": "x"}', null], 'non-object config')]
    public function fromComposerJsonReadsTheVendorDirSetting(string $manifest, string|null $expected): void
    {
        file_put_contents(
            "{$this->tempDir}/composer.json",
            $manifest,
        );

        Assert::same(
            ProjectConfig::fromComposerJson("{$this->tempDir}/composer.json")->vendorDir,
            $expected,
            'Vendor directory setting must match.',
        );
    }

    /**
     * Ensures a manifest without a usable `extra` block allows no package.
     */
    public function fromComposerJsonWithoutExtraAllowsNothing(): void
    {
        file_put_contents(
            "{$this->tempDir}/composer.json",
            '{"name": "a/b", "extra": "x"}',
        );

        Assert::same(
            ProjectConfig::fromComposerJson("{$this->tempDir}/composer.json")->allowedPackages,
            [],
            'Allowlist must be empty.',
        );
    }

    /**
     * Ensures non-string allowlist entries are dropped and counted.
     */
    /**
     * Ensures `ignore` keeps its non-empty strings in canonical form, from the `extra` section and from the file.
     */
    public function ignoreKeepsNonEmptyStringsInCanonicalForm(): void
    {
        $scaffold = ['allowed-packages' => ['p/a'], 'ignore' => ['docs/*.md', '', 7, '.\\public\\css//site.css']];

        file_put_contents(
            "{$this->tempDir}/composer.json",
            json_encode(['extra' => ['scaffold' => $scaffold]], JSON_THROW_ON_ERROR),
        );

        Assert::same(
            [
                ProjectConfig::fromExtra(['scaffold' => $scaffold])->ignore,
                ProjectConfig::fromComposerJson("{$this->tempDir}/composer.json")->ignore,
                ProjectConfig::fromExtra(['scaffold' => ['ignore' => 'docs']])->ignore,
                ProjectConfig::fromExtra([])->ignore,
            ],
            [['docs/*.md', 'public/css/site.css'], ['docs/*.md', 'public/css/site.css'], [], []],
            'Only non-empty strings must be kept, without redundant segments; anything else means no pattern.',
        );
    }

    /**
     * Ensures the project selects layers of a provider by name, as one name or a list of names, and that anything else
     * selects none.
     */
    public function layersAreSelectedByNameOrListPerProvider(): void
    {
        $config = ProjectConfig::fromExtra(
            [
                'scaffold' => [
                    'allowed-packages' => [
                        'p/frontend',
                        'p/runtime',
                    ],
                    'layer' => [
                        'p/frontend' => 'bootstrap',
                        'p/runtime' => [
                            'vscode',
                            'nginx',
                            'vscode',
                            'xdebug',
                        ],
                        'p/digits' => ['8'],
                        'p/empty-list' => [],
                        'p/empty-name' => [
                            'a',
                            '',
                        ],
                        'p/not-a-name' => [
                            'a',
                            5,
                            '',
                        ],
                        'p/map' => ['ide' => 'vscode'],
                        'p/empty' => '',
                        'p/number' => 5,
                        7 => 'numeric',
                    ],
                ],
            ],
        );

        Assert::same(
            [
                $config->layers,
                $config->layers('p/frontend'),
                $config->layers('p/runtime'),
                $config->layers('p/empty-list'),
                $config->layers('p/other'),
                $config->invalid,
                $config->selection('p/runtime'),
                ProjectConfig::fromExtra(['scaffold' => ['layer' => 'bootstrap']])->layers,
                ProjectConfig::fromExtra(['scaffold' => ['allowed-packages' => []]])->layers,
            ],
            [
                [
                    'p/frontend' => ['bootstrap'],
                    'p/runtime' => [
                        'vscode',
                        'nginx',
                        'xdebug',
                    ],
                    'p/digits' => ['8'],
                    'p/empty-name' => ['a'],
                    'p/not-a-name' => ['a'],
                ],
                ['bootstrap'],
                [
                    'vscode',
                    'nginx',
                    'xdebug',
                ],
                [],
                [],
                [
                    'p/empty-name' => '""',
                    'p/not-a-name' => '5',
                ],
                [
                    'vscode',
                    'nginx',
                    'xdebug',
                ],
                [],
                [],
            ],
            'A name or a list of them must be a selection, each name once, and a list must name its first invalid entry.',
        );
    }

    public function nonStringEntriesAreCountedAndIgnored(): void
    {
        $config = ProjectConfig::fromExtra(['scaffold' => ['allowed-packages' => ['p/a', 42, null]]]);

        Assert::same(
            $config->allowedPackages,
            ['p/a'],
            'Only string entries are kept.',
        );
        Assert::same(
            $config->ignoredEntries,
            2,
            'Every non-string entry is counted.',
        );
    }

    /**
     * Ensures a provider listed again counts once, at its first position, whether or not a provider declares `extends`.
     */
    public function repeatedNamesCountOnceAtTheirFirstPosition(): void
    {
        Assert::same(
            ProjectConfig::fromExtra(['scaffold' => ['allowed-packages' => ['p/a', 'p/b', 'p/a', 'p/b', 'p/c']]])
                ->allowedPackages,
            ['p/a', 'p/b', 'p/c'],
            'Each name must be kept once, at its first position.',
        );
    }

    /**
     * Ensures an unreadable `composer.json` throws with the PHP warning as the reason.
     */
    public function throwRuntimeExceptionWhenComposerJsonCannotBeRead(): void
    {
        $path = "{$this->tempDir}/composer.json";

        file_put_contents(
            $path,
            '{}',
        );

        $this->restrictFileAccess($path, 0o000);

        Expect::exception(RuntimeException::class)
            ->withMessage(
                Message::FILESYSTEM_FAILED->getMessage(
                    Message::CONFIG_MANIFEST_UNREADABLE->getMessage($path),
                    PhpMessageHelper::warning('file_get_contents', $path, 'Failed to open stream: Permission denied'),
                ),
            );

        ProjectConfig::fromComposerJson($path);
    }

    /**
     * Ensures an invalid JSON manifest throws with the decoder error.
     */
    public function throwRuntimeExceptionWhenComposerJsonIsInvalidJson(): void
    {
        file_put_contents("{$this->tempDir}/composer.json", '{not json');

        Expect::exception(RuntimeException::class)
            ->withMessage(
                Message::CONFIG_MANIFEST_INVALID_JSON->getMessage("{$this->tempDir}/composer.json", PhpMessageHelper::jsonError('{not json')),
            )
            ->withCode(0);

        ProjectConfig::fromComposerJson("{$this->tempDir}/composer.json");
    }

    /**
     * Ensures a missing `composer.json` throws.
     */
    public function throwRuntimeExceptionWhenComposerJsonIsMissing(): void
    {
        Expect::exception(RuntimeException::class)
            ->withMessage(
                Message::CONFIG_MANIFEST_NOT_FOUND->getMessage("{$this->tempDir}/composer.json"),
            );

        ProjectConfig::fromComposerJson("{$this->tempDir}/composer.json");
    }

    /**
     * Ensures a manifest whose root is not a JSON object throws.
     */
    public function throwRuntimeExceptionWhenComposerJsonIsNotAnObject(): void
    {
        file_put_contents("{$this->tempDir}/composer.json", '"text"');

        Expect::exception(RuntimeException::class)
            ->withMessage(
                Message::CONFIG_MANIFEST_NOT_OBJECT->getMessage("{$this->tempDir}/composer.json"),
            );

        ProjectConfig::fromComposerJson("{$this->tempDir}/composer.json");
    }

    /**
     * Ensures loading a provider whose selection list holds an entry that names no layer fails with the package and
     * the entry.
     */
    public function throwRuntimeExceptionWhenTheSelectionListHoldsAnEntryThatNamesNoLayer(): void
    {
        $config = ProjectConfig::fromExtra(['scaffold' => ['layer' => ['p/runtime' => ['nginx', '']]]]);

        Expect::exception(RuntimeException::class)
            ->withMessage(Message::CONFIG_LAYER_SELECTION_INVALID->getMessage('p/runtime', '""'));

        $config->selection('p/runtime');
    }
}
