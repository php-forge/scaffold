<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold\Lock;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use PHPForge\Scaffold\Tests\Provider\LockFileProvider;
use PHPForge\Scaffold\Tests\Support\{FileAssert, PhpMessageHelper, TempDirectoryTrait};
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\{DataProvider, DataSet};
use Testo\Expect;
use Testo\Test;

use function array_map;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function json_encode;
use function mkdir;
use function preg_match;
use function preg_quote;
use function str_contains;
use function str_replace;
use function unlink;

/**
 * Unit tests for {@see LockFile} read/write operations, deterministic formatting, and error reporting.
 *
 * {@see LockFileProvider} for test case data providers.
 */
#[Test]
#[Covers(LockFile::class)]
final class LockFileTest
{
    use TempDirectoryTrait;

    /**
     * Ensures the `composer` record is read with objects kept apart from lists and written back unchanged by a write
     * that does not name it, ahead of the unknown top-level keys.
     */
    public function composerRecordIsCarriedOverExactlyByAWriteThatDoesNotNameIt(): void
    {
        $lock = new LockFile($this->tempDir);

        file_put_contents(
            $lock->getPath(),
            <<<JSON
            {
                "version": 2,
                "composer": {"empty": {}, "labels": {"0": "a"}, "count": 1.0},
                "providers": {},
                "files": {}
            }
            JSON,
        );

        $read = $lock->read();
        $record = $lock->composer();

        $lock->write($read);

        Assert::same(
            [
                $read,
                json_encode($record, JSON_PRESERVE_ZERO_FRACTION),
            ],
            [
                [
                    'providers' => [],
                    'files' => [],
                ],
                '{"empty":{},"labels":{"0":"a"},"count":1.0}',
            ],
            'Record must stay out of the lock data and keep its objects and fractions.',
        );
        FileAssert::contentSame(
            $lock->getPath(),
            <<<JSON
            {
                "providers": {},
                "files": {},
                "composer": {
                    "empty": {},
                    "labels": {
                        "0": "a"
                    },
                    "count": 1.0
                },
                "version": 2
            }

            JSON,
            'Record must follow the maps unchanged, and the unknown key must follow it.',
        );
    }

    /**
     * Ensures a write that names the `composer` record replaces it, a later write of the same instance keeps the one
     * written, and `null` takes it away.
     */
    public function composerRecordIsReplacedByAWriteThatNamesItAndTakenAwayByNull(): void
    {
        $lock = new LockFile($this->tempDir);

        $missing = $lock->composer();

        $lock->write(
            [
                'providers' => [],
                'files' => [],
                'composer' => (object) ['entries' => []],
            ],
        );
        $lock->write(
            [
                'providers' => [],
                'files' => [],
            ],
        );

        $kept = (string) file_get_contents($lock->getPath());

        $lock->write(
            [
                'providers' => [],
                'files' => [],
                'composer' => null,
            ]
        );

        Assert::same(
            [
                $missing,
                $kept,
                (new LockFile($this->tempDir))->composer(),
            ],
            [
                null,
                "{\n    \"providers\": {},\n    \"files\": {},\n    \"composer\": {\n        \"entries\": []\n    }\n}\n",
                null,
            ],
            'Record must be absent at first, kept by the second write and taken away by the third.',
        );
    }

    public function existsOnlyAfterWrite(): void
    {
        $lock = new LockFile($this->tempDir);

        $before = $lock->exists();

        $lock->write(
            [
                'providers' => ['p/a' => ['version' => '1.0.0']],
                'files' => [],
            ],
        );

        Assert::same(
            [$before, $lock->exists()],
            [false, true],
            "Lock must exist only after 'write()'.",
        );
    }

    public function getPathJoinsProjectRootWithOneSeparator(): void
    {
        Assert::same(
            [
                (new LockFile($this->tempDir))->getPath(),
                (new LockFile('/tmp/project/'))->getPath(),
            ],
            [
                $this->tempDir . DIRECTORY_SEPARATOR . 'scaffold-lock.json',
                '/tmp/project' . DIRECTORY_SEPARATOR . 'scaffold-lock.json',
            ],
            'Lock path must hold one separator before the file name.',
        );
    }

    /**
     * Ensures a destination recorded with redundant segments is read under its canonical path with its unknown keys,
     * the entry already under the canonical path wins, and an absolute destination or a backslash in a file name stays
     * as written.
     */
    public function readAddressesEntriesByCanonicalDestination(): void
    {
        $lock = new LockFile($this->tempDir);

        $entry = static fn(string $provider): string => <<<JSON
        {"hash": "sha256:x", "provider": "$provider", "source": "s", "mode": "replace", "future": "$provider"}
        JSON;

        file_put_contents(
            $lock->getPath(),
            <<<JSON
            {
                "providers": {},
                "files": {
                    "./a.txt": {$entry('p/a')},
                    "docs//./b.md": {$entry('p/b')},
                    "c.txt": {$entry('p/c')},
                    "./c.txt": {$entry('p/d')},
                    "./d.txt": {$entry('p/e')},
                    "d.txt": {$entry('p/f')},
                    "/etc//x": {$entry('p/g')},
                    "123": {$entry('p/h')},
                    "assets/a\\\\b.txt": {$entry('p/i')}
                }
            }
            JSON,
        );

        $files = $lock->read()['files'];

        $lock->write(
            [
                'providers' => [],
                'files' => array_map(
                    static fn(array $file): array => ['provider' => $file['provider']],
                    $files,
                ),
            ],
        );

        Assert::same(
            [
                array_map(
                    static fn(array $file): string => $file['provider'],
                    $files
                ),
                $lock->read()['files'],
            ],
            [
                [
                    'a.txt' => 'p/a',
                    'docs/b.md' => 'p/b',
                    'c.txt' => 'p/c',
                    'd.txt' => 'p/f',
                    '/etc//x' => 'p/g',
                    123 => 'p/h',
                    'assets/a\\b.txt' => 'p/i',
                ],
                [
                    '/etc//x' => [
                        'provider' => 'p/g',
                        'future' => 'p/g',
                    ],
                    123 => [
                        'provider' => 'p/h',
                        'future' => 'p/h',
                    ],
                    'a.txt' => [
                        'provider' => 'p/a',
                        'future' => 'p/a',
                    ],
                    'assets/a\\b.txt' => [
                        'provider' => 'p/i',
                        'future' => 'p/i',
                    ],
                    'c.txt' => [
                        'provider' => 'p/c',
                        'future' => 'p/c',
                    ],
                    'd.txt' => [
                        'provider' => 'p/f',
                        'future' => 'p/f',
                    ],
                    'docs/b.md' => [
                        'provider' => 'p/b',
                        'future' => 'p/b',
                    ],
                ],
            ],
            'Every entry must be keyed by its canonical destination and keep the unknown keys of the entry kept.',
        );
    }

    public function readCachesResultAfterFirstCall(): void
    {
        $lock = new LockFile($this->tempDir);

        $lock->write(
            [
                'providers' => [],
                'files' => [
                    'a.txt' => [
                        'hash' => 'sha256:abc',
                        'provider' => 'pkg/a',
                        'source' => 'stubs/a.txt',
                        'mode' => 'replace'],
                ],
            ],
        );

        $first = $lock->read();

        unlink($lock->getPath());

        Assert::same(
            $lock->read(),
            $first,
            'Cached data must be returned without reading the file again.',
        );
    }

    public function readPreservesIntegerLikeDestinationsAfterWrite(): void
    {
        $entry = [
            'hash' => 'sha256:abc',
            'provider' => 'pkg/name',
            'source' => '0',
            'mode' => 'replace',
        ];

        $lock = new LockFile($this->tempDir);

        $lock->write(
            [
                'providers' => [],
                'files' => [
                    0 => $entry,
                    1 => $entry,
                ],
            ],
        );

        Assert::true(
            str_contains((string) file_get_contents($lock->getPath()), '"0": {'),
            "Integer-like destination '0' must stay a JSON object key.",
        );
        Assert::same(
            $lock->read()['files']['1'] ?? null,
            $entry,
            'Entry must be readable by its string name.',
        );
    }

    public function readReturnsEmptyStructureWhenFileIsMissing(): void
    {
        Assert::same(
            (new LockFile($this->tempDir))->read(),
            ['providers' => [], 'files' => []],
            'Missing lock must read as empty providers and files.',
        );
    }

    public function readReturnsWhatWasWritten(): void
    {
        $data = [
            'providers' => ['pkg/name' => ['path' => '/vendor/pkg/name']],
            'files' => [
                'config/params.php' => [
                    'hash' => 'sha256:abc',
                    'provider' => 'pkg/name',
                    'mode' => 'preserve',
                ],
            ],
        ];

        (new LockFile($this->tempDir))->write($data);

        Assert::same(
            (new LockFile($this->tempDir))->read(),
            $data,
            'Lock data must survive a write/read round trip.',
        );
    }

    public function throwRuntimeExceptionWhenDataCannotBeEncoded(): void
    {
        $lock = new LockFile($this->tempDir);

        Expect::exception(RuntimeException::class)
            ->withMessage(
                Message::LOCK_ENCODE_FAILED->getMessage(
                    $lock->getPath(),
                    'Malformed UTF-8 characters, possibly incorrectly encoded',
                ),
            )
            ->withCode(0);

        $lock->write(
            [
                'providers' => ["bad\xB1name" => []],
                'files' => [],
            ],
        );
    }

    #[DataProvider(LockFileProvider::class . '::invalidContents')]
    public function throwRuntimeExceptionWhenLockContentIsInvalid(string $content, string $message): void
    {
        $lock = new LockFile($this->tempDir);

        file_put_contents(
            $lock->getPath(),
            $content,
        );

        Expect::exception(RuntimeException::class)
            ->withMessage(
                str_replace('{path}', $lock->getPath(), $message),
            )
            ->withCode(0);

        $lock->read();
    }

    public function throwRuntimeExceptionWhenLockFileIsUnreadable(): void
    {
        $lock = new LockFile($this->tempDir);

        $path = $lock->getPath();

        file_put_contents(
            $path,
            '{"providers":{},"files":{}}',
        );

        $this->restrictFileAccess($path, 0o000);

        Expect::exception(RuntimeException::class)
            ->withMessage(
                Message::FILESYSTEM_FAILED->getMessage(
                    Message::LOCK_UNREADABLE->getMessage($path),
                    PhpMessageHelper::warning(
                        'file_get_contents',
                        $path,
                        'Failed to open stream: Permission denied',
                    ),
                ),
            );

        $lock->read();
    }

    public function throwRuntimeExceptionWhenRenameFails(): void
    {
        $lock = new LockFile($this->tempDir);

        $path = $lock->getPath();

        // A non-empty directory at the lock path makes the rename of the temporary file fail.
        mkdir("{$path}/entry", 0o777, true);

        $message = null;

        try {
            $lock->write(
                [
                    'providers' => ['p/a' => ['version' => '1.0.0']],
                    'files' => [],
                ],
            );
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        Assert::same(
            preg_match(
                '/^' . preg_quote(Message::LOCK_UNWRITABLE->getMessage($path) . ' Reason: rename(', '/')
                . '.+\.$/',
                (string) $message,
            ),
            1,
            "Failed 'rename()' must surface with the lock path and its reason.",
        );
        Assert::same(
            glob("{$path}*"),
            [$path],
            'No temporary file may remain after a failed rename.',
        );
    }

    public function throwRuntimeExceptionWhenWritingTemporaryFileFails(): void
    {
        $lock = new LockFile("{$this->tempDir}/missing");

        Expect::exception(RuntimeException::class)
            ->withMessageMatchingRegex(
                '/^' . preg_quote(
                    Message::LOCK_UNWRITABLE->getMessage($lock->getPath()) . ' Reason: file_put_contents(',
                    '/',
                )
                . '.*\): Failed to open stream: No such file or directory\.$/',
            );

        $lock->write(['providers' => ['p/a' => ['version' => '1.0.0']], 'files' => []]);
    }

    /**
     * Ensures an entry written under a spelling with redundant segments lands on the canonical destination and keeps
     * the unknown keys read for it.
     */
    public function writeAddressesEntriesByCanonicalDestination(): void
    {
        $lock = new LockFile($this->tempDir);

        file_put_contents(
            $lock->getPath(),
            <<<JSON
            {
                "providers": {},
                "files": {
                    "./a.txt": {"provider": "p/a", "future": 1}
                }
            }
            JSON,
        );

        $lock->read();
        $lock->write(
            [
                'providers' => [],
                'files' => ['./a.txt' => ['provider' => 'p/b']],
            ],
        );

        Assert::same(
            $lock->read()['files'],
            ['a.txt' => ['provider' => 'p/b', 'future' => 1]],
            'The entry must be written under the canonical destination with its unknown key.',
        );
    }

    /**
     * Ensures a write that would record nothing deletes the lock, or writes none, and that the record it took away does
     * not come back with a later write.
     */
    public function writeDeletesALockThatWouldRecordNothing(): void
    {
        $lock = new LockFile($this->tempDir);

        $lock->write(
            [
                'providers' => ['p/a' => ['version' => '1.0.0']],
                'files' => [],
                'composer' => (object) ['entries' => []],
            ],
        );

        $written = $lock->exists();

        $lock->write(['providers' => [], 'files' => [], 'composer' => null]);

        $deleted = $lock->exists();

        $lock->write(['providers' => [], 'files' => []]);

        $absent = $lock->exists();

        $lock->write(['providers' => ['p/a' => ['version' => '1.0.0']], 'files' => []]);

        Assert::same(
            [$written, $deleted, $absent, (string) file_get_contents($lock->getPath())],
            [
                true,
                false,
                false,
                "{\n    \"providers\": {\n        \"p/a\": {\n            \"version\": \"1.0.0\"\n        }\n    },\n"
                . "    \"files\": {}\n}\n",
            ],
            'An empty lock must go, none may be written, and the record taken away must stay away.',
        );
    }

    public function writeEncodesEmptyMapsAsObjects(): void
    {
        $lock = new LockFile($this->tempDir);

        $lock->write(
            [
                'providers' => [],
                'files' => [],
                'note' => 'kept',
            ],
        );

        FileAssert::contentSame(
            $lock->getPath(),
            <<<JSON
            {
                "providers": {},
                "files": {},
                "note": "kept"
            }

            JSON,
            "Empty maps must be '{}' and the file must end with one newline.",
        );
    }

    public function writeKeepsExtraTopLevelKeysAndNonArrayMapsAsGiven(): void
    {
        $lock = new LockFile($this->tempDir);

        $lock->write(
            [
                'providers' => 'not-a-map',
                'files' => [],
                'version' => 2,
            ],
        );

        FileAssert::contentSame(
            $lock->getPath(),
            <<<JSON
            {
                "providers": "not-a-map",
                "files": {},
                "version": 2
            }

            JSON,
            'Extra key must follow the maps and a value that is not an array must be written unchanged.',
        );
    }

    public function writePreservesUnknownEntryKeysOfRewrittenEntries(): void
    {
        $lock = new LockFile($this->tempDir);

        file_put_contents(
            $lock->getPath(),
            <<<JSON
            {
                "providers": {},
                "files": {
                    "a.txt": {
                        "hash": "sha256:old",
                        "provider": "p/a",
                        "source": "a.txt",
                        "mode": "replace",
                        "ejected": true,
                        "future": [1]
                    },
                    "b.txt": {
                        "hash": "sha256:b",
                        "provider": "p/a",
                        "source": "b.txt",
                        "mode": "replace",
                        "other": true
                    }
                }
            }
            JSON,
        );

        $lock->read();
        $lock->write(
            [
                'providers' => [],
                'files' => [
                    'a.txt' => [
                        'hash' => 'sha256:new',
                        'provider' => 'p/a',
                        'source' => 'a.txt',
                        'mode' => 'replace',
                        'stub-hash' => 'sha256:stub',
                        'adopted' => true,
                    ],
                ],
            ],
        );

        Assert::same(
            $lock->read()['files'],
            [
                'a.txt' => [
                    'hash' => 'sha256:new',
                    'provider' => 'p/a',
                    'source' => 'a.txt',
                    'mode' => 'replace',
                    'stub-hash' => 'sha256:stub',
                    'adopted' => true,
                    'future' => [1],
                ],
            ],
            'Only unknown entry keys may survive the rewrite.',
        );
    }

    #[DataSet([true], 'after read')]
    #[DataSet([false], 'without prior read')]
    public function writePreservesUnknownTopLevelKeys(bool $readFirst): void
    {
        $lock = new LockFile($this->tempDir);

        file_put_contents(
            $lock->getPath(),
            <<<JSON
            {
                "version": 2,
                "providers": {},
                "files": {},
                "ejected": ["a.txt"]
            }
            JSON,
        );

        $lock->write($readFirst ? $lock->read() : ['providers' => [], 'files' => []]);

        FileAssert::contentSame(
            $lock->getPath(),
            <<<JSON
            {
                "providers": {},
                "files": {},
                "version": 2,
                "ejected": [
                    "a.txt"
                ]
            }

            JSON,
            'Unknown top-level keys must survive a rewrite.',
        );
    }

    public function writeSortsKeysInByteOrder(): void
    {
        $entry = [
            'hash' => 'h',
            'provider' => 'p/b',
            'source' => 's',
            'mode' => 'replace',
        ];

        $lock = new LockFile($this->tempDir);

        $lock->write(
            [
                'providers' => [
                    'p/b' => [
                        'version' => '1.0.0',
                        'path' => 'vendor/p/b',
                    ],
                    'p/a' => [
                        'version' => '2.0.0',
                        'path' => 'vendor/p/a',
                    ],
                ],
                'files' => [
                    'b.txt' => $entry,
                    'B.txt' => $entry,
                    '.a' => $entry,
                    '10' => $entry,
                    '9' => $entry,
                ],
            ],
        );

        FileAssert::contentSame(
            $lock->getPath(),
            <<<JSON
            {
                "providers": {
                    "p/a": {
                        "version": "2.0.0",
                        "path": "vendor/p/a"
                    },
                    "p/b": {
                        "version": "1.0.0",
                        "path": "vendor/p/b"
                    }
                },
                "files": {
                    ".a": {
                        "hash": "h",
                        "provider": "p/b",
                        "source": "s",
                        "mode": "replace"
                    },
                    "10": {
                        "hash": "h",
                        "provider": "p/b",
                        "source": "s",
                        "mode": "replace"
                    },
                    "9": {
                        "hash": "h",
                        "provider": "p/b",
                        "source": "s",
                        "mode": "replace"
                    },
                    "B.txt": {
                        "hash": "h",
                        "provider": "p/b",
                        "source": "s",
                        "mode": "replace"
                    },
                    "b.txt": {
                        "hash": "h",
                        "provider": "p/b",
                        "source": "s",
                        "mode": "replace"
                    }
                }
            }

            JSON,
            'Keys must be sorted in byte order, independent of insertion order.',
        );
    }
}
