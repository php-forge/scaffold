<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Merge;

use function array_flip;
use function array_map;
use function rtrim;
use function trim;

/**
 * Merges plain text by appending the non-blank provider lines the consumer lacks, compared after right-trim.
 *
 * @phpstan-import-type MergePlan from AbstractLineMergeStrategy
 */
final class TextMergeStrategy extends AbstractLineMergeStrategy
{
    /**
     * Identifies a line by its text without trailing whitespace, as the merge compares lines.
     *
     * @param list<string> $lines Lines without terminators.
     *
     * @return array<int, string|null> Text of each line; `null` for a blank line.
     */
    protected function identify(array $lines): array
    {
        return array_map(
            static fn(string $line): string|null => trim($line) === '' ? null : rtrim($line),
            $lines,
        );
    }

    /**
     * Plans one block, appended at the end, with the missing provider lines in provider order.
     *
     * @param list<string> $provider Provider lines.
     * @param list<string> $consumer Consumer lines without terminators.
     *
     * @return MergePlan No insertions, and one block of missing lines, or no block when the consumer has them all.
     */
    protected function plan(array $provider, array $consumer): array
    {
        $present = array_flip(array_map(rtrim(...), $consumer));

        $missing = [];

        foreach ($provider as $line) {
            $line = rtrim($line);

            if ($line === '' || isset($present[$line])) {
                continue;
            }

            $present[$line] = $line;
            $missing[] = $line;
        }

        return [
            'insertAfter' => [],
            'blocks' => $missing === [] ? [] : [$missing],
        ];
    }
}
