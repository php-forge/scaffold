<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Tests\Scaffold\Lock\LockFileTest;
use PHPForge\Scaffold\Tests\Support\PhpMessageHelper;

/**
 * Data provider for {@see LockFileTest} test cases.
 *
 * Provides lock contents that are not valid JSON objects, locks as scaffold writes them, and malformed locks with the
 * key the error names and what it must hold.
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

    /**
     * @return iterable<string, array{array<mixed>, string, string}>
     */
    public static function malformed(): iterable
    {
        $entry = [
            'hash' => 'sha256:a',
            'provider' => 'p/a',
            'source' => 'a.txt',
            'mode' => 'replace',
        ];

        $provider = 'an object with a string version and path';
        $relative = 'a relative path without empty, "." or ".." segments';
        $record = 'the record of what add wrote into composer.json';

        $value = [
            'path' => [
                'extra',
                'a',
            ],
            'value' => 1,
            'providers' => ['p/a'],
        ];

        yield 'providers is a string' => [
            ['providers' => 'p/a'],
            'providers',
            'an object keyed by package name',
        ];
        yield 'provider without a name' => [
            [
                'providers' => [
                    [
                        'version' => '1.0.0',
                        'path' => 'vendor/p/a',
                    ],
                ],
            ],
            'providers.0',
            $provider,
        ];
        yield 'provider is a string' => [
            ['providers' => ['p/a' => '1.0.0']],
            'providers.p/a',
            $provider,
        ];
        yield 'provider without version' => [
            ['providers' => ['p/a' => ['path' => 'vendor/p/a']]],
            'providers.p/a',
            $provider,
        ];
        yield 'provider path is a number' => [
            [
                'providers' => [
                    'p/a' => [
                        'version' => '1.0.0',
                        'path' => 5,
                    ],
                ],
            ],
            'providers.p/a',
            $provider,
        ];
        yield 'files is a string' => [
            ['files' => 'a.txt'],
            'files',
            'an object keyed by destination',
        ];
        yield 'absolute destination' => [
            ['files' => ['/etc/passwd' => $entry]],
            'files."/etc/passwd"',
            $relative,
        ];
        yield 'destination with a traversal' => [
            ['files' => ['a/../../b.txt' => $entry]],
            'files."a/../../b.txt"',
            $relative,
        ];
        yield 'destination with a dot segment' => [
            ['files' => ['./a.txt' => $entry]],
            'files."./a.txt"',
            $relative,
        ];
        yield 'destination with an empty segment' => [
            ['files' => ['a//b.txt' => $entry]],
            'files."a//b.txt"',
            $relative,
        ];
        yield 'destination is the project root' => [
            ['files' => ['.' => $entry]],
            'files."."',
            $relative,
        ];
        yield 'entry is a string' => [
            ['files' => ['a.txt' => 'sha256:a']],
            'files."a.txt"',
            'an object',
        ];
        yield 'entry without hash' => [
            [
                'files' => [
                    'a.txt' => [
                        'provider' => 'p/a',
                        'source' => 'a.txt',
                        'mode' => 'replace',
                    ],
                ],
            ],
            'files."a.txt".hash',
            'a string',
        ];
        yield 'provider of an entry is a number' => [
            [
                'files' => [
                    'a.txt' => [
                        ...$entry,
                        'provider' => 5,
                    ],
                ],
            ],
            'files."a.txt".provider',
            'a string',
        ];
        yield 'source with a traversal' => [
            [
                'files' => [
                    'a.txt' => [
                        ...$entry,
                        'source' => '../a.txt',
                    ],
                ],
            ],
            'files."a.txt".source',
            $relative,
        ];
        yield 'source is a number' => [
            [
                'files' => [
                    'a.txt' => [
                        ...$entry,
                        'source' => 5,
                    ],
                ],
            ],
            'files."a.txt".source',
            $relative,
        ];
        yield 'unknown mode' => [
            [
                'files' => [
                    'a.txt' => [
                        ...$entry,
                        'mode' => 'copy',
                    ],
                ],
            ],
            'files."a.txt".mode',
            'append, prepend, preserve or replace',
        ];
        yield 'unknown merge strategy' => [
            [
                'files' => [
                    'a.txt' => [
                        ...$entry,
                        'merge' => 'yaml',
                    ],
                ],
            ],
            'files."a.txt".merge',
            'ini, json, list or text',
        ];
        yield 'stub-hash is null' => [
            [
                'files' => [
                    'a.txt' => [
                        ...$entry,
                        'stub-hash' => null,
                    ],
                ],
            ],
            'files."a.txt".stub-hash',
            'a string',
        ];
        yield 'ejected is a string' => [
            [
                'files' => [
                    'a.txt' => [
                        ...$entry,
                        'ejected' => 'yes',
                    ],
                ],
            ],
            'files."a.txt".ejected',
            'true or false',
        ];
        yield 'adopted is a number' => [
            [
                'files' => [
                    'a.txt' => [
                        ...$entry,
                        'adopted' => 1,
                    ],
                ],
            ],
            'files."a.txt".adopted',
            'true or false',
        ];
        yield 'composer is a string' => [
            ['composer' => 'p/a'],
            'composer',
            $record,
        ];
        yield 'composer without created' => [
            ['composer' => ['entries' => [$value]]],
            'composer',
            $record,
        ];
        yield 'created path that is empty' => [
            [
                'composer' => [
                    'created' => [[]],
                    'entries' => [$value],
                ],
            ],
            'composer',
            $record,
        ];
        yield 'created path with a number' => [
            [
                'composer' => [
                    'created' => [['extra', 1]],
                    'entries' => [$value],
                ],
            ],
            'composer',
            $record,
        ];
        yield 'composer without entries' => [
            ['composer' => ['created' => []]],
            'composer',
            $record,
        ];
        yield 'composer with no entry' => [
            [
                'composer' => [
                    'created' => [],
                    'entries' => [],
                ],
            ],
            'composer',
            $record,
        ];
        yield 'entry is a number' => [
            [
                'composer' => [
                    'created' => [],
                    'entries' => [1],
                ],
            ],
            'composer',
            $record,
        ];
        yield 'entry without path' => [
            [
                'composer' => [
                    'created' => [],
                    'entries' => [
                        [
                            'value' => 1,
                            'providers' => ['p/a'],
                        ],
                    ],
                ],
            ],
            'composer',
            $record,
        ];
        yield 'entry without providers' => [
            [
                'composer' => [
                    'created' => [],
                    'entries' => [
                        [
                            'path' => [
                                'extra',
                                'a',
                            ],
                            'value' => 1,
                        ],
                    ],
                ],
            ],
            'composer',
            $record,
        ];
        yield 'entry with an item and a value' => [
            [
                'composer' => [
                    'created' => [],
                    'entries' => [
                        [
                            ...$value,
                            'item' => 1,
                        ],
                    ],
                ],
            ],
            'composer',
            $record,
        ];
        yield 'entry with neither an item nor a value' => [
            [
                'composer' => [
                    'created' => [],
                    'entries' => [
                        [
                            'path' => [
                                'extra',
                                'a',
                            ],
                            'providers' => ['p/a'],
                        ],
                    ],
                ],
            ],
            'composer',
            $record,
        ];
    }

    /**
     * @return iterable<string, array{array{providers: array<mixed>, files: array<mixed>, composer?: array<mixed>}}>
     */
    public static function valid(): iterable
    {
        $entry = [
            'hash' => 'sha256:a',
            'provider' => 'p/a',
            'source' => 'a.txt',
            'mode' => 'replace',
        ];
        $provider = [
            'p/a' => [
                'version' => '1.0.0',
                'path' => 'vendor/p/a',
            ],
        ];

        yield 'empty maps written as lists, as 0.2.x did' => [
            [
                'providers' => [],
                'files' => [],
            ],
        ];
        yield 'entry without stub-hash, as 0.2.x wrote it' => [
            [
                'providers' => $provider,
                'files' => ['a.txt' => $entry],
            ],
        ];
        yield 'entry with every optional key and an unknown one' => [
            [
                'providers' => $provider,
                'files' => [
                    'a.txt' => [
                        ...$entry,
                        'mode' => 'append',
                        'stub-hash' => 'sha256:b',
                        'merge' => 'list',
                        'ejected' => false,
                        'adopted' => true,
                        'future' => 1,
                    ],
                ],
            ],
        ];
        yield 'integer-like destination and a backslash in a file name' => [
            [
                'providers' => $provider,
                'files' => [
                    '123' => $entry,
                    'assets/a\\b.txt' => $entry,
                ],
            ],
        ];
        yield 'composer record with an item and a value' => [
            [
                'providers' => $provider,
                'files' => [],
                'composer' => [
                    'created' => [['extra']],
                    'entries' => [
                        [
                            'path' => ['extra', 'a'],
                            'value' => 1,
                            'providers' => ['p/a'],
                        ],
                        [
                            'path' => ['require'],
                            'item' => 'x',
                            'providers' => [
                                'p/a',
                                'p/b#apache',
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
