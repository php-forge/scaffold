<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Support;

use Closure;
use PHPForge\Scaffold\Console\OutputWriter;

use function str_starts_with;

/**
 * In-memory {@see OutputWriter} that buffers writes like {@see BufferedOutputWriter} and runs a callback before it
 * buffers a stdout message that starts with a given prefix, so a test can change the disk at that moment of a command.
 */
final class HookedOutputWriter implements OutputWriter
{
    /**
     * Buffers all messages written to stderr.
     */
    public string $stderrBuffer = '';
    /**
     * Buffers all messages written to stdout.
     */
    public string $stdoutBuffer = '';

    /**
     * Creates the writer with the prefix that triggers the callback and the callback itself.
     *
     * @param string $prefix Start of the stdout message that triggers the callback.
     * @param Closure(): void $hook Callback run before each such message is buffered.
     */
    public function __construct(private readonly string $prefix, private readonly Closure $hook) {}

    /**
     * Writes a message to stderr followed by a single trailing `PHP_EOL`.
     *
     * @param string $message Message to write.
     */
    public function writeStderr(string $message): void
    {
        $this->stderrBuffer .= $message . PHP_EOL;
    }

    /**
     * Runs the callback when `$message` starts with the prefix, then writes it to stdout followed by a single trailing
     * `PHP_EOL`.
     *
     * @param string $message Message to write.
     */
    public function writeStdout(string $message): void
    {
        if (str_starts_with($message, $this->prefix)) {
            ($this->hook)();
        }

        $this->stdoutBuffer .= $message . PHP_EOL;
    }
}
