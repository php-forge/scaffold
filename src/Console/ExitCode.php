<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Console;

/**
 * Represents the exit codes that scaffold services return to the console commands.
 */
enum ExitCode: int
{
    /**
     * Reports a failure.
     */
    case Error = 1;

    /**
     * Reports success, including a preview or a run that changes nothing.
     */
    case Ok = 0;
}
