<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Tests\Services\LayerSelectionRoutesTest;

/**
 * Data provider for {@see LayerSelectionRoutesTest} test cases.
 *
 * Provides the routes of `add` and `remove` calls to one selection of layers, the providers removed whole, and the
 * changes made while another allowed provider cannot be read.
 */
final class LayerSelectionRoutesProvider
{
    /**
     * @return iterable<string, array{string, list<string>, string, bool}>
     */
    public static function removedProviders(): iterable
    {
        yield 'without layers' => [
            'p/plain',
            [],
            '/plain/',
            false,
        ];
        yield 'one layer' => [
            'p/rt',
            ['nginx'],
            '/nginx/',
            false,
        ];
        yield 'several layers' => [
            'p/rt',
            [
                'nginx',
                'xdebug',
                'vscode',
            ],
            '/nginx/',
            false,
        ];
        yield 'another provider ships the files, without layers' => [
            'p/plain',
            [],
            '/plain/',
            true,
        ];
        yield 'another provider ships the files, with layers' => [
            'p/rt',
            [
                'nginx',
                'xdebug',
            ],
            '/nginx/',
            true,
        ];
    }

    /**
     * @return iterable<string, array{list<array{string, list<string>}>}>
     */
    public static function routes(): iterable
    {
        yield 'one call' => [
            [
                [
                    'add',
                    [
                        'nginx',
                        'xdebug',
                        'vscode',
                    ],
                ],
            ],
        ];
        yield 'separate calls' => [
            [
                [
                    'add',
                    ['nginx'],
                ],
                [
                    'add',
                    ['xdebug'],
                ],
                [
                    'add',
                    ['vscode'],
                ],
            ],
        ];
        yield 'another order' => [
            [
                [
                    'add',
                    [
                        'vscode',
                        'nginx',
                    ],
                ],
                [
                    'add',
                    ['xdebug'],
                ],
            ],
        ];
        yield 'replacement inside a group' => [
            [
                [
                    'add',
                    [
                        'frankenphp',
                        'xdebug',
                        'vscode',
                    ],
                ],
                [
                    'add',
                    ['nginx'],
                ],
            ],
        ];
        yield 'round trip through remove' => [
            [
                [
                    'add',
                    [
                        'nginx',
                        'xdebug',
                        'vscode',
                        'tailwind',
                    ],
                ],
                [
                    'remove',
                    ['xdebug'],
                ],
                [
                    'remove',
                    ['tailwind'],
                ],
                [
                    'add',
                    ['xdebug'],
                ],
            ],
        ];
    }

    /**
     * @return iterable<string, array{list<string>, string, list<string>, bool, list<string>, bool}>
     */
    public static function unreadableProviders(): iterable
    {
        yield 'replacement inside a group' => [
            [
                'frankenphp',
                'xdebug',
                'vscode',
            ],
            'add',
            ['nginx'],
            true,
            [
                'nginx',
                'xdebug',
                'vscode',
            ],
            true,
        ];
        yield 'remove of a layer' => [
            [
                'nginx',
                'xdebug',
                'vscode',
            ],
            'remove',
            ['vscode'],
            false,
            [
                'nginx',
                'xdebug',
            ],
            true,
        ];
        yield 'remove of the provider' => [
            ['nginx'],
            'remove',
            [],
            true,
            [],
            true,
        ];
        yield 'first add of the provider' => [
            [],
            'add',
            [
                'nginx',
                'vscode',
            ],
            true,
            [
                'nginx',
                'vscode',
            ],
            false,
        ];
    }
}
