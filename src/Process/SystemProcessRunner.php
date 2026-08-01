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
        // Replacing the process image keeps signals, TTY and exit codes
        // behaving exactly as if the user had invoked the script directly.
        if (function_exists('pcntl_exec')) {
            pcntl_exec($command[0], array_slice($command, 1), $env);

            throw new PhprunException('exec failed: ' . $command[0]);
        }

        $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, null, $env);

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

        if ($path === '') {
            return null;
        }

        // command -v returns whatever PATH entry matched, verbatim. A
        // relative entry (e.g. '.' or './tools' in PATH) would otherwise
        // come back as something like './composer.phar', which Provisioner
        // then runs with cwd set to the cache environment directory rather
        // than the invocation directory — resolve it to an absolute path.
        $resolved = realpath($path);

        return $resolved === false ? null : $resolved;
    }
}
