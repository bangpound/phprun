<?php

declare(strict_types=1);

namespace Phprun\Tests\Support;

use Phprun\Process\ProcessRunner;

/**
 * Records invocations instead of touching the process table.
 */
final class FakeProcessRunner implements ProcessRunner
{
    /** @var list<array{command: list<string>, cwd: string}> */
    public array $runs = [];

    /** @var list<array{command: list<string>, env: array<string, string>}> */
    public array $executions = [];

    /** @var array<string, string> */
    private array $binaries = [];

    private int $runExitCode = 0;

    /** @var (callable(list<string>, string): void)|null */
    private $onRun = null;

    public function __construct(string ...$availableBinaries)
    {
        foreach ($availableBinaries as $binary) {
            $this->binaries[$binary] = '/usr/bin/' . $binary;
        }
    }

    /**
     * Make run() report this exit status from now on.
     */
    public function failRunsWith(int $exitCode): void
    {
        $this->runExitCode = $exitCode;
    }

    /**
     * Side effect to perform on every run() — typically creating the files a
     * real invocation of the command would have created.
     *
     * @param callable(list<string>, string): void $callback
     */
    public function onRun(callable $callback): void
    {
        $this->onRun = $callback;
    }

    public function run(array $command, string $cwd): int
    {
        $this->runs[] = ['command' => $command, 'cwd' => $cwd];

        if ($this->onRun !== null) {
            ($this->onRun)($command, $cwd);
        }

        return $this->runExitCode;
    }

    public function execute(array $command, array $env): int
    {
        $this->executions[] = ['command' => $command, 'env' => $env];

        return 0;
    }

    public function locate(string $name): ?string
    {
        return $this->binaries[$name] ?? null;
    }
}
