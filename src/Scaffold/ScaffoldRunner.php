<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold;

use PHPForge\Scaffold\Config\{ProjectConfig, ProviderPackage};
use PHPForge\Scaffold\Console\{Message as ConsoleMessage, OutputWriter};
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Exception\ScaffoldException;
use PHPForge\Scaffold\Manifest\{FileMapping, FileMode, ManifestLoader, ProviderManifest};
use PHPForge\Scaffold\Scaffold\Lock\{Hasher, LockFile};
use PHPForge\Scaffold\Scaffold\Modes\{
    AppendMode,
    ApplyOutcome,
    ApplyResult,
    ModeInterface,
    PrependMode,
    PreserveMode,
    ReplaceMode,
};
use PHPForge\Scaffold\Scaffold\ThreeWay\BaseStore;
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;
use Throwable;

use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_shift;
use function count;
use function file_exists;
use function is_string;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function stripos;
use function strlen;
use function substr;

/**
 * Applies the files of every allowed and installed provider and records them in the lock file.
 *
 * @phpstan-import-type LockEntry from LockFile
 */
final readonly class ScaffoldRunner
{
    /**
     * @var array<string, ModeInterface> Mode implementations keyed by the backing value of {@see FileMode}.
     */
    private array $modes;

    /**
     * Creates a runner and its mode implementations.
     *
     * @param ManifestLoader $loader Loads provider manifests into file mappings.
     * @param FileApplier $applier Validates and applies each mapping.
     * @param LockFile $lockFile Lock file of the project.
     * @param OutputWriter $out Output sink: notices on stdout, warnings and errors on stderr.
     * @param ScaffoldSummary $summary Counters that the runs of this runner update.
     */
    public function __construct(
        private ManifestLoader $loader,
        private FileApplier $applier,
        private LockFile $lockFile,
        private OutputWriter $out,
        private ScaffoldSummary $summary,
    ) {
        $this->modes = [
            FileMode::Replace->value => new ReplaceMode(),
            FileMode::Preserve->value => new PreserveMode(),
            FileMode::Append->value => new AppendMode(),
            FileMode::Prepend->value => new PrependMode(),
        ];
    }

    /**
     * Applies the files of every allowed and installed provider and records them in the lock file.
     *
     * @param ProjectConfig $config Consumer settings that list the allowed providers in order.
     * @param array<string, ProviderPackage> $providers Installed packages keyed by package name.
     * @param string $projectRoot Absolute path to the project root.
     * @param bool $force Whether to overwrite user-modified and adopted `replace` destinations.
     *
     * @throws ScaffoldException when a manifest cannot be loaded or merged; nothing is applied.
     * @throws \RuntimeException when the lock file cannot be read or written.
     *
     * @return ScaffoldSummary Counters of the run; a mapping that fails to apply is counted as an error.
     */
    public function run(
        ProjectConfig $config,
        array $providers,
        string $projectRoot,
        bool $force = false,
    ): ScaffoldSummary {
        $merged = [];
        $overrides = [];
        $providerEntries = [];

        $loaded = $this->loadManifests($config, $providers, $projectRoot);

        $manifests = $loaded['manifests'];
        $failures = $loaded['failures'];

        foreach ($this->applyOrder($config, $manifests, $failures !== []) as $name) {
            $provider = $providers[$name] ?? null;

            if ($provider === null) {
                $this->out->writeStderr(
                    ConsoleMessage::SCAFFOLD_PROVIDER_NOT_INSTALLED->getMessage($name),
                );

                $this->summary->warnings++;

                continue;
            }

            if ($provider->installPath === null) {
                $this->out->writeStderr(
                    ConsoleMessage::SCAFFOLD_PROVIDER_INSTALL_PATH_MISSING->getMessage($name),
                );

                $this->summary->warnings++;

                continue;
            }

            $failure = $failures[$name] ?? null;

            // The failure recorded while loading the manifests is reported in the turn of its provider.
            if ($failure !== null) {
                $this->abort($name, $failure);
            }

            $manifest = $manifests[$name] ?? new ProviderManifest([]);
            $mappings = $manifest->mappings;

            // Recorded only after a successful load, so a failing provider never advances its version in the lock.
            $providerEntries[$name] = [
                'version' => $provider->prettyVersion,
                // Both sides are canonical, so symlinked or short-name roots still yield a relative path.
                'path' => self::toProjectRelative(
                    PathResolver::realpathOrFallback($provider->installPath),
                    PathResolver::realpathOrFallback($projectRoot),
                ),
            ];

            // Removals apply even when every file of the provider is excluded and it ships nothing itself.
            MappingMerger::remove($merged, $manifest->remove);

            // A removed destination forgets who overrode it: a provider that ships it again starts from nothing.
            $overrides = array_intersect_key($overrides, $merged);

            if ($mappings === []) {
                $this->out->writeStderr(
                    ConsoleMessage::SCAFFOLD_PROVIDER_MAPPINGS_EMPTY->getMessage($name),
                );

                $this->summary->warnings++;

                continue;
            }

            try {
                $merges = MappingMerger::merge($merged, $mappings);
            } catch (RuntimeException $e) {
                // Layers that cannot stack on the inherited mode fail their provider.
                $this->abort($name, $e);
            }

            foreach ($merges as [$mapping, $previous]) {
                $overrides[$mapping->destination] = [$mapping->providerName, $previous->providerName];
            }
        }

        // The project has the last word: a destination it ignores is taken from no provider.
        MappingMerger::remove($merged, $config->ignore);

        $this->reportOverrides(array_intersect_key($overrides, $merged));

        if ($merged === []) {
            if ($this->lockFile->exists()) {
                $this->reportOrphans(new ExpectedState([]), $this->lockFile->read()['files']);
            }

            return $this->summary;
        }

        $lockData = $this->lockFile->read();

        $dirty = false;
        $rewritten = [];
        $conflictsBefore = $this->summary->conflict;

        foreach ($providerEntries as $providerName => $entry) {
            if (($lockData['providers'][$providerName] ?? null) !== $entry) {
                $lockData['providers'][$providerName] = $entry;
                $dirty = true;
            }
        }

        // Keys are not used: PHP turns integer-like destinations ("123") into integer array keys.
        foreach ($merged as $mapping) {
            $destination = $mapping->destination;
            $existing = $lockData['files'][$destination] ?? null;

            // Ejected files belong to the user: never touched, never rehashed.
            if (($existing['ejected'] ?? false) === true) {
                $this->summary->unchanged++;

                continue;
            }

            try {
                $entry = $this->applyMapping($mapping, $existing, $projectRoot, $force, $rewritten);

                if ($entry !== null && $entry !== $existing) {
                    $lockData['files'][$destination] = $entry;
                    $dirty = true;
                }
            } catch (Throwable $e) {
                $this->out->writeStderr(
                    ConsoleMessage::SCAFFOLD_APPLY_FAILED->getMessage($destination, $e->getMessage()),
                );

                $this->summary->errors++;
            }
        }

        if ($dirty) {
            $this->lockFile->write($lockData);
        }

        // A file written from its stubs is no longer a merged one: its stored base goes; a failure is only reported.
        foreach ($rewritten as $destination) {
            try {
                BaseStore::remove($projectRoot, $destination);
            } catch (RuntimeException $e) {
                $this->out->writeStderr(
                    ConsoleMessage::SCAFFOLD_BASE_NOT_REMOVED->getMessage($destination, $e->getMessage()),
                );
            }
        }

        $conflicts = $this->summary->conflict - $conflictsBefore;

        if ($conflicts > 0) {
            $this->out->writeStderr(
                ConsoleMessage::SCAFFOLD_CONFLICTS->getMessage(
                    $conflicts,
                    ConsoleMessage::plural(
                        $conflicts,
                        ConsoleMessage::FRAGMENT_CONFLICT_FILE,
                        ConsoleMessage::FRAGMENT_CONFLICT_FILES,
                    ),
                ),
            );
        }

        $this->reportOrphans(new ExpectedState($merged), $lockData['files']);

        return $this->summary;
    }

    /**
     * Reports the provider whose manifest cannot be applied and stops the run.
     *
     * @param string $name Provider package name.
     * @param Throwable $failure Why the manifest failed to load or its mappings to merge.
     *
     * @throws ScaffoldException always, with the reported message.
     */
    private function abort(string $name, Throwable $failure): never
    {
        $message = Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage($name, $failure->getMessage());

        $this->out->writeStderr(
            $message,
        );

        $repair = ConsoleMessage::repair($failure, $name);

        if ($repair !== null) {
            $this->out->writeStderr(
                $repair,
            );
        }

        $this->summary->errors++;

        throw new ScaffoldException($message, previous: $failure);
    }

    /**
     * Applies one mapping and returns the lock entry to record for it.
     *
     * @param FileMapping $mapping File mapping to apply.
     * @param LockEntry|null $existing Current lock entry, or `null` when the destination is untracked.
     * @param string $projectRoot Absolute path to the project root.
     * @param bool $force Whether to overwrite a user-modified or adopted `replace` destination.
     * @param list<string> $rewritten Destinations written from their stubs so far, to which a written one is added.
     *
     * @throws RuntimeException when a path fails validation or a file cannot be read, written or hashed.
     *
     * @return LockEntry|null Entry to record, or `null` when the current entry must stay unchanged.
     */
    private function applyMapping(
        FileMapping $mapping,
        array|null $existing,
        string $projectRoot,
        bool $force,
        array &$rewritten,
    ): array|null {
        $destination = $mapping->destination;
        $destPath = PathResolver::destination($projectRoot, $destination);

        $existed = file_exists($destPath);
        $hashAtScaffold = $existing['hash'] ?? null;

        if ($mapping->mode === FileMode::Replace && $existed) {
            if ($force) {
                // A forced replace treats the current content as pristine, so the stub overwrites it silently.
                $hashAtScaffold = Hasher::hash($destPath);

                unset($existing['adopted']);
            } elseif (($existing['adopted'] ?? false) === true) {
                $this->out->writeStderr(
                    ConsoleMessage::SCAFFOLD_ADOPTED_SKIPPED->getMessage($destination),
                );

                $this->summary->warnings++;

                if ($this->stubChanged($mapping, $existing)) {
                    $this->summary->conflict++;
                }

                return null;
            }
        }

        $result = $this->applier->apply($mapping, $projectRoot, $this->modes[$mapping->mode->value], $hashAtScaffold);

        if ($result->outcome === ApplyOutcome::Written) {
            $rewritten[] = $destination;
        }

        $this->count($result, $existed ? $hashAtScaffold : null);

        if ($result->outcome === ApplyOutcome::Skipped && $this->stubChanged($mapping, $existing)) {
            // Only a user-modified `replace` destination is skipped without a hash.
            if ($result->newHash === '') {
                // The consumer changed the file and the provider changed its stub: the update is not taken.
                $this->summary->conflict++;
            } elseif ($mapping->mode === FileMode::Preserve) {
                $this->summary->outdated++;
            }
        }

        return $this->buildEntry($mapping, $result, $existing);
    }

    /**
     * Returns the order in which the allowed providers are applied, each after the providers it `extends`.
     *
     * @param ProjectConfig $config Consumer settings that list the allowed providers in order.
     * @param array<string, ProviderManifest> $manifests Manifests that loaded, keyed by provider name.
     * @param bool $failed Whether a manifest failed to load, which leaves the order as written.
     *
     * @throws ScaffoldException when a provider extends one without a usable manifest or closes a cycle.
     *
     * @return list<string> Allowed providers in the order to apply.
     */
    private function applyOrder(ProjectConfig $config, array $manifests, bool $failed): array
    {
        $extends = array_map(static fn(ProviderManifest $manifest): array => $manifest->extends, $manifests);

        // Without `extends` the allowed list is applied as written.
        if ($failed || array_filter($extends) === []) {
            return $config->allowedPackages;
        }

        $resolved = ProviderOrder::resolve(array_keys($manifests), $extends);

        foreach ($resolved['rejected'] as $name => $reason) {
            $message = Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage($name, $reason);

            $this->out->writeStderr(
                $message,
            );

            $this->summary->errors++;

            // Applying without the layer order could write the wrong owner of a shared destination: abort first.
            throw new ScaffoldException($message);
        }

        $order = [];
        $queue = $resolved['order'];

        foreach ($config->allowedPackages as $name) {
            // The providers with a manifest take, in resolved order, the positions they hold in the allowed list.
            $order[] = isset($manifests[$name]) ? array_shift($queue) ?? $name : $name;
        }

        return $order;
    }

    /**
     * Returns the lock entry to record for an applied mapping, with a fresh `stub-hash`.
     *
     * @param FileMapping $mapping Applied file mapping.
     * @param ApplyResult $result Result returned by the mode for the mapping.
     * @param LockEntry|null $existing Current lock entry, or `null` when untracked.
     *
     * @throws \RuntimeException when the provider source cannot be hashed.
     *
     * @return LockEntry|null Entry to record, or `null` when the current entry must stay unchanged.
     */
    private function buildEntry(FileMapping $mapping, ApplyResult $result, array|null $existing): array|null
    {
        if ($result->outcome === ApplyOutcome::Skipped && $result->newHash === '') {
            return null;
        }

        $written = $result->outcome === ApplyOutcome::Written;

        $entry = [
            'hash' => $written ? $result->newHash : $existing['hash'] ?? $result->newHash,
            'provider' => $mapping->providerName,
            'source' => $mapping->source,
            'mode' => $mapping->mode->value,
            'stub-hash' => Stub::hash($mapping),
        ];

        if ($mapping->mergeStrategy !== null) {
            $entry['merge'] = $mapping->mergeStrategy->value;
        }

        $adopted = ($existing['adopted'] ?? false) === true
            || ($existing === null && $mapping->mode === FileMode::Preserve);

        if (!$written && $adopted) {
            $entry['adopted'] = true;
        }

        return $entry;
    }

    /**
     * Counts an apply result as written, unchanged or warned; rewriting the same content counts as unchanged.
     *
     * @param ApplyResult $result Result returned by the mode for the mapping.
     * @param string|null $previousHash Recorded hash of a destination that existed before, or `null`.
     */
    private function count(ApplyResult $result, string|null $previousHash): void
    {
        $rewritten = $previousHash !== null && $previousHash === $result->newHash;

        if ($result->outcome === ApplyOutcome::Written && !$rewritten) {
            $this->summary->written++;
        } elseif ($result->warning === null) {
            $this->summary->unchanged++;
        }

        if ($result->warning !== null) {
            $this->summary->warnings++;
        }
    }

    /**
     * Loads the manifests of the allowed and installed providers, keeping each failure and warning of layer conflicts.
     *
     * @param ProjectConfig $config Consumer settings that list the allowed providers in order.
     * @param array<string, ProviderPackage> $providers Installed packages keyed by package name.
     * @param string $projectRoot Absolute path to the project root, whose reserved files no provider may map.
     *
     * @return array{manifests: array<string, ProviderManifest>, failures: array<string, Throwable>} By provider name.
     */
    private function loadManifests(ProjectConfig $config, array $providers, string $projectRoot): array
    {
        $manifests = [];
        $failures = [];

        foreach ($config->allowedPackages as $name) {
            $provider = $providers[$name] ?? null;

            if ($provider === null || $provider->installPath === null) {
                continue;
            }

            try {
                $layers = $config->layers($name);
                $manifest = $provider->extra === null
                    ? $this->loader->manifestFromPath($name, $provider->installPath, $layers)
                    : $this->loader->manifestFromExtra($provider->extra, $name, $provider->installPath, $layers);

                (new PathValidator())->validateMappings($manifest->mappings, $projectRoot);

                $manifests[$name] = $manifest;

                // Layers that give one key of composer.json different values stop `add`; their files still apply.
                if (count($layers) > 1) {
                    try {
                        $this->loader->contributions($manifest, $provider->installPath, $layers);
                    } catch (RuntimeException $e) {
                        $lines = [
                            ConsoleMessage::SCAFFOLD_LAYER_CONFLICT->getMessage($name, $e->getMessage()),
                            ConsoleMessage::repair($e, $name),
                        ];

                        foreach (array_filter($lines, is_string(...)) as $line) {
                            $this->out->writeStderr(
                                $line,
                            );
                        }

                        $this->summary->warnings++;
                    }
                }
            } catch (Throwable $e) {
                $failures[$name] = $e;
            }
        }

        return ['manifests' => $manifests, 'failures' => $failures];
    }

    /**
     * Returns whether `$haystack` starts with `$needle`, ignoring case when `$caseInsensitive` is `true`.
     *
     * @param string $haystack String to inspect.
     * @param string $needle Prefix to look for.
     * @param bool $caseInsensitive Whether to compare ignoring case.
     *
     * @return bool `true` when `$haystack` starts with `$needle`, `false` otherwise.
     */
    private static function prefixMatches(string $haystack, string $needle, bool $caseInsensitive): bool
    {
        return $caseInsensitive
            ? stripos($haystack, $needle) === 0
            : str_starts_with($haystack, $needle);
    }

    /**
     * Lists on stderr the lock entries no allowed and installed provider ships anymore; nothing is deleted.
     *
     * @param ExpectedState $expected Destinations the allowed and installed providers ship.
     * @param array<array-key, LockEntry> $files `files` map of `scaffold-lock.json`.
     */
    private function reportOrphans(ExpectedState $expected, array $files): void
    {
        $lines = $expected->orphanReport($files);

        if ($lines === []) {
            return;
        }

        $this->summary->orphan += count($expected->orphans($files));

        foreach ($lines as $line) {
            $this->out->writeStderr(
                $line,
            );
        }
    }

    /**
     * Writes one notice per pair of providers with the number of files the winner takes from the other.
     *
     * @param array<array-key, array{string, string}> $overrides Winner and overridden provider by destination.
     */
    private function reportOverrides(array $overrides): void
    {
        $counts = [];

        foreach ($overrides as [$winner, $loser]) {
            $counts[$winner][$loser] ??= 0;
            $counts[$winner][$loser]++;
        }

        foreach ($counts as $winner => $losers) {
            foreach ($losers as $loser => $count) {
                $this->out->writeStdout(
                    ConsoleMessage::SCAFFOLD_OVERRIDE->getMessage(
                        $winner,
                        $count,
                        ConsoleMessage::plural(
                            $count,
                            ConsoleMessage::FRAGMENT_FILE,
                            ConsoleMessage::FRAGMENT_FILES,
                        ),
                        $loser,
                    ),
                );
            }
        }
    }

    /**
     * Returns whether the provider stub of `$mapping` differs from the recorded `stub-hash`.
     *
     * @param FileMapping $mapping File mapping whose provider source is hashed.
     * @param LockEntry|null $existing Current lock entry, or `null` when untracked.
     *
     * @throws \RuntimeException when the provider source cannot be hashed.
     *
     * @return bool `true` when the recorded `stub-hash` differs from the current one, `false` when none is recorded.
     */
    private function stubChanged(FileMapping $mapping, array|null $existing): bool
    {
        $recorded = $existing['stub-hash'] ?? null;

        if ($recorded === null) {
            return false;
        }

        return $recorded !== Stub::hash($mapping);
    }

    /**
     * Converts a canonical absolute path to a project-relative one with forward slashes.
     *
     * @param string $absolutePath Absolute path to convert.
     * @param string $projectRoot Absolute path to the project root.
     *
     * @return string Relative path, or the absolute path when it lies outside the project root.
     */
    private static function toProjectRelative(string $absolutePath, string $projectRoot): string
    {
        $normalizedRoot = rtrim(str_replace('\\', '/', $projectRoot), '/') . '/';
        $normalizedPath = str_replace('\\', '/', $absolutePath);

        if (self::prefixMatches($normalizedPath . '/', $normalizedRoot, DIRECTORY_SEPARATOR === '\\')) {
            return substr($normalizedPath, strlen($normalizedRoot));
        }

        return $normalizedPath;
    }
}
