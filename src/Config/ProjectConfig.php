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
use function array_key_exists;
use function array_map;
use function array_unique;
use function array_values;
use function in_array;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;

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
     * @param bool $declared Whether `extra.scaffold` is present.
     * @param string|null $vendorDir Non-empty `config.vendor-dir` as written in `composer.json`, or `null` when unset.
     * @param list<string> $ignore Destination paths or glob patterns the project takes from no provider, with forward
     * slashes.
     * @param array<string, non-empty-list<string>> $layers Layers the project selects of each provider that ships
     * layers, keyed by package name, each name once.
     * @param int $ignoredEntries Always `0`; the hook of 0.6, still in memory while Composer updates scaffold, reads it.
     */
    public function __construct(
        public array $allowedPackages = [],
        public bool $auto = true,
        public bool $declared = false,
        public string|null $vendorDir = null,
        public array $ignore = [],
        public array $layers = [],
        public int $ignoredEntries = 0,
    ) {}

    /**
     * Reads the configuration from a `composer.json` file.
     *
     * @param string $path Absolute path to the project `composer.json`.
     *
     * @throws RuntimeException when the file is missing, unreadable, or not a JSON object, or `extra.scaffold` is
     * malformed.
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
            $config->declared,
            is_string($vendorDir) && $vendorDir !== '' ? $vendorDir : null,
            $config->ignore,
            $config->layers,
        );
    }

    /**
     * Reads the configuration from the `extra` section of the root package; only an explicit `false` in `auto`
     * disables the Composer hooks.
     *
     * @param array<mixed> $extra `extra` section of the root package.
     *
     * @throws RuntimeException when `extra.scaffold`, `allowed-packages`, `ignore`, `layer` or a selection in it is
     * not of the kind it holds.
     *
     * @return self Configuration from `extra.scaffold`, or the defaults when it is absent.
     */
    public static function fromExtra(array $extra): self
    {
        if (!array_key_exists('scaffold', $extra)) {
            return new self();
        }

        $scaffold = $extra['scaffold'];

        if (!self::isObject($scaffold)) {
            throw self::invalid('extra.scaffold', 'an object');
        }

        $allowed = array_key_exists('allowed-packages', $scaffold) ? $scaffold['allowed-packages'] : [];

        if (!self::isNames($allowed)) {
            throw self::invalid('extra.scaffold.allowed-packages', 'a list of package names');
        }

        $ignore = array_key_exists('ignore', $scaffold) ? $scaffold['ignore'] : [];

        if (!self::isNames($ignore)) {
            throw self::invalid('extra.scaffold.ignore', 'a list of non-empty paths or glob patterns');
        }

        $selections = array_key_exists('layer', $scaffold) ? $scaffold['layer'] : [];

        if (!self::isObject($selections)) {
            throw self::invalid('extra.scaffold.layer', 'an object keyed by package name');
        }

        $layers = [];

        foreach ($selections as $package => $layer) {
            $names = is_string($layer) ? [$layer] : $layer;

            if (!is_string($package) || $names === [] || !self::isNames($names)) {
                throw self::invalid(
                    "extra.scaffold.layer.{$package}",
                    'a layer name or a non-empty list of layer names',
                );
            }

            $layers[$package] = array_values(array_unique($names));
        }

        return new self(
            // A name listed again counts once, at its first position.
            array_values(array_unique($allowed)),
            ($scaffold['auto'] ?? null) !== false,
            true,
            null,
            array_map(PathValidator::normalize(...), $ignore),
            $layers,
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
     * Returns the error for a key of `extra.scaffold` that does not hold what it must.
     *
     * @param string $key Key path, such as `extra.scaffold.ignore`.
     * @param string $expected What the key must hold.
     *
     * @return RuntimeException Error that names the key.
     */
    private static function invalid(string $key, string $expected): RuntimeException
    {
        return new RuntimeException(
            Message::CONFIG_SCAFFOLD_INVALID->getMessage($key, $expected),
        );
    }

    /**
     * Returns whether `$value` is a list of non-empty strings.
     *
     * @param mixed $value Raw value.
     *
     * @return bool `true` for a list, possibly empty, whose entries are non-empty strings; `false` otherwise.
     *
     * @phpstan-assert-if-true list<non-empty-string> $value
     */
    private static function isNames(mixed $value): bool
    {
        return is_array($value)
            && array_is_list($value)
            && array_filter($value, static fn(mixed $name): bool => !is_string($name) || $name === '') === [];
    }

    /**
     * Returns whether `$value` decodes a JSON object: an array that is empty or not a list.
     *
     * @param mixed $value Raw value.
     *
     * @return bool `true` for an object, `false` otherwise.
     *
     * @phpstan-assert-if-true array<mixed> $value
     */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }
}
