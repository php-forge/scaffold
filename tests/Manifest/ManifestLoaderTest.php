<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Manifest;

use Exception;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Manifest\{
    FileMapping,
    FileMode,
    ManifestExpander,
    ManifestLoader,
    ManifestSchema,
    ProviderManifest,
};
use PHPForge\Scaffold\Tests\Provider\ManifestLoaderProvider;
use PHPForge\Scaffold\Tests\Support\PhpMessageHelper;
use PHPForge\Scaffold\Tests\Support\TempDirectoryTrait;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\{DataProvider, DataSet};
use Testo\Expect;
use Testo\Test;

use function dirname;
use function file_put_contents;
use function json_encode;

/**
 * Unit tests for {@see ManifestLoader} reading the inline or external provider manifest, from the `extra` section or
 * from the provider `composer.json`, and expanding it into file mappings.
 *
 * {@see ManifestLoaderProvider} for test case data providers.
 */
#[Test]
#[Covers(ManifestLoader::class)]
#[Covers(ProviderManifest::class)]
final class ManifestLoaderTest
{
    use TempDirectoryTrait;

    /**
     * Ensures the contributions are read with their JSON types, from the inline block or from the external manifest:
     * an empty object and an object with numeric keys stay objects, a list stays a list, and only the sections the
     * manifest validated are returned.
     */
    #[DataSet([false], 'inline manifest')]
    #[DataSet([true], 'external manifest')]
    public function contributionsKeepTheirJsonTypes(bool $external): void
    {
        $body = <<<JSON
        "copy": ["src"],
        "composer": {
            "extra": {
                "tool": {"options": {}, "labels": {"0": "first"}, "list": ["a"]}
            },
            "scripts": {},
            "config": {"sort-packages": true}
        }
        JSON;

        $this->seed('src/Foo.php');
        $this->seed(
            'composer.json',
            $external
                ? <<<JSON
                {
                    "extra": {
                        "scaffold": {
                            "manifest": "scaffold.json",
                            "composer": {"scripts": {"x": "y"}}
                        }
                    }
                }
                JSON
                : <<<JSON
                {"extra": {"scaffold": {{$body}}}}
                JSON,
        );
        $this->seed('scaffold.json', "{{$body}}");

        $loader = $this->loader();

        Assert::same(
            json_encode($loader->contributions($loader->manifestFromPath('p/a', $this->tempDir), $this->tempDir)),
            '{"extra":{"tool":{"options":{},"labels":{"0":"first"},"list":["a"]}},"config":{"sort-packages":true}}',
            'Objects must stay objects, and the empty section must be left out.',
        );
    }

    /**
     * Ensures a `null` is a value of its own: one a layer gives replaces the value of the provider, and one the
     * provider gives at a key no layer gives stays with the provider, which keeps no section the layers fully replace.
     */
    public function contributionsOfLayersKeepTheNullsTheyAndTheProviderGive(): void
    {
        $this->seed('a.txt');
        $this->seed('b.txt');
        $this->seed(
            'composer.json',
            <<<JSON
            {
                "extra": {
                    "scaffold": {
                        "copy": [],
                        "composer": {
                            "config": {"sort-packages": true},
                            "extra": {"flag": true, "keep": null, "labels": {"0": "base"}, "tool": {"a": 1, "b": null}}
                        },
                        "layers": {
                            "a": {
                                "group": "one",
                                "copy": ["a.txt"],
                                "composer": {"extra": {"flag": null, "labels": {"1": "a"}, "other": true, "tool": {"a": null}}}
                            },
                            "b": {
                                "group": "two",
                                "copy": ["b.txt"],
                                "composer": {"config": {"sort-packages": false}, "extra": {"bee": true}, "scripts": {"build": "build"}}
                            }
                        }
                    }
                }
            }
            JSON,
        );

        $loader = $this->loader();
        $manifest = $loader->manifestFromPath('p/a', $this->tempDir, ['a', 'b']);

        Assert::same(
            [
                json_encode($loader->contributions($manifest, $this->tempDir, ['a', 'b'])),
                json_encode($loader->parts($manifest, $this->tempDir, ['a', 'b'])),
            ],
            [
                '{"config":{"sort-packages":false},"extra":{"flag":null,"keep":null,"labels":{"0":"base","1":"a"},'
                . '"tool":{"a":null,"b":null},"other":true,"bee":true},"scripts":{"build":"build"}}',
                '{"b":{"config":{"sort-packages":false},"extra":{"bee":true},"scripts":{"build":"build"}},"":{"extra":'
                . '{"keep":null,"labels":{"0":"base"},"tool":{"b":null}}},"a":{"extra":{"flag":null,"labels":{"1":"a"},'
                . '"other":true,"tool":{"a":null}}}}',
            ],
            'A null of a layer must win, and a null of the provider at a key no layer gives must stay its own.',
        );
    }

    /**
     * Ensures an external manifest named in `composer.json` next to consumer keys is read from the provider root.
     */
    public function expandsTheExternalManifestOfComposerJson(): void
    {
        // Shape of 'php-forge/coding-standard': a provider that is also a consumer of 'php-forge/baseline'.
        $this->seed('src/Foo.php');
        $this->seed('stubs/ecs.php');
        $this->seed('config/params.php');
        $this->seed('config/web.php');
        $this->seed(
            'composer.json',
            <<<JSON
            {
                "extra": {
                    "scaffold": {
                        "manifest": "scaffold.json",
                        "allowed-packages": ["php-forge/baseline"]
                    }
                }
            }
            JSON,
        );
        $this->seed(
            'scaffold.json',
            <<<JSON
            {
                "copy": ["src", {"from": "stubs/ecs.php", "to": "ecs.php"}, "config"],
                "exclude": ["config/web.php"],
                "modes": {"config/*.php": "preserve", "ecs.php": "append"}
            }
            JSON,
        );

        $provider = 'php-forge/coding-standard';

        Assert::equals(
            $this->loader()->loadFromPath($provider, $this->tempDir),
            [
                $this->mapping('src/Foo.php', 'src/Foo.php', FileMode::Replace, $provider),
                $this->mapping('ecs.php', 'stubs/ecs.php', FileMode::Append, $provider),
                $this->mapping('config/params.php', 'config/params.php', FileMode::Preserve, $provider),
            ],
            "Every key of the external manifest must apply to the mappings of 'php-forge/coding-standard'.",
        );
    }

    /**
     * Ensures an inline manifest is expanded even when the block also carries the consumer keys.
     */
    public function expandsTheInlineManifestNextToConsumerKeys(): void
    {
        $this->seed('src/Foo.php');
        $this->seed('config/params.php');

        Assert::equals(
            $this->loader()->loadFromExtra(
                [
                    'scaffold' => [
                        'copy' => ['src', 'config'],
                        'modes' => ['config/*.php' => 'preserve'],
                        'allowed-packages' => ['php-forge/baseline'],
                        'auto' => false,
                    ],
                ],
                'pkg/example',
                $this->tempDir,
            ),
            [
                $this->mapping('src/Foo.php', 'src/Foo.php', FileMode::Replace, 'pkg/example'),
                $this->mapping('config/params.php', 'config/params.php', FileMode::Preserve, 'pkg/example'),
            ],
            'Inline manifest must expand into one mapping per file of the provider.',
        );
    }

    /**
     * Ensures a manifest reference with a colon past the drive-letter position is a relative path.
     */
    public function externalManifestPathMayHoldAColonPastTheDriveLetter(): void
    {
        $this->seed('src/Foo.php');
        $this->seed('subdir/a:b.json', '{"copy": ["src"]}');

        Assert::equals(
            $this->loader()->loadFromExtra(
                ['scaffold' => ['manifest' => 'subdir/a:b.json']],
                'pkg/example',
                $this->tempDir,
            ),
            [$this->mapping('src/Foo.php', 'src/Foo.php', FileMode::Replace, 'pkg/example')],
            "Manifest 'subdir/a:b.json' must be read.",
        );
    }

    /**
     * Ensures a provider `composer.json` without a `scaffold` object declares no layers.
     */
    #[DataSet(['{}'], 'no extra')]
    #[DataSet(['{"extra": "text"}'], 'extra not an object')]
    #[DataSet(['{"extra": {"scaffold": "invalid"}}'], 'scaffold not an object')]
    public function layersFromPathYieldsNoLayersWithoutAScaffoldObject(string $composerJson): void
    {
        $this->seed('composer.json', $composerJson);

        $layers = $this
            ->loader()
            ->layersFromPath('p/a', $this->tempDir);

        Assert::same(
            [
                $layers->groups,
                $layers->requires,
                $layers->required,
            ],
            [
                [],
                [],
                false,
            ],
            "Package without a 'scaffold' object must declare no layers.",
        );
    }

    /**
     * Ensures a provider `composer.json` without a `scaffold` object yields no mappings.
     */
    #[DataSet(['{}'], 'no extra')]
    #[DataSet(['{"extra": "text"}'], 'extra not an object')]
    #[DataSet(['{"extra": {"scaffold": "invalid"}}'], 'scaffold not an object')]
    public function loadFromPathYieldsNothingWithoutAScaffoldObject(string $composerJson): void
    {
        $this->seed('composer.json', $composerJson);

        Assert::same(
            $this->loader()->loadFromPath('p/a', $this->tempDir),
            [],
            "Package without a 'scaffold' object must yield no mappings.",
        );
    }

    /**
     * Ensures the loaded manifest carries the providers it extends next to its mappings.
     */
    public function manifestCarriesTheExtendedProvidersNextToItsMappings(): void
    {
        $this->seed('src/Foo.php');

        $manifest = $this->loader()->manifestFromExtra(
            ['scaffold' => ['copy' => ['src'], 'extends' => ['p/base'], 'remove' => ['old.php']]],
            'pkg/example',
            $this->tempDir,
        );

        Assert::equals(
            [$manifest->mappings, $manifest->extends, $manifest->remove],
            [[$this->mapping('src/Foo.php', 'src/Foo.php', FileMode::Replace, 'pkg/example')], ['p/base'], ['old.php']],
            'Mappings, extended providers and removed destinations must all be returned.',
        );
    }

    /**
     * Ensures a provider `composer.json` without a `scaffold` object yields a manifest that ships and extends nothing.
     */
    public function manifestWithoutAScaffoldObjectShipsAndExtendsNothing(): void
    {
        $this->seed('composer.json', '{}');

        $manifest = $this->loader()->manifestFromPath('p/a', $this->tempDir);

        Assert::same(
            [$manifest->mappings, $manifest->extends, $manifest->remove],
            [[], [], []],
            'Manifest must be empty.',
        );
    }

    /**
     * Ensures an empty, non-string, absolute or traversing manifest reference is rejected.
     */
    #[DataProvider(ManifestLoaderProvider::class . '::invalidReferences')]
    public function throwRuntimeExceptionForInvalidReference(mixed $reference, Message $message): void
    {
        Expect::exception(RuntimeException::class)
            ->withMessage(
                $message->getMessage('pkg/bad'),
            );

        $this
            ->loader()
            ->loadFromExtra(['scaffold' => ['manifest' => $reference]], 'pkg/bad', $this->tempDir);
    }

    /**
     * Ensures a provider file with a number that cannot be read exactly is rejected instead of contributing another
     * number.
     */
    public function throwRuntimeExceptionWhenAContributionHoldsANumberBeyondTheNativeRange(): void
    {
        $this->seed('src/Foo.php');
        $this->seed(
            'composer.json',
            <<<JSON
            {
                "extra": {
                    "scaffold": {
                        "copy": ["src"],
                        "composer": {"extra": {"id": 9223372036854775809}}
                    }
                }
            }
            JSON,
        );

        $loader = $this->loader();

        $manifest = $loader->manifestFromPath('p/a', $this->tempDir);

        Expect::exception(RuntimeException::class)
            ->withMessage(Message::MERGE_JSON_NUMBER_UNSUPPORTED->getMessage());

        $loader->contributions($manifest, $this->tempDir);
    }

    /**
     * Ensures an external manifest body may not carry the consumer keys of the inline block.
     */
    public function throwRuntimeExceptionWhenExternalManifestDeclaresConsumerKey(): void
    {
        $this->seed('scaffold.json', '{"copy": ["src"], "allowed-packages": ["a/b"]}');

        Expect::exception(RuntimeException::class)
            ->withMessage(Message::MANIFEST_KEY_UNKNOWN->getMessage('allowed-packages', 'composer, copy, exclude, extends, layers, merge, modes, remove'));

        $this
            ->loader()
            ->loadFromExtra(['scaffold' => ['manifest' => 'scaffold.json']], 'pkg/example', $this->tempDir);
    }

    /**
     * Ensures an unreadable provider file is reported with the PHP warning.
     */
    #[DataSet(['composer.json'], 'composer.json')]
    #[DataSet(['manifest file'], 'manifest file')]
    public function throwRuntimeExceptionWhenProviderFileCannotBeRead(string $label): void
    {
        $path = $this->seedProviderFile($label, '{}');

        $this->restrictFileAccess($path, 0o000);

        Expect::exception(RuntimeException::class)
            ->withMessage(
                Message::FILESYSTEM_FAILED->getMessage(
                    Message::MANIFEST_PROVIDER_FILE_UNREADABLE->getMessage('p/a', $label, $path),
                    PhpMessageHelper::warning('file_get_contents', $path, 'Failed to open stream: Permission denied'),
                ),
            );

        $this
            ->loader()
            ->loadFromPath('p/a', $this->tempDir);
    }

    /**
     * Ensures a missing, non-object or invalid JSON provider file is rejected.
     *
     * @param string|null $content Content of the file, or `null` when it is missing.
     * @param class-string<Exception> $exception Expected exception class.
     * @param Message|string $message Message case rendered with the package, label and path, or the literal message.
     */
    #[DataProvider(ManifestLoaderProvider::class . '::decodeFailures')]
    public function throwWhenProviderFileCannotBeDecoded(
        string $label,
        string|null $content,
        string $exception,
        Message|string $message,
    ): void {
        $path = $this->seedProviderFile($label, $content);

        Expect::exception($exception)
            ->withMessage($message instanceof Message ? $message->getMessage('p/a', $label, $path) : $message);

        $this
            ->loader()
            ->loadFromPath('p/a', $this->tempDir);
    }

    /**
     * Returns a manifest loader with the default schema and expander.
     */
    private function loader(): ManifestLoader
    {
        return new ManifestLoader(new ManifestSchema(), new ManifestExpander());
    }

    /**
     * Returns the mapping of a file of the provider rooted at the temp directory.
     */
    private function mapping(string $destination, string $source, FileMode $mode, string $provider): FileMapping
    {
        // The manifests of these tests name a mode for every file that is not a `replace` file.
        return new FileMapping($destination, $source, $mode, $provider, $this->tempDir, null, $mode !== FileMode::Replace);
    }

    /**
     * Writes `$content` at `$relative` under the temp directory, creating intermediate directories as needed.
     */
    private function seed(string $relative, string $content = ''): void
    {
        $absolute = "{$this->tempDir}/{$relative}";

        $this->ensureTestDirectory(dirname($absolute));

        file_put_contents(
            $absolute,
            $content,
        );
    }

    /**
     * Writes the provider `composer.json`, or the external manifest it names, and returns the path of that file.
     *
     * @param string $label `composer.json`, or `manifest file` for the external manifest.
     * @param string|null $content Content of the file, or `null` to leave it missing.
     *
     * @return string Absolute path of the file.
     */
    private function seedProviderFile(string $label, string|null $content): string
    {
        $relative = $label === 'composer.json' ? 'composer.json' : 'scaffold.json';

        if ($relative === 'scaffold.json') {
            $this->seed('composer.json', '{"extra": {"scaffold": {"manifest": "scaffold.json"}}}');
        }

        if ($content !== null) {
            $this->seed($relative, $content);
        }

        return "{$this->tempDir}/{$relative}";
    }
}
