<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Support;

use PHPForge\Scaffold\Config\ProjectContext;
use PHPForge\Scaffold\Console\OutputWriter;
use PHPForge\Scaffold\Scaffold\Lock\{Hasher, LockFile};
use PHPForge\Scaffold\Services\{AddService, RemoveService};
use RuntimeException;

use function array_filter;
use function dirname;
use function file_put_contents;
use function is_dir;
use function is_file;
use function json_encode;
use function mkdir;
use function sprintf;
use function unlink;
use function var_export;

/**
 * Builds a consumer project with providers under `<root>/vendor` and a hand-written `scaffold-lock.json`, for the
 * inspection services and commands.
 *
 * @phpstan-import-type LockEntry from LockFile
 */
final readonly class InspectionProject
{
    /**
     * Creates the project over an existing root directory.
     *
     * @param string $root Absolute path to the project root; it must exist.
     */
    public function __construct(public string $root) {}

    /**
     * Runs `add` of `$layers`, or `remove` of the one layer in `$layers` or of the provider when it is empty, with
     * `--yes`.
     *
     * @param OutputWriter $out Output sink of the command.
     * @param string $command Command to run, `add` or `remove`.
     * @param string $package Composer package name of the provider.
     * @param list<string> $layers Layers given to `add`, or the one layer given to `remove`.
     *
     * @return int Exit code of the command.
     */
    public function change(OutputWriter $out, string $command, string $package, array $layers = []): int
    {
        return $command === 'add'
            ? (new AddService())->run($this->context(), $out, $package, true, false, $layers)
            : (new RemoveService())->run($this->context(), $out, $package, true, false, $layers[0] ?? '');
    }

    /**
     * Writes the root `composer.json` with the given `allowed-packages`, `ignore` and `layer`.
     *
     * @param list<string> $allowed Package names allowed to write scaffold files.
     * @param list<string> $ignore Destination patterns the project ignores.
     * @param array<string, list<string>> $layers Layers the project selects, keyed by package name.
     *
     * @return self Same project.
     */
    public function composer(array $allowed, array $ignore = [], array $layers = []): self
    {
        $scaffold = ['allowed-packages' => $allowed];

        if ($ignore !== []) {
            $scaffold['ignore'] = $ignore;
        }

        if ($layers !== []) {
            $scaffold['layer'] = $layers;
        }

        $this->write(
            'composer.json',
            json_encode(['extra' => ['scaffold' => $scaffold]], JSON_THROW_ON_ERROR),
        );

        return $this;
    }

    /**
     * Returns the context of the project, whose `composer.json` keeps the default vendor directory `<root>/vendor`.
     *
     * @return ProjectContext Context of the project.
     */
    public function context(): ProjectContext
    {
        return ProjectContext::create($this->root);
    }

    /**
     * Removes a project file.
     *
     * @param string $destination Path relative to the project root.
     *
     * @return self Same project.
     */
    public function delete(string $destination): self
    {
        unlink("{$this->root}/{$destination}");

        return $this;
    }

    /**
     * Writes a project file.
     *
     * @param string $destination Path relative to the project root.
     * @param string $content File content to write.
     *
     * @return self Same project.
     */
    public function file(string $destination, string $content): self
    {
        $this->write($destination, $content);

        return $this;
    }

    /**
     * Writes `vendor/composer/installed.php` listing the given packages with their versions.
     *
     * @param array<string, string> $versions Pretty versions keyed by package name.
     *
     * @return self Same project.
     */
    public function installed(array $versions): self
    {
        $packages = [];

        foreach ($versions as $name => $version) {
            $packages[$name] = ['pretty_version' => $version, 'install_path' => "{$this->root}/vendor/{$name}"];
        }

        $this->write(
            'vendor/composer/installed.php',
            '<?php return ' . var_export(['root' => [], 'versions' => $packages], true) . ';',
        );

        return $this;
    }

    /**
     * Installs `p/c`, whose layers `a`, `b` and `c` (groups `g1`, `g2`, `g3`) ship `a.txt`, `b.txt` and `c.txt`.
     *
     * @param string $first `composer` section of the layer `a`, as JSON.
     * @param string $second `composer` section of the layer `b`, as JSON.
     * @param array<string, list<string>> $requires Groups each layer requires, keyed by layer name.
     * @param string $third `composer` section of the layer `c`, as JSON.
     *
     * @return self Same project.
     */
    public function layered(string $first, string $second, array $requires = [], string $third = '{}'): self
    {
        $a = json_encode($requires['a'] ?? [], JSON_THROW_ON_ERROR);
        $b = json_encode($requires['b'] ?? [], JSON_THROW_ON_ERROR);

        $this->write('vendor/p/c/a.txt', "a\n");
        $this->write('vendor/p/c/b.txt', "b\n");
        $this->write('vendor/p/c/c.txt', "c\n");
        $this->write(
            'vendor/p/c/composer.json',
            <<<JSON
            {
                "name": "p/c",
                "extra": {
                    "scaffold": {
                        "layers": {
                            "a": {"group": "g1", "requires-groups": {$a}, "copy": ["a.txt"], "composer": {$first}},
                            "b": {"group": "g2", "requires-groups": {$b}, "copy": ["b.txt"], "composer": {$second}},
                            "c": {"group": "g3", "copy": ["c.txt"], "composer": {$third}}
                        }
                    }
                }
            }
            JSON,
        );

        return $this->installed(['p/c' => '1.0.0']);
    }

    /**
     * Returns the lock file of the project.
     *
     * @return LockFile Lock file of the project.
     */
    public function lock(): LockFile
    {
        return new LockFile($this->root);
    }

    /**
     * Writes a provider package with one stub per destination at `stubs/<destination>`.
     *
     * @param string $name Provider package name.
     * @param array<string, string> $files Stub contents keyed by destination.
     * @param array<string, string> $modes Manifest `modes` map.
     * @param array<string, string> $merge Manifest `merge` map.
     * @param list<string> $extends Manifest `extends` list.
     * @param list<string> $remove Manifest `remove` list.
     * @param array<string, array<array-key, mixed>> $composer Manifest `composer` contributions.
     *
     * @return self Same project.
     */
    public function provider(
        string $name,
        array $files,
        array $modes = [],
        array $merge = [],
        array $extends = [],
        array $remove = [],
        array $composer = [],
    ): self {
        $copy = [];

        foreach ($files as $destination => $content) {
            $copy[] = ['from' => "stubs/{$destination}", 'to' => $destination];

            $this->stub($name, $destination, $content);
        }

        $scaffold = ['copy' => $copy];

        if ($modes !== []) {
            $scaffold['modes'] = $modes;
        }

        if ($merge !== []) {
            $scaffold['merge'] = $merge;
        }

        if ($extends !== []) {
            $scaffold['extends'] = $extends;
        }

        if ($remove !== []) {
            $scaffold['remove'] = $remove;
        }

        if ($composer !== []) {
            $scaffold['composer'] = $composer;
        }

        $this->write(
            "vendor/{$name}/composer.json",
            json_encode(['name' => $name, 'extra' => ['scaffold' => $scaffold]], JSON_THROW_ON_ERROR),
        );

        return $this;
    }

    /**
     * Overwrites the stub of a destination in a provider package.
     *
     * @param string $provider Provider package name.
     * @param string $destination Destination path of the stub.
     * @param string $content Stub content to write.
     *
     * @return self Same project.
     */
    public function stub(string $provider, string $destination, string $content): self
    {
        $this->write("vendor/{$provider}/stubs/{$destination}", $content);

        return $this;
    }

    /**
     * Records a lock entry with the current disk hash and the current stub hash, merged with `$extra`.
     *
     * @param string $destination Destination path relative to the project root.
     * @param string $provider Provider package name.
     * @param string $mode Mode recorded in the entry.
     * @param array<string, bool|string|null> $extra Entry keys that replace or extend the computed ones.
     * @param string $version Version recorded for the provider.
     *
     * @return self Same project.
     */
    public function track(
        string $destination,
        string $provider,
        string $mode = 'replace',
        array $extra = [],
        string $version = '1.0.0',
    ): self {
        $lock = $this->lock();

        $data = $lock->read();

        $diskPath = "{$this->root}/{$destination}";
        $stubPath = "{$this->root}/vendor/{$provider}/stubs/{$destination}";

        $entry = [
            'hash' => is_file($diskPath) ? Hasher::hash($diskPath) : 'sha256:none',
            'provider' => $provider,
            'source' => "stubs/{$destination}",
            'mode' => $mode,
        ];

        if (is_file($stubPath)) {
            $entry['stub-hash'] = Hasher::hash($stubPath);
        }

        $data['providers'][$provider] = ['version' => $version, 'path' => "vendor/{$provider}"];
        /** @var LockEntry $tracked */
        $tracked = array_filter([...$entry, ...$extra], static fn(bool|string|null $value): bool => $value !== null);

        $data['files'][$destination] = $tracked;

        $lock->write($data);

        return $this;
    }

    /**
     * Writes `$content` to a path relative to the project root, creating parent directories.
     *
     * @param string $relative Path relative to the project root.
     * @param string $content Content to write.
     */
    private function write(string $relative, string $content): void
    {
        $path = "{$this->root}/{$relative}";
        $dir = dirname($path);

        if (!is_dir($dir) && !mkdir($dir, 0o777, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Could not create directory "%s".', $dir));
        }

        if (file_put_contents($path, $content) === false) {
            throw new RuntimeException(sprintf('Could not write "%s".', $path));
        }
    }
}
