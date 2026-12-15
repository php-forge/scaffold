<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Manifest;

use PHPForge\Scaffold\Manifest\{ManifestSchema, ProviderLayers};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * Unit tests for {@see ProviderLayers} as {@see ManifestSchema} reads it from the layers of a provider.
 */
#[Test]
#[Covers(ManifestSchema::class)]
#[Covers(ProviderLayers::class)]
final class ProviderLayersTest
{
    /**
     * Ensures the group of each layer, the groups each one requires, and whether the provider ships files only through
     * its layers are read from the manifest, in declaration order.
     */
    public function layersAreReadWithTheirGroupsAndRequirements(): void
    {
        $schema = new ManifestSchema();

        $layers = [
            'vscode' => [
                'group' => 'ide',
                'requires-groups' => ['runtime'],
                'copy' => ['vscode'],
            ],
            '8' => [
                'group' => 'runtime',
                'requires-groups' => [],
                'copy' => ['eight'],
            ],
            'plain' => ['copy' => ['plain']],
        ];

        $only = $schema->layers(['layers' => $layers]);
        $own = $schema->layers(
            [
                'copy' => ['src'],
                'layers' => $layers,
            ],
        );
        $none = $schema->layers([]);

        Assert::same(
            [
                $only->groups,
                $only->requires,
                $only->required,
                $own->required,
                $none->groups,
                $none->required,
            ],
            [
                [
                    'vscode' => 'ide',
                    8 => 'runtime',
                    'plain' => '',
                ],
                ['vscode' => ['runtime']],
                true,
                false,
                [],
                false,
            ],
            'Groups, requirements and whether a layer is needed must match the manifest.',
        );
    }

    /**
     * Ensures the members of a group and the order of a selection follow the declaration order of the layers, with
     * layer names made of digits kept as strings.
     */
    public function membersAndOrderFollowTheDeclarationOrder(): void
    {
        $layers = new ProviderLayers(
            [
                'vscode' => 'ide',
                8 => 'runtime',
                'nginx' => 'runtime',
                'plain' => '',
            ],
        );

        Assert::same(
            [
                $layers->group('vscode'),
                $layers->group('8'),
                $layers->group('plain'),
                $layers->group('tailwind'),
                $layers->members('runtime'),
                $layers->members(''),
                $layers->members('debug'),
                $layers->order(
                    [
                        'nginx',
                        'tailwind',
                        '8',
                        'vscode',
                        'nginx',
                        'tailwind',
                    ],
                ),
                $layers->order([]),
            ],
            [
                'ide',
                'runtime',
                '',
                '',
                [
                    '8',
                    'nginx',
                ],
                ['plain'],
                [],
                [
                    'vscode',
                    '8',
                    'nginx',
                    'tailwind',
                ],
                [],
            ],
            'Groups, members and order must follow the declaration, with unknown layers last and each name once.',
        );
    }

    /**
     * Ensures a selection lays its layers in declaration order and keeps the `copy` list of each selected layer that
     * ships files of its own.
     */
    public function selectionKeepsTheCopyListOfEachLayerThatShipsFiles(): void
    {
        $selection = (new ManifestSchema())->select(
            [
                'copy' => ['src'],
                'layers' => [
                    'vscode' => [
                        'group' => 'ide',
                        'copy' => ['vscode'],
                    ],
                    'empty' => [
                        'group' => 'debug',
                        'copy' => [],
                    ],
                    'modes' => [
                        'group' => 'runtime',
                        'modes' => ['a.txt' => 'preserve'],
                    ],
                    'plain' => ['copy' => ['plain', 'more']],
                ],
            ],
            [
                'plain',
                'modes',
                'empty',
                'vscode',
            ],
        );

        Assert::same(
            $selection,
            [
                'manifest' => [
                    'copy' => [
                        'src',
                        'vscode',
                        'plain',
                        'more',
                    ],
                    'modes' => ['a.txt' => 'preserve'],
                ],
                'copies' => [
                    'vscode' => ['vscode'],
                    'plain' => ['plain', 'more'],
                ],
            ],
            'Manifest must hold every selected layer, and copies only the layers that ship files.',
        );
    }
}
