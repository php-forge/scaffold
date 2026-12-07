<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold\ThreeWay;

use function array_map;
use function is_resource;
use function proc_close;
use function proc_open;
use function stream_get_contents;

use const DIRECTORY_SEPARATOR;

/**
 * Runs git commands for the three-way merge and returns what they print.
 */
final readonly class Git
{
    /**
     * Creates the runner.
     *
     * @param string $executable Git executable to run.
     */
    public function __construct(private string $executable = 'git') {}

    /**
     * Runs git with the given arguments and waits for it to finish.
     *
     * @param list<string> $arguments Arguments after the executable; no shell interprets them.
     * @param string $directory Working directory of the command.
     *
     * @return array{code: int, output: string}|null Exit code and standard output of the command, or `null` when git
     * could not be started.
     */
    public function run(array $arguments, string $directory): array|null
    {
        $process = @proc_open(
            [$this->executable, ...$arguments],
            [
                1 => ['pipe', 'w'],
                // the diagnostics of git go to the null device: a pipe nobody reads blocks git once it is full.
                2 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'w'],
            ],
            $pipes,
            $directory,
        );

        if (!is_resource($process)) {
            return null;
        }

        $outputs = array_map(static fn($pipe): string => (string) stream_get_contents($pipe), $pipes);

        return [
            'code' => proc_close($process),
            'output' => $outputs[1] ?? '',
        ];
    }
}
