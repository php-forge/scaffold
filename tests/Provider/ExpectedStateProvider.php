<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Exception\Message;

/**
 * Data provider for {@see \PHPForge\Scaffold\Scaffold\ExpectedState} test cases.
 */
final class ExpectedStateProvider
{
    /**
     * @return iterable<string, array{non-empty-list<string>, string, string, string, array<string, list<string>>, list<string>}>
     */
    public static function layerConflicts(): iterable
    {
        $repair = ConsoleMessage::SCAFFOLD_SELECTION_REPAIR->getMessage('p/c', 'b', 'b', 'p/c');

        $big = '{"extra": {"big": 123456789012345678901234567890}}';

        yield 'values at one key' => [
            [
                'a',
                'b',
            ],
            '{"config": {"foo": "bar"}}',
            '{"config": {"foo": {"x": true}}}',
            '{}',
            [],
            [
                ConsoleMessage::SCAFFOLD_LAYER_CONFLICT->getMessage(
                    'p/c',
                    Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'b', 'config.foo'),
                ),
                $repair,
            ],
        ];
        yield 'earlier layer requiring the group of the later one' => [
            [
                'a',
                'b',
            ],
            '{"config": {"foo": "bar"}}',
            '{"config": {"foo": {"x": true}}}',
            '{}',
            ['a' => ['g2']],
            [
                ConsoleMessage::SCAFFOLD_LAYER_CONFLICT->getMessage(
                    'p/c',
                    Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'b', 'config.foo'),
                ),
                ConsoleMessage::SCAFFOLD_SELECTION_REPAIR->getMessage('p/c', 'a', 'a', 'p/c'),
            ],
        ];
        yield 'layers requiring the group of each other' => [
            [
                'a',
                'b',
            ],
            '{"config": {"foo": "bar"}}',
            '{"config": {"foo": {"x": true}}}',
            '{}',
            [
                'a' => ['g2'],
                'b' => ['g1'],
            ],
            [
                ConsoleMessage::SCAFFOLD_LAYER_CONFLICT->getMessage(
                    'p/c',
                    Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'b', 'config.foo'),
                ),
            ],
        ];
        yield 'three layers, the first one differing' => [
            [
                'a',
                'b',
                'c',
            ],
            '{"config": {"foo": 0}}',
            '{"config": {"foo": 1}}',
            '{"config": {"foo": 1}}',
            [],
            [
                ConsoleMessage::SCAFFOLD_LAYER_CONFLICT->getMessage(
                    'p/c',
                    Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'b', 'config.foo'),
                ),
                ConsoleMessage::SCAFFOLD_SELECTION_REPAIR->getMessage('p/c', 'a', 'a', 'p/c'),
            ],
        ];
        yield 'three layers, the third one differing' => [
            [
                'a',
                'b',
                'c',
            ],
            '{"config": {"foo": 1}}',
            '{"config": {"foo": 1}}',
            '{"config": {"foo": 0}}',
            [],
            [
                ConsoleMessage::SCAFFOLD_LAYER_CONFLICT->getMessage(
                    'p/c',
                    Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'c', 'config.foo'),
                ),
                ConsoleMessage::SCAFFOLD_SELECTION_REPAIR->getMessage('p/c', 'c', 'c', 'p/c'),
            ],
        ];
        yield 'three layers, each its own value' => [
            [
                'a',
                'b',
                'c',
            ],
            '{"config": {"foo": 0}}',
            '{"config": {"foo": 1}}',
            '{"config": {"foo": 2}}',
            [],
            [
                ConsoleMessage::SCAFFOLD_LAYER_CONFLICT->getMessage(
                    'p/c',
                    Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'b', 'config.foo'),
                ),
            ],
        ];
        yield 'package in both requirement sections' => [
            [
                'a',
                'b',
            ],
            '{"require": {"x/y": "^1.0"}}',
            '{"require-dev": {"x/y": "^1.0"}}',
            '{}',
            [],
            [
                ConsoleMessage::SCAFFOLD_LAYER_CONFLICT->getMessage(
                    'p/c',
                    Message::MANIFEST_LAYER_REQUIREMENT_CONFLICT->getMessage('a', 'b', 'x/y'),
                ),
                $repair,
            ],
        ];
        yield 'number beyond the native range' => [
            [
                'a',
                'b',
            ],
            $big,
            '{"config": {"other": true}}',
            '{}',
            [],
            [
                ConsoleMessage::SCAFFOLD_LAYER_CONFLICT->getMessage(
                    'p/c',
                    Message::MERGE_JSON_NUMBER_UNSUPPORTED->getMessage(),
                ),
            ],
        ];
        yield 'one layer' => [
            ['a'],
            $big,
            '{"config": {"other": true}}',
            '{}',
            [],
            [],
        ];
        yield 'layers that agree' => [
            ['a', 'b'],
            '{"config": {"foo": "bar"}}',
            '{"config": {"other": true}}',
            '{}',
            [],
            [],
        ];
    }
}
