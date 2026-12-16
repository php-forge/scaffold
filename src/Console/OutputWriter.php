<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Console;

/**
 * Writes service messages to standard output or standard error, one line per message.
 */
interface OutputWriter
{
    /**
     * Writes `$message` and a newline to the standard error stream.
     *
     * @param string $message Message without a trailing newline.
     */
    public function writeStderr(string $message): void;

    /**
     * Writes `$message` and a newline to the standard output stream.
     *
     * @param string $message Message without a trailing newline.
     */
    public function writeStdout(string $message): void;
}
