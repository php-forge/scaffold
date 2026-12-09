<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Tests\Manifest\ManifestLayerTest;

/**
 * Data provider for {@see ManifestLayerTest} test cases.
 *
 * Provides manifests with layers, the layer a project selects, and the manifest or the error that results.
 */
final class ManifestLayerProvider
{
    /**
     * @return iterable<string, array{array<mixed>, string|null, bool, string}>
     */
    public static function rejected(): iterable
    {
        $layer = ['copy' => ['css']];

        yield 'layers is a list' => [
            [
                'copy' => ['src'],
                'layers' => [$layer],
            ],
            null,
            false,
            'Manifest "layers" must be an object that maps a layer name to its manifest.',
        ];
        yield 'layers is a string' => [
            [
                'copy' => ['src'],
                'layers' => 'bootstrap',
            ],
            null,
            false,
            'Manifest "layers" must be an object that maps a layer name to its manifest.',
        ];
        yield 'layer is a string' => [
            ['layers' => ['bootstrap' => 'css']],
            'bootstrap',
            false,
            'Manifest layer "bootstrap" must be an object.',
        ];
        yield 'layer is a list' => [
            ['layers' => ['bootstrap' => ['css']]],
            'bootstrap',
            false,
            'Manifest layer "bootstrap" must be an object.',
        ];
        yield 'recommended is not a boolean' => [
            [
                'layers' => [
                    'bootstrap' => [
                        ...$layer,
                        'recommended' => 'yes',
                    ],
                ],
            ],
            'bootstrap',
            false,
            'Manifest layer "bootstrap" has a "recommended" that is not true or false.',
        ];
        yield 'recommended is null' => [
            [
                'layers' => [
                    'bootstrap' => [
                        ...$layer,
                        'recommended' => null,
                    ],
                ],
            ],
            'bootstrap',
            false,
            'Manifest layer "bootstrap" has a "recommended" that is not true or false.',
        ];
        yield 'more than one recommended layer' => [
            [
                'layers' => [
                    'bootstrap' => [
                        ...$layer,
                        'recommended' => true,
                    ],
                    'inertia' => [
                        ...$layer,
                        'recommended' => false,
                    ],
                    'plain' => [
                        ...$layer,
                        'recommended' => true,
                    ],
                ],
            ],
            'inertia',
            false,
            'Manifest "layers" recommends more than one layer (bootstrap, plain); a provider recommends at most one.',
        ];
        yield 'summary is not a string' => [
            [
                'layers' => [
                    'bootstrap' => [
                        ...$layer,
                        'summary' => 6,
                    ],
                ],
            ],
            'bootstrap',
            false,
            'Manifest layer "bootstrap" has a "summary" that is not a string.',
        ];
        yield 'tools is not a list' => [
            [
                'layers' => [
                    'bootstrap' => [
                        ...$layer,
                        'requires-tools' => ['node' => 'npm'],
                    ],
                ],
            ],
            'bootstrap',
            false,
            'Manifest layer "bootstrap" has a "requires-tools" that is not a list of executable names.',
        ];
        yield 'tools is a string' => [
            [
                'layers' => [
                    'bootstrap' => [
                        ...$layer,
                        'requires-tools' => 'npm',
                    ],
                ],
            ],
            'bootstrap',
            false,
            'Manifest layer "bootstrap" has a "requires-tools" that is not a list of executable names.',
        ];
        yield 'tool is not a string' => [
            [
                'layers' => [
                    'bootstrap' => [
                        ...$layer,
                        'requires-tools' => [
                            'npm',
                            8,
                        ],
                    ],
                ],
            ],
            'bootstrap',
            false,
            'Manifest layer "bootstrap" has a "requires-tools" that is not a list of executable names.',
        ];
        yield 'tool is empty' => [
            [
                'layers' => [
                    'bootstrap' => [
                        ...$layer,
                        'requires-tools' => [''],
                    ],
                ],
            ],
            'bootstrap',
            false,
            'Manifest layer "bootstrap" has a "requires-tools" that is not a list of executable names.',
        ];
        yield 'layer with an unknown key' => [
            [
                'layers' => [
                    'bootstrap' => [
                        ...$layer,
                        'layers' => [],
                    ],
                ],
            ],
            'bootstrap',
            false,
            'Manifest contains unknown key "layers". Allowed keys: composer, copy, exclude, extends, merge, modes, remove.',
        ];
        yield 'layer that is not selected and does not validate' => [
            [
                'copy' => ['src'],
                'layers' => [
                    'bootstrap' => $layer,
                    'broken' => ['copy' => 'css'],
                ],
            ],
            'bootstrap',
            false,
            'Manifest is missing required key "copy" or it is not an array.',
        ];
        yield 'layer of an inline block with a consumer key of its own' => [
            [
                'allowed-packages' => ['p/a'],
                'layers' => [
                    'bootstrap' => [
                        ...$layer,
                        'auto' => false,
                        'not-a-key' => [],
                    ],
                ],
            ],
            'bootstrap',
            true,
            'Manifest contains unknown key "not-a-key". Allowed keys: allowed-packages, auto, composer, copy, exclude, '
            . 'extends, ignore, layer, manifest, merge, modes, remove.',
        ];
        yield 'selected layer that does not exist' => [
            [
                'layers' => [
                    'apache' => $layer,
                    'nginx' => $layer,
                ],
            ],
            'tailwind',
            false,
            'The provider has no layer "tailwind". Available layers: apache, nginx.',
        ];
        yield 'layer selected of a provider without layers' => [
            ['copy' => ['src']],
            'bootstrap',
            false,
            'The project selects the layer "bootstrap" of a provider that declares no layers.',
        ];
        yield 'layer selected of a provider with an empty layers object' => [
            [
                'copy' => ['src'],
                'layers' => [],
            ],
            'bootstrap',
            false,
            'The project selects the layer "bootstrap" of a provider that declares no layers.',
        ];
        yield 'no layer selected of a provider that ships only layers' => [
            [
                'layers' => [
                    'apache' => $layer,
                    'nginx' => $layer,
                ],
            ],
            null,
            false,
            'The provider ships its files through layers; select one of: apache, nginx.',
        ];
    }

    /**
     * @return iterable<string, array{array<mixed>, string|null, array<mixed>}>
     */
    public static function resolved(): iterable
    {
        $base = [
            'copy' => ['src'],
            'exclude' => ['src/tmp'],
            'extends' => ['p/core'],
            'remove' => ['old.txt'],
            'modes' => [
                'a.txt' => 'preserve',
                'b.txt' => 'replace',
            ],
            'merge' => ['.env' => 'ini'],
            'composer' => [
                'scripts' => ['build' => 'base'],
                'config' => ['sort-packages' => true],
            ],
        ];
        $layers = [
            'bootstrap' => [
                'summary' => 'Bootstrap 6 views.',
                'recommended' => true,
                'requires-tools' => ['npm'],
                'copy' => [
                    'css', [
                        'from' => 'stubs/gitignore',
                        'to' => '.gitignore',
                    ],
                ],
                'exclude' => ['css/tmp'],
                'extends' => ['p/other'],
                'remove' => ['plain.css'],
                'modes' => [
                    'b.txt' => 'preserve',
                    '.gitignore' => 'append',
                ],
                'merge' => ['.gitignore' => 'list'],
                'composer' => ['scripts' => ['serve' => 'layer']],
            ],
            'plain' => [
                'recommended' => false,
                'copy' => ['plain'],
            ],
        ];

        yield 'provider without layers' => [
            $base,
            null,
            $base,
        ];
        yield 'layers and none selected' => [
            [
                ...$base,
                'layers' => $layers,
            ],
            null,
            $base,
        ];
        yield 'empty layers object' => [
            [
                ...$base,
                'layers' => [],
            ],
            null,
            $base,
        ];
        yield 'layer laid over the provider' => [
            [
                ...$base,
                'layers' => $layers,
            ],
            'bootstrap',
            [
                'copy' => [
                    'src',
                    'css', [
                        'from' => 'stubs/gitignore',
                        'to' => '.gitignore',
                    ],
                ],
                'exclude' => [
                    'src/tmp',
                    'css/tmp',
                ],
                'extends' => [
                    'p/core',
                    'p/other',
                ],
                'remove' => [
                    'old.txt',
                    'plain.css',
                ],
                'modes' => [
                    'a.txt' => 'preserve',
                    'b.txt' => 'preserve',
                    '.gitignore' => 'append',
                ],
                'merge' => [
                    '.env' => 'ini',
                    '.gitignore' => 'list',
                ],
                'composer' => [
                    'scripts' => ['serve' => 'layer'],
                    'config' => ['sort-packages' => true],
                ],
            ],
        ];
        yield 'map entries named with digits keep their names' => [
            [
                'copy' => ['src'],
                'modes' => [
                    '123' => 'preserve',
                    '7' => 'replace',
                ],
                'layers' => [
                    'x' => [
                        'modes' => [
                            '123' => 'append',
                            '9' => 'preserve',
                        ],
                    ],
                ],
            ],
            'x',
            [
                'copy' => ['src'],
                'modes' => [
                    '123' => 'append',
                    '7' => 'replace',
                    '9' => 'preserve',
                ],
            ],
        ];
        yield 'layer of a provider that ships only layers' => [
            ['layers' => $layers],
            'plain',
            ['copy' => ['plain']],
        ];
        yield 'consumer keys of an inline block are kept' => [
            [
                'allowed-packages' => ['p/a'],
                'layer' => ['p/a' => 'x'],
                'copy' => ['src'],
                'layers' => $layers,
            ],
            'plain',
            [
                'allowed-packages' => ['p/a'],
                'layer' => ['p/a' => 'x'],
                'copy' => [
                    'src',
                    'plain',
                ],
            ],
        ];
    }
}
