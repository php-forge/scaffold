<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Tests\Services\LayerInheritanceSyncTest;

/**
 * Data provider for {@see LayerInheritanceSyncTest} test cases.
 *
 * Provides selections of layers that inherit a mode, and the `add` and `remove` calls that change them.
 */
final class LayerInheritanceSyncProvider
{
    /**
     * @return iterable<string, array{list<string>, list<string>, string, string, string}>
     */
    public static function inheritedModes(): iterable
    {
        yield 'inherited replace' => [
            [
                'p/base',
                'p/child',
            ],
            [
                'e',
                'f',
            ],
            'e',
            'f',
            'LICENSE',
        ];
        yield 'inherited replace of three layers' => [
            [
                'p/base',
                'p/child',
            ],
            [
                'e',
                'f',
                'r',
            ],
            'e',
            'f',
            'LICENSE',
        ];
        yield 'inherited preserve' => [
            [
                'p/base',
                'p/child',
            ],
            [
                'g',
                'h',
            ],
            'g',
            'h',
            'keep.txt',
        ];
        yield 'destination the extended provider does not ship' => [
            [
                'p/base',
                'p/child',
            ],
            [
                'i',
                'j',
            ],
            'i',
            'j',
            'only.txt',
        ];
    }

    /**
     * @return iterable<string, array{
     *   list<string>,
     *   array<string, string|list<string>>,
     *   string,
     *   string,
     *   list<string>,
     *   string,
     *   string,
     *   string,
     *   string,
     * }>
     */
    public static function refusedChanges(): iterable
    {
        yield 'add of a second layer' => [
            [
                'p/base',
                'p/child',
            ],
            ['p/child' => 'e'],
            'add',
            'p/child',
            ['f'],
            'p/child',
            'e',
            'f',
            'LICENSE',
        ];
        yield 'add to a provider that already fails' => [
            [
                'p/base',
                'p/child',
            ],
            ['p/child' => ['e', 'f']],
            'add',
            'p/child',
            ['a'],
            'p/child',
            'e',
            'f',
            'LICENSE',
        ];
        yield 'remove of the provider the layers inherit from' => [
            [
                'p/base',
                'p/solo',
            ],
            ['p/solo' => ['k', 'l']],
            'remove',
            'p/base',
            [],
            'p/solo',
            'k',
            'l',
            '.gitignore',
        ];
        yield 'remove of the layer that names the mode' => [
            ['p/solo'],
            [
                'p/solo' => [
                    'k',
                    'l',
                    'm',
                ],
            ],
            'remove',
            'p/solo',
            ['m'],
            'p/solo',
            'k',
            'l',
            '.gitignore',
        ];
    }

    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function stackedSelections(): iterable
    {
        yield 'two layers out of declaration order' => [
            [
                'b',
                'a',
            ],
            "/vendor/\n\n/a/\n\n/b/\n",
            "# b\n# a\n# base\n",
        ];
        yield 'three layers' => [
            [
                'a',
                'b',
                'c',
            ],
            "/vendor/\n\n/a/\n\n/b/\n\n/c/\n",
            "# c\n# b\n# a\n# base\n",
        ];
        yield 'next to a layer that names the mode' => [
            [
                'a',
                'd',
            ],
            "/vendor/\n\n/a/\n\n/d/\n",
            "# d\n# a\n# base\n",
        ];
    }
}
