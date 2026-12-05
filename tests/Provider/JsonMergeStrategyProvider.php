<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Tests\Merge\JsonMergeStrategyTest;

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
        $provider = "{\n    \"name\": \"stub\",\n    \"scripts\": {\"build\": \"vite build\", \"dev\": \"vite\"},\n"
            . "    \"files\": [\"dist\", \"src\"],\n    \"private\": true\n}\n";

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
        yield 'empty provider and absent consumer change nothing' => [
            '',
            '',
            '',
        ];
        yield 'consumer with everything is returned byte for byte' => [
            '{"a": 1, "b": {"c": [1, 2]}}',
            "{ \"b\":{\"c\":[2,1,3]},\n\"a\":1 }",
            "{ \"b\":{\"c\":[2,1,3]},\n\"a\":1 }",
        ];
        yield 'missing keys and list items are added with two-space indentation' => [
            $provider,
            "{\n  \"name\": \"mine\",\n  \"scripts\": {\n    \"dev\": \"mine\"\n  },\n  \"files\": [\n    \"src\"\n  ]\n}\n",
            "{\n  \"name\": \"mine\",\n  \"scripts\": {\n    \"dev\": \"mine\",\n    \"build\": \"vite build\"\n  },\n"
            . "  \"files\": [\n    \"src\",\n    \"dist\"\n  ],\n  \"private\": true\n}\n",
        ];
        yield 'tab indentation, CRLF and a missing final line ending are kept' => [
            '{"a": {"b": 1}, "c": 2}',
            "{\r\n\t\"a\": {}\r\n}",
            "{\r\n\t\"a\": {\r\n\t\t\"b\": 1\r\n\t},\r\n\t\"c\": 2\r\n}",
        ];
        yield 'single-line consumer is written with four spaces' => [
            '{"b": {"c": 1}}',
            '{"a": 1}',
            "{\n    \"a\": 1,\n    \"b\": {\n        \"c\": 1\n    }\n}",
        ];
        yield 'consumer wins a scalar, a null and a type mismatch' => [
            '{"a": 2, "b": {"x": 1}, "c": [1], "d": {"y": 1}, "e": 1}',
            '{"a": 1, "b": null, "c": {"k": 1}, "d": [1], "e": 1, "f": 0}',
            '{"a": 1, "b": null, "c": {"k": 1}, "d": [1], "e": 1, "f": 0}',
        ];
        yield 'list items are compared by value and type, and added once' => [
            '[1, "1", {"a": 1}, {"a": 1}, [1], 2, 2]',
            '["1", {"a": 1}]',
            "[\n    \"1\",\n    {\n        \"a\": 1\n    },\n    1,\n    [\n        1\n    ],\n    2\n]",
        ];
        yield 'slashes, Unicode, floats, empty containers and numeric keys are kept as written' => [
            '{"z": 1}',
            "{\n  \"url\": \"https://a/b\",\n  \"n\": \"ñ\",\n  \"f\": 1.0,\n  \"o\": {},\n  \"l\": [],\n  \"7\": 7\n}\n",
            "{\n  \"url\": \"https://a/b\",\n  \"n\": \"ñ\",\n  \"f\": 1.0,\n  \"o\": {},\n  \"l\": [],\n  \"7\": 7,\n"
            . "  \"z\": 1\n}\n",
        ];
        yield 'empty objects on both sides stay objects' => [
            '{"a": {}}',
            '{"a": {}, "b": 1}',
            '{"a": {}, "b": 1}',
        ];
        yield 'provider scalar against consumer object changes nothing' => [
            '1',
            '{"a": 1}',
            '{"a": 1}',
        ];
        yield 'empty-string key is merged like any other' => [
            '{"": {"a": 1}}',
            '{"": {}}',
            "{\n    \"\": {\n        \"a\": 1\n    }\n}",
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
    }
}
