<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Tests\Scaffold\ProviderOrderTest;

/**
 * Data provider for {@see ProviderOrderTest} test cases.
 *
 * Provides representative input/output pairs for the `extends` manifest key.
 */
final class ProviderOrderProvider
{
    /**
     * @return iterable<string, array{list<string>, array<string, list<string>>, list<string>, array<string, string>}>
     */
    public static function orders(): iterable
    {
        $unavailable = static fn(string $base): string => Message::MANIFEST_EXTENDS_UNAVAILABLE->getMessage($base);
        $cycle = static fn(string $name): string => Message::MANIFEST_EXTENDS_CYCLE->getMessage($name);

        yield 'no extends keeps the allowed order' => [
            ['p/b', 'p/a', 'p/c'],
            [],
            ['p/b', 'p/a', 'p/c'],
            [],
        ];
        yield 'base listed after its layer moves before it' => [
            ['p/layer', 'p/base'],
            ['p/layer' => ['p/base']],
            ['p/base', 'p/layer'],
            [],
        ];
        yield 'layer stays ahead of the providers listed after its base' => [
            ['p/layer', 'p/base', 'p/other'],
            ['p/layer' => ['p/base']],
            ['p/base', 'p/layer', 'p/other'],
            [],
        ];
        yield 'base already before its layer stays' => [
            ['p/base', 'p/other', 'p/layer'],
            ['p/layer' => ['p/base']],
            ['p/base', 'p/other', 'p/layer'],
            [],
        ];
        yield 'chain is applied from the deepest base' => [
            ['p/a', 'p/b', 'p/c'],
            ['p/a' => ['p/b'], 'p/b' => ['p/c']],
            ['p/c', 'p/b', 'p/a'],
            [],
        ];
        yield 'several bases keep the allowed order' => [
            ['p/layer', 'p/x', 'p/y'],
            ['p/layer' => ['p/y', 'p/x']],
            ['p/x', 'p/y', 'p/layer'],
            [],
        ];
        yield 'providers without extends keep their order when a layer moves' => [
            ['p/layer', 'p/x', 'p/y'],
            ['p/layer' => ['p/y']],
            ['p/x', 'p/y', 'p/layer'],
            [],
        ];
        yield 'shared base is placed once' => [
            ['p/one', 'p/two', 'p/base'],
            ['p/one' => ['p/base'], 'p/two' => ['p/base']],
            ['p/base', 'p/one', 'p/two'],
            [],
        ];
        yield 'missing base rejects the layer only' => [
            ['p/layer', 'p/other'],
            ['p/layer' => ['p/base']],
            ['p/other'],
            ['p/layer' => $unavailable('p/base')],
        ];
        yield 'layer of a rejected layer is rejected too' => [
            ['p/top', 'p/layer', 'p/other'],
            ['p/top' => ['p/layer'], 'p/layer' => ['p/base']],
            ['p/other'],
            ['p/layer' => $unavailable('p/base'), 'p/top' => $unavailable('p/layer')],
        ];
        yield 'provider that extends itself' => [
            ['p/a', 'p/b'],
            ['p/a' => ['p/a']],
            ['p/b'],
            ['p/a' => $cycle('p/a')],
        ];
        yield 'two providers that extend each other' => [
            ['p/a', 'p/b', 'p/c'],
            ['p/a' => ['p/b'], 'p/b' => ['p/a']],
            ['p/c'],
            ['p/a' => $cycle('p/a'), 'p/b' => $unavailable('p/a')],
        ];
        yield 'provider that extends a cycle it is not part of' => [
            ['p/c', 'p/a', 'p/b'],
            ['p/c' => ['p/a'], 'p/a' => ['p/b'], 'p/b' => ['p/a']],
            [],
            ['p/a' => $cycle('p/a'), 'p/c' => $unavailable('p/a'), 'p/b' => $unavailable('p/a')],
        ];
    }
}
