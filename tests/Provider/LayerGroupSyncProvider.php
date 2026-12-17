<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Exception\Message;

/**
 * Data provider for {@see \PHPForge\Scaffold\Services\AddService} and {@see \PHPForge\Scaffold\Services\RemoveService}
 * test cases.
 */
final class LayerGroupSyncProvider
{
    /**
     * @return iterable<
     *   string,
     *   array{
     *     array<string, array<string, mixed>>,
     *     bool,
     *     list<string>,
     *     string,
     *     string,
     *     list<string>,
     *     string,
     *     7?: array<string, array<string, mixed>>,
     *   }
     * >
     */
    public static function incompleteSelections(): iterable
    {
        yield 'only layer that requires two groups' => [
            [
                'nginx' => self::layer('nginx', 'runtime'),
                'xdebug' => self::layer('xdebug', 'debug', ['runtime']),
                'vscode' => self::layer('vscode', 'ide', ['runtime', 'debug']),
            ],
            false,
            ['vscode'],
            ConsoleMessage::SCAFFOLD_SELECTION_COMPLETE->getMessage(
                'p/runtime',
                '--layer=<runtime> --layer=<debug>',
                'p/runtime',
                'runtime (nginx), debug (xdebug)',
            ),
            'add',
            ['nginx', 'xdebug'],
            '{"p\\/runtime":["nginx","xdebug","vscode"]}',
        ];
        yield 'group whose layer requires a group the selection holds' => [
            [
                'nginx' => self::layer('nginx', 'runtime'),
                'xdebug' => self::layer('xdebug', 'debug', ['runtime']),
                'vscode' => self::layer('vscode', 'ide', ['debug']),
            ],
            false,
            ['nginx', 'vscode'],
            ConsoleMessage::SCAFFOLD_SELECTION_COMPLETE->getMessage(
                'p/runtime',
                '--layer=<debug>',
                'p/runtime',
                'debug (xdebug)',
            ),
            'add',
            ['xdebug'],
            '{"p\\/runtime":["nginx","xdebug","vscode"]}',
        ];
        yield 'group whose layers require a group nothing selects' => [
            [
                'caddy' => self::layer('caddy', 'web'),
                'nginx' => self::layer('nginx', 'runtime', ['web']),
                'vscode' => self::layer('vscode', 'ide', ['runtime']),
            ],
            true,
            ['vscode'],
            ConsoleMessage::SCAFFOLD_SELECTION_REPAIR->getMessage('p/runtime', 'vscode', 'vscode', 'p/runtime'),
            'remove',
            ['vscode'],
            'null',
        ];
        yield 'layer the provider no longer declares, whose group the rest requires' => [
            [
                'nginx-fpm' => self::layer('nginx-fpm', 'runtime'),
                'vscode' => self::layer('vscode', 'ide', ['runtime']),
            ],
            false,
            [
                'nginx',
                'vscode',
            ],
            ConsoleMessage::SCAFFOLD_SELECTION_COMPLETE->getMessage(
                'p/runtime',
                '--layer=<runtime>',
                'p/runtime',
                'runtime (nginx-fpm)',
            ),
            'add',
            ['nginx-fpm'],
            '{"p\\/runtime":["nginx-fpm","vscode"]}',
        ];
        yield 'layer the provider no longer declares, beside two layers it put in one group' => [
            [
                'nginx' => self::layer('nginx', 'runtime'),
                'a' => self::layer('a', 'ide', ['runtime']),
                'b' => self::layer('b', 'ide', ['runtime']),
            ],
            false,
            [
                'gone',
                'a',
                'b',
            ],
            ConsoleMessage::SCAFFOLD_SELECTION_COMPLETE->getMessage(
                'p/runtime',
                '--layer=<runtime> --layer=<ide>',
                'p/runtime',
                'runtime (nginx), ide (a, b)',
            ),
            'add',
            [
                'nginx',
                'a',
            ],
            '{"p\\/runtime":["nginx","a"]}',
        ];
        yield 'layer the provider no longer declares, beside two layers of a group that takes several' => [
            [
                'nginx' => self::layer('nginx', 'runtime'),
                'a' => self::layer('a', 'ide', ['runtime']),
                'b' => self::layer('b', 'ide', ['runtime']),
            ],
            false,
            [
                'gone',
                'nginx',
                'a',
                'b',
            ],
            ConsoleMessage::SCAFFOLD_SELECTION_REPAIR->getMessage('p/runtime', 'gone', 'gone', 'p/runtime'),
            'remove',
            ['gone'],
            '{"p\\/runtime":["nginx","a","b"]}',
            ['ide' => ['multiple' => true]],
        ];
        yield 'layer the provider no longer declares, which the rest does not need' => [
            [
                'nginx' => self::layer('nginx', 'runtime'),
                'vscode' => self::layer('vscode', 'ide', ['runtime']),
            ],
            false,
            [
                'old',
                'nginx',
                'vscode',
            ],
            ConsoleMessage::SCAFFOLD_SELECTION_REPAIR->getMessage('p/runtime', 'old', 'old', 'p/runtime'),
            'remove',
            ['old'],
            '{"p\\/runtime":["nginx","vscode"]}',
        ];
        yield 'layer the provider no longer declares, beside a layer without a group' => [
            [
                'tools' => [
                    'copy' => [
                        [
                            'from' => 'tools.txt',
                            'to' => 'tools.txt',
                        ],
                    ],
                ],
            ],
            false,
            [
                'gone',
                'tools',
            ],
            ConsoleMessage::SCAFFOLD_SELECTION_REPAIR->getMessage('p/runtime', 'gone', 'gone', 'p/runtime'),
            'remove',
            ['gone'],
            '{"p\\/runtime":"tools"}',
        ];
        yield 'group named by a number' => [
            [
                'nginx' => self::layer('nginx', '1'),
                'vscode' => self::layer('vscode', 'ide', ['1']),
            ],
            false,
            ['vscode'],
            ConsoleMessage::SCAFFOLD_SELECTION_COMPLETE->getMessage(
                'p/runtime',
                '--layer=<1>',
                'p/runtime',
                '1 (nginx)',
            ),
            'add',
            ['nginx'],
            '{"p\\/runtime":["nginx","vscode"]}',
        ];
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function orderedSelections(): iterable
    {
        yield 'runtime before ide' => [
            [
                'nginx',
                'vscode',
            ],
            'vscode',
        ];
        yield 'debug before runtime' => [
            [
                'xdebug',
                'nginx',
            ],
            'nginx',
        ];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, array<string, mixed>, list<string>}>
     */
    public static function requirementConflicts(): iterable
    {
        yield 'two layers' => [
            [],
            ['require' => ['x/tool' => '^1.0']],
            ['require-dev' => ['x/tool' => '^2.0']],
            [
                'a',
                'b',
            ],
        ];
        yield 'two layers, development first' => [
            [],
            ['require-dev' => ['x/tool' => '^2.0']],
            ['require' => ['x/tool' => '^1.0']],
            [
                'b',
                'a',
            ],
        ];
        yield 'provider and layer' => [
            ['require' => ['x/tool' => '^1.0']],
            ['require-dev' => ['x/tool' => '^2.0']],
            [],
            [],
        ];
        yield 'layer and provider' => [
            ['require-dev' => ['x/tool' => '^2.0']],
            ['require' => ['x/tool' => '^1.0']],
            [],
            [],
        ];
        yield 'one layer' => [
            [],
            [
                'require' => ['x/tool' => '^1.0'],
                'require-dev' => ['x/tool' => '^2.0'],
            ],
            [],
            [],
        ];
    }

    /**
     * @return iterable<string, array{list<string>, string, list<string>, string, string}>
     */
    public static function staleSelections(): iterable
    {
        yield 'layer the provider no longer declares' => [
            [
                'nginx',
                'tailwind',
            ],
            'remove',
            ['tailwind'],
            ConsoleMessage::SCAFFOLD_SELECTION_REPAIR->getMessage('p/runtime', 'tailwind', 'tailwind', 'p/runtime'),
            '{"p\\/runtime":"nginx"}',
        ];
        yield 'only layer the provider no longer declares' => [
            ['gone'],
            'add',
            ['phpstorm'],
            ConsoleMessage::SCAFFOLD_SELECTION_REPLACE->getMessage(
                'p/runtime',
                'phpstorm, nginx, frankenphp',
                'gone',
                'p/runtime',
            ),
            '{"p\\/runtime":"phpstorm"}',
        ];
        yield 'two layers of one group' => [
            [
                'nginx',
                'frankenphp',
            ],
            'remove',
            ['frankenphp'],
            ConsoleMessage::SCAFFOLD_SELECTION_REPAIR->getMessage('p/runtime', 'frankenphp', 'frankenphp', 'p/runtime'),
            '{"p\\/runtime":"nginx"}',
        ];
        yield 'group the only layer requires now' => [
            ['vscode'],
            'add',
            ['nginx'],
            ConsoleMessage::SCAFFOLD_SELECTION_COMPLETE->getMessage(
                'p/runtime',
                '--layer=<runtime>',
                'p/runtime',
                'runtime (nginx, frankenphp)',
            ),
            '{"p\\/runtime":["vscode","nginx"]}',
        ];
    }

    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function unhonouredSelections(): iterable
    {
        yield 'two layers of one group' => [
            [
                'nginx',
                'frankenphp',
            ],
            Message::MANIFEST_LAYER_GROUP_MANY->getMessage('nginx', 'frankenphp', 'runtime'),
            ConsoleMessage::SCAFFOLD_SELECTION_REPAIR->getMessage('p/runtime', 'frankenphp', 'frankenphp', 'p/runtime'),
        ];
        yield 'layer the provider does not declare' => [
            [
                'nginx',
                'tailwind',
            ],
            Message::MANIFEST_LAYER_UNKNOWN->getMessage('tailwind', 'vscode, phpstorm, nginx, frankenphp, xdebug'),
            ConsoleMessage::SCAFFOLD_SELECTION_REPAIR->getMessage('p/runtime', 'tailwind', 'tailwind', 'p/runtime'),
        ];
        yield 'layer without the group it requires' => [
            ['vscode'],
            Message::MANIFEST_LAYER_GROUP_MISSING->getMessage('vscode', 'runtime', 'nginx, frankenphp'),
            ConsoleMessage::SCAFFOLD_SELECTION_COMPLETE->getMessage(
                'p/runtime',
                '--layer=<runtime>',
                'p/runtime',
                'runtime (nginx, frankenphp)',
            ),
        ];
    }

    /**
     * Returns a layer of `$group` that ships `<name>.txt` and requires `$requires`.
     *
     * @param string $name Layer name, also the base name of its file.
     * @param string $group Group the layer belongs to.
     * @param list<string> $requires Groups the layer requires.
     *
     * @return array<string, mixed> Layer body.
     */
    private static function layer(string $name, string $group, array $requires = []): array
    {
        return [
            'group' => $group,
            'copy' => [
                [
                    'from' => "{$name}.txt",
                    'to' => "{$name}.txt",
                ],
            ],
            ...($requires === [] ? [] : ['requires-groups' => $requires]),
        ];
    }
}
