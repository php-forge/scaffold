<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Tests\Services\ContributionRecordTest;

/**
 * Data provider for {@see ContributionRecordTest} test cases.
 */
final class ContributionRecordProvider
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function held(): iterable
    {
        yield 'unrecorded list items and equal values' => [
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["scripts", "a"], "value": "x", "providers": ["p/a"]},
                    {"path": ["scripts", "o"], "item": "x", "providers": ["p/a"]},
                    {"path": ["scripts", "b"], "item": "y", "providers": ["p/a"]},
                    {"path": ["scripts", "r"], "value": "rec", "providers": ["p/a"]},
                    {"path": ["scripts", "s"], "value": "other", "providers": ["p/a"]}
                ]
            }
            JSON,
            [
                'scripts.a',
                'scripts.s',
            ],
        ];
        yield 'nothing recorded' => [
            '{}',
            [
                'scripts.a',
                'scripts.b',
                'scripts.s',
                'scripts.r',
            ],
        ];
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function malformed(): iterable
    {
        $valid = '{"path": ["scripts", "a"], "item": "x", "providers": ["p/a"]}';

        yield 'record that is no object' => [
            '["created", "entries"]',
            null,
        ];
        yield 'created and entries that are no lists' => [
            '{"created": {"a": ["x"]}, "entries": {"a": ' . $valid . '}}',
            null,
        ];
        yield 'entry that is no object' => [
            '{"entries": [["scripts", "a"]]}',
            null,
        ];
        yield 'entry without path' => [
            '{"entries": [{"item": "x", "providers": ["p/a"]}]}',
            null,
        ];
        yield 'entry with an empty path' => [
            '{"entries": [{"path": [], "item": "x", "providers": ["p/a"]}]}',
            null,
        ];
        yield 'entry with a path of no strings' => [
            '{"entries": [{"path": ["scripts", 1], "item": "x", "providers": ["p/a"]}]}',
            null,
        ];
        yield 'entry with a path that is a string' => [
            '{"entries": [{"path": "scripts", "item": "x", "providers": ["p/a"]}]}',
            null,
        ];
        yield 'entry without providers' => [
            '{"entries": [{"path": ["scripts", "a"], "item": "x"}]}',
            null,
        ];
        yield 'entry with no provider' => [
            '{"entries": [{"path": ["scripts", "a"], "item": "x", "providers": []}]}',
            null,
        ];
        yield 'entry with a provider that is no string' => [
            '{"entries": [{"path": ["scripts", "a"], "item": "x", "providers": [true]}]}',
            null,
        ];
        yield 'entry with an item and a value' => [
            '{"entries": [{"path": ["scripts", "a"], "item": "x", "value": "x", "providers": ["p/a"]}]}',
            null,
        ];
        yield 'entry with neither an item nor a value' => [
            '{"entries": [{"path": ["scripts", "a"], "providers": ["p/a"]}]}',
            null,
        ];
        yield 'created paths that are empty, no list or hold no string' => [
            '{"created": [[], "scripts", ["scripts", 1], ["scripts"]], "entries": [' . $valid . ']}',
            '{"created": [["scripts"]], "entries": [' . $valid . ']}',
        ];
    }

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function recorded(): iterable
    {
        yield 'object written whole at a section the project lacks' => [
            '{"name": "acme/app"}',
            <<<JSON
            {
                "autoload": {
                    "psr-4": {"app/": "src/"},
                    "files": ["helpers.php"]
                }
            }
            JSON,
            <<<JSON
            {
                "created": [["autoload"], ["autoload", "psr-4"], ["autoload", "files"]],
                "entries": [
                    {"path": ["autoload", "psr-4", "app/"], "value": "src/", "providers": ["p/a"]},
                    {"path": ["autoload", "files"], "item": "helpers.php", "providers": ["p/a"]}
                ]
            }
            JSON,
        ];
        yield 'items the project lacks appended to its list, once each' => [
            '{"scripts": {"post-update-cmd": ["own", "@php shared.php"]}}',
            '{"scripts": {"post-update-cmd": ["@php shared.php", "@php new.php", "@php new.php"]}}',
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["scripts", "post-update-cmd"], "item": "@php new.php", "providers": ["p/a"]}
                ]
            }
            JSON,
        ];
        yield 'list written whole at a key the project lacks' => [
            '{"scripts": {"test": "phpunit"}}',
            '{"scripts": {"post-install-cmd": ["a", "a", "b"]}}',
            <<<JSON
            {
                "created": [["scripts", "post-install-cmd"]],
                "entries": [
                    {"path": ["scripts", "post-install-cmd"], "item": "a", "providers": ["p/a"]},
                    {"path": ["scripts", "post-install-cmd"], "item": "b", "providers": ["p/a"]}
                ]
            }
            JSON,
        ];
        yield 'values the project holds, of the same type or another' => [
            <<<JSON
            {
                "config": {
                    "sort-packages": false,
                    "list": ["x"],
                    "map": {"a": 1},
                    "scalar": "s",
                    "nothing": null
                }
            }
            JSON,
            <<<JSON
            {
                "config": {
                    "sort-packages": true,
                    "list": {"a": 1},
                    "map": ["x"],
                    "scalar": ["s"],
                    "nothing": 1
                }
            }
            JSON,
            null,
        ];
        yield 'empty containers, numeric keys and floats as written' => [
            '{"extra": {}}',
            <<<JSON
            {
                "extra": {
                    "tags": [],
                    "options": {},
                    "labels": {"0": "first"},
                    "count": 1.0
                }
            }
            JSON,
            <<<JSON
            {
                "created": [["extra", "labels"]],
                "entries": [
                    {"path": ["extra", "tags"], "value": [], "providers": ["p/a"]},
                    {"path": ["extra", "options"], "value": {}, "providers": ["p/a"]},
                    {"path": ["extra", "labels", "0"], "value": "first", "providers": ["p/a"]},
                    {"path": ["extra", "count"], "value": 1.0, "providers": ["p/a"]}
                ]
            }
            JSON,
        ];
        yield 'requirements of both sections' => [
            '{"require": {"php": ">=8.3"}}',
            <<<JSON
            {
                "require": {"php": ">=8.4", "x/a": "^1.0"},
                "require-dev": {"x/b": "^2.0"}
            }
            JSON,
            <<<JSON
            {
                "created": [["require-dev"]],
                "entries": [
                    {"path": ["require", "x/a"], "value": "^1.0", "providers": ["p/a"]},
                    {"path": ["require-dev", "x/b"], "value": "^2.0", "providers": ["p/a"]}
                ]
            }
            JSON,
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function roundTrips(): iterable
    {
        foreach (self::recorded() as $name => [$ours, $theirs]) {
            yield $name => [$ours, $theirs];
        }

        yield 'section and list the project had empty' => [
            '{"scripts": {"a": []}, "config": {}}',
            '{"scripts": {"a": ["x"], "b": ["y"]}, "config": {"c": true}}',
        ];
        yield 'object nested in a section the project had' => [
            '{"extra": {"keep": 1}}',
            '{"extra": {"tool": {"options": {"level": 5}}}}',
        ];
        yield 'section created at the top of the document' => [
            '{"name": "acme/app"}',
            '{"scripts": {"a": "b"}}',
        ];
    }

    /**
     * @return iterable<string, array{string, string, array<string, string|null>, string, list<string>, string|null}>
     */
    public static function takenBack(): iterable
    {
        yield 'entries of the package and of its layers, beside the layers of another provider' => [
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["scripts", "a"], "value": "1", "providers": ["p/a"]},
                    {"path": ["scripts", "b"], "value": "2", "providers": ["p/a#x"]},
                    {"path": ["scripts", "c"], "value": "3", "providers": ["p/a#x", "p/b#y"]},
                    {"path": ["scripts", "d"], "value": "4", "providers": ["p/ab"]},
                    {"path": ["scripts", "e"], "value": "5", "providers": ["p/a#y", "p/gone#z"]}
                ]
            }
            JSON,
            '{"scripts": {"a": "1", "b": "2", "c": "3", "d": "4", "e": "5"}}',
            ['p/b' => '{}'],
            '{"scripts": {"c": "3", "d": "4"}}',
            [],
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["scripts", "c"], "value": "3", "providers": ["p/b#y"]},
                    {"path": ["scripts", "d"], "value": "4", "providers": ["p/ab"]}
                ]
            }
            JSON,
        ];
        yield 'value the project changed is left and named' => [
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["require", "x/a"], "value": "^1.0", "providers": ["p/a"]},
                    {"path": ["scripts", "s"], "value": "cmd", "providers": ["p/a"]}
                ]
            }
            JSON,
            '{"require": {"x/a": "^2.0"}, "scripts": {"s": "cmd"}}',
            [],
            '{"require": {"x/a": "^2.0"}, "scripts": {}}',
            ['require.x/a'],
            null,
        ];
        yield 'what the project took out itself is not named' => [
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["scripts", "a"], "item": "x", "providers": ["p/a"]},
                    {"path": ["scripts", "b"], "item": "y", "providers": ["p/a"]},
                    {"path": ["extra", "gone", "v"], "value": 1, "providers": ["p/a"]},
                    {"path": ["config", "c"], "value": 2, "providers": ["p/a"]},
                    {"path": ["scripts", "gone"], "value": "cmd", "providers": ["p/a"]},
                    {"path": ["scripts", "d"], "item": "z", "providers": ["p/a"]}
                ]
            }
            JSON,
            '{"scripts": {"a": ["own"], "b": "y", "d": ["z", "z"]}, "extra": {"gone": 5}}',
            [],
            '{"scripts": {"a": ["own"], "b": "y", "d": []}, "extra": {"gone": 5}}',
            [],
            null,
        ];
        yield 'entry another allowed provider records stays for it' => [
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["scripts", "a"], "item": "x", "providers": ["p/b", "p/a", "p/c"]},
                    {"path": ["scripts", "a"], "item": "w", "providers": ["p/a", "p/gone"]}
                ]
            }
            JSON,
            '{"scripts": {"a": ["x", "w"]}}',
            [
                'p/c' => '{}',
                'p/b' => '{}',
            ],
            '{"scripts": {"a": ["x"]}}',
            [],
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["scripts", "a"], "item": "x", "providers": ["p/b", "p/c"]}
                ]
            }
            JSON,
        ];
        yield 'entry another provider contributes stays, recorded for the first one' => [
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["scripts", "a"], "item": "x", "providers": ["p/a"]},
                    {"path": ["require", "x/r"], "value": "^1.0", "providers": ["p/a"]},
                    {"path": ["config", "c"], "value": true, "providers": ["p/a"]},
                    {"path": ["scripts", "a"], "item": "y", "providers": ["p/a"]},
                    {"path": ["require-dev", "x/d"], "value": "^2.0", "providers": ["p/a"]},
                    {"path": ["config", "d"], "value": 1, "providers": ["p/a"]},
                    {"path": ["require", "x/gone"], "value": "^3.0", "providers": ["p/a"]}
                ]
            }
            JSON,
            <<<JSON
            {
                "scripts": {"a": ["x", "y"]},
                "require": {"x/r": "^1.0", "x/gone": "^3.0"},
                "require-dev": {"x/d": "^2.0"},
                "config": {"c": true, "d": 1}
            }
            JSON,
            [
                'p/none' => '{}',
                'p/b' => '{"scripts": {"a": ["x"]}, "require-dev": {"x/r": "^9.0"}, "config": {"c": false}}',
                'p/c' => '{"scripts": {"a": "y"}, "require": {"x/d": "^2.0"}, "extra": {"config": {"d": 1}}}',
                'p/d' => '{"scripts": {"a": ["x"]}}',
            ],
            <<<JSON
            {
                "scripts": {"a": ["x"]},
                "require": {"x/r": "^1.0"},
                "require-dev": {"x/d": "^2.0"},
                "config": {"c": true}
            }
            JSON,
            [],
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["scripts", "a"], "item": "x", "providers": ["p/b"]},
                    {"path": ["require", "x/r"], "value": "^1.0", "providers": ["p/b"]},
                    {"path": ["config", "c"], "value": true, "providers": ["p/b"]},
                    {"path": ["require-dev", "x/d"], "value": "^2.0", "providers": ["p/c"]}
                ]
            }
            JSON,
        ];
        yield 'nothing is taken back while another provider cannot be read' => [
            <<<JSON
            {
                "created": [["extra"]],
                "entries": [
                    {"path": ["scripts", "a"], "item": "x", "providers": ["p/a"]},
                    {"path": ["require", "x/r"], "value": "^1.0", "providers": ["p/a"]},
                    {"path": ["extra", "e"], "value": "v", "providers": ["p/a"]},
                    {"path": ["scripts", "a"], "item": "gone", "providers": ["p/a"]},
                    {"path": ["scripts", "a"], "item": "y", "providers": ["p/a"]}
                ]
            }
            JSON,
            '{"scripts": {"a": ["x", "y"]}, "require": {"x/r": "^2.0"}, "extra": {"e": "v"}}',
            [
                'p/broken' => null,
                'p/b' => '{"scripts": {"a": ["y"]}}',
            ],
            '{"scripts": {"a": ["x", "y"]}, "require": {"x/r": "^2.0"}, "extra": {"e": "v"}}',
            [
                'scripts.a',
                'require.x/r',
                'extra.e',
            ],
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["scripts", "a"], "item": "y", "providers": ["p/b"]}
                ]
            }
            JSON,
        ];
        yield 'containers the merge created go when taking back leaves them empty' => [
            <<<JSON
            {
                "created": [
                    ["scripts"],
                    ["scripts", "a"],
                    ["extra", "tool"],
                    ["extra", "tool", "options"],
                    ["config", "kept"]
                ],
                "entries": [
                    {"path": ["scripts", "a"], "item": "x", "providers": ["p/a"]},
                    {"path": ["extra", "tool", "options", "level"], "value": 1, "providers": ["p/a"]},
                    {"path": ["config", "kept", "flag"], "value": true, "providers": ["p/a"]},
                    {"path": ["config", "kept", "other"], "value": "o", "providers": ["p/b"]}
                ]
            }
            JSON,
            <<<JSON
            {
                "scripts": {"a": ["x"]},
                "extra": {"keep": 1, "tool": {"options": {"level": 1}}},
                "config": {"kept": {"flag": true, "other": "o"}}
            }
            JSON,
            [
                'p/b' => '{}',
            ],
            '{"extra": {"keep": 1}, "config": {"kept": {"other": "o"}}}',
            [],
            <<<JSON
            {
                "created": [["config", "kept"]],
                "entries": [
                    {"path": ["config", "kept", "other"], "value": "o", "providers": ["p/b"]}
                ]
            }
            JSON,
        ];
        yield 'containers the project had stay empty' => [
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["scripts", "a"], "item": "x", "providers": ["p/a"]},
                    {"path": ["extra", "v"], "value": 1, "providers": ["p/a"]}
                ]
            }
            JSON,
            '{"scripts": {"a": ["x"]}, "extra": {"v": 1}}',
            [],
            '{"scripts": {"a": []}, "extra": {}}',
            [],
            null,
        ];
        yield 'entries of other providers stay as they are' => [
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["scripts", "a"], "item": "x", "providers": ["p/b"]},
                    {"path": ["scripts", "a"], "item": "y", "providers": ["p/a"]},
                    {"path": ["scripts", "a"], "item": "z", "providers": ["p/c"]}
                ]
            }
            JSON,
            '{"scripts": {"a": ["x", "y", "z"]}}',
            [
                'p/b' => '{}',
                'p/c' => '{}',
            ],
            '{"scripts": {"a": ["x", "z"]}}',
            [],
            <<<JSON
            {
                "created": [],
                "entries": [
                    {"path": ["scripts", "a"], "item": "x", "providers": ["p/b"]},
                    {"path": ["scripts", "a"], "item": "z", "providers": ["p/c"]}
                ]
            }
            JSON,
        ];
        yield 'container the project added inside a created one stays' => [
            <<<JSON
            {
                "created": [["extra", "tool"]],
                "entries": [
                    {"path": ["extra", "tool", "level"], "value": 1, "providers": ["p/b"]},
                    {"path": ["extra", "tool", "options", "flag"], "value": true, "providers": ["p/a"]}
                ]
            }
            JSON,
            '{"extra": {"tool": {"level": 1, "options": {"flag": true}}}}',
            [
                'p/b' => '{}',
            ],
            '{"extra": {"tool": {"level": 1, "options": {}}}}',
            [],
            <<<JSON
            {
                "created": [["extra", "tool"]],
                "entries": [
                    {"path": ["extra", "tool", "level"], "value": 1, "providers": ["p/b"]}
                ]
            }
            JSON,
        ];
    }

    /**
     * @return iterable<
     *   string,
     *   array{string, string, string, array<string, string|null>, string, list<string>, string|null},
     * >
     */
    public static function takenBackLayer(): iterable
    {
        $lock = <<<JSON
        {
            "created": [["extra"], ["scripts"]],
            "entries": [
                {"path": ["scripts", "s1"], "value": "a", "providers": ["p/a#x"]},
                {"path": ["scripts", "s2"], "value": "b", "providers": ["p/a#x", "p/a#y"]},
                {"path": ["scripts", "s3"], "value": "c", "providers": ["p/a"]},
                {"path": ["scripts", "s4"], "value": "d", "providers": ["p/a"]},
                {"path": ["scripts", "s5"], "value": "e", "providers": ["p/a"]},
                {"path": ["scripts", "s6"], "value": "f", "providers": ["p/a#x"]},
                {"path": ["scripts", "s7"], "value": "g", "providers": ["p/a#x"]},
                {"path": ["scripts", "s8"], "value": "h", "providers": ["p/a"]},
                {"path": ["scripts", "s9"], "value": "k", "providers": ["p/a#x"]},
                {"path": ["require", "x/r"], "value": "^1.0", "providers": ["p/a#x", "p/b"]},
                {"path": ["extra", "tool"], "value": 1, "providers": ["p/a#x"]}
            ]
        }
        JSON;
        $document = <<<JSON
        {
            "require": {"x/r": "^1.0"},
            "scripts": {
                "s1": "a", "s2": "b", "s3": "c", "s4": "d", "s5": "e", "s6": "f", "s7": "own", "s8": "mine", "s9": "k"
            },
            "extra": {"tool": 1}
        }
        JSON;
        $kept = '{"scripts": {"s4": "d", "s9": "k"}}';

        yield 'entries of the layer and of its provider' => [
            $lock,
            $document,
            $kept,
            [
                'p/b' => '{"scripts": {"s6": "f"}}',
            ],
            '{"require": {"x/r": "^1.0"}, "scripts": {"s2": "b", "s4": "d", "s6": "f", "s7": "own", "s8": "mine", '
            . '"s9": "k"}}',
            [
                'scripts.s7',
                'scripts.s8',
            ],
            <<<JSON
            {
                "created": [["scripts"]],
                "entries": [
                    {"path": ["scripts", "s2"], "value": "b", "providers": ["p/a#y"]},
                    {"path": ["scripts", "s4"], "value": "d", "providers": ["p/a"]},
                    {"path": ["scripts", "s6"], "value": "f", "providers": ["p/b"]},
                    {"path": ["scripts", "s9"], "value": "k", "providers": ["p/a"]},
                    {"path": ["require", "x/r"], "value": "^1.0", "providers": ["p/b"]}
                ]
            }
            JSON,
        ];
        yield 'contributions of a provider that cannot be read' => [
            $lock,
            $document,
            $kept,
            [
                'p/b' => null,
            ],
            $document,
            [
                'scripts.s1',
                'scripts.s3',
                'scripts.s5',
                'scripts.s6',
                'scripts.s7',
                'scripts.s8',
                'extra.tool',
            ],
            <<<JSON
            {
                "created": [["scripts"]],
                "entries": [
                    {"path": ["scripts", "s2"], "value": "b", "providers": ["p/a#y"]},
                    {"path": ["scripts", "s4"], "value": "d", "providers": ["p/a"]},
                    {"path": ["scripts", "s9"], "value": "k", "providers": ["p/a"]},
                    {"path": ["require", "x/r"], "value": "^1.0", "providers": ["p/b"]}
                ]
            }
            JSON,
        ];
    }
}
