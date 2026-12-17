<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

/**
 * Data provider for {@see \PHPForge\Scaffold\Manifest\ManifestSchema} and
 * {@see \PHPForge\Scaffold\Exception\LayerSelectionException} test cases.
 */
final class ManifestLayerProvider
{
    /**
     * @return iterable<string, array{array<mixed>, list<string>, array<string, string>, array<string, string>}>
     */
    public static function composed(): iterable
    {
        yield 'second spelling of a pattern in a later layer' => [
            [
                'copy' => ['src'],
                'layers' => [
                    'x' => [
                        'group' => 'one',
                        'modes' => ['./stub.txt' => 'append'],
                        'merge' => ['./a.json' => 'json'],
                    ],
                    'y' => [
                        'group' => 'two',
                        'modes' => [
                            'stub.txt' => 'append',
                            './stub.txt' => 'preserve',
                            'c.txt' => 'prepend',
                        ],
                        'merge' => [
                            'a.json' => 'json',
                            './a.json' => 'text',
                        ],
                    ],
                ],
            ],
            [
                'x',
                'y',
            ],
            [
                'stub.txt' => 'append',
                'c.txt' => 'prepend',
            ],
            ['a.json' => 'json'],
        ];
        yield 'layer that spells the pattern of the provider otherwise' => [
            [
                'copy' => ['src'],
                'modes' => [
                    '*.txt' => 'preserve',
                    './a.txt' => 'preserve',
                    'b.txt' => 'replace',
                ],
                'merge' => ['./.env' => 'ini'],
                'layers' => [
                    'x' => [
                        'modes' => [
                            './*.txt' => 'append',
                            'a.txt' => 'prepend',
                        ],
                        'merge' => ['.env' => 'text'],
                    ],
                ],
            ],
            ['x'],
            [
                '*.txt' => 'append',
                'a.txt' => 'prepend',
                'b.txt' => 'replace',
            ],
            ['.env' => 'text'],
        ];
    }

    /**
     * @return iterable<string, array{array<mixed>, list<string>, bool, string}>
     */
    public static function rejected(): iterable
    {
        $layer = ['copy' => ['css']];

        yield 'layers is a list' => [
            [
                'copy' => ['src'],
                'layers' => [$layer],
            ],
            [],
            false,
            'Manifest "layers" must be an object that maps a layer name to its manifest.',
        ];
        yield 'layers is a string' => [
            [
                'copy' => ['src'],
                'layers' => 'bootstrap',
            ],
            [],
            false,
            'Manifest "layers" must be an object that maps a layer name to its manifest.',
        ];
        yield 'layer is a string' => [
            ['layers' => ['bootstrap' => 'css']],
            ['bootstrap'],
            false,
            'Manifest layer "bootstrap" must be an object.',
        ];
        yield 'layer is a list' => [
            ['layers' => ['bootstrap' => ['css']]],
            ['bootstrap'],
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
            ['bootstrap'],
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
            ['bootstrap'],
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
            ['inertia'],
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
            ['bootstrap'],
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
            ['bootstrap'],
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
            ['bootstrap'],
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
            ['bootstrap'],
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
            ['bootstrap'],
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
            ['bootstrap'],
            false,
            'Manifest layer "bootstrap" contains unknown key "layers". Allowed keys: composer, copy, exclude, extends, '
            . 'group, merge, modes, recommended, remove, requires-groups, requires-tools, summary.',
        ];
        yield 'layer that is not selected and does not validate' => [
            [
                'copy' => ['src'],
                'layers' => [
                    'bootstrap' => $layer,
                    'broken' => ['copy' => 'css'],
                ],
            ],
            ['bootstrap'],
            false,
            'Manifest is missing required key "copy" or it is not an array; a provider that ships its files only '
            . 'through "layers" may leave "copy" out.',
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
            ['bootstrap'],
            true,
            'Manifest layer "bootstrap" contains unknown key "auto". Allowed keys: composer, copy, exclude, extends, '
            . 'group, merge, modes, recommended, remove, requires-groups, requires-tools, summary.',
        ];
        yield 'selected layer that does not exist' => [
            [
                'layers' => [
                    'apache' => $layer,
                    'nginx' => $layer,
                ],
            ],
            ['tailwind'],
            false,
            'The provider has no layer "tailwind". Available layers: apache, nginx.',
        ];
        yield 'layer selected of a provider without layers' => [
            ['copy' => ['src']],
            ['bootstrap'],
            false,
            'The project selects the layer "bootstrap" of a provider that declares no layers.',
        ];
        yield 'layer selected of a provider with an empty layers object' => [
            [
                'copy' => ['src'],
                'layers' => [],
            ],
            ['bootstrap'],
            false,
            'The project selects the layer "bootstrap" of a provider that declares no layers.',
        ];
        $grouped = static fn(string $group, array $extra = []): array => [
            'group' => $group,
            'copy' => ['css'],
            ...$extra,
        ];
        $groups = [
            'vscode' => $grouped('ide', ['requires-groups' => ['runtime']]),
            'phpstorm' => $grouped('ide', ['requires-groups' => ['runtime']]),
            'nginx' => $grouped('runtime'),
            'apache' => $grouped('runtime'),
            'plain' => $layer,
            'bare' => $layer,
        ];

        yield 'group is not a string' => [
            ['layers' => ['nginx' => $grouped('runtime', ['group' => 5])]],
            [],
            false,
            'Manifest layer "nginx" has a "group" that is not a non-empty string.',
        ];
        yield 'group is empty' => [
            ['layers' => ['nginx' => $grouped('')]],
            [],
            false,
            'Manifest layer "nginx" has a "group" that is not a non-empty string.',
        ];
        yield 'group is null' => [
            ['layers' => ['nginx' => $grouped('runtime', ['group' => null])]],
            [],
            false,
            'Manifest layer "nginx" has a "group" that is not a non-empty string.',
        ];
        yield 'required groups is a string' => [
            ['layers' => ['vscode' => $grouped('ide', ['requires-groups' => 'runtime'])]],
            [],
            false,
            'Manifest layer "vscode" has a "requires-groups" that is not a list of group names.',
        ];
        yield 'required groups is not a list' => [
            ['layers' => ['vscode' => $grouped('ide', ['requires-groups' => ['a' => 'runtime']])]],
            [],
            false,
            'Manifest layer "vscode" has a "requires-groups" that is not a list of group names.',
        ];
        yield 'required group is empty' => [
            ['layers' => ['vscode' => $grouped('ide', ['requires-groups' => ['']])]],
            [],
            false,
            'Manifest layer "vscode" has a "requires-groups" that is not a list of group names.',
        ];
        yield 'required group is not a string' => [
            ['layers' => ['vscode' => $grouped('ide', ['requires-groups' => ['runtime', 7]])]],
            [],
            false,
            'Manifest layer "vscode" has a "requires-groups" that is not a list of group names.',
        ];
        yield 'required group of the layer itself' => [
            ['layers' => ['vscode' => $grouped('ide', ['requires-groups' => ['runtime', 'ide']])]],
            [],
            false,
            'Manifest layer "vscode" requires its own group "ide"; a layer can only require another group.',
        ];
        yield 'required group that no layer declares' => [
            [
                'layers' => [
                    'vscode' => $grouped('ide', ['requires-groups' => ['css', 'runtime']]),
                    'tailwind' => $grouped('css'),
                    'plain' => $layer,
                ],
            ],
            [],
            false,
            'Manifest layer "vscode" requires the group "runtime", which no layer declares.',
        ];
        yield 'more than one recommended layer of a group' => [
            [
                'layers' => [
                    'plain' => [
                        ...$layer,
                        'recommended' => true,
                    ],
                    'nginx' => $grouped('runtime', ['recommended' => true]),
                    'vscode' => $grouped('ide', ['recommended' => true]),
                    'apache' => $grouped('runtime', ['recommended' => true]),
                ],
            ],
            [],
            false,
            'Manifest "layers" recommends more than one layer of the group "runtime" (nginx, apache); a group '
            . 'recommends at most one.',
        ];
        yield 'more than one recommended layer without a group next to a group' => [
            [
                'layers' => [
                    'nginx' => $grouped('runtime', ['recommended' => true]),
                    'plain' => [
                        ...$layer,
                        'recommended' => true,
                    ],
                    'bare' => [
                        ...$layer,
                        'recommended' => true,
                    ],
                ],
            ],
            [],
            false,
            'Manifest "layers" recommends more than one layer (plain, bare); a provider recommends at most one.',
        ];
        yield 'two layers of one group, named in declaration order' => [
            ['layers' => $groups],
            [
                'apache',
                'nginx',
            ],
            false,
            'The project selects the layers "nginx" and "apache" of the group "runtime"; select at most one layer of '
            . 'a group.',
        ];
        yield 'two layers without a group' => [
            ['layers' => $groups],
            [
                'bare',
                'nginx',
                'plain',
            ],
            false,
            'The project selects the layers "plain" and "bare", which declare no group; select at most one layer '
            . 'without a group.',
        ];
        yield 'layer that requires a group the project takes no layer of' => [
            ['layers' => $groups],
            [
                'plain',
                'phpstorm',
            ],
            false,
            'The layer "phpstorm" requires a layer of the group "runtime"; select one of: nginx, apache.',
        ];
        yield 'two layers that give one pattern of modes different values in two spellings' => [
            [
                'copy' => ['src'],
                'modes' => ['.gitignore' => 'replace'],
                'layers' => [
                    'vscode' => $grouped('ide', ['modes' => ['.gitignore' => 'append']]),
                    'nginx' => $grouped('runtime', ['modes' => ['./.gitignore' => 'prepend']]),
                ],
            ],
            [
                'nginx',
                'vscode',
            ],
            false,
            'The layers "vscode" and "nginx" declare different values for the pattern ".gitignore" of "modes".',
        ];
        yield 'layer that gives one pattern of merge another value than two layers before it' => [
            [
                'layers' => [
                    'nginx' => $grouped(
                        'runtime',
                        [
                            'modes' => ['.env' => 'preserve'],
                            'merge' => ['.env' => 'ini'],
                        ],
                    ),
                    'vscode' => $grouped('ide', ['merge' => ['.env' => 'ini']]),
                    'xdebug' => $grouped('debug', ['merge' => ['.env' => 'text']]),
                ],
            ],
            [
                'xdebug',
                'vscode',
                'nginx',
            ],
            false,
            'The layers "nginx" and "xdebug" declare different values for the pattern ".env" of "merge".',
        ];
        yield 'unknown layer after a known one' => [
            ['layers' => $groups],
            [
                'nginx',
                'tailwind',
            ],
            false,
            'The provider has no layer "tailwind". Available layers: vscode, phpstorm, nginx, apache, plain, bare.',
        ];
        yield 'list selected of a provider without layers' => [
            ['copy' => ['src']],
            [
                'nginx',
                'vscode',
            ],
            false,
            'The project selects the layer "nginx" of a provider that declares no layers.',
        ];
        yield 'no layer selected of a provider that ships only layers' => [
            [
                'layers' => [
                    'apache' => $layer,
                    'nginx' => $layer,
                ],
            ],
            [],
            false,
            'The provider ships its files through layers; select one of: apache, nginx.',
        ];

        $extensions = [
            'yaml' => $grouped('extensions'),
            'soap' => $grouped('extensions'),
            'plain' => $layer,
        ];

        yield 'groups is a list' => [
            [
                'groups' => [['multiple' => true]],
                'layers' => $extensions,
            ],
            [],
            false,
            'Manifest "groups" must be an object that maps a group name to its settings.',
        ];
        yield 'groups is a string' => [
            [
                'groups' => 'extensions',
                'layers' => $extensions,
            ],
            [],
            false,
            'Manifest "groups" must be an object that maps a group name to its settings.',
        ];
        yield 'group settings are a string' => [
            [
                'groups' => ['extensions' => 'multiple'],
                'layers' => $extensions,
            ],
            [],
            false,
            'Manifest group "extensions" must be an object.',
        ];
        yield 'group settings are a list' => [
            [
                'groups' => ['extensions' => [true]],
                'layers' => $extensions,
            ],
            [],
            false,
            'Manifest group "extensions" must be an object.',
        ];
        yield 'group with an unknown key' => [
            [
                'groups' => [
                    'extensions' => [
                        'multiple' => true,
                        'recommended' => true,
                    ],
                ],
                'layers' => $extensions,
            ],
            [],
            false,
            'Manifest group "extensions" contains unknown key "recommended". Allowed keys: multiple, summary.',
        ];
        yield 'multiple is not a boolean' => [
            [
                'groups' => ['extensions' => ['multiple' => 'yes']],
                'layers' => $extensions,
            ],
            [],
            false,
            'Manifest group "extensions" has a "multiple" that is not true or false.',
        ];
        yield 'multiple is null' => [
            [
                'groups' => ['extensions' => ['multiple' => null]],
                'layers' => $extensions,
            ],
            [],
            false,
            'Manifest group "extensions" has a "multiple" that is not true or false.',
        ];
        yield 'group summary is not a string' => [
            [
                'groups' => ['extensions' => ['summary' => 5]],
                'layers' => $extensions,
            ],
            [],
            false,
            'Manifest group "extensions" has a "summary" that is not a non-empty string.',
        ];
        yield 'group summary is empty' => [
            [
                'groups' => ['extensions' => ['summary' => '']],
                'layers' => $extensions,
            ],
            [],
            false,
            'Manifest group "extensions" has a "summary" that is not a non-empty string.',
        ];
        yield 'group that no layer declares' => [
            [
                'groups' => ['extension' => ['multiple' => true]],
                'layers' => $extensions,
            ],
            [],
            false,
            'Manifest "groups" names the group "extension", which no layer declares.',
        ];
        yield 'group with an empty name beside a layer without a group' => [
            [
                'groups' => ['' => ['multiple' => true]],
                'layers' => $extensions,
            ],
            [],
            false,
            'Manifest "groups" names the group "", which no layer declares.',
        ];
        yield 'groups of a provider without layers' => [
            [
                'copy' => ['src'],
                'groups' => ['extensions' => []],
            ],
            [],
            false,
            'Manifest "groups" names the group "extensions", which no layer declares.',
        ];
        yield 'layer that declares groups' => [
            ['layers' => ['yaml' => $grouped('extensions', ['groups' => ['extensions' => ['multiple' => true]]])]],
            [],
            false,
            'Manifest layer "yaml" contains unknown key "groups". Allowed keys: composer, copy, exclude, extends, group, '
            . 'merge, modes, recommended, remove, requires-groups, requires-tools, summary.',
        ];
        yield 'two layers of a group whose multiple is false' => [
            [
                'groups' => [
                    'runtime' => [
                        'multiple' => false,
                        'summary' => 'Web server.',
                    ],
                ],
                'layers' => $groups,
            ],
            [
                'nginx',
                'apache',
            ],
            false,
            'The project selects the layers "nginx" and "apache" of the group "runtime"; select at most one layer of '
            . 'a group.',
        ];
        yield 'two layers of a group that declares only a summary' => [
            [
                'groups' => ['runtime' => ['summary' => 'Web server.']],
                'layers' => $groups,
            ],
            [
                'nginx',
                'apache',
            ],
            false,
            'The project selects the layers "nginx" and "apache" of the group "runtime"; select at most one layer of '
            . 'a group.',
        ];
        yield 'layer that requires a group that takes several, of which the project takes none' => [
            [
                'groups' => ['extensions' => ['multiple' => true]],
                'layers' => [
                    ...$extensions,
                    'tune' => $grouped('tuning', ['requires-groups' => ['extensions']]),
                ],
            ],
            ['tune'],
            false,
            'The layer "tune" requires a layer of the group "extensions"; select one of: yaml, soap.',
        ];
    }

    /**
     * @return iterable<string, array{array<mixed>, list<string>, array<mixed>}>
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
            [],
            $base,
        ];
        yield 'layers and none selected' => [
            [
                ...$base,
                'layers' => $layers,
            ],
            [],
            $base,
        ];
        yield 'empty layers object' => [
            [
                ...$base,
                'layers' => [],
            ],
            [],
            $base,
        ];
        yield 'layer laid over the provider' => [
            [
                ...$base,
                'layers' => $layers,
            ],
            ['bootstrap'],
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
                    'scripts' => [
                        'build' => 'base',
                        'serve' => 'layer',
                    ],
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
            ['x'],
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
            ['plain'],
            ['copy' => ['plain']],
        ];
        yield 'layers of several groups laid in declaration order' => [
            [
                ...$base,
                'layers' => [
                    'vscode' => [
                        'group' => 'ide',
                        'requires-groups' => ['runtime'],
                        'copy' => ['vscode'],
                        'modes' => ['b.txt' => 'append'],
                        'composer' => ['config' => ['ide' => 'vscode']],
                    ],
                    'phpstorm' => [
                        'group' => 'ide',
                        'copy' => ['phpstorm'],
                    ],
                    'nginx' => [
                        'group' => 'runtime',
                        'recommended' => true,
                        'copy' => ['nginx'],
                        'exclude' => ['nginx/tmp'],
                        'modes' => [
                            'b.txt' => 'append',
                            'c.txt' => 'prepend',
                        ],
                    ],
                    'xdebug' => [
                        'group' => 'debug',
                        'recommended' => true,
                        'requires-groups' => ['runtime'],
                        'composer' => ['scripts' => ['debug' => 'on']],
                    ],
                ],
            ],
            [
                'xdebug',
                'nginx',
                'vscode',
                'xdebug',
            ],
            [
                ...$base,
                'copy' => [
                    'src',
                    'vscode',
                    'nginx',
                ],
                'modes' => [
                    'a.txt' => 'preserve',
                    'b.txt' => 'append',
                    'c.txt' => 'prepend',
                ],
                'composer' => [
                    'scripts' => [
                        'build' => 'base',
                        'debug' => 'on',
                    ],
                    'config' => [
                        'sort-packages' => true,
                        'ide' => 'vscode',
                    ],
                ],
                'exclude' => [
                    'src/tmp',
                    'nginx/tmp',
                ],
            ],
        ];
        yield 'layers that give one pattern the same value replace the value of the provider' => [
            [
                'copy' => ['src'],
                'modes' => ['.gitignore' => 'replace'],
                'merge' => ['.env' => 'ini'],
                'layers' => [
                    'nginx' => [
                        'group' => 'runtime',
                        // Two spellings of one pattern in a layer are one entry, whose value is the first one declared.
                        'modes' => [
                            '.gitignore' => 'append',
                            './.gitignore' => 'prepend',
                        ],
                        'merge' => ['.env' => 'text'],
                    ],
                    'xdebug' => [
                        'group' => 'debug',
                        'modes' => ['./.gitignore' => 'append'],
                        'merge' => ['.env' => 'text'],
                    ],
                ],
            ],
            [
                'xdebug',
                'nginx',
            ],
            [
                'copy' => ['src'],
                'modes' => ['./.gitignore' => 'append'],
                'merge' => ['.env' => 'text'],
            ],
        ];
        yield 'layers named with digits keep their names' => [
            [
                'layers' => [
                    '8' => [
                        'group' => 'runtime',
                        'copy' => ['eight'],
                    ],
                    '9' => [
                        'group' => 'ide',
                        'requires-groups' => ['runtime'],
                        'copy' => ['nine'],
                    ],
                ],
            ],
            [
                '9',
                '8',
            ],
            [
                'copy' => [
                    'eight',
                    'nine',
                ],
            ],
        ];
        yield 'empty groups object' => [
            [
                ...$base,
                'groups' => [],
                'layers' => $layers,
            ],
            [],
            $base,
        ];
        yield 'several layers of a group that takes several, recommended and required by another layer' => [
            [
                'copy' => ['src'],
                'groups' => [
                    '8' => [
                        'multiple' => true,
                        'summary' => 'PHP extensions to add to the image.',
                    ],
                ],
                'layers' => [
                    'yaml' => [
                        'group' => '8',
                        'recommended' => true,
                        'copy' => ['yaml'],
                    ],
                    'soap' => [
                        'group' => '8',
                        'recommended' => true,
                        'copy' => ['soap'],
                    ],
                    'tune' => [
                        'group' => 'tuning',
                        'requires-groups' => ['8'],
                        'copy' => ['tune'],
                    ],
                ],
            ],
            [
                'tune',
                'soap',
                'yaml',
            ],
            [
                'copy' => [
                    'src',
                    'yaml',
                    'soap',
                    'tune',
                ],
            ],
        ];
        yield 'consumer keys of an inline block are kept' => [
            [
                'allowed-packages' => ['p/a'],
                'layer' => ['p/a' => 'x'],
                'copy' => ['src'],
                'layers' => $layers,
            ],
            ['plain'],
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
