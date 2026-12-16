<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Config;

use PHPForge\Scaffold\Config\ProjectConfig;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Tests\Provider\ProjectConfigProvider;
use PHPForge\Scaffold\Tests\Support\PhpMessageHelper;
use PHPForge\Scaffold\Tests\Support\TempDirectoryTrait;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

use function file_put_contents;

/**
 * Unit tests for {@see ProjectConfig} reading `extra.scaffold` from the root package and the project `composer.json`.
 *
 * {@see ProjectConfigProvider} for test case data providers.
 */
#[Test]
#[Covers(ProjectConfig::class)]
final class ProjectConfigTest
{
    use TempDirectoryTrait;

    /**
     * @param array<string, mixed> $extra Root package `extra` block.
     * @param bool $expected Expected `auto` setting.
     */
    #[DataProvider(ProjectConfigProvider::class . '::auto')]
    public function autoIsDisabledOnlyByExplicitFalse(array $extra, bool $expected): void
    {
        Assert::same(
            ProjectConfig::fromExtra($extra)->auto,
            $expected,
            "Only 'false' may disable auto.",
        );
    }

    public function emptyObjectsAreAccepted(): void
    {
        Assert::same(
            [
                ProjectConfig::fromExtra([])->declared,
                ProjectConfig::fromExtra(['scaffold' => []])->declared,
                ProjectConfig::fromExtra(['scaffold' => ['layer' => []]])->layers,
            ],
            [
                false,
                true,
                [],
            ],
            "An empty 'extra.scaffold' or 'layer' must be accepted as an empty object.",
        );
    }

    public function fromComposerJsonReadsAllowedPackages(): void
    {
        file_put_contents(
            "{$this->tempDir}/composer.json",
            '{"extra": {"scaffold": {"allowed-packages": ["p/a", "p/b"]}}}',
        );

        $config = ProjectConfig::fromComposerJson("{$this->tempDir}/composer.json");

        Assert::same(
            $config->allowedPackages,
            [
                'p/a',
                'p/b',
            ],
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
     * @param string $manifest Content of `composer.json`.
     * @param string|null $expected Expected `config.vendor-dir`, or `null` when none is kept.
     */
    #[DataProvider(ProjectConfigProvider::class . '::vendorDir')]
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

    public function fromComposerJsonWithoutExtraAllowsNothing(): void
    {
        file_put_contents(
            "{$this->tempDir}/composer.json",
            '{"name": "a/b", "extra": "x"}',
        );

        $config = ProjectConfig::fromComposerJson("{$this->tempDir}/composer.json");

        Assert::same(
            [
                $config->allowedPackages,
                $config->ignoredEntries,
            ],
            [
                [],
                0,
            ],
            "Allowlist must be empty, and 'ignoredEntries' must stay '0' for the hook of 0.6.",
        );
    }

    public function ignoreKeepsPatternsInCanonicalForm(): void
    {
        $scaffold = [
            'allowed-packages' => ['p/a'],
            'ignore' => [
                'docs/*.md',
                '.\\public\\css//site.css',
            ],
        ];

        file_put_contents(
            "{$this->tempDir}/composer.json",
            json_encode(['extra' => ['scaffold' => $scaffold]], JSON_THROW_ON_ERROR),
        );

        Assert::same(
            [
                ProjectConfig::fromExtra(['scaffold' => $scaffold])->ignore,
                ProjectConfig::fromComposerJson("{$this->tempDir}/composer.json")->ignore,
                ProjectConfig::fromExtra([])->ignore,
            ],
            [['docs/*.md', 'public/css/site.css'], ['docs/*.md', 'public/css/site.css'], []],
            'Patterns must be kept without redundant segments.',
        );
    }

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
                    ],
                ],
            ],
        );

        Assert::same(
            [
                $config->layers,
                $config->layers('p/frontend'),
                $config->layers('p/other'),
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
                ],
                ['bootstrap'],
                [],
                [],
            ],
            'A name or a list of them must be a selection, each name once.',
        );
    }

    public function repeatedNamesCountOnceAtTheirFirstPosition(): void
    {
        Assert::same(
            ProjectConfig::fromExtra(
                [
                    'scaffold' => [
                        'allowed-packages' => [
                            'p/a',
                            'p/b',
                            'p/a',
                            'p/b',
                            'p/c',
                        ],
                    ],
                ],
            )->allowedPackages,
            [
                'p/a',
                'p/b',
                'p/c',
            ],
            'Each name must be kept once, at its first position.',
        );
    }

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
                    PhpMessageHelper::warning(
                        'file_get_contents',
                        $path,
                        'Failed to open stream: Permission denied',
                    ),
                ),
            );

        ProjectConfig::fromComposerJson($path);
    }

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

    public function throwRuntimeExceptionWhenComposerJsonIsMissing(): void
    {
        Expect::exception(RuntimeException::class)
            ->withMessage(
                Message::CONFIG_MANIFEST_NOT_FOUND->getMessage("{$this->tempDir}/composer.json"),
            );

        ProjectConfig::fromComposerJson("{$this->tempDir}/composer.json");
    }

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
     * @param array<mixed> $extra Root package `extra` block.
     * @param string $key Key the error names.
     * @param string $expected What the key must hold.
     */
    #[DataProvider(ProjectConfigProvider::class . '::malformed')]
    public function throwRuntimeExceptionWhenExtraScaffoldIsMalformed(array $extra, string $key, string $expected): void
    {
        Expect::exception(RuntimeException::class)
            ->withMessage(Message::CONFIG_SCAFFOLD_INVALID->getMessage($key, $expected));

        ProjectConfig::fromExtra($extra);
    }
}
