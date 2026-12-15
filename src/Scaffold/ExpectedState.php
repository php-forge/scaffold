<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold;

use LogicException;
use PHPForge\Scaffold\Config\ProjectContext;
use PHPForge\Scaffold\Console\Message as ConsoleMessage;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Manifest\{
    FileMapping,
    Glob,
    ManifestExpander,
    ManifestLoader,
    ManifestSchema,
    ProviderManifest,
};
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function array_reverse;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function is_string;

/**
 * Represents the file mappings that the allowed and installed providers ship now, merged with the rule of
 * {@see ScaffoldRunner}.
 */
final readonly class ExpectedState
{
    /**
     * Maximum number of orphaned files that {@see self::orphanReport()} lists by name.
     */
    private const int ORPHAN_LIST_LIMIT = 10;

    /**
     * Creates an expected state from merged mappings and provider diagnostics.
     *
     * @param array<array-key, FileMapping> $mappings Expected mappings keyed by destination.
     * @param list<string> $failedProviders Allowed and installed providers whose manifest could not be loaded.
     * @param list<string> $warnings Messages about provider roots and manifests, prefixed with `[scaffold]`.
     * @param list<string> $ignore Destination paths or glob patterns the project takes from no provider.
     * @param array<string, list<string>> $removed Destination paths or glob patterns that the providers listed after
     * a failed provider take away with `remove`, keyed by the failed provider.
     * @param array<string, string> $reasons Why each failed provider contributes nothing, keyed by provider name.
     */
    public function __construct(
        private array $mappings,
        private array $failedProviders = [],
        public array $warnings = [],
        private array $ignore = [],
        private array $removed = [],
        private array $reasons = [],
    ) {}

    /**
     * Returns every expected mapping keyed by destination, in `allowed-packages` and manifest order.
     *
     * @return array<array-key, FileMapping> Mappings keyed by destination; integer-like destinations (`"123"`) are
     * integer keys.
     */
    public function all(): array
    {
        return $this->mappings;
    }

    /**
     * Loads the manifests of every allowed and installed provider, in `allowed-packages` order.
     *
     * @param ProjectContext $context Project whose providers are loaded.
     * @param array<string, mixed> $lockProviders `providers` map of `scaffold-lock.json`, used for recorded paths.
     * @param ManifestLoader $loader Loads the provider manifests into file mappings.
     *
     * @return self Merged mappings, the providers whose manifest failed to load, and their warnings.
     */
    public static function build(
        ProjectContext $context,
        array $lockProviders,
        ManifestLoader $loader = new ManifestLoader(new ManifestSchema(), new ManifestExpander()),
    ): self {
        $resolved = $context->providers($lockProviders);

        $manifests = [];
        $reasons = [];
        $warnings = [];
        $validator = new PathValidator();

        foreach ($resolved['providers'] as $name => $provider) {
            if (isset($resolved['warnings'][$name])) {
                $warnings[] = $resolved['warnings'][$name];
            }

            try {
                $manifest = $loader->manifestFromPath(
                    $name,
                    $provider->installPath ?? throw new LogicException(
                        Message::PROVIDER_INSTALL_PATH_MISSING->getMessage($name),
                    ),
                    $context->config->selection($name),
                );

                $validator->validateMappings($manifest->mappings, $context->projectRoot);

                $manifests[$name] = $manifest;
            } catch (Throwable $e) {
                $reasons[$name] = $e->getMessage();
                $warnings[] = Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage($name, $e->getMessage());
                $warnings[] = ConsoleMessage::repair($e, $name);
            }
        }

        $extends = array_map(static fn(ProviderManifest $manifest): array => $manifest->extends, $manifests);

        // Without `extends` the allowed list is applied as it is written, like a real run.
        $order = array_filter($extends) === []
            ? ['order' => $context->config->allowedPackages, 'rejected' => []]
            : ProviderOrder::resolve(array_keys($manifests), $extends);

        // A provider whose `extends` cannot be honored contributes nothing, like one whose manifest failed to load.
        foreach ($order['rejected'] as $name => $reason) {
            $reasons[$name] = $reason;
            $warnings[] = Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage($name, $reason);
        }

        $merged = [];

        foreach ($order['order'] as $name) {
            $manifest = $manifests[$name] ?? new ProviderManifest([]);

            // A provider that layers on one that failed fails too, as it would if the manifest of its base had not
            // loaded; the order puts every base first, so the failure reaches each provider that extends it in turn.
            foreach ($manifest->extends as $base) {
                if (isset($reasons[$base])) {
                    $reasons[$name] = Message::MANIFEST_EXTENDS_UNAVAILABLE->getMessage($base);
                    $warnings[] = Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage($name, $reasons[$name]);

                    continue 2;
                }
            }

            // Merged on a copy: a provider whose layers cannot stack on the mode they inherit contributes nothing, like
            // one whose manifest failed to load.
            $next = $merged;

            try {
                MappingMerger::remove($next, $manifest->remove);
                MappingMerger::merge($next, $manifest->mappings);
            } catch (RuntimeException $e) {
                $reasons[$name] = $e->getMessage();
                $warnings[] = Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage($name, $e->getMessage());

                continue;
            }

            $merged = $next;
        }

        // The project has the last word: a destination it ignores is expected from no provider.
        MappingMerger::remove($merged, $context->config->ignore);

        $failed = [];

        foreach ($resolved['providers'] as $name => $_) {
            if (isset($reasons[$name])) {
                $failed[] = $name;
            }
        }

        $removed = [];
        $later = [];

        // Walked backwards, so each failed provider collects the removals of the providers listed after it.
        foreach (array_reverse($context->config->allowedPackages) as $name) {
            if (in_array($name, $failed, true)) {
                $removed[$name] = $later;
            } elseif (in_array($name, $order['order'], true)) {
                $later = [...$later, ...($manifests[$name] ?? new ProviderManifest([]))->remove];
            }
        }

        return new self($merged, $failed, array_values(array_filter($warnings, is_string(...))), $context->config->ignore, $removed, $reasons);
    }

    /**
     * Returns the allowed and installed providers whose manifest could not be loaded.
     *
     * @return list<string> Provider names in `allowed-packages` order.
     */
    public function failedProviders(): array
    {
        return $this->failedProviders;
    }

    /**
     * Returns whether the manifest of `$provider` could not be loaded.
     *
     * @param string $provider Provider package name.
     *
     * @return bool `true` when the provider manifest failed to load, `false` otherwise.
     */
    public function hasFailed(string $provider): bool
    {
        return in_array($provider, $this->failedProviders, true);
    }

    /**
     * Returns the expected mapping of `$destination`, or `null` when no allowed and installed provider ships it.
     *
     * @param string $destination Destination path relative to the project root.
     *
     * @return FileMapping|null Expected mapping, or `null` when no allowed and installed provider ships it.
     */
    public function mapping(string $destination): FileMapping|null
    {
        return $this->mappings[$destination] ?? null;
    }

    /**
     * Returns the stderr lines that announce the orphans of `$files`: a header with the count and the `prune` hint,
     * at most ten destinations with their provider, and the number of the others.
     *
     * @param array<array-key, array<array-key, mixed>> $files `files` map of `scaffold-lock.json`.
     *
     * @return list<string> Lines prefixed with `[scaffold]`; empty when there is no orphan.
     */
    public function orphanReport(array $files): array
    {
        $orphans = $this->orphans($files);

        $total = count($orphans);

        if ($total === 0) {
            return [];
        }

        $lines = [
            ConsoleMessage::SCAFFOLD_ORPHAN_HEADER->getMessage(
                $total,
                ConsoleMessage::plural($total, ConsoleMessage::FRAGMENT_FILE, ConsoleMessage::FRAGMENT_FILES),
            ),
        ];

        foreach (array_slice($orphans, 0, self::ORPHAN_LIST_LIMIT, true) as $destination => $entry) {
            $provider = $entry['provider'] ?? null;

            $lines[] = ConsoleMessage::SCAFFOLD_ORPHAN_ENTRY->getMessage(
                (string) $destination,
                is_string($provider) ? $provider : ConsoleMessage::FRAGMENT_UNKNOWN_PROVIDER->getMessage(),
            );
        }

        if ($total > self::ORPHAN_LIST_LIMIT) {
            $lines[] = ConsoleMessage::SCAFFOLD_ORPHAN_MORE->getMessage($total - self::ORPHAN_LIST_LIMIT);
        }

        return $lines;
    }

    /**
     * Returns the lock entries that no allowed and installed provider ships anymore; ejected entries are never
     * orphans, and neither are the entries of a provider whose manifest could not be loaded unless their destination
     * is taken away from it.
     *
     * @template TEntry of array<array-key, mixed>
     *
     * @param array<array-key, TEntry> $files `files` map of `scaffold-lock.json`.
     *
     * @return array<array-key, TEntry> Orphan entries keyed by destination, in lock order; integer-like destinations
     * (`"123"`) are integer keys.
     */
    public function orphans(array $files): array
    {
        $orphans = [];

        foreach ($files as $destination => $entry) {
            // PHP turns integer-like destinations ("123") into integer array keys.
            if (($entry['ejected'] ?? false) === true || $this->mapping((string) $destination) !== null) {
                continue;
            }

            $provider = $entry['provider'] ?? null;

            // A failed provider may still ship its files, except the ones taken away from it.
            if (is_string($provider) && $this->shipsUnknown((string) $destination, $provider)) {
                continue;
            }

            $orphans[$destination] = $files[$destination];
        }

        return $orphans;
    }

    /**
     * Returns why a provider contributes nothing.
     *
     * @param string $provider Provider package name.
     *
     * @return string|null Reason, as {@see Message::SCAFFOLD_MANIFEST_LOAD_FAILED} reports it; `null` for a provider
     * that did not fail.
     */
    public function reason(string $provider): string|null
    {
        return $this->reasons[$provider] ?? null;
    }

    /**
     * Returns whether it is unknown that `$provider` still ships `$destination`: its manifest could not be loaded,
     * and neither the project's `ignore` nor the `remove` of a provider listed after it takes the destination away.
     *
     * @param string $destination Project-relative destination path with forward slashes, without an expected mapping.
     * @param string $provider Provider recorded for the destination.
     *
     * @return bool `true` when the provider failed to load and may still ship the destination, `false` when the
     * provider loaded or the destination is taken away from it.
     */
    public function shipsUnknown(string $destination, string $provider): bool
    {
        return $this->hasFailed($provider)
            && !Glob::matchesAny($this->ignore, $destination)
            && !Glob::matchesAny($this->removed[$provider] ?? [], $destination);
    }
}
