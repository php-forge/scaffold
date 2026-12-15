<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use Closure;
use PHPForge\Diff\UnifiedDiffRenderer;
use PHPForge\Scaffold\Config\{ProjectConfig, ProjectContext, VendorDirResolver};
use PHPForge\Scaffold\Console\{DiffColorizer, Message, OutputWriter};
use PHPForge\Scaffold\Exception\Message as ExceptionMessage;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use PHPForge\Scaffold\Scaffold\{ExpectedState, PathResolver};
use PHPForge\Scaffold\Scaffold\Lock\{Hasher, LockFile};
use RuntimeException;
use stdClass;

use function basename;
use function implode;
use function json_decode;
use function realpath;

use const JSON_THROW_ON_ERROR;

/**
 * Represents the root `composer.json` of a project as the `add` and `remove` commands edit it: its content is shown
 * as a diff before anything is written, written only when the change is confirmed, and written back as it was when
 * what must go with the change fails.
 */
final readonly class RootManifest
{
    /**
     * Creates the manifest from its location and content.
     *
     * @param string $path Absolute path to the root `composer.json`.
     * @param string $content Content of the file.
     * @param string $projectRoot Absolute path to the project root, which the other files the change rewrites are
     * relative to.
     */
    private function __construct(public string $path, public string $content, public string $projectRoot) {}

    /**
     * Returns the error of the first allowed provider that fails in `$next` and not in `$current`, such as selected
     * layers that could not stack on the mode they inherit, so the change is refused before anything is written;
     * `$package` is reported whenever it fails in `$next`.
     *
     * @param ExpectedState $current Mappings the project expects now.
     * @param ExpectedState $next Mappings the project expects after the change.
     * @param string $package Composer package name of the provider the command adds or changes.
     *
     * @return string|null Error of that provider, as a run would report it; `null` when the change fails no provider.
     */
    public static function breaks(ExpectedState $current, ExpectedState $next, string $package): string|null
    {
        foreach ($next->failedProviders() as $name) {
            if ($name === $package || !$current->hasFailed($name)) {
                return ExceptionMessage::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage($name, (string) $next->reason($name));
            }
        }

        return null;
    }

    /**
     * Returns the context to sync with after this file was written: the configuration as it is on disk now, with the
     * vendor directory and the installed packages of `$context`, because Composer has not run since the write.
     *
     * @param ProjectContext $context Context the command started with.
     *
     * @throws RuntimeException when the file cannot be read or is not a valid project manifest.
     *
     * @return ProjectContext Context with the new configuration and the current installation.
     */
    public function contextAfterWrite(ProjectContext $context): ProjectContext
    {
        return new ProjectContext(
            $context->projectRoot,
            $context->vendorDir,
            ProjectConfig::fromComposerJson($this->path),
            $context->installed,
        );
    }

    /**
     * Returns the decoded content, with objects kept apart from lists.
     *
     * @throws RuntimeException when the document is not valid JSON, or holds a number beyond the native range, which
     * could not be written back unchanged.
     *
     * @return mixed Decoded document; an object for a valid project manifest.
     */
    public function decode(): mixed
    {
        return JsonMergeStrategy::decode($this->content, ExceptionMessage::MERGE_JSON_CONSUMER_INVALID);
    }

    /**
     * Returns the content of each file the provider adds to in the `append` or `prepend` mode once the change is
     * written, as {@see ProviderLines::changes()} returns it; when that file is this one, its lines are reconciled in
     * `$proposed`, so {@see self::propose()} writes both changes as one document.
     *
     * @param ExpectedState $current Mappings the project expects now.
     * @param ExpectedState $next Mappings the project expects after the change.
     * @param string $provider Composer package name of the provider whose selection changes, or that goes.
     * @param string $proposed Content the change writes into this file.
     *
     * @throws RuntimeException when a file or a stub cannot be read, fails path validation, or a merge strategy rejects
     * a document.
     *
     * @return array<array-key, array{string, string}> Other files the change rewrites, as {@see self::propose()} takes
     * them; this file with its content on disk and the content the change leaves in it.
     */
    public function lines(ExpectedState $current, ExpectedState $next, string $provider, string $proposed): array
    {
        $files = ProviderLines::changes(
            $current,
            $next,
            $provider,
            $this->projectRoot,
            [(string) realpath($this->path) => $proposed],
        );

        // This file is compared with what the lock recorded as it is on disk, as every other file is.
        foreach ($files as $destination => [, $after]) {
            if ($this->locates((string) $destination)) {
                $files[$destination] = [$this->content, $after];
            }
        }

        return $files;
    }

    /**
     * Prints the diff between the content on disk and `$proposed`, then writes `$proposed` when `$confirmed`, or
     * tells how to confirm.
     *
     * With `$commit`, the write stands only once `$commit` succeeds too: when it fails, the file is written back as it
     * was read and the write is not reported, so the command changes nothing and can run again.
     *
     * @param string $proposed Content the file would have.
     * @param bool $confirmed Whether to write the file; `false` only shows the plan.
     * @param OutputWriter $out Output sink.
     * @param bool $decorated Whether to wrap the diff lines in ANSI color escape codes.
     * @param bool $requires Whether `$proposed` requires packages that are not installed yet, or no longer requires
     * packages that are, so the notice of the write does not ask for a lock refresh, which would install or uninstall
     * nothing.
     * @param (Closure(): void)|null $commit Work that must succeed with the write, such as recording in the lock what
     * the write contributes; `null` for none.
     * @param array<array-key, array{string, string}> $files Other files of the project the change rewrites: their
     * content now and after the change, keyed by destination as `scaffold-lock.json` records it; their diffs follow the
     * one of this file, and they are written before `$commit` runs, and written back with this file when it fails.
     *
     * @throws RuntimeException when the file cannot be written, or `$commit` fails; the message then also tells whether
     * the file is back as it was.
     *
     * @return bool `true` when the file was written, `false` when the change was only shown.
     */
    public function propose(
        string $proposed,
        bool $confirmed,
        OutputWriter $out,
        bool $decorated,
        bool $requires = false,
        Closure|null $commit = null,
        array $files = [],
    ): bool {
        $name = basename($this->path);

        // A file the change rewrites that is this very file already holds what the change writes into it.
        foreach ($files as $destination => [, $after]) {
            if ($this->locates((string) $destination)) {
                $proposed = $after;

                unset($files[$destination]);
            }
        }

        $renderer = new UnifiedDiffRenderer();

        $diffs = [$renderer->render($this->content, $proposed, "a/{$name}", "b/{$name}")];

        foreach ($files as $destination => [$before, $after]) {
            $diffs[] = $renderer->render($before, $after, "a/{$destination}", "b/{$destination}");
        }

        foreach ($diffs as $diff) {
            $out->writeStdout(
                $decorated ? (new DiffColorizer())->colorize($diff) : $diff,
            );
        }

        if (!$confirmed) {
            $out->writeStdout(
                Message::ROOT_CONFIRMATION_REQUIRED->getMessage(),
            );

            return false;
        }

        Filesystem::writeAtomic(
            $this->path,
            $proposed,
            ExceptionMessage::ROOT_MANIFEST_UNWRITABLE->getMessage($this->path),
        );

        $written = [];

        try {
            // Written in place, as a run writes an `append` or `prepend` file, so each one keeps its permissions.
            foreach ($files as $destination => $change) {
                $path = PathResolver::destination($this->projectRoot, (string) $destination);

                Filesystem::write($path, $change[1], ExceptionMessage::MODE_WRITE_FAILED->getMessage($path));

                $written[$destination] = $change;
            }

            if ($commit !== null) {
                $commit();
            }
        } catch (RuntimeException $e) {
            throw $this->restore($e, $written);
        }

        $out->writeStdout(
            ($requires ? Message::ROOT_UPDATED_WITH_REQUIREMENTS : Message::ROOT_UPDATED)->getMessage($name),
        );

        return true;
    }

    /**
     * Reads the root `composer.json` of the project.
     *
     * @param string $projectRoot Absolute path to the project root.
     *
     * @throws RuntimeException when the file cannot be read.
     *
     * @return self Manifest with the content on disk.
     */
    public static function read(string $projectRoot): self
    {
        $path = VendorDirResolver::manifestPath($projectRoot);

        return new self(
            $path,
            Filesystem::read($path, ExceptionMessage::CONFIG_MANIFEST_UNREADABLE->getMessage($path)),
            $projectRoot,
        );
    }

    /**
     * Returns the work that records a change in the lock: what `add` wrote into this file, and the content each other
     * file the change rewrote now holds, so the lock follows the files it tracks. A file that did not hold what the
     * lock recorded keeps its recorded hash, so it still reads as changed by the project.
     *
     * @param LockFile $lock Lock of the project.
     * @param stdClass|null $recorded Record of the contributions, as {@see ContributionRecord::toLock()} returns it.
     * @param array<array-key, array{string, string}> $files Other files the change rewrites, as
     * {@see self::propose()} takes them.
     *
     * @return (Closure(): void)|null Work to pass to {@see self::propose()}; `null` when the lock has nothing to record.
     */
    public static function recorder(LockFile $lock, stdClass|null $recorded, array $files): Closure|null
    {
        if ($lock->composer() === null && $recorded === null && $files === []) {
            return null;
        }

        return static function () use ($lock, $recorded, $files): void {
            $data = [...$lock->read(), 'composer' => $recorded];

            foreach ($files as $destination => [$before, $after]) {
                // A file the project changed since the lock recorded it stays changed, so a later `replace` keeps it.
                if (($data['files'][$destination]['hash'] ?? null) === Hasher::content($before)) {
                    $data['files'][$destination]['hash'] = Hasher::content($after);
                }
            }

            $lock->write($data);
        };
    }

    /**
     * Returns the mappings the project expects now, and the ones it would expect with `$proposed` written.
     *
     * @param ProjectContext $context Context the command started with.
     * @param string $proposed Content the command would write, a valid project manifest.
     *
     * @throws \JsonException when `$proposed` is not valid JSON.
     * @throws RuntimeException when the lock cannot be read.
     *
     * @return array{ExpectedState, ExpectedState} Mappings now, and mappings after the write.
     */
    public function states(ProjectContext $context, string $proposed): array
    {
        $recorded = (new LockFile($context->projectRoot))->read()['providers'];

        /** @var array{extra?: array<mixed>} $document Both commands write an object with an `extra` object. */
        $document = json_decode($proposed, true, flags: JSON_THROW_ON_ERROR);

        return [
            ExpectedState::build($context, $recorded),
            ExpectedState::build(
                new ProjectContext(
                    $context->projectRoot,
                    $context->vendorDir,
                    ProjectConfig::fromExtra($document['extra'] ?? []),
                    $context->installed,
                ),
                $recorded,
            ),
        ];
    }

    /**
     * Returns whether a destination, as `scaffold-lock.json` records it, is this file.
     *
     * @param string $destination Destination relative to the project root.
     *
     * @return bool `true` when both resolve to the same file, `false` otherwise.
     */
    private function locates(string $destination): bool
    {
        return realpath(PathResolver::destination($this->projectRoot, $destination)) === realpath($this->path);
    }

    /**
     * Writes the file back as it was read, and the other files the change rewrote, after `$failure` stopped the change.
     *
     * Every file is written back even when another one cannot be, and this file last, whatever happened to the others.
     *
     * @param RuntimeException $failure Error that stopped the change.
     * @param array<array-key, array{string, string}> $files Other files the change wrote, as {@see self::propose()}
     * takes them.
     *
     * @return RuntimeException Error that reports `$failure`, whether the files are back as they were, and the error
     * of each one that could not be written back.
     */
    private function restore(RuntimeException $failure, array $files): RuntimeException
    {
        $errors = [];

        foreach ($files as $destination => [$before]) {
            $path = PathResolver::destination($this->projectRoot, (string) $destination);

            try {
                Filesystem::write($path, $before, ExceptionMessage::MODE_WRITE_FAILED->getMessage($path));
            } catch (RuntimeException $e) {
                $errors[] = $e->getMessage();
            }
        }

        try {
            Filesystem::writeAtomic(
                $this->path,
                $this->content,
                ExceptionMessage::ROOT_MANIFEST_UNWRITABLE->getMessage($this->path),
            );
        } catch (RuntimeException $e) {
            return new RuntimeException(
                ExceptionMessage::ROOT_MANIFEST_NOT_RESTORED->getMessage(
                    $failure->getMessage(),
                    implode(' ', [...$errors, $e->getMessage()]),
                ),
                previous: $failure,
            );
        }

        if ($errors !== []) {
            return new RuntimeException(
                ExceptionMessage::ROOT_FILES_NOT_RESTORED->getMessage(
                    $failure->getMessage(),
                    implode(' ', $errors),
                    $this->path,
                ),
                previous: $failure,
            );
        }

        return new RuntimeException(
            ExceptionMessage::ROOT_MANIFEST_RESTORED->getMessage($failure->getMessage(), $this->path),
            previous: $failure,
        );
    }
}
