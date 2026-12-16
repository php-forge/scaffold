<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use Composer\Script\ScriptEvents;

/**
 * Data provider for {@see \PHPForge\Scaffold\EventSubscriber} test cases.
 */
final class PostCreateProjectProvider
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function installEvents(): iterable
    {
        yield 'post-install-cmd' => [ScriptEvents::POST_INSTALL_CMD];
        yield 'post-update-cmd' => [ScriptEvents::POST_UPDATE_CMD];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function scaffoldEvents(): iterable
    {
        yield 'post-create-project-cmd' => [ScriptEvents::POST_CREATE_PROJECT_CMD];
        yield from self::installEvents();
    }
}
