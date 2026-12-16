<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

/**
 * Data provider for {@see \PHPForge\Scaffold\Console\ComposerIoWriter}, {@see \PHPForge\Scaffold\EventSubscriber},
 * {@see \PHPForge\Scaffold\Plugin} and {@see \PHPForge\Scaffold\Scaffold\Scaffolder} test cases.
 */
final class ComposerFreeRuntimeProvider
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function adapterOnlyReferences(): iterable
    {
        yield 'Composer adapter classes' => ['/\b(?:Scaffolder|EventSubscriber|ComposerIoWriter)\b(?!::)/'];
        yield 'Composer classes other than InstalledVersions' => ['/Composer\\\\(?!InstalledVersions\b)[A-Za-z]+/'];
    }
}
