<?php

declare(strict_types=1);

namespace Phprun\Process;

use Phprun\Exception\PhprunException;

/**
 * Drives the real process table.
 */
final class SystemProcessRunner implements ProcessRunner
{
    public function run(array $command, string $cwd): int
    {
        $process = proc_open($command, [0 => STDIN, 1 => STDERR, 2 => STDERR], $pipes, $cwd);

        if (!is_resource($process)) {
            throw new PhprunException('failed to spawn ' . $command[0]);
        }

        return proc_close($process);
    }

    public function execute(array $command, array $env): int
    {
        // Merge the passed environment with the current environment so that
        // system-critical variables (PATH, HOME, etc.) are preserved while
        // the caller can set specific variables for the command.
        $mergedEnv = array_merge((array) getenv(), $env);

        // Replacing the process image keeps signals, TTY and exit codes
        // behaving exactly as if the user had invoked the script directly.
        if (function_exists('pcntl_exec')) {
            pcntl_exec($command[0], array_slice($command, 1), $mergedEnv);

            throw new PhprunException('exec failed: ' . $command[0]);
        }

        $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, null, $mergedEnv);

        if (!is_resource($process)) {
            throw new PhprunException('failed to spawn ' . $command[0]);
        }

        return proc_close($process);
    }

    public function locate(string $name): ?string
    {
        $path = shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null');

        if (!is_string($path)) {
            return null;
        }

        $path = trim($path);

        return $path === '' ? null : $path;
    }
}
