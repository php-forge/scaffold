<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Manifest;

use function in_array;

/**
 * Represents the layers a provider declares, their groups, the groups they require and whether the provider needs one.
 */
final readonly class ProviderLayers
{
    /**
     * Creates the layers of a provider.
     *
     * @param array<array-key, string> $groups Group by layer name in declaration order, empty for no group.
     * @param array<array-key, list<non-empty-string>> $requires Groups each layer needs a selected layer of, by name.
     * @param bool $required Whether the provider has no `copy` of its own, so a project must select a layer.
     * @param list<string> $multiple Groups a project may select several layers of.
     */
    public function __construct(
        public array $groups = [],
        public array $requires = [],
        public bool $required = false,
        public array $multiple = [],
    ) {}

    /**
     * Returns the group of a layer.
     *
     * @param string $layer Layer name.
     *
     * @return string Group name, empty for a layer without a group or one the provider does not declare.
     */
    public function group(string $layer): string
    {
        return $this->groups[$layer] ?? '';
    }

    /**
     * Returns the layers of a group in declaration order.
     *
     * @param string $group Group name, empty for the layers without a group.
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
     * Returns layer names in declaration order, followed by the undeclared ones in the order given.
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
