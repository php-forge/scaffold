<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold;

use PHPForge\Scaffold\Manifest\{FileMapping, FileMode};
use PHPForge\Scaffold\Merge\MergeStrategyKind;
use PHPForge\Scaffold\Scaffold\Lock\Hasher;
use PHPForge\Scaffold\Scaffold\Stub;
use PHPForge\Scaffold\Tests\Support\{InspectionProject, TempDirectoryTrait};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

use function array_map;
use function hash;

/**
 * Unit tests for {@see Stub} reading the stubs of a mapping and of the mappings it stacks on.
 */
#[Test]
#[Covers(Stub::class)]
final class StubTest
{
    use TempDirectoryTrait;

    /**
     * Ensures `append` merges every stub into the destination content, the stacked ones first, with the strategy of
     * the mapping or the default of the destination name, and that content lacking nothing is returned as it is.
     */
    public function appendMergesEveryStubInOrder(): void
    {
        (new InspectionProject($this->tempDir))
            ->stub('p/base', 'list.txt', "# base\nvendor\n")
            ->stub('p/mid', 'list.txt', "# mid\nnode_modules\n")
            ->stub('p/top', 'list.txt', "# top\nvendor\ndist\n");

        $mapping = $this->mapping('p/top', FileMode::Append, ['p/base', 'p/mid'], MergeStrategyKind::ListFile);

        $composed = "# base\nvendor\n\n# mid\nnode_modules\n\n# top\ndist\n";

        Assert::same(
            [
                Stub::append($mapping, null),
                Stub::append($mapping, "mine\nvendor\n"),
                Stub::append($mapping, $composed),
                Stub::append($this->mapping('p/top', FileMode::Append, ['p/base', 'p/mid']), "mine\nvendor\n"),
            ],
            [
                $composed,
                "mine\nvendor\n\n# mid\nnode_modules\n\n# top\ndist\n",
                $composed,
                "mine\nvendor\n\n# base\n\n# mid\nnode_modules\n\n# top\ndist\n",
            ],
            'Every stub must be merged in stack order with the strategy of the mapping.',
        );
    }

    /**
     * Ensures a mapping without a stack is hashed as its stub, and a stacked one as one hash over every stub hash in
     * stack order.
     */
    public function hashCoversEveryStubOfAStackedMapping(): void
    {
        (new InspectionProject($this->tempDir))
            ->stub('p/base', 'list.txt', "base\n")
            ->stub('p/top', 'list.txt', "top\n");

        $base = Hasher::hash("{$this->tempDir}/vendor/p/base/stubs/list.txt");
        $top = Hasher::hash("{$this->tempDir}/vendor/p/top/stubs/list.txt");

        $stacked = $this->mapping('p/top', FileMode::Append, ['p/base']);

        Assert::same(
            [
                Stub::hash($this->mapping('p/top', FileMode::Append, [])),
                Stub::hash($stacked),
                array_map(static fn(FileMapping $part): string => $part->providerName, Stub::parts($stacked)),
            ],
            [$top, 'sha256:' . hash('sha256', "{$base}\n{$top}"), ['p/base', 'p/top']],
            'A stacked mapping must hash every stub and list its parts with itself last.',
        );
    }

    /**
     * Ensures `prepend` puts every block above the content, the block of the last provider on top, and adds only the
     * blocks the content lacks.
     */
    public function prependPutsEveryMissingBlockOnTop(): void
    {
        (new InspectionProject($this->tempDir))
            ->stub('p/base', 'list.txt', "# base\n")
            ->stub('p/top', 'list.txt', "# top\n");

        $mapping = $this->mapping('p/top', FileMode::Prepend, ['p/base']);

        Assert::same(
            [
                Stub::prepend($mapping, null),
                Stub::prepend($mapping, "body\n"),
                Stub::prepend($mapping, "# base\nbody\n"),
                Stub::prepend($mapping, "# top\n# base\nbody\n"),
                Stub::prepend($this->mapping('p/top', FileMode::Prepend, []), ''),
            ],
            ["# top\n# base\n", "# top\n# base\nbody\n", "# top\n# base\nbody\n", "# top\n# base\nbody\n", "# top\n"],
            'Each missing block must be prepended, the last provider on top.',
        );
    }

    /**
     * Returns the mapping of `list.txt` for `$provider`, stacked on the mappings of `$stack`.
     *
     * @param list<string> $stack Providers the mapping stacks on, in the order they are applied.
     */
    private function mapping(
        string $provider,
        FileMode $mode,
        array $stack,
        MergeStrategyKind|null $strategy = null,
    ): FileMapping {
        $parts = [];

        foreach ($stack as $name) {
            $parts[] = new FileMapping('list.txt', 'stubs/list.txt', $mode, $name, "{$this->tempDir}/vendor/{$name}");
        }

        return new FileMapping(
            'list.txt',
            'stubs/list.txt',
            $mode,
            $provider,
            "{$this->tempDir}/vendor/{$provider}",
            $strategy,
            true,
            $parts,
        );
    }
}
