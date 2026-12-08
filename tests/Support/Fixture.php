<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Support;

use RuntimeException;

use function file_get_contents;
use function sprintf;

/**
 * Reads the fixture documents under `tests/Fixtures`.
 */
final class Fixture
{
    /**
     * Returns a JSON document of `tests/Fixtures/json` byte for byte: its indentation and its final line ending are
     * what the tests that read it are about.
     *
     * @param string $path Path relative to `tests/Fixtures/json`.
     *
     * @throws RuntimeException when the fixture cannot be read.
     *
     * @return string Content of the fixture.
     */
    public static function json(string $path): string
    {
        $content = @file_get_contents(__DIR__ . "/../Fixtures/json/{$path}");

        if ($content === false) {
            throw new RuntimeException(sprintf('Could not read JSON fixture "%s".', $path));
        }

        return $content;
    }
}
