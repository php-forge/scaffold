<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Manifest;

use PHPForge\Scaffold\Manifest\ManifestSchema;
use PHPForge\Scaffold\Tests\Provider\ManifestLayerProvider;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * Unit tests for {@see ManifestSchema} resolving the layer a project selects of a provider.
 *
 * {@see ManifestLayerProvider} for test case data providers.
 */
#[Test]
#[Covers(ManifestSchema::class)]
final class ManifestLayerTest
{
    /**
     * Ensures the layer is laid over the body of the provider: lists follow, map entries replace, and the keys that
     * only describe a layer are left out.
     *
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
     * Ensures malformed layers, a layer that does not validate, and a selection the provider cannot honour are
     * rejected with a message that names the layer or the available ones.
     *
     * @param array<mixed> $raw Raw manifest.
     * @param list<string> $layers Layers the project selects.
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
