<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Merge;

/**
 * Merges provider content into consumer content without removing, reordering or overriding consumer content.
 */
interface MergeStrategy
{
    /**
     * Adds the provider entries missing from the consumer.
     *
     * @param string $provider Provider content whose missing entries are added.
     * @param string $consumer Consumer content; an empty string stands for an absent file.
     *
     * @return MergeResult Merged content and whether it differs from the consumer.
     */
    public function merge(string $provider, string $consumer): MergeResult;

    /**
     * Takes out of the consumer the entries of the provider that no content in `$kept` holds, as this strategy tells
     * one entry from another; the consumer keeps every other entry and its own changes.
     *
     * @param string $provider Provider content whose entries are taken out.
     * @param string $consumer Consumer content.
     * @param list<string> $kept Contents whose entries stay.
     *
     * @return string Consumer content without those entries; `$consumer` itself when it holds none of them.
     */
    public function remove(string $provider, string $consumer, array $kept): string;
}
