<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Console\Message;
use PHPForge\Scaffold\Exception\Message as ExceptionMessage;
use PHPForge\Scaffold\Tests\Services\AddServiceTest;

use const PHP_EOL;

/**
 * Data provider for {@see AddServiceTest} test cases.
 */
final class AddServiceProvider
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rejectedPackages(): iterable
    {
        yield 'not installed' => [
            'p/missing',
            Message::ADD_NOT_INSTALLED->getMessage('p/missing', 'p/missing'),
        ];
        yield 'no manifest' => [
            'p/plain',
            Message::ADD_NOT_A_PROVIDER->getMessage('p/plain'),
        ];
        yield 'invalid manifest' => [
            'p/broken',
            ExceptionMessage::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
                'p/broken',
                ExceptionMessage::MANIFEST_COPY_MISSING->getMessage(),
            ),
        ];
        yield 'invalid layers' => [
            'p/listed',
            ExceptionMessage::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
                'p/listed',
                ExceptionMessage::MANIFEST_LAYERS_NOT_OBJECT->getMessage(),
            ),
        ];
        yield 'contributes a number beyond the native range' => [
            'p/bigint',
            ExceptionMessage::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
                'p/bigint',
                ExceptionMessage::MERGE_JSON_NUMBER_UNSUPPORTED->getMessage(),
            ),
        ];
        yield 'extends a provider that is not allowed' => [
            'p/orphan',
            Message::ADD_EXTENDS_NOT_ALLOWED->getMessage('p/orphan', 'p/absent', 'p/absent'),
        ];
    }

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
