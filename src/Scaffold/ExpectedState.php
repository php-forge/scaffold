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
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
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
 * Represents the file mappings the allowed and installed providers ship now, merged as {@see ScaffoldRunner} does.
 *
 * @phpstan-import-type LockEntry from LockFile
 * @phpstan-import-type LockProvider from LockFile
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
     * @param array<string, list<string>> $removed Destinations that later providers `remove`, by failed provider.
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
     * @return array<array-key, FileMapping> Mappings keyed by destination, integer-like ones as integer keys.
     */
    public function all(): array
    {
        return $this->mappings;
    }

    /**
     * Loads the manifests of every allowed and installed provider and merges their mappings.
     *
     * @param ProjectContext $context Project whose providers are loaded.
     * @param array<string, LockProvider> $lockProviders `providers` map of `scaffold-lock.json`.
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

            $layers = $context->config->layers($name);

            try {
                $manifest = $loader->manifestFromPath(
                    $name,
                    $provider->installPath ?? throw new LogicException(
                        Message::PROVIDER_INSTALL_PATH_MISSING->getMessage($name),
                    ),
                    $layers,
                );

                $validator->validateMappings($manifest->mappings, $context->projectRoot);

                $manifests[$name] = $manifest;

                // Layers that give one key of composer.json different values stop `add`; their files still apply.
                if (count($layers) > 1) {
                    try {
                        $loader->contributions($manifest, $provider->installPath, $layers);
                    } catch (RuntimeException $e) {
                        $warnings[] = ConsoleMessage::SCAFFOLD_LAYER_CONFLICT->getMessage($name, $e->getMessage());
                        $warnings[] = ConsoleMessage::repair($e, $name);
                    }
                }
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

            // A provider that extends one that failed fails too; the order puts every base first.
            foreach ($manifest->extends as $base) {
                if (isset($reasons[$base])) {
                    $reasons[$name] = Message::MANIFEST_EXTENDS_UNAVAILABLE->getMessage($base);
                    $warnings[] = Message::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage($name, $reasons[$name]);

                    continue 2;
                }
            }

            // Merged on a copy: a provider whose layers cannot stack on the inherited mode contributes nothing.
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
     * Returns the stderr lines that announce the orphans of `$files`, listing at most ten.
     *
     * @param array<array-key, LockEntry> $files `files` map of `scaffold-lock.json`.
     *
     * @return list<string> Lines prefixed with `[scaffold]`, empty when there is no orphan.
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
            $lines[] = ConsoleMessage::SCAFFOLD_ORPHAN_ENTRY->getMessage((string) $destination, $entry['provider']);
        }

        if ($total > self::ORPHAN_LIST_LIMIT) {
            $lines[] = ConsoleMessage::SCAFFOLD_ORPHAN_MORE->getMessage($total - self::ORPHAN_LIST_LIMIT);
        }

        return $lines;
    }

    /**
     * Returns the lock entries no allowed and installed provider ships anymore, leaving out ejected ones.
     *
     * @param array<array-key, LockEntry> $files `files` map of `scaffold-lock.json`.
     *
     * @return array<array-key, LockEntry> Orphan entries keyed by destination, in lock order.
     */
    public function orphans(array $files): array
    {
        $orphans = [];

        foreach ($files as $destination => $entry) {
            // PHP turns integer-like destinations ("123") into integer array keys.
            if (($entry['ejected'] ?? false) === true || $this->mapping((string) $destination) !== null) {
                continue;
            }

            // A failed provider may still ship its files, except the ones taken away from it.
            if ($this->shipsUnknown((string) $destination, $entry['provider'])) {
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
     * @return string|null Reason of the failure, or `null` for a provider that did not fail.
     */
    public function reason(string $provider): string|null
    {
        return $this->reasons[$provider] ?? null;
    }

    /**
     * Returns whether a provider whose manifest failed to load may still ship `$destination`.
     *
     * @param string $destination Project-relative destination path without an expected mapping.
     * @param string $provider Provider recorded for the destination.
     *
     * @return bool `true` when the provider failed to load and nothing takes the destination away from it.
     */
    public function shipsUnknown(string $destination, string $provider): bool
    {
        return $this->hasFailed($provider)
            && !Glob::matchesAny($this->ignore, $destination)
            && !Glob::matchesAny($this->removed[$provider] ?? [], $destination);
    }
}
