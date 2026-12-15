<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Merge;

use Closure;

use function array_diff;
use function array_intersect;
use function array_map;
use function array_pop;
use function implode;
use function in_array;

/**
 * Provides the merge pipeline shared by the line-oriented strategies.
 *
 * @phpstan-type MergePlan array{insertAfter: array<int, list<string>>, blocks: list<list<string>>}
 */
abstract class AbstractLineMergeStrategy implements MergeStrategy
{
    /**
     * Returns what tells each line apart from the others, as the merge compares them.
     *
     * @param list<string> $lines Lines without terminators.
     *
     * @return array<int, string|null> Identity of each line keyed by its index; `null` for a blank line.
     */
    abstract protected function identify(array $lines): array;

    /**
     * Computes the insertions that make the consumer satisfy the provider.
     *
     * @param list<string> $provider Provider lines.
     * @param list<string> $consumer Consumer lines without terminators.
     *
     * @return MergePlan Lines to insert after a consumer line index (`-1` inserts at the top) and blocks to append at
     * the end; both empty when the consumer already satisfies the provider.
     */
    abstract protected function plan(array $provider, array $consumer): array;

    /**
     * Adds the provider entries missing from the consumer.
     *
     * @param string $provider Provider content whose missing entries are added.
     * @param string $consumer Consumer content; an empty string stands for an absent file.
     *
     * @return MergeResult Merged content and whether it differs from the consumer.
     */
    public function merge(string $provider, string $consumer): MergeResult
    {
        $providerLines = Lines::split(Lines::normalise($provider));

        if ($consumer === '') {
            return new MergeResult($provider, $provider !== '');
        }

        $segments = Lines::splitRaw($consumer);

        $plan = $this->plan(
            $providerLines,
            array_map(static fn(array $segment): string => $segment[0], $segments),
        );

        if ($plan['insertAfter'] === [] && $plan['blocks'] === []) {
            return new MergeResult($consumer, false);
        }

        $content = Lines::rebuild(
            $segments,
            $plan['insertAfter'],
            $plan['blocks'],
            Lines::detectEol($consumer),
            Lines::endsWithEol($consumer) || Lines::endsWithEol($provider),
        );

        return new MergeResult($content, $content !== $consumer);
    }

    /**
     * Takes out of the consumer the lines of the provider that no content in `$kept` holds, with the blank line that
     * separated a block of them from the lines around it.
     *
     * @param string $provider Provider content whose lines are taken out.
     * @param string $consumer Consumer content.
     * @param list<string> $kept Contents whose lines stay.
     *
     * @return string Consumer content without those lines; `$consumer` itself when it holds none of them.
     */
    public function remove(string $provider, string $consumer, array $kept): string
    {
        $staying = [];

        foreach ($kept as $content) {
            $staying = [
                ...$staying,
                ...$this->identify(Lines::split(Lines::normalise($content))),
            ];
        }

        $gone = array_diff($this->identify(Lines::split(Lines::normalise($provider))), $staying);

        $segments = Lines::splitRaw($consumer);

        $identities = $this->identify(array_map(static fn(array $segment): string => $segment[0], $segments));
        $removed = $this->settle($identities, array_intersect($identities, $gone));

        $output = [];
        $gap = false;
        // The start of the file reads as a blank line.
        $lastBlank = true;

        foreach ($segments as $index => [$text, $terminator]) {
            if (isset($removed[$index])) {
                $gap = true;

                continue;
            }

            $blank = ($identities[$index] ?? null) === null;

            // A removed block takes the blank line that separated it: the one below it when it opened the file or
            // followed a blank line.
            if ($gap && $blank && $lastBlank) {
                $gap = false;

                continue;
            }

            $gap = false;
            $lastBlank = $blank;
            $output[] = "{$text}{$terminator}";
        }

        // A removed block that closed the file takes the blank line above it.
        if ($gap && $lastBlank) {
            array_pop($output);
        }

        return implode('', $output);
    }

    /**
     * Returns the lines to take out without the comments of each block, between blank lines, that keeps a line of the
     * consumer, so a line that stays never loses its comment.
     *
     * @param array<int, string|null> $identities Identity of each consumer line, as {@see self::identify()} returns.
     * @param array<int, string|null> $removed Identity of each line to take out, keyed by index.
     * @param Closure(string): bool $isComment Whether an identity is the one of a comment line.
     *
     * @return array<int, string|null> Lines to take out, keyed by index.
     */
    protected static function keepComments(array $identities, array $removed, Closure $isComment): array
    {
        $block = null;
        $kept = [];

        foreach ($identities as $index => $identity) {
            $block = $identity === null ? $index : $block;

            if ($identity !== null && !isset($removed[$index]) && !$isComment($identity)) {
                $kept[] = $block;
            }
        }

        $block = null;

        foreach ($identities as $index => $identity) {
            $block = $identity === null ? $index : $block;

            if (isset($removed[$index]) && $isComment($removed[$index]) && in_array($block, $kept, true)) {
                unset($removed[$index]);
            }
        }

        return $removed;
    }

    /**
     * Returns the lines to take out once the strategy has looked at the whole document; by default the ones found.
     *
     * @param array<int, string|null> $identities Identity of each consumer line, as {@see self::identify()} returns.
     * @param array<int, string|null> $removed Identity of each line the provider alone holds, keyed by index.
     *
     * @return array<int, string|null> Lines to take out, keyed by index.
     */
    protected function settle(array $identities, array $removed): array
    {
        return $removed;
    }
}
