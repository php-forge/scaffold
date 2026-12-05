<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Tests\Scaffold\Lock\LockFileTest;
use PHPForge\Scaffold\Tests\Support\PhpMessageHelper;

/**
 * Data provider for {@see LockFileTest} test cases.
 */
final class LockFileProvider
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidContents(): iterable
    {
        $markerInsideLine = "{\"files\": \"a=======b\" invalid}\n";
        $conflictMarkers = "{\n<<<<<<< HEAD\n    \"files\": {}\n=======\n    \"files\": []\n>>>>>>> feature\n}\n";
        $malformed = '{ invalid json }';

        yield 'conflict marker inside a line' => [
            $markerInsideLine,
            Message::LOCK_INVALID_JSON->getMessage('{path}', PhpMessageHelper::jsonError($markerInsideLine)),
        ];
        yield 'Git conflict markers' => [
            $conflictMarkers,
            Message::LOCK_CONFLICT_MARKERS->getMessage('{path}', PhpMessageHelper::jsonError($conflictMarkers)),
        ];
        yield 'JSON scalar' => [
            '"just a string"',
            Message::LOCK_NOT_OBJECT->getMessage('{path}'),
        ];
        yield 'malformed JSON' => [
            $malformed,
            Message::LOCK_INVALID_JSON->getMessage('{path}', PhpMessageHelper::jsonError($malformed)),
        ];
    }
}
