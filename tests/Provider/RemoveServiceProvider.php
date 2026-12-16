<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

/**
 * Data provider for {@see \PHPForge\Scaffold\Services\RemoveService} test cases.
 */
final class RemoveServiceProvider
{
    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function otherKeysOfExtra(): iterable
    {
        yield 'other key in extra' => [
            '{"extra": {"branch-alias": {"dev-main": "1.0-dev"}, "scaffold": {"allowed-packages": ["p/k"]}}}',
            ['extra' => ['branch-alias' => ['dev-main' => '1.0-dev']]],
        ];
        yield 'other key in extra.scaffold' => [
            '{"extra": {"scaffold": {"auto": true, "allowed-packages": ["p/k"]}}}',
            ['extra' => ['scaffold' => ['auto' => true]]],
        ];
    }
}
