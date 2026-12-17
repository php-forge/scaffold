<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Manifest;

use Exception;
use PHPForge\Scaffold\Exception\{LayerSelectionException, Message};
use PHPForge\Scaffold\Manifest\{
    FileMapping,
    FileMode,
    ManifestExpander,
    ManifestLoader,
    ManifestSchema,
    ProviderManifest,
};
use PHPForge\Scaffold\Tests\Provider\ManifestLoaderProvider;
use PHPForge\Scaffold\Tests\Support\{InspectionProject, PhpMessageHelper, TempDirectoryTrait};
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
     * @param non-empty-list<string> $layers Layers of `p/c` the project selects.
     * @param string $first `composer` section of the layer `a`, as JSON.
     * @param string $second `composer` section of the layer `b`, as JSON.
     * @param string $third `composer` section of the layer `c`, as JSON.
     * @param array<string, list<string>> $requires Groups each layer requires, keyed by layer name.
     * @param string $message Expected error message.
     * @param string $layer Layer the error names to drop, empty for none.
     */
    #[DataProvider(ManifestLoaderProvider::class . '::layerConflicts')]
    public function conflictingLayersNameTheLayerRemoveCanDrop(
        array $layers,
        string $first,
        string $second,
        string $third,
        array $requires,
        string $message,
        string $layer,
    ): void {
        (new InspectionProject($this->tempDir))
            ->layered($first, $second, $requires, $third);

        $path = "{$this->tempDir}/vendor/p/c";

        $loader = new ManifestLoader(new ManifestSchema(), new ManifestExpander());

        $failure = null;

        try {
            $loader->contributions($loader->manifestFromPath('p/c', $path, $layers), $path, $layers);
        } catch (RuntimeException $e) {
            $failure = $e;
        }

        Assert::same(
            [
                $failure?->getMessage(),
                $failure instanceof LayerSelectionException ? $failure->layer : '',
            ],
            [$message, $layer],
            "The layer to drop must be one that remove accepts, the second preferred, or ''.",
        );
    }

    /**
     * @param bool $external Whether the manifest is the external file instead of the inline block.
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
            "A 'null' of a layer must win, and a 'null' of the provider at a key no layer gives must stay its own.",
        );
    }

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
     * @param string $composerJson Content of the provider `composer.json`.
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
     * @param string $composerJson Content of the provider `composer.json`.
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
     * @param mixed $reference Invalid manifest reference.
     * @param Message $message Expected exception message case.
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

    public function throwRuntimeExceptionWhenExternalManifestDeclaresConsumerKey(): void
    {
        $this->seed('scaffold.json', '{"copy": ["src"], "allowed-packages": ["a/b"]}');

        Expect::exception(RuntimeException::class)
            ->withMessage(Message::MANIFEST_KEY_UNKNOWN->getMessage('allowed-packages', 'composer, copy, exclude, extends, groups, layers, merge, modes, remove'));

        $this
            ->loader()
            ->loadFromExtra(['scaffold' => ['manifest' => 'scaffold.json']], 'pkg/example', $this->tempDir);
    }

    /**
     * @param string $label `composer.json`, or `manifest file` for the external manifest.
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
     * @param string $label `composer.json`, or `manifest file` for the external manifest.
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
     *
     * @return ManifestLoader Loader under test.
     */
    private function loader(): ManifestLoader
    {
        return new ManifestLoader(new ManifestSchema(), new ManifestExpander());
    }

    /**
     * Returns the mapping of a file of the provider rooted at the temp directory.
     *
     * @param string $destination Destination path.
     * @param string $source Source path.
     * @param FileMode $mode Mode of the file.
     * @param string $provider Name of the provider.
     *
     * @return FileMapping Expected mapping.
     */
    private function mapping(string $destination, string $source, FileMode $mode, string $provider): FileMapping
    {
        // The manifests of these tests name a mode for every file that is not a `replace` file.
        return new FileMapping($destination, $source, $mode, $provider, $this->tempDir, null, $mode !== FileMode::Replace);
    }

    /**
     * Writes `$content` at `$relative` under the temp directory, creating intermediate directories as needed.
     *
     * @param string $relative Path relative to the temp directory.
     * @param string $content Content of the file.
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
