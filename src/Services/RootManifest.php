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

use const JSON_THROW_ON_ERROR;

/**
 * Represents the root `composer.json` as `add` and `remove` edit it: shown, confirmed, written and rolled back.
 *
 * @phpstan-import-type LockRecord from LockFile
 */
final readonly class RootManifest
{
    /**
     * Creates the manifest from its location and content.
     *
     * @param string $path Absolute path to the root `composer.json`.
     * @param string $content Content of the file.
     * @param string $projectRoot Absolute path to the project root.
     */
    private function __construct(public string $path, public string $content, public string $projectRoot) {}

    /**
     * Returns the error of the first allowed provider that fails in `$next` and not in `$current`, or of `$package`.
     *
     * @param ExpectedState $current Mappings the project expects now.
     * @param ExpectedState $next Mappings the project expects after the change.
     * @param string $package Composer package name of the provider the command adds or changes.
     *
     * @return string|null Error of that provider as a run reports it, `null` when the change fails no provider.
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
     * Returns the context to sync with after the write: the configuration on disk with the installation of `$context`.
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
     * @throws RuntimeException when the document is not valid JSON or holds a number beyond the native range.
     *
     * @return mixed Decoded document, an object for a valid project manifest.
     */
    public function decode(): mixed
    {
        return JsonMergeStrategy::decode($this->content, ExceptionMessage::MERGE_JSON_CONSUMER_INVALID);
    }

    /**
     * Prints the diff against `$proposed`, writes it when `$confirmed` and restores the files if `$commit` fails.
     *
     * @param string $proposed Content the file would have.
     * @param bool $confirmed Whether to write the file; `false` only shows the plan.
     * @param OutputWriter $out Output sink.
     * @param bool $decorated Whether to color the diff lines.
     * @param bool $requires Whether `$proposed` changes the requirements, so a lock refresh is not the next step.
     * @param (Closure(): void)|null $commit Work that must succeed with the write, `null` for none.
     * @param array<array-key, array{string, string}> $files Other rewritten files by destination, before and after.
     *
     * @throws RuntimeException when the file cannot be written or `$commit` fails, saying whether the file is restored.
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
            // Written in place, as a run writes an `append` or `prepend` file, so each keeps its permissions.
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
     * Returns the work that records in the lock what `add` wrote and the content of the other rewritten files.
     *
     * @param LockFile $lock Lock of the project.
     * @param LockRecord|null $recorded Record of the contributions, as {@see ContributionRecord::toLock()} returns it.
     * @param array<array-key, array{string, string}> $files Other rewritten files, as {@see self::propose()}.
     *
     * @return (Closure(): void)|null Work to pass to {@see self::propose()}, `null` when the lock records nothing.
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
     * Returns the mappings the project expects now and after `$proposed` is written.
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
     * Writes this file and the other rewritten files back as they were, this file last.
     *
     * @param RuntimeException $failure Error that stopped the change.
     * @param array<array-key, array{string, string}> $files Other written files, as {@see self::propose()} takes them.
     *
     * @return RuntimeException Error that reports `$failure`, whether the files are restored and each restore error.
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
