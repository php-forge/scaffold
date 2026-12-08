<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Tests\Merge\JsonMergeStrategyTest;

use function implode;
use function str_repeat;

/**
 * Data provider for {@see JsonMergeStrategyTest} test cases.
 */
final class JsonMergeStrategyProvider
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function cases(): iterable
    {
        $provider = <<<JSON
        {
            "name": "stub",
            "scripts": {"build": "vite build", "dev": "vite"},
            "files": ["dist", "src"],
            "private": true
        }

        JSON;

        yield 'absent consumer takes the provider document as it is' => [
            $provider,
            '',
            $provider,
        ];
        yield 'blank consumer takes the provider document as it is' => [
            $provider,
            " \n",
            $provider,
        ];
        yield 'consumer with everything is returned byte for byte' => [
            '{"a": 1, "b": {"c": [1, 2]}}',
            "{ \"b\":{\"c\":[2,1,3]},\n\"a\":1 }",
            "{ \"b\":{\"c\":[2,1,3]},\n\"a\":1 }",
        ];
        yield 'missing keys and list items are added with two-space indentation' => [
            $provider,
            <<<JSON
            {
              "name": "mine",
              "scripts": {
                "dev": "mine"
              },
              "files": [
                "src"
              ]
            }

            JSON,
            <<<JSON
            {
              "name": "mine",
              "scripts": {
                "dev": "mine",
                "build": "vite build"
              },
              "files": [
                "src",
                "dist"
              ],
              "private": true
            }

            JSON,
        ];
        yield 'tab indentation, CRLF and a missing final line ending are kept' => [
            '{"a": {"b": 1}, "c": 2}',
            "{\r\n\t\"a\": {}\r\n}",
            "{\r\n\t\"a\": {\r\n\t\t\"b\": 1\r\n\t},\r\n\t\"c\": 2\r\n}",
        ];
        yield 'single-line consumer is written with four spaces' => [
            '{"b": {"c": 1}}',
            '{"a": 1}',
            <<<JSON
            {
                "a": 1,
                "b": {
                    "c": 1
                }
            }
            JSON,
        ];
        yield 'consumer wins a scalar, a null and a type mismatch' => [
            '{"a": 2, "b": {"x": 1}, "c": [1], "d": {"y": 1}, "e": 1}',
            '{"a": 1, "b": null, "c": {"k": 1}, "d": [1], "e": 1, "f": 0}',
            '{"a": 1, "b": null, "c": {"k": 1}, "d": [1], "e": 1, "f": 0}',
        ];
        yield 'list items are compared by value and type, and added once' => [
            '[1, "1", {"a": 1}, {"a": 1}, [1], 2, 2]',
            '["1", {"a": 1}]',
            <<<JSON
            [
                "1",
                {
                    "a": 1
                },
                1,
                [
                    1
                ],
                2
            ]
            JSON,
        ];
        yield 'slashes, Unicode, floats, empty containers and numeric keys are kept as written' => [
            '{"z": 1}',
            <<<JSON
            {
              "url": "https://a/b",
              "n": "ñ",
              "f": 1.0,
              "o": {},
              "l": [],
              "7": 7
            }

            JSON,
            <<<JSON
            {
              "url": "https://a/b",
              "n": "ñ",
              "f": 1.0,
              "o": {},
              "l": [],
              "7": 7,
              "z": 1
            }

            JSON,
        ];
        yield 'empty objects on both sides stay objects' => [
            '{"a": {}}',
            '{"a": {}, "b": 1}',
            '{"a": {}, "b": 1}',
        ];
        yield 'list objects are equal whatever the order of their keys, at any depth' => [
            '[{"b": 2, "a": {"y": 1, "x": [{"q": 1, "p": 2}]}}, {"a": 1}, [1, 2], {"0": 1, "1": 2}]',
            '[{"a": {"x": [{"p": 2, "q": 1}], "y": 1}, "b": 2}, [2, 1], [1, 2]]',
            <<<JSON
            [
                {
                    "a": {
                        "x": [
                            {
                                "p": 2,
                                "q": 1
                            }
                        ],
                        "y": 1
                    },
                    "b": 2
                },
                [
                    2,
                    1
                ],
                [
                    1,
                    2
                ],
                {
                    "a": 1
                },
                {
                    "0": 1,
                    "1": 2
                }
            ]
            JSON,
        ];
        yield 'list items nested deeper than half the encoder limit are still told apart' => [
            '[' . str_repeat('{"a":', 260) . '2' . str_repeat('}', 260) . ']',
            '[' . str_repeat('{"a":', 260) . '1' . str_repeat('}', 260) . ']',
            self::deepList(),
        ];
        yield 'provider scalar against consumer object changes nothing' => [
            '1',
            '{"a": 1}',
            '{"a": 1}',
        ];
        yield 'empty-string key is merged like any other' => [
            '{"": {"a": 1}}',
            '{"": {}}',
            <<<JSON
            {
                "": {
                    "a": 1
                }
            }
            JSON,
        ];
    }

    /**
     * @return iterable<string, array{string, string, Message}>
     */
    public static function invalidDocuments(): iterable
    {
        yield 'consumer' => [
            '{}',
            '{broken',
            Message::MERGE_JSON_CONSUMER_INVALID,
        ];
        yield 'provider' => [
            '{broken',
            '{}',
            Message::MERGE_JSON_PROVIDER_INVALID,
        ];
        yield 'provider for an absent consumer' => [
            '{broken',
            '',
            Message::MERGE_JSON_PROVIDER_INVALID,
        ];
        yield 'empty provider for an absent consumer' => [
            '',
            '',
            Message::MERGE_JSON_PROVIDER_INVALID,
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unsupportedNumbers(): iterable
    {
        yield 'consumer integer beyond the native range' => [
            '{"added": true}',
            '{"id": 9223372036854775809}',
        ];
        yield 'consumer float beyond the native range' => [
            '{"added": true}',
            '{"big": 1e400}',
        ];
        yield 'provider integer beyond the native range' => [
            '{"id": 9223372036854775809}',
            '{"keep": true}',
        ];
        yield 'provider float beyond the native range' => [
            '{"value": 1e400}',
            '{"keep": true}',
        ];
        yield 'consumer float beyond the native range when nothing is added' => [
            '{"big": 1}',
            '{"big": 1e400}',
        ];
        yield 'consumer integer beyond the native range when nothing is added' => [
            '{"id": 1}',
            '{"id": 9223372036854775809}',
        ];
        yield 'list integers beyond the native range that round to the same float' => [
            '[9223372036854775809]',
            '[9223372036854775808]',
        ];
        yield 'provider float beyond the native range for an absent consumer' => [
            '{"n": 1e400}',
            '',
        ];
        yield 'provider integer beyond the native range for an absent consumer' => [
            '{"n": 9223372036854775809}',
            '',
        ];
    }

    /**
     * Returns the pretty-printed list of two objects nested 260 levels deep that differ only in their innermost value.
     */
    private static function deepList(): string
    {
        $item = static function (int $leaf): string {
            $lines = [];

            for ($depth = 1; $depth <= 260; $depth++) {
                $lines[] = str_repeat('    ', $depth) . ($depth === 1 ? '{' : '"a": {');
            }

            $lines[] = str_repeat('    ', 261) . "\"a\": {$leaf}";

            for ($depth = 260; $depth >= 1; $depth--) {
                $lines[] = str_repeat('    ', $depth) . '}';
            }

            return implode("\n", $lines);
        };

        return "[\n" . $item(1) . ",\n" . $item(2) . "\n]";
    }
}
