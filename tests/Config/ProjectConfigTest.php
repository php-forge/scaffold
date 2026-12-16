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
     * Ensures only a non-empty string `config.vendor-dir` is kept as written.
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

    /**
     * Ensures a manifest without a usable `extra` block allows no package.
     */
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

    /**
     * Ensures `ignore` keeps its patterns in canonical form, from the `extra` section and from the file.
     */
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

    /**
     * Ensures a provider listed again counts once, at its first position, whether or not a provider declares `extends`.
     */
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
                    PhpMessageHelper::warning(
                        'file_get_contents',
                        $path,
                        'Failed to open stream: Permission denied',
                    ),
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
