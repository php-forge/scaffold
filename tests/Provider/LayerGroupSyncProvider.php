<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Tests\Services\LayerGroupSyncTest;

/**
 * Data provider for {@see LayerGroupSyncTest} test cases.
 *
 * Provides selections of layers in groups, the requirements of layers, and the commands that change a selection.
 */
final class LayerGroupSyncProvider
{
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
            ConsoleMessage::SCAFFOLD_SELECTION_REPLACE->getMessage('p/runtime', 'nginx, frankenphp', 'vscode', 'p/runtime'),
            '{"p\\/runtime":["vscode","nginx"]}',
        ];
        yield 'entry that names no layer' => [
            [
                'nginx',
                '',
            ],
            'add',
            ['nginx'],
            '',
            '{"p\\/runtime":"nginx"}',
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
            ConsoleMessage::SCAFFOLD_SELECTION_REPLACE->getMessage('p/runtime', 'nginx, frankenphp', 'vscode', 'p/runtime'),
        ];
    }
}
