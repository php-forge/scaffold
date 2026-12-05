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
     * Ensures a mapping without a stack is hashed as its stub, byte for byte, and a stacked one as the content its
     * stubs leave in an empty destination, in the order of its mode.
     */
    public function hashOfAStackedMappingIsTheHashOfWhatItsStubsLeave(): void
    {
        (new InspectionProject($this->tempDir))
            ->stub('p/base', 'list.txt', "base\n")
            ->stub('p/top', 'list.txt', "top\ntop\n")
            ->stub('p/top', 'data.json', '{not json');

        $stacked = $this->mapping('p/top', FileMode::Append, ['p/base']);

        // A single stub is hashed as a file: no merge strategy reads it, so its content does not have to be valid.
        $json = new FileMapping('data.json', 'stubs/data.json', FileMode::Append, 'p/top', "{$this->tempDir}/vendor/p/top");

        Assert::same(
            [
                Stub::hash($this->mapping('p/top', FileMode::Append, [])),
                Stub::hash($json),
                Stub::hash($stacked),
                Stub::hash($this->mapping('p/top', FileMode::Prepend, ['p/base'])),
                array_map(static fn(FileMapping $part): string => $part->providerName, Stub::parts($stacked)),
            ],
            [
                Hasher::hash("{$this->tempDir}/vendor/p/top/stubs/list.txt"),
                'sha256:' . hash('sha256', '{not json'),
                'sha256:' . hash('sha256', "base\n\ntop\n"),
                'sha256:' . hash('sha256', "top\ntop\nbase\n"),
                ['p/base', 'p/top'],
            ],
            'A stacked mapping must record the hash of the content its stubs alone produce.',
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
