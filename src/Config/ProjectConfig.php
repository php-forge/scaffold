<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Config;

use JsonException;
use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Filesystem;
use PHPForge\Scaffold\Security\PathValidator;
use RuntimeException;

use function array_filter;
use function array_is_list;
use function array_unique;
use function array_values;
use function in_array;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;

/**
 * Represents the consumer settings read from the project `composer.json`: `extra.scaffold` and `config.vendor-dir`.
 */
final readonly class ProjectConfig
{
    /**
     * Creates consumer settings from scaffold configuration and the configured vendor-directory value.
     *
     * @param list<string> $allowedPackages Package names allowed to write scaffold files, in declaration order.
     * @param bool $auto Whether the Composer hooks scaffold automatically.
     * @param int $ignoredEntries Number of non-string `allowed-packages` entries that were ignored.
     * @param bool $declared Whether `extra.scaffold` is an object.
     * @param string|null $vendorDir Non-empty `config.vendor-dir` as written in `composer.json`, or `null` when unset.
     * @param list<string> $ignore Destination paths or glob patterns the project takes from no provider, with forward
     * slashes.
     * @param array<string, non-empty-list<string>> $layers Layers the project selects of each provider that ships
     * layers, keyed by package name, each name once.
     * @param array<string, string> $invalid First entry of a selection list that names no layer, encoded as JSON, keyed
     * by package name.
     */
    public function __construct(
        public array $allowedPackages = [],
        public bool $auto = true,
        public int $ignoredEntries = 0,
        public bool $declared = false,
        public string|null $vendorDir = null,
        public array $ignore = [],
        public array $layers = [],
        public array $invalid = [],
    ) {}

    /**
     * Reads the configuration from a `composer.json` file.
     *
     * @param string $path Absolute path to the project `composer.json`.
     *
     * @throws RuntimeException when the file is missing, unreadable, or not a JSON object.
     *
     * @return self Configuration from `extra.scaffold` and `config.vendor-dir`, or the defaults when they are absent.
     */
    public static function fromComposerJson(string $path): self
    {
        if (!is_file($path)) {
            throw new RuntimeException(
                Message::CONFIG_MANIFEST_NOT_FOUND->getMessage($path),
            );
        }

        $content = Filesystem::read($path, Message::CONFIG_MANIFEST_UNREADABLE->getMessage($path));

        try {
            $decoded = json_decode($content, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(
                Message::CONFIG_MANIFEST_INVALID_JSON->getMessage($path, $e->getMessage()),
                0,
                $e,
            );
        }

        if (!is_array($decoded)) {
            throw new RuntimeException(
                Message::CONFIG_MANIFEST_NOT_OBJECT->getMessage($path),
            );
        }

        $extra = $decoded['extra'] ?? [];

        $vendorDir = is_array($decoded['config'] ?? null) ? $decoded['config']['vendor-dir'] ?? null : null;

        $config = self::fromExtra(is_array($extra) ? $extra : []);

        return new self(
            $config->allowedPackages,
            $config->auto,
            $config->ignoredEntries,
            $config->declared,
            is_string($vendorDir) && $vendorDir !== '' ? $vendorDir : null,
            $config->ignore,
            $config->layers,
            $config->invalid,
        );
    }

    /**
     * Reads the configuration from the `extra` section of the root package; only an explicit `false` in `auto`
     * disables the Composer hooks, and `ignore` entries that are not non-empty strings are dropped.
     *
     * @param array<mixed> $extra `extra` section of the root package.
     *
     * @return self Configuration from `extra.scaffold`, or the defaults when it is absent or not an object.
     */
    public static function fromExtra(array $extra): self
    {
        $scaffold = $extra['scaffold'] ?? null;

        if (!is_array($scaffold)) {
            return new self();
        }

        $rawAllowed = $scaffold['allowed-packages'] ?? null;

        $allowed = [];
        $ignored = 0;

        if (is_array($rawAllowed)) {
            foreach ($rawAllowed as $item) {
                if (!is_string($item)) {
                    $ignored++;
                } elseif (!in_array($item, $allowed, true)) {
                    // A name listed again counts once, at its first position.
                    $allowed[] = $item;
                }
            }
        }

        $rawIgnore = $scaffold['ignore'] ?? null;

        $ignore = [];

        if (is_array($rawIgnore)) {
            foreach ($rawIgnore as $pattern) {
                if (is_string($pattern) && $pattern !== '') {
                    $ignore[] = PathValidator::normalize($pattern);
                }
            }
        }

        $rawLayers = $scaffold['layer'] ?? null;
        $layers = [];
        $invalid = [];

        foreach (is_array($rawLayers) ? $rawLayers : [] as $package => $layer) {
            // A project selects layers of a provider by name, one or a list of them; anything else selects none, but a
            // list with an entry that names no layer is a mistake, reported when the provider loads.
            $names = is_string($layer) ? [$layer] : $layer;

            if (!is_string($package) || !is_array($names) || $names === [] || !array_is_list($names)) {
                continue;
            }

            $valid = array_filter($names, static fn(mixed $name): bool => is_string($name) && $name !== '');

            if ($valid !== [] && (is_array($layer) || $valid === $names)) {
                $layers[$package] = array_values(array_unique($valid));
            }

            foreach (is_array($layer) ? $names : [] as $name) {
                if (!in_array($name, $valid, true)) {
                    $invalid[$package] = (string) json_encode($name);

                    break;
                }
            }
        }

        return new self(
            $allowed,
            ($scaffold['auto'] ?? null) !== false,
            $ignored,
            true,
            null,
            $ignore,
            $layers,
            $invalid,
        );
    }

    /**
     * Returns whether `$packageName` is listed in `allowed-packages`.
     *
     * @param string $packageName Package name to check.
     *
     * @return bool `true` when the package is allowed to write scaffold files, `false` otherwise.
     */
    public function isAllowed(string $packageName): bool
    {
        return in_array($packageName, $this->allowedPackages, true);
    }

    /**
     * Returns the layers the project selects of a provider.
     *
     * @param string $packageName Package name of the provider.
     *
     * @return list<string> Names of the layers in the order the project lists them, each once; empty when the project
     * selects none of that provider.
     */
    public function layers(string $packageName): array
    {
        return $this->layers[$packageName] ?? [];
    }

    /**
     * Returns the layers the project selects of a provider, for loading it.
     *
     * @param string $packageName Package name of the provider.
     *
     * @throws RuntimeException when the selection is a list with an entry that names no layer.
     *
     * @return list<string> Names of the layers, as {@see self::layers()} returns them.
     */
    public function selection(string $packageName): array
    {
        if (isset($this->invalid[$packageName])) {
            throw new RuntimeException(
                Message::CONFIG_LAYER_SELECTION_INVALID->getMessage($packageName, $this->invalid[$packageName]),
            );
        }

        return $this->layers($packageName);
    }
}
