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

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function releasedClashes(): iterable
    {
        yield 'scalar and object, second layer dropped' => [
            '"bar"',
            '{"x": true}',
            'b',
            'a',
        ];
        yield 'scalar and object, first layer dropped' => [
            '"bar"',
            '{"x": true}',
            'a',
            'b',
        ];
        yield 'object and scalar, second layer dropped' => [
            '{"x": true}',
            '"bar"',
            'b',
            'a',
        ];
        yield 'object and scalar, first layer dropped' => [
            '{"x": true}',
            '"bar"',
            'a',
            'b',
        ];
        yield 'two scalars, second layer dropped' => [
            '"bar"',
            '"baz"',
            'b',
            'a',
        ];
        yield 'two scalars, first layer dropped' => [
            '"bar"',
            '"baz"',
            'a',
            'b',
        ];
        yield 'list and scalar, second layer dropped' => [
            '["x"]',
            '"bar"',
            'b',
            'a',
        ];
        yield 'list and scalar, first layer dropped' => [
            '["x"]',
            '"bar"',
            'a',
            'b',
        ];
    }
}
