<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Scaffold\Config\ProjectContext;
use PHPForge\Scaffold\Console\{ExitCode, Message, OutputWriter};
use PHPForge\Scaffold\Exception\Message as ExceptionMessage;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Manifest\{FileMapping, FileMode};
use PHPForge\Scaffold\Merge\MergeStrategyKind;
use PHPForge\Scaffold\Scaffold\{ExpectedState, FileApplier, PathResolver, Stub};
use PHPForge\Scaffold\Scaffold\Lock\{Hasher, LockFile};
use PHPForge\Scaffold\Scaffold\Modes\{AppendMode, ApplyOutcome, PrependMode, ReplaceMode};
use PHPForge\Scaffold\Scaffold\ThreeWay\{BaseFinder, BaseStore, Git, ThreeWayMerger};
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;
use Throwable;

use function array_filter;
use function file_exists;
use function is_file;

use const ARRAY_FILTER_USE_BOTH;

/**
 * Rewrites tracked files from their provider stubs; without `force` it merges `append` and `prepend` files and skips
 * ejected, adopted, user-modified and existing `preserve` files; it always skips orphaned files. On request it merges
 * a provider update into a user-modified `replace` file instead of skipping it.
 *
 * @phpstan-import-type LockEntry from LockFile
 */
final class ReapplyService
{
    /**
     * @var array<array-key, string> Stubs of the files merged in the current run, keyed by destination, that become
     * their stored bases once the lock is written.
     */
    private array $bases = [];

    /**
     * @var list<string> Destinations written again from their stubs in the current run.
     */
    private array $rewritten = [];

    /**
     * Creates the service.
     *
     * @param Git $git Runs the git commands of a three-way merge.
     */
    public function __construct(private readonly Git $git = new Git()) {}

    /**
     * Reapplies the tracked files that match the filters and records their new hashes in `scaffold-lock.json`, or only
     * prints what would change with `$dryRun`, ending with a summary line.
     *
     * @param ProjectContext $context Project to reapply.
     * @param OutputWriter $out Output sink.
     * @param string $file Destination path to reapply, or an empty string for every tracked file.
     * @param string $provider Provider package name to reapply, or an empty string for every provider.
     * @param bool $force Whether to overwrite every matching file with its stub, including ejected, adopted,
     * user-modified, `preserve`, `append` and `prepend` files, and to clear the `ejected` and `adopted` flags.
     * @param bool $dryRun Whether to print the diff of every file that would change instead of writing anything.
     * @param bool $exitCode Whether a dry run returns `1` when any file would change.
     * @param bool $threeWay Whether a user-modified `replace` file whose provider stub changed gets the update merged
     * in, with conflict markers where both changed the same lines, instead of being skipped. `$force` wins over it.
     *
     * @throws RuntimeException when the lock file cannot be read or written, or the base of a merged file cannot be
     * stored.
     *
     * @return int `1` when a filter matches no tracked file or an entry was skipped for an error (unsafe entry,
     * provider not allowed, missing stub, unknown mode, read, hash or write failure), or with `$dryRun` and `$exitCode`
     * when any file would change; `0` otherwise, including user-modified, `preserve`, ejected and orphaned skips.
     */
    public function run(
        ProjectContext $context,
        OutputWriter $out,
        string $file = '',
        string $provider = '',
        bool $force = false,
        bool $dryRun = false,
        bool $exitCode = false,
        bool $threeWay = false,
    ): int {
        $projectRoot = $context->projectRoot;

        $this->bases = [];
        $this->rewritten = [];

        $lock = new LockFile($projectRoot);

        $data = $lock->read();

        $matching = array_filter(
            $data['files'],
            // PHP turns integer-like destinations ("123") into integer array keys.
            static fn(array $entry, int|string $destination): bool => ($file === '' || (string) $destination === $file)
                && ($provider === '' || $entry['provider'] === $provider),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($matching === [] && ($file !== '' || $provider !== '')) {
            $out->writeStderr(
                Message::REAPPLY_NO_MATCH->getMessage(),
            );

            return ExitCode::Error->value;
        }

        $expected = ExpectedState::build($context, $data['providers']);

        $applier = new FileApplier($context->config, new PathValidator(), $out);
        $summary = new ReapplySummary();

        $updatedFiles = $data['files'];

        $anyUpdated = false;

        foreach ($matching as $destination => $recorded) {
            // A provider whose manifest failed to load keeps its files: without it the winner is only what is left.
            $entry = $expected->hasFailed($recorded['provider'])
                ? $recorded
                : self::currentOwner($recorded, $expected->mapping((string) $destination));

            $updated = $this->reapplyEntry(
                (string) $destination,
                $entry,
                $context,
                $data['providers'][$entry['provider']] ?? null,
                $expected,
                $applier,
                $summary,
                $out,
                $force,
                $dryRun,
                $threeWay,
            );

            // A skipped, failed or previewed file returns `null`, so the lock keeps what it recorded.
            if ($updated !== null && $updated !== $recorded) {
                $updatedFiles[$destination] = $updated;
                $anyUpdated = true;
            }
        }

        // A dry run never reaches the update of an entry, so an updated entry implies a real run.
        if ($anyUpdated) {
            $lock->write(['providers' => $data['providers'], 'files' => $updatedFiles]);

            foreach ($this->bases as $destination => $stub) {
                BaseStore::write($projectRoot, (string) $destination, $stub);
            }
        }

        // A file written again from its stub is no longer a merged one. Its stored base goes only now: had the lock
        // write failed, the lock would still record the hash that base has.
        foreach ($this->rewritten as $destination) {
            try {
                BaseStore::remove($projectRoot, $destination);
            } catch (RuntimeException $e) {
                $out->writeStderr(
                    Message::SCAFFOLD_BASE_NOT_REMOVED->getMessage($destination, $e->getMessage()),
                );

                $summary->errors++;
            }
        }

        $out->writeStdout(
            $summary->line($dryRun),
        );

        if ($summary->errors > 0) {
            return ExitCode::Error->value;
        }

        return $dryRun && $exitCode && $summary->written > 0 ? ExitCode::Error->value : ExitCode::Ok->value;
    }

    /**
     * Returns the entry as the provider that wins the destination now would record it, so a file whose lock entry
     * names another provider is reapplied from its current owner: a provider that is no longer allowed loses the file,
     * and so does an allowed provider that a later one in `allowed-packages` overrides.
     *
     * @param LockEntry $entry Lock entry of the destination.
     * @param FileMapping|null $winner Mapping of the allowed provider that wins the destination, or `null` when none
     * ships it.
     *
     * @return LockEntry `$entry` itself when no provider ships the destination or the recorded provider wins it;
     * otherwise the entry with the provider, source, mode and merge strategy of `$winner`.
     */
    private static function currentOwner(array $entry, FileMapping|null $winner): array
    {
        if ($winner === null || $winner->providerName === $entry['provider']) {
            return $entry;
        }

        $current = $entry;

        $current['provider'] = $winner->providerName;
        $current['source'] = $winner->source;
        $current['mode'] = $winner->mode->value;

        unset($current['merge']);

        if ($winner->mergeStrategy !== null) {
            $current['merge'] = $winner->mergeStrategy->value;
        }

        return $current;
    }

    /**
     * Returns the entry with new hashes, without `ejected` and `adopted`, keeping `merge`.
     *
     * @param LockEntry $entry Current lock entry.
     * @param string $hash Destination hash after the write.
     * @param string $stubHash Provider source hash.
     *
     * @return LockEntry Updated entry.
     */
    private static function entry(array $entry, string $hash, string $stubHash): array
    {
        $updated = [
            'hash' => $hash,
            'provider' => $entry['provider'],
            'source' => $entry['source'],
            'mode' => $entry['mode'],
            'stub-hash' => $stubHash,
        ];

        if (isset($entry['merge'])) {
            $updated['merge'] = $entry['merge'];
        }

        return $updated;
    }

    /**
     * Returns whether an existing destination is adopted or differs from its recorded hash.
     *
     * @param string $destPath Absolute path to the destination.
     * @param LockEntry $entry Lock entry of the destination.
     *
     * @throws RuntimeException when the destination cannot be hashed.
     *
     * @return bool `true` when the destination is a file that is adopted or changed since the last apply, `false`
     * otherwise.
     */
    private static function isUserModified(string $destPath, array $entry): bool
    {
        return is_file($destPath)
            && (($entry['adopted'] ?? false) === true || Hasher::hash($destPath) !== $entry['hash']);
    }

    /**
     * Builds the mapping of a lock entry, warning about an unknown recorded merge strategy of a merged entry.
     *
     * @param string $destination Destination path relative to the project root.
     * @param LockEntry $entry Lock entry of the destination.
     * @param string $providerRoot Absolute path to the provider root.
     * @param bool $merge Whether the entry is merged with its `append` or `prepend` mode.
     * @param OutputWriter $out Output sink for the unknown merge strategy warning.
     * @param list<FileMapping> $stack Mappings of the providers whose stubs are merged before the stub of the entry.
     *
     * @throws RuntimeException when the recorded mode is unknown.
     *
     * @return FileMapping Mapping of the entry, without a merge strategy when it is not merged or none or an unknown
     * one is recorded.
     */
    private static function mapping(
        string $destination,
        array $entry,
        string $providerRoot,
        bool $merge,
        OutputWriter $out,
        array $stack = [],
    ): FileMapping {
        $strategy = null;

        // A stacked entry is composed from its stubs even when forced, so it needs its strategy too.
        if (($merge || $stack !== []) && isset($entry['merge'])) {
            $strategy = MergeStrategyKind::tryFrom($entry['merge']);

            if ($strategy === null) {
                $out->writeStderr(
                    Message::REAPPLY_MERGE_STRATEGY_UNKNOWN->getMessage($entry['merge'], $destination),
                );
            }
        }

        return new FileMapping(
            $destination,
            $entry['source'],
            FileMode::tryFrom($entry['mode'])
                ?? throw new RuntimeException(ExceptionMessage::LOCK_MODE_UNKNOWN->getMessage($entry['mode'])),
            $entry['provider'],
            $providerRoot,
            $strategy,
            stack: $stack,
        );
    }

    /**
     * Runs the `append` or `prepend` mode for a lock entry, reports the outcome, and refreshes the entry `stub-hash`.
     *
     * @param FileMapping $mapping Mapping of the entry.
     * @param LockEntry $entry Lock entry of the destination.
     * @param string $projectRoot Absolute path to the project root.
     * @param ReapplySummary $summary Run counters, updated in place.
     * @param OutputWriter $out Output sink.
     *
     * @throws RuntimeException when a file cannot be read, written or hashed, or a directory cannot be created.
     *
     * @return LockEntry Entry to record.
     */
    private function merge(
        FileMapping $mapping,
        array $entry,
        string $projectRoot,
        ReapplySummary $summary,
        OutputWriter $out,
    ): array {
        $mode = $mapping->mode === FileMode::Append ? new AppendMode() : new PrependMode();

        $result = $mode->apply($mapping, $projectRoot, $entry['hash']);
        $stubHash = Stub::hash($mapping);

        if ($result->outcome === ApplyOutcome::Written) {
            $out->writeStdout(
                Message::REAPPLY_APPLIED->getMessage($mapping->destination),
            );

            $summary->written++;

            return self::entry($entry, $result->newHash, $stubHash);
        }

        $out->writeStdout(
            Message::REAPPLY_ALREADY_UP_TO_DATE->getMessage($mapping->destination),
        );

        $summary->unchanged++;

        $updated = $entry;
        $updated['stub-hash'] = $stubHash;

        return $updated;
    }

    /**
     * Reapplies one tracked file, or with `$dryRun` prints what reapplying it would change, and reports why a file
     * is skipped.
     *
     * @param string $destination Destination path as recorded in `scaffold-lock.json`.
     * @param LockEntry $entry Lock entry of the destination.
     * @param ProjectContext $context Project the entry belongs to.
     * @param mixed $providerLock Lock data recorded for the provider of the entry, or `null` when there is none.
     * @param ExpectedState $expected Expected mappings, used to detect orphans and providers that failed to load.
     * @param FileApplier $applier Applier that validates a mapping and reports the mode warning on stderr.
     * @param ReapplySummary $summary Run counters, updated in place.
     * @param OutputWriter $out Output sink.
     * @param bool $force Whether to overwrite the file with its stub whatever its state.
     * @param bool $dryRun Whether to print the change instead of writing it.
     * @param bool $threeWay Whether to merge the provider update into a user-modified `replace` file.
     *
     * @return LockEntry|null Entry to record after a write or a merge, also when the file was already up to date, or
     * `null` when the file is skipped, fails or is only previewed.
     */
    private function reapplyEntry(
        string $destination,
        array $entry,
        ProjectContext $context,
        mixed $providerLock,
        ExpectedState $expected,
        FileApplier $applier,
        ReapplySummary $summary,
        OutputWriter $out,
        bool $force,
        bool $dryRun,
        bool $threeWay,
    ): array|null {
        $projectRoot = $context->projectRoot;
        $validator = new PathValidator();

        if (!$context->config->isAllowed($entry['provider'])) {
            $out->writeStderr(
                Message::COMMAND_PROVIDER_NOT_ALLOWED->getMessage($destination, $entry['provider']),
            );

            $summary->errors++;

            return null;
        }

        $resolved = $context->providerRoot($entry['provider'], $providerLock);

        $providerRoot = $resolved['root'];

        if ($resolved['warning'] !== null) {
            $out->writeStderr($resolved['warning']);
        }

        try {
            $validator->validateDestination($destination, $projectRoot);
        } catch (RuntimeException $e) {
            $out->writeStderr(
                Message::REAPPLY_UNSAFE_ENTRY->getMessage($destination, $e->getMessage()),
            );

            $summary->errors++;

            return null;
        }

        if (!$force && ($entry['ejected'] ?? false) === true) {
            $out->writeStderr(
                Message::REAPPLY_EJECTED->getMessage($destination),
            );
            $summary->skip('ejected');

            return null;
        }

        // While a provider fails to load, a missing mapping is an orphan only when the destination is taken away from
        // it by the project's `ignore` or by the `remove` of a later provider.
        if ($expected->mapping($destination) === null && !$expected->shipsUnknown($destination, $entry['provider'])) {
            $out->writeStderr(
                Message::REAPPLY_ORPHANED->getMessage($destination),
            );
            $summary->skip('orphaned');

            return null;
        }

        try {
            // The source is validated after the orphan check: the root of an uninstalled provider does not exist.
            $validator->validateSource($entry['source'], $providerRoot);
        } catch (RuntimeException $e) {
            $out->writeStderr(
                Message::REAPPLY_UNSAFE_ENTRY->getMessage($destination, $e->getMessage()),
            );

            $summary->errors++;

            return null;
        }

        $merge = !$force
            && ($entry['mode'] === FileMode::Append->value || $entry['mode'] === FileMode::Prepend->value);
        $destPath = PathResolver::destination($projectRoot, $destination);
        $stubPath = PathResolver::source($providerRoot, $entry['source']);

        if (!$force && $entry['mode'] === FileMode::Preserve->value && is_file($destPath)) {
            $out->writeStderr(
                Message::REAPPLY_PRESERVE->getMessage($destination),
            );
            $summary->skip('preserve');

            return null;
        }

        if (!is_file($stubPath)) {
            $out->writeStderr(
                Message::REAPPLY_STUB_NOT_FOUND->getMessage($stubPath),
            );

            $summary->errors++;

            return null;
        }

        try {
            $winner = $expected->mapping($destination);

            // The stubs of the providers the entry stacks on are part of what it ships, as long as the entry is
            // recorded in the mode it stacks in: a file recorded as `replace` is still copied from its own stub.
            $stacked = $winner !== null
                && $winner->providerName === $entry['provider']
                && $winner->mode->value === $entry['mode'];

            $stack = $stacked ? $winner->stack : [];

            foreach ($stack as $part) {
                $validator->validateSource($part->source, $part->providerPath);
            }

            $mapping = self::mapping($destination, $entry, $providerRoot, $merge, $out, $stack);

            if (!$merge && !$force && self::isUserModified($destPath, $entry)) {
                // An adopted file was never written by scaffold and a stacked one has no single stub: neither has a
                // base to merge from.
                if ($threeWay && ($entry['adopted'] ?? false) !== true && $mapping->stack === []) {
                    return $this->threeWay($mapping, $entry, $projectRoot, $destPath, $stubPath, $summary, $out, $dryRun);
                }

                $out->writeStderr(
                    Message::REAPPLY_USER_MODIFIED->getMessage($destination),
                );
                $summary->skip('user-modified');

                return null;
            }

            if ($dryRun) {
                $preview = $merge
                    ? (new ApplyPreviewer())->preview($mapping, $projectRoot, $entry)
                    : self::stubPreview($mapping, $destPath, $stubPath);

                if ((new DiffService())->renderPreview($preview, $out)) {
                    $summary->written++;
                } else {
                    $summary->unchanged++;
                }

                return null;
            }

            return $merge
                ? $this->merge($mapping, $entry, $projectRoot, $summary, $out)
                : $this->write($applier, $mapping, $entry, $projectRoot, $destPath, $summary, $out);
        } catch (Throwable $e) {
            $out->writeStderr(
                Message::REAPPLY_FAILED->getMessage($destination, $e->getMessage()),
            );

            $summary->errors++;

            return null;
        }
    }

    /**
     * Returns the preview of a stub write that a dry run skips.
     *
     * @param FileMapping $mapping Mapping of the entry.
     * @param string $destPath Absolute path to the destination.
     * @param string $stubPath Absolute path to the provider stub.
     *
     * @throws RuntimeException when the destination or the stub cannot be read.
     *
     * @return ApplyPreview Current destination content and the stub content that the write would copy.
     */
    private static function stubPreview(FileMapping $mapping, string $destPath, string $stubPath): ApplyPreview
    {
        $exists = is_file($destPath);

        return new ApplyPreview(
            $mapping,
            $exists,
            $exists
                ? Filesystem::read($destPath, ExceptionMessage::SERVICE_CURRENT_FILE_UNREADABLE->getMessage($destPath))
                : '',
            match (true) {
                $mapping->stack === [] => Filesystem::read(
                    $stubPath,
                    ExceptionMessage::SERVICE_STUB_UNREADABLE->getMessage($stubPath),
                ),
                $mapping->mode === FileMode::Append => Stub::append($mapping, null),
                default => Stub::prepend($mapping, null),
            },
        );
    }

    /**
     * Merges the provider update into a user-modified file, or with `$dryRun` prints what the merge would change.
     *
     * After a merge the lock records the hash of the stub as the content scaffold wrote, so the file stays
     * user-modified, and {@see BaseStore} keeps the stub as the base of the next merge, once the lock is written.
     *
     * @param FileMapping $mapping Mapping of the entry.
     * @param LockEntry $entry Lock entry of the destination.
     * @param string $projectRoot Absolute path to the project root.
     * @param string $destPath Absolute path to the destination.
     * @param string $stubPath Absolute path to the provider stub.
     * @param ReapplySummary $summary Run counters, updated in place.
     * @param OutputWriter $out Output sink.
     * @param bool $dryRun Whether to print the change instead of writing it.
     *
     * @throws RuntimeException when a file cannot be read, written or hashed, or a directory cannot be created.
     *
     * @return LockEntry|null Entry to record after a merge, or `null` when the stub did not change, the base is not
     * found, git cannot merge the file, or the merge is only previewed.
     */
    private function threeWay(
        FileMapping $mapping,
        array $entry,
        string $projectRoot,
        string $destPath,
        string $stubPath,
        ReapplySummary $summary,
        OutputWriter $out,
        bool $dryRun,
    ): array|null {
        $destination = $mapping->destination;
        $stubHash = Hasher::hash($stubPath);

        if ($stubHash === ($entry['stub-hash'] ?? $entry['hash'])) {
            $out->writeStdout(
                Message::REAPPLY_MERGE_NOTHING->getMessage($destination),
            );

            $summary->unchanged++;

            return null;
        }

        $base = (new BaseFinder($this->git))->find($projectRoot, $destination, $entry['hash']);

        if ($base === null) {
            $out->writeStderr(
                Message::REAPPLY_MERGE_NO_BASE->getMessage($destination),
            );
            $summary->skip('user-modified');

            return null;
        }

        $merged = (new ThreeWayMerger($this->git))->merge($destination, $destPath, $base, $stubPath);

        if ($merged === null) {
            $out->writeStderr(
                Message::REAPPLY_MERGE_FAILED->getMessage($destination),
            );

            $summary->errors++;

            return null;
        }

        $conflicts = Message::plural($merged['conflicts'], Message::FRAGMENT_CONFLICT, Message::FRAGMENT_CONFLICTS);

        if ($dryRun) {
            if ($merged['conflicts'] > 0) {
                $out->writeStderr(
                    Message::REAPPLY_MERGE_WOULD_CONFLICT->getMessage($destination, $merged['conflicts'], $conflicts),
                );
            }

            $current = Filesystem::read(
                $destPath,
                ExceptionMessage::SERVICE_CURRENT_FILE_UNREADABLE->getMessage($destPath),
            );

            if ((new DiffService())->renderPreview(new ApplyPreview($mapping, true, $current, $merged['content']), $out)) {
                $summary->written++;
            } else {
                $summary->unchanged++;
            }

            return null;
        }

        $stub = Filesystem::read($stubPath, ExceptionMessage::SERVICE_STUB_UNREADABLE->getMessage($stubPath));

        // written in place, so the file keeps its permissions: a new file would get the default ones.
        Filesystem::write($destPath, $merged['content'], ExceptionMessage::MODE_WRITE_FAILED->getMessage($destPath));

        // stored once the lock is written: if that fails, the lock and the stored base still describe each other,
        // and the next run merges again from the same base.
        $this->bases[$destination] = $stub;

        if ($merged['conflicts'] === 0) {
            $out->writeStdout(
                Message::REAPPLY_MERGED->getMessage($destination),
            );
        } else {
            $out->writeStderr(
                Message::REAPPLY_MERGED_WITH_CONFLICTS->getMessage($destination, $merged['conflicts'], $conflicts),
            );
        }

        $summary->written++;

        return self::entry($entry, $stubHash, $stubHash);
    }

    /**
     * Overwrites the destination with its stub through the `replace` mode and reports the write.
     *
     * @param FileApplier $applier Applier that validates the mapping and reports the mode warning on stderr.
     * @param FileMapping $mapping Mapping of the entry.
     * @param LockEntry $entry Lock entry of the destination.
     * @param string $projectRoot Absolute path to the project root.
     * @param string $destPath Absolute path to the destination.
     * @param ReapplySummary $summary Run counters, updated in place.
     * @param OutputWriter $out Output sink.
     *
     * @throws RuntimeException when a file cannot be copied or hashed, or a directory cannot be created.
     *
     * @return LockEntry Entry to record.
     */
    private function write(
        FileApplier $applier,
        FileMapping $mapping,
        array $entry,
        string $projectRoot,
        string $destPath,
        ReapplySummary $summary,
        OutputWriter $out,
    ): array {
        // A stacked entry has no single stub to copy: its mode writes what every provider ships, from nothing.
        $mode = match (true) {
            $mapping->stack === [] => new ReplaceMode(),
            $mapping->mode === FileMode::Append => new AppendMode(true),
            default => new PrependMode(true),
        };

        // The destination is pristine or forced: passing its current hash lets the stub overwrite it without warning.
        $result = $applier->apply(
            $mapping,
            $projectRoot,
            $mode,
            file_exists($destPath) ? Hasher::hash($destPath) : null,
        );

        $summary->written++;
        $this->rewritten[] = $mapping->destination;

        $out->writeStdout(
            Message::REAPPLY_APPLIED->getMessage($mapping->destination),
        );

        // A copy of the stub has the hash of the stub; a stacked entry records the hash over all its stubs.
        return self::entry($entry, $result->newHash, $mapping->stack === [] ? $result->newHash : Stub::hash($mapping));
    }
}
