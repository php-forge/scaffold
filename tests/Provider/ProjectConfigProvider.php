<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Tests\Config\ProjectConfigTest;

/**
 * Data provider for {@see ProjectConfigTest} test cases.
 *
 * Provides `auto` values, `config.vendor-dir` settings, and `extra` sections whose `extra.scaffold` is malformed, with
 * the key the error names and what it must hold.
 */
final class ProjectConfigProvider
{
    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function auto(): iterable
    {
        yield 'missing block' => [
            [],
            true,
        ];
        yield 'integer zero' => [
            ['scaffold' => ['auto' => 0]],
            true,
        ];
        yield 'explicit false' => [
            ['scaffold' => ['auto' => false]],
            false,
        ];
    }

    /**
     * @return iterable<string, array{array<mixed>, string, string}>
     */
    public static function malformed(): iterable
    {
        $object = 'an object';
        $names = 'a list of package names';
        $patterns = 'a list of non-empty paths or glob patterns';
        $selection = 'a layer name or a non-empty list of layer names';

        yield 'scaffold is a string' => [
            ['scaffold' => 'p/a'],
            'extra.scaffold',
            $object,
        ];
        yield 'scaffold is null' => [
            ['scaffold' => null],
            'extra.scaffold',
            $object,
        ];
        yield 'scaffold is a list' => [
            ['scaffold' => ['p/a']],
            'extra.scaffold',
            $object,
        ];
        yield 'allowed-packages is a string' => [
            ['scaffold' => ['allowed-packages' => 'p/a']],
            'extra.scaffold.allowed-packages',
            $names,
        ];
        yield 'allowed-packages is null' => [
            ['scaffold' => ['allowed-packages' => null]],
            'extra.scaffold.allowed-packages',
            $names,
        ];
        yield 'allowed-packages is an object' => [
            ['scaffold' => ['allowed-packages' => ['a' => 'p/a']]],
            'extra.scaffold.allowed-packages',
            $names,
        ];
        yield 'allowed-packages holds a number' => [
            ['scaffold' => ['allowed-packages' => ['p/a', 42]]],
            'extra.scaffold.allowed-packages',
            $names,
        ];
        yield 'allowed-packages holds an empty name' => [
            ['scaffold' => ['allowed-packages' => ['p/a', '']]],
            'extra.scaffold.allowed-packages',
            $names,
        ];
        yield 'ignore is a string' => [
            ['scaffold' => ['ignore' => 'docs']],
            'extra.scaffold.ignore',
            $patterns,
        ];
        yield 'ignore holds an empty pattern' => [
            ['scaffold' => ['ignore' => ['docs', '']]],
            'extra.scaffold.ignore',
            $patterns,
        ];
        yield 'ignore holds a number' => [
            ['scaffold' => ['ignore' => [7]]],
            'extra.scaffold.ignore',
            $patterns,
        ];
        yield 'layer is a string' => [
            ['scaffold' => ['layer' => 'apache']],
            'extra.scaffold.layer',
            'an object keyed by package name',
        ];
        yield 'layer is a list' => [
            ['scaffold' => ['layer' => ['apache']]],
            'extra.scaffold.layer',
            'an object keyed by package name',
        ];
        yield 'selection is an empty name' => [
            ['scaffold' => ['layer' => ['p/a' => '']]],
            'extra.scaffold.layer.p/a',
            $selection,
        ];
        yield 'selection is an empty list' => [
            ['scaffold' => ['layer' => ['p/a' => []]]],
            'extra.scaffold.layer.p/a',
            $selection,
        ];
        yield 'selection is an object' => [
            ['scaffold' => ['layer' => ['p/a' => ['ide' => 'vscode']]]],
            'extra.scaffold.layer.p/a',
            $selection,
        ];
        yield 'selection holds an empty name' => [
            ['scaffold' => ['layer' => ['p/a' => ['apache', '']]]],
            'extra.scaffold.layer.p/a',
            $selection,
        ];
        yield 'selection holds a number' => [
            ['scaffold' => ['layer' => ['p/a' => ['apache', 5]]]],
            'extra.scaffold.layer.p/a',
            $selection,
        ];
        yield 'selection is a number' => [
            ['scaffold' => ['layer' => ['p/a' => 5]]],
            'extra.scaffold.layer.p/a',
            $selection,
        ];
        yield 'selection of a numeric key' => [
            ['scaffold' => ['layer' => ['p/a' => 'apache', 7 => 'nginx']]],
            'extra.scaffold.layer.7',
            $selection,
        ];
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function vendorDir(): iterable
    {
        yield 'non-empty string' => [
            '{"config": {"vendor-dir": "lib/vendor"}}',
            'lib/vendor',
        ];
        yield 'empty string' => [
            '{"config": {"vendor-dir": ""}}',
            null,
        ];
        yield 'non-object config' => [
            '{"config": "x"}',
            null,
        ];
    }
}
