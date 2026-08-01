<?php

declare(strict_types=1);

namespace Phprun\Process;

use Phprun\Exception\PhprunException;

/**
 * The boundary between phprun and the operating system's process table.
 *
 * Everything that spawns or replaces a process goes through here, so that
 * tests can drive the whole tool without Composer, a network, or a fork.
 */
interface ProcessRunner
{
    /**
     * Run a command to completion, redirecting its stdout to stderr.
     *
     * The redirect matters: Composer writes progress to stdout, and stdout
     * belongs to the script phprun is about to run.
     *
     * @param list<string> $command
     *
     * @return int The command's exit status.
     *
     * @throws PhprunException When the process cannot be spawned.
     */
    public function run(array $command, string $cwd): int;

    /**
     * Hand this process over to $command.
     *
     * Returns only where process handover is unavailable, in which case the
     * command ran as a child with stdio passed through.
     *
     * @param list<string>          $command
     * @param array<string, string> $env
     *
     * @throws PhprunException When the process cannot be spawned or replaced.
     */
    public function execute(array $command, array $env): int;

    /**
     * Resolve an executable name against PATH.
     *
     * @return string|null Absolute path, or null when not found.
     */
    public function locate(string $name): ?string;
}
