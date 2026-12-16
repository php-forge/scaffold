<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold\Modes;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Manifest\FileMapping;
use PHPForge\Scaffold\Merge\Lines;
use PHPForge\Scaffold\Scaffold\Lock\Hasher;
use PHPForge\Scaffold\Scaffold\{PathResolver, Stub};
use RuntimeException;

use function array_intersect;
use function array_keys;
use function array_map;
use function array_slice;
use function array_splice;
use function count;
use function implode;

/**
 * Applies a file by prepending the source block unless the destination already contains it.
 */
final readonly class PrependMode implements ModeInterface
{
    /**
     * Creates the mode.
     *
     * @param bool $fresh Whether to ignore the destination content and write only what the providers ship.
     */
    public function __construct(private bool $fresh = false) {}

    /**
     * Prepends the source block when the destination lacks it as a contiguous run of lines.
     *
     * @param FileMapping $mapping File mapping to apply.
     * @param string $projectRoot Absolute path to the project root.
     * @param string|null $hashAtScaffold Hash recorded in the lock file, which this mode ignores.
     *
     * @throws RuntimeException when a file cannot be read, written or hashed, or a directory cannot be created.
     *
     * @return ApplyResult `Written` with the new hash when the block is prepended, else `Skipped`.
     */
    public function apply(
        FileMapping $mapping,
        string $projectRoot,
        string|null $hashAtScaffold,
    ): ApplyResult {
        $destination = PathResolver::destination($projectRoot, $mapping->destination);

        $existing = file_exists($destination)
            ? Filesystem::read($destination, Message::MODE_DESTINATION_UNREADABLE->getMessage($destination))
            : null;

        $content = Stub::prepend($mapping, $this->fresh ? null : $existing);

        if ($content === $existing) {
            return new ApplyResult(ApplyOutcome::Skipped, Hasher::hash($destination), null);
        }

        PathResolver::ensureDirectory($destination);
        Filesystem::write($destination, $content, Message::MODE_WRITE_FAILED->getMessage($destination));

        // A fresh write stands for a copy of the stub, so it takes the permissions of the stub.
        $warning = $this->fresh
            ? PathResolver::syncPermissions(
                PathResolver::source($mapping->providerPath, $mapping->source),
                $destination,
            )
            : null;

        return new ApplyResult(ApplyOutcome::Written, Hasher::hash($destination), $warning);
    }

    /**
     * Returns the destination content after prepending the source block, with the destination end-of-line sequence.
     *
     * @param string $source Provider content.
     * @param string|null $existing Destination content, or `null` when the destination does not exist.
     *
     * @return string|null Content to write, `null` when the destination already contains the block.
     */
    public static function prepend(string $source, string|null $existing): string|null
    {
        if ($existing === null) {
            return $source;
        }

        $block = Lines::split(Lines::normalise($source));

        if ($block === [] || self::offset(Lines::split(Lines::normalise($existing)), $block) !== null) {
            return null;
        }

        if ($existing === '') {
            return $source;
        }

        $eol = Lines::detectEol($existing);

        return implode($eol, $block) . $eol . $existing;
    }

    /**
     * Takes the block of `$source` out of `$existing`, unless a stub in `$kept` prepends the same block.
     *
     * @param string $source Stub whose block is taken out.
     * @param string $existing Destination content.
     * @param list<string> $kept Stubs that stay.
     *
     * @return string Destination content without the first run of the block, `$existing` itself when it holds none.
     */
    public static function retract(string $source, string $existing, array $kept): string
    {
        $block = Lines::split(Lines::normalise($source));

        foreach ($kept as $stub) {
            if (Lines::split(Lines::normalise($stub)) === $block) {
                return $existing;
            }
        }

        $segments = Lines::splitRaw($existing);
        $lines = array_map(static fn(array $segment): string => $segment[0], $segments);

        // The lines of a block that stays are its own, even where they hold the lines of the block that goes.
        $taken = [];

        foreach ($kept as $stub) {
            $own = Lines::split(Lines::normalise($stub));
            $at = self::offset($lines, $own);

            if ($at !== null) {
                $taken = [
                    ...$taken,
                    ...array_slice(array_keys($lines), $at, count($own)),
                ];
            }
        }

        $offset = self::offset($lines, $block, $taken);

        if ($block === [] || $offset === null) {
            return $existing;
        }

        array_splice($segments, $offset, count($block));

        return implode('', array_map(static fn(array $segment): string => $segment[0] . $segment[1], $segments));
    }

    /**
     * Returns where `$block` starts as one contiguous run in `$lines`.
     *
     * @param list<string> $lines Lines to search.
     * @param list<string> $block Lines of the block.
     * @param list<int> $taken Indexes of the lines a run may not include.
     *
     * @return int|null Index of the first line of the first run, or `null` when the lines hold no such run.
     */
    private static function offset(array $lines, array $block, array $taken = []): int|null
    {
        $size = count($block);

        // A run that starts too close to the end is shorter than the block, so it never matches.
        foreach (array_keys($lines) as $offset) {
            if (
                array_slice($lines, $offset, $size) === $block
                && array_intersect(array_slice(array_keys($lines), $offset, $size), $taken) === []
            ) {
                return $offset;
            }
        }

        return null;
    }
}
