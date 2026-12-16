<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Console\Message;

/**
 * Data provider for {@see \PHPForge\Scaffold\Services\ProvidersService} test cases.
 */
final class ProvidersServiceProvider
{
    /**
     * @return iterable<string, array{array<string, string>, array<string, string>, array<string, int>}>
     */
    public static function counts(): iterable
    {
        yield 'empty lock' => [
            [],
            [],
            [],
        ];
        yield 'files aggregated per provider' => [
            [],
            ['a.txt' => 'pkg/a', 'b.txt' => 'pkg/a', 'c.txt' => 'pkg/b'],
            ['pkg/a' => 2, 'pkg/b' => 1],
        ];
        yield 'provider metadata without files' => [
            ['pkg/with-files' => '0.1.0', 'pkg/zero-files' => '0.1.0'],
            ['a.txt' => 'pkg/with-files'],
            ['pkg/with-files' => 1, 'pkg/zero-files' => 0],
        ];
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>, string, string}>
     */
    public static function tables(): iterable
    {
        yield 'no providers' => [
            [],
            [],
            '{}',
            Message::PROVIDERS_NONE->getMessage(),
        ];
        yield 'one provider' => [
            [],
            ['a.txt' => 'pkg/a'],
            '{}',
            <<<TEXT
            Provider  Files  Layers
            -----------------------
            pkg/a     1
            TEXT,
        ];
        yield 'columns as wide as their longest cell' => [
            ['pkg/zero-files' => '0.1.0'],
            ['a.txt' => 'pkg/a', 'b.txt' => 'pkg/a'],
            '{}',
            <<<TEXT
            Provider        Files  Layers
            -----------------------------
            pkg/zero-files  0
            pkg/a           2
            TEXT,
        ];
        yield 'layers in the order the project selects them' => [
            [],
            ['a.txt' => 'pkg/a', 'b.txt' => 'pkg/b', 'c.txt' => 'pkg/c', 'd.txt' => 'pkg/gone'],
            <<<JSON
            {
                "extra": {
                    "scaffold": {
                        "allowed-packages": ["pkg/a", "pkg/b", "pkg/c"],
                        "layer": {"pkg/b": "api", "pkg/c": ["web", "cli"], "pkg/gone": "old"}
                    }
                }
            }
            JSON,
            <<<TEXT
            Provider  Files  Layers
            -------------------------
            pkg/a     1
            pkg/b     1      api
            pkg/c     1      web, cli
            pkg/gone  1      old
            TEXT,
        ];
        yield 'malformed extra.scaffold' => [
            [],
            ['a.txt' => 'pkg/a'],
            <<<JSON
            {"extra": {"scaffold": {"allowed-packages": "x", "layer": {"pkg/a": "api"}}}}
            JSON,
            <<<TEXT
            Provider  Files  Layers
            -----------------------
            pkg/a     1
            TEXT,
        ];
    }
}
