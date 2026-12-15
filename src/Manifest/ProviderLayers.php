<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Manifest;

use function in_array;

/**
 * Represents the layers a provider declares: the group of each one, the groups each one requires, and whether the
 * provider ships files only through them.
 */
final readonly class ProviderLayers
{
    /**
     * Creates the layers of a provider.
     *
     * @param array<array-key, string> $groups Group of each layer keyed by layer name, in declaration order; an empty
     * string for a layer that declares no group.
     * @param array<array-key, list<non-empty-string>> $requires Groups of which each layer needs a selected layer,
     * keyed by layer name; a layer that requires none is left out.
     * @param bool $required Whether the provider has no `copy` of its own, so a project that lists it selects a layer.
     */
    public function __construct(
        public array $groups = [],
        public array $requires = [],
        public bool $required = false,
    ) {}

    /**
     * Returns the group of a layer.
     *
     * @param string $layer Layer name.
     *
     * @return string Group name; an empty string for a layer without a group or one the provider does not declare.
     */
    public function group(string $layer): string
    {
        return $this->groups[$layer] ?? '';
    }

    /**
     * Returns the layers of a group in declaration order.
     *
     * @param string $group Group name; an empty string for the layers without a group.
     *
     * @return list<string> Layer names.
     */
    public function members(string $group): array
    {
        $members = [];

        foreach ($this->groups as $layer => $of) {
            if ($of === $group) {
                $members[] = (string) $layer;
            }
        }

        return $members;
    }

    /**
     * Returns layer names in the order the provider declares them, followed by the ones it does not declare in the
     * order given, each once.
     *
     * @param array<string> $layers Layer names in any order.
     *
     * @return list<string> Layer names in declaration order.
     */
    public function order(array $layers): array
    {
        $ordered = [];

        foreach ($this->groups as $layer => $_) {
            if (in_array((string) $layer, $layers, true)) {
                $ordered[] = (string) $layer;
            }
        }

        foreach ($layers as $layer) {
            if (!in_array($layer, $ordered, true)) {
                $ordered[] = $layer;
            }
        }

        return $ordered;
    }
}
