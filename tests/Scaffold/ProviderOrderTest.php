<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold;

use PHPForge\Scaffold\Scaffold\ProviderOrder;
use PHPForge\Scaffold\Tests\Provider\ProviderOrderProvider;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * Unit tests for {@see ProviderOrder} ordering providers after the providers their manifest extends.
 *
 * {@see ProviderOrderProvider} for test case data providers.
 */
#[Test]
#[Covers(ProviderOrder::class)]
final class ProviderOrderTest
{
    /**
     * @param list<string> $names Providers in `allowed-packages` order.
     * @param array<string, list<string>> $extends Providers each provider layers on.
     * @param list<string> $order Expected order of the accepted providers.
     * @param array<string, string> $rejected Expected rejection reason per provider, in rejection order.
     */
    #[DataProvider(ProviderOrderProvider::class . '::orders')]
    public function resolvePlacesEveryProviderAfterTheOnesItExtends(
        array $names,
        array $extends,
        array $order,
        array $rejected,
    ): void {
        Assert::same(
            ProviderOrder::resolve($names, $extends),
            ['order' => $order, 'rejected' => $rejected],
            'Order and rejections must match.',
        );
    }
}
