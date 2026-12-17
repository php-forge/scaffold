<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

use PHPForge\Scaffold\Config\{ProjectConfig, VendorDirResolver};
use PHPForge\Scaffold\Console\{ExitCode, Message, OutputWriter, Table};
use PHPForge\Scaffold\Scaffold\Lock\LockFile;
use RuntimeException;

use function array_fill_keys;
use function array_keys;
use function implode;

/**
 * Lists scaffold providers recorded in `scaffold-lock.json` with their file counts and the layers the project selects.
 */
final class ProvidersService
{
    /**
     * Returns the number of tracked files of every provider recorded in the lock file.
     *
     * @param string $projectRoot Absolute path to the project root.
     *
     * @throws \RuntimeException when the lock file cannot be read.
     *
     * @return array<string, int> Number of tracked files by provider name.
     */
    public function getProviders(string $projectRoot): array
    {
        $data = (new LockFile($projectRoot))->read();

        // Providers without tracked files still appear, with a count of zero.
        $providers = array_fill_keys(array_keys($data['providers']), 0);

        foreach ($data['files'] as $entry) {
            $name = $entry['provider'];
            $providers[$name] = ($providers[$name] ?? 0) + 1;
        }

        return $providers;
    }

    /**
     * Renders the providers table, with empty layers while `extra.scaffold` cannot be read.
     *
     * @param string $projectRoot Absolute path to the project root directory.
     * @param OutputWriter $out Output sink used for stdout writes.
     *
     * @throws \RuntimeException when the lock file cannot be read.
     *
     * @return int `0` on success.
     */
    public function run(string $projectRoot, OutputWriter $out): int
    {
        $providers = $this->getProviders($projectRoot);

        if ($providers === []) {
            $out->writeStdout(
                Message::PROVIDERS_NONE->getMessage(),
            );

            return ExitCode::Ok->value;
        }

        try {
            $config = ProjectConfig::fromComposerJson(VendorDirResolver::manifestPath($projectRoot));
        } catch (RuntimeException) {
            // The lock is listed also while the project configuration is malformed, without the layers it selects.
            $config = new ProjectConfig();
        }

        $rows = [];

        foreach ($providers as $name => $count) {
            $rows[] = [$name, (string) $count, implode(', ', $config->layers($name))];
        }

        foreach (Table::render(['Provider', 'Files', 'Layers'], $rows) as $line) {
            $out->writeStdout(
                $line,
            );
        }

        return ExitCode::Ok->value;
    }
}
