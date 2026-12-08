<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Console\Message;
use PHPForge\Scaffold\Tests\Services\AddServiceTest;

use const PHP_EOL;

/**
 * Data provider for {@see AddServiceTest} test cases.
 */
final class AddServiceProvider
{
    /**
     * @return iterable<string, array{
     *   string,
     *   array<string, array<string, string>>,
     *   string,
     *   array<string, string>|null,
     *   array<string, string>|null,
     *   string|false,
     * }>
     */
    public static function requirements(): iterable
    {
        yield 'both sections, a kept constraint and a package held in the other section' => [
            <<<JSON
            {
                "require": {
                    "x/held": "^1.0",
                    "x/prod": "^2.0"
                },
                "require-dev": {
                    "x/tool": "^3.0"
                }
            }
            JSON,
            [
                'require' => [
                    'x/held' => '^5.0',
                    'x/new' => '^1.0',
                    'x/tool' => '^3.0',
                ],
                'require-dev' => [
                    'x/prod' => '^2.0',
                    'x/dev' => '^4.0',
                ],
            ],
            Message::ADD_REQUIREMENT_ELSEWHERE->getMessage('x/tool', 'require-dev', 'p/req', 'require')
            . PHP_EOL
            . Message::ADD_REQUIREMENT_ELSEWHERE->getMessage('x/prod', 'require', 'p/req', 'require-dev')
            . PHP_EOL
            . Message::ADD_VALUE_KEPT->getMessage('require.x/held', 'p/req')
            . PHP_EOL,
            [
                'x/held' => '^1.0',
                'x/prod' => '^2.0',
                'x/new' => '^1.0',
            ],
            [
                'x/tool' => '^3.0',
                'x/dev' => '^4.0',
            ],
            Message::ADD_REQUIREMENTS_ADDED->getMessage('x/new, x/dev') . PHP_EOL,
        ];
        yield 'section whose only package is held in the other section is not created' => [
            <<<JSON
            {
                "require": {
                    "x/a": "^1.0"
                }
            }
            JSON,
            [
                'require' => ['x/b' => '^2.0'],
                'require-dev' => ['x/a' => '^1.0'],
            ],
            Message::ADD_REQUIREMENT_ELSEWHERE->getMessage('x/a', 'require', 'p/req', 'require-dev')
            . PHP_EOL,
            [
                'x/a' => '^1.0',
                'x/b' => '^2.0',
            ],
            null,
            Message::ADD_REQUIREMENTS_ADDED->getMessage('x/b') . PHP_EOL,
        ];
        yield 'development requirement of a project that has only development requirements' => [
            <<<JSON
            {
                "require-dev": {
                    "y/y": "^1.0"
                }
            }
            JSON,
            ['require-dev' => ['x/dev' => '^4.0']],
            '',
            null,
            [
                'y/y' => '^1.0',
                'x/dev' => '^4.0',
            ],
            Message::ADD_REQUIREMENTS_ADDED->getMessage('x/dev')
            . PHP_EOL,
        ];
        yield 'requirement of a project that requires nothing' => [
            <<<JSON
            {
                "extra": {}
            }
            JSON,
            ['require' => ['x/n' => '^1.0']],
            '',
            ['x/n' => '^1.0'],
            null,
            Message::ADD_REQUIREMENTS_ADDED->getMessage('x/n')
            . PHP_EOL,
        ];
        yield 'requirement the project already holds' => [
            <<<JSON
            {
                "require": {
                    "x/a": "^1.0"
                }
            }
            JSON,
            ['require' => ['x/a' => '^1.0']],
            '',
            ['x/a' => '^1.0'],
            null,
            false,
        ];
    }
}
