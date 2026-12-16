<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Config;

use PHPForge\Scaffold\Security\PathValidator;

use function dirname;
use function is_file;
use function rtrim;

/**
 * Finds the project root by walking up from a directory to the nearest one that contains the Composer manifest.
 */
final class ProjectRootFinder
{
    /**
     * Returns the nearest directory, from `$directory` upward, that holds the manifest named by `manifestName()`.
     *
     * @param string $directory Absolute path of the directory where the search starts.
     *
     * @return string|null Absolute path of the project root, or `null` when no manifest is found.
     */
    public static function find(string $directory): string|null
    {
        $manifest = VendorDirResolver::manifestName();

        if (PathValidator::isAbsolute($manifest)) {
            return is_file($manifest) ? dirname($manifest) : null;
        }

        $current = rtrim($directory, '/\\');

        if ($current === '') {
            $current = DIRECTORY_SEPARATOR;
        }

        // The loop ends on the directory that holds the manifest, so the method ends on a reached line.
        while (!is_file($current . DIRECTORY_SEPARATOR . $manifest)) {
            $parent = dirname($current);

            if ($parent === $current) {
                return null;
            }

            $current = $parent;
        }

        return $current;
    }
}
