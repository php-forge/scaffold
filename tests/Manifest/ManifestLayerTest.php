<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Manifest;

use PHPForge\Scaffold\Exception\LayerSelectionException;
use PHPForge\Scaffold\Manifest\{FileMode, ManifestSchema};
use PHPForge\Scaffold\Merge\MergeStrategyKind;
use PHPForge\Scaffold\Tests\Provider\ManifestLayerProvider;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

use function array_map;

/**
 * Unit tests for {@see ManifestSchema} resolving the layer a project selects of a provider.
 *
 * {@see ManifestLayerProvider} for test case data providers.
 */
#[Test]
#[Covers(ManifestSchema::class)]
#[Covers(LayerSelectionException::class)]
final class ManifestLayerTest
{
    /**
     * @param array<mixed> $raw Raw manifest.
     * @param list<string> $layers Layers the project selects.
     * @param array<string, string> $modes Mode of each pattern, in order.
     * @param array<string, string> $merge Strategy of each pattern, in order.
     */
    #[DataProvider(ManifestLayerProvider::class . '::composed')]
    public function layerEntriesAreComposedByPattern(array $raw, array $layers, array $modes, array $merge): void
    {
        $schema = new ManifestSchema();

        $validated = $schema->validate($schema->resolve($raw, $layers));

        Assert::same(
            [
                array_map(static fn(FileMode $mode): string => $mode->value, $validated['modes']),
                array_map(static fn(MergeStrategyKind $kind): string => $kind->value, $validated['merge']),
            ],
            [
                $modes,
                $merge,
            ],
            'Resolved modes and strategies must match.',
        );
    }

    /**
     * @param array<mixed> $raw Raw manifest.
     * @param list<string> $layers Layers the project selects.
     * @param array<mixed> $expected Raw manifest of the provider with the layers.
     */
    #[DataProvider(ManifestLayerProvider::class . '::resolved')]
    public function layerIsLaidOverTheBodyOfTheProvider(array $raw, array $layers, array $expected): void
    {
        Assert::same(
            (new ManifestSchema())->resolve($raw, $layers, isset($raw['allowed-packages'])),
            $expected,
            'Resolved manifest must match.',
        );
    }

    /**
     * @param array<mixed> $raw Raw manifest.
     * @param list<string> $layers Layers the project selects.
     * @param bool $inline Whether the consumer-side keys may share the block.
     * @param string $message Expected exception message.
     */
    #[DataProvider(ManifestLayerProvider::class . '::rejected')]
    public function throwRuntimeExceptionForLayersThatCannotBeResolved(
        array $raw,
        array $layers,
        bool $inline,
        string $message,
    ): void {
        Expect::exception(RuntimeException::class)
            ->withMessage($message);

        (new ManifestSchema())->resolve($raw, $layers, $inline);
    }
}
