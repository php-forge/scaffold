<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use Exception;
use JsonException;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Tests\Support\PhpMessageHelper;
use RuntimeException;

/**
 * Data provider for {@see \PHPForge\Scaffold\Manifest\ManifestLoader} test cases.
 */
final class ManifestLoaderProvider
{
    /**
     * @return iterable<string, array{string, string|null, class-string<Exception>, Message|string}>
     */
    public static function decodeFailures(): iterable
    {
        yield 'composer.json invalid JSON' => [
            'composer.json', '{broken',
            JsonException::class,
            PhpMessageHelper::jsonError('{broken'),
        ];
        yield 'composer.json missing' => [
            'composer.json',
            null,
            RuntimeException::class,
            Message::MANIFEST_PROVIDER_FILE_NOT_FOUND,
        ];
        yield 'composer.json not an object' => [
            'composer.json',
            '3',
            RuntimeException::class,
            Message::MANIFEST_PROVIDER_FILE_NOT_OBJECT,
        ];
        yield 'manifest file invalid JSON' => [
            'manifest file',
            '{ not valid json ',
            JsonException::class,
            PhpMessageHelper::jsonError('{ not valid json '),
        ];
        yield 'manifest file missing' => [
            'manifest file',
            null,
            RuntimeException::class,
            Message::MANIFEST_PROVIDER_FILE_NOT_FOUND,
        ];
        yield 'manifest file not an object' => [
            'manifest file',
            '"just-a-string"',
            RuntimeException::class,
            Message::MANIFEST_PROVIDER_FILE_NOT_OBJECT,
        ];
    }

    /**
     * @return iterable<string, array{mixed, Message}>
     */
    public static function invalidReferences(): iterable
    {
        yield 'absolute path' => [
            '/etc/malicious.json',
            Message::MANIFEST_REFERENCE_NOT_RELATIVE,
        ];
        yield 'empty string' => [
            '',
            Message::MANIFEST_REFERENCE_EMPTY,
        ];
        yield 'not a string' => [
            42,
            Message::MANIFEST_REFERENCE_EMPTY,
        ];
        yield 'traversal' => [
            '../escape.json',
            Message::MANIFEST_REFERENCE_NOT_RELATIVE,
        ];
    }

    /**
     * @return iterable<string, array{
     *   non-empty-list<string>,
     *   string,
     *   string,
     *   string,
     *   array<string, list<string>>,
     *   string,
     *   string,
     * }>
     */
    public static function layerConflicts(): iterable
    {
        yield 'neither layer required' => [
            [
                'a',
                'b',
            ],
            '{"config": {"foo": "bar"}}',
            '{"config": {"foo": {"x": true}}}',
            '{}',
            [],
            Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'b', 'config.foo'),
            'b',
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
            Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'b', 'config.foo'),
            'a',
        ];
        yield 'later layer requiring the group of the earlier one' => [
            [
                'a',
                'b',
            ],
            '{"config": {"foo": "bar"}}',
            '{"config": {"foo": {"x": true}}}',
            '{}',
            ['b' => ['g1']],
            Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'b', 'config.foo'),
            'b',
        ];
        yield 'layers requiring the group of each other' => [
            [
                'a',
                'b',
            ],
            '{"config": {"foo": "bar"}}',
            '{"config": {"foo": {"x": true}}}',
            '{}',
            ['a' => ['g2'], 'b' => ['g1']],
            Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'b', 'config.foo'),
            '',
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
            Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'b', 'config.foo'),
            'a',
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
            Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'c', 'config.foo'),
            'c',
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
            Message::MANIFEST_LAYER_COMPOSER_CONFLICT->getMessage('a', 'b', 'config.foo'),
            '',
        ];
    }
}
