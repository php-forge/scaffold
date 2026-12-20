<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

/**
 * Data provider for {@see \PHPForge\Scaffold\Services\AddService} and {@see \PHPForge\Scaffold\Services\RemoveService}
 * test cases.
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
     * @return iterable<string, array{0: list<array{string, list<string>}>, 1?: string}>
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
        yield 'separate calls from a root without extra' => [
            [
                [
                    'add',
                    ['nginx'],
                ],
                [
                    'add',
                    [
                        'xdebug',
                        'vscode',
                    ],
                ],
            ],
            <<<JSON
            {
                "name": "app/app"
            }

            JSON,
        ];
        yield 'round trip through remove from a root without extra' => [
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
            <<<JSON
            {
                "name": "app/app"
            }

            JSON,
        ];
        yield 'separate calls with sort-packages' => [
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
            <<<JSON
            {
                "name": "app/app",
                "require-dev": {
                    "z/own": "^1.0"
                },
                "config": {
                    "sort-packages": true
                }
            }

            JSON,
        ];
        yield 'round trip through remove with sort-packages' => [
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
            <<<JSON
            {
                "name": "app/app",
                "require-dev": {
                    "z/own": "^1.0"
                },
                "config": {
                    "sort-packages": true
                }
            }

            JSON,
        ];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textReplacedByJson(): iterable
    {
        yield 'text that is not JSON' => ["plain line\n"];
        yield 'text that reads as a JSON number beyond the native range' => ["99999999999999999999999\n"];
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
