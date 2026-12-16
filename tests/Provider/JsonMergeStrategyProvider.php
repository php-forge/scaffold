<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Tests\Support\Fixture;

use function implode;
use function str_repeat;

/**
 * Data provider for {@see \PHPForge\Scaffold\Merge\JsonMergeStrategy} test cases.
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
            Fixture::json('merge-strategy/two-space-consumer.json'),
            Fixture::json('merge-strategy/two-space-merged.json'),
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
            Fixture::json('merge-strategy/as-written-consumer.json'),
            Fixture::json('merge-strategy/as-written-merged.json'),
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
     * @return iterable<string, array{string, string, list<string>, string}>
     */
    public static function removeCases(): iterable
    {
        yield 'keys, an object and list items' => [
            '{"a": 1, "b": {"c": 2}, "l": [1, 2]}',
            "{\n    \"a\": 1,\n    \"own\": true,\n    \"b\": {\n        \"c\": 2\n    },\n    \"l\": [\n        0,\n        1,\n"
            . "        2\n    ]\n}\n",
            ['{"l": [2]}'],
            "{\n    \"own\": true,\n    \"l\": [\n        0,\n        2\n    ]\n}\n",
        ];
        yield 'value the consumer changed' => [
            '{"a": 1}',
            "{\n    \"a\": 5\n}\n",
            [],
            "{\n    \"a\": 5\n}\n",
        ];
        yield 'key the consumer lacks' => [
            '{"a": 1, "b": 2}',
            "{\n    \"b\": 2\n}\n",
            [],
            "{}\n",
        ];
        yield 'key a content that stays gives another value goes' => [
            '{"a": 1, "o": {"b": 1, "c": 1}}',
            "{\n    \"a\": 1,\n    \"o\": {\n        \"b\": 1,\n        \"c\": 1,\n        \"own\": true\n    }\n}\n",
            ['{"a": 2, "o": {"b": 2}}'],
            "{\n    \"o\": {\n        \"own\": true\n    }\n}\n",
        ];
        yield 'key a content that stays gives the same value stays' => [
            '{"a": 1}',
            "{\n    \"a\": 1\n}\n",
            ['{"b": 2}', '{"a": 1}'],
            "{\n    \"a\": 1\n}\n",
        ];
        yield 'empty containers of the consumer against provider scalars stay' => [
            '{"l": 1, "o": 2}',
            "{\n    \"l\": [],\n    \"o\": {}\n}\n",
            [],
            "{\n    \"l\": [],\n    \"o\": {}\n}\n",
        ];
        yield 'list left empty goes with its key' => [
            '{"l": [1]}',
            "{\n    \"own\": true,\n    \"l\": [\n        1\n    ]\n}\n",
            [],
            "{\n    \"own\": true\n}\n",
        ];
        yield 'list left empty stays while a content that stays holds its key' => [
            '{"l": [1]}',
            "{\n    \"own\": true,\n    \"l\": [\n        1\n    ]\n}\n",
            ['{"l": []}'],
            "{\n    \"own\": true,\n    \"l\": []\n}\n",
        ];
        yield 'empty containers of the consumer against provider containers stay' => [
            '{"l": [1], "o": {"a": 1}, "x": 1}',
            "{\n    \"l\": [],\n    \"o\": {},\n    \"x\": 1\n}\n",
            [],
            "{\n    \"l\": [],\n    \"o\": {}\n}\n",
        ];
        yield 'containers that taking out empties go with their keys' => [
            '{"l": [1, 2], "o": {"a": 1, "b": 2}}',
            "{\n    \"own\": true,\n    \"l\": [\n        2,\n        1\n    ],\n    \"o\": {\n        \"a\": 1\n    }\n}\n",
            [],
            "{\n    \"own\": true\n}\n",
        ];
        yield 'containers emptied where a content that stays gives another type go with their keys' => [
            '{"l": [1], "o": {"a": 1}}',
            "{\n    \"own\": true,\n    \"l\": [\n        1\n    ],\n    \"o\": {\n        \"a\": 1\n    }\n}\n",
            ['{"l": "b", "o": [2]}'],
            "{\n    \"own\": true\n}\n",
        ];
        yield 'containers emptied where a content that stays gives the same type stay' => [
            '{"l": [1], "o": {"a": 1}}',
            "{\n    \"own\": true,\n    \"l\": [\n        1\n    ],\n    \"o\": {\n        \"a\": 1\n    }\n}\n",
            ['{"l": [3], "o": {"b": 2}}'],
            "{\n    \"own\": true,\n    \"l\": [],\n    \"o\": {}\n}\n",
        ];
        yield 'empty containers of the provider go with their keys' => [
            '{"l": [], "o": {}}',
            "{\n    \"own\": true,\n    \"l\": [],\n    \"o\": {}\n}\n",
            [],
            "{\n    \"own\": true\n}\n",
        ];
        yield 'null of the consumer against a provider value stays' => [
            '{"a": 1, "n": null}',
            "{\n    \"a\": null,\n    \"n\": null\n}\n",
            [],
            "{\n    \"a\": null\n}\n",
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
     *
     * @return string Pretty-printed JSON text.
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
