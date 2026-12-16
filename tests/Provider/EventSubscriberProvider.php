<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

/**
 * Data provider for {@see \PHPForge\Scaffold\EventSubscriber} test cases.
 */
final class EventSubscriberProvider
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function autoEnabledExtra(): iterable
    {
        yield 'no scaffold block' => [[]];
        yield 'explicit auto true' => [['scaffold' => ['auto' => true]]];
    }
}
