<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Tests\Services\RemoveContributionsTest;

/**
 * Data provider for {@see RemoveContributionsTest} test cases.
 */
final class RemoveContributionsProvider
{
    /**
     * @return iterable<string, array{list<string>, mixed, bool}>
     */
    public static function edited(): iterable
    {
        yield 'autoload' => [
            [
                'autoload',
                'psr-4',
                'app\\',
            ],
            'lib/',
            true,
        ];
        yield 'autoload-dev' => [
            [
                'autoload-dev',
                'psr-4',
                'app\\tests\\',
            ],
            'spec/',
            true,
        ];
        yield 'config' => [
            [
                'config',
                'sort-packages',
            ],
            false,
            true,
        ];
        yield 'extra' => [
            [
                'extra',
                'tool',
                'level',
            ],
            2,
            true,
        ];
        yield 'require' => [
            [
                'require',
                'x/run',
            ],
            '^1.1',
            true,
        ];
        yield 'require-dev' => [
            [
                'require-dev',
                'x/dev',
            ],
            '^2.1',
            true,
        ];
        yield 'scripts' => [
            [
                'scripts',
                'build',
            ],
            'vite build --watch',
            true,
        ];
        yield 'scripts list item' => [
            [
                'scripts',
                'post-install-cmd',
            ],
            [
                'own',
                '@php host.php --verbose',
            ],
            false,
        ];
    }
}
