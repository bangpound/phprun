<?php

declare(strict_types=1);

namespace Phprun\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

final class BuiltBinaryTest extends TestCase
{
    private string $root;
    private string $binary;
    private string $cacheRoot;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->binary = $this->root . '/bin/phprun';
        $this->cacheRoot = sys_get_temp_dir() . '/phprun-e2e-' . bin2hex(random_bytes(6));

        if (!is_file($this->binary)) {
            exec(
                escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->root . '/build/build.php') . ' 2>&1',
                $output,
                $status,
            );

            self::assertSame(0, $status, implode("\n", $output));
        }
    }

    protected function tearDown(): void
    {
        if (is_dir($this->cacheRoot)) {
            exec('rm -rf ' . escapeshellarg($this->cacheRoot));
        }
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{status: int, output: string}
     */
    private function invoke(array $arguments): array
    {
        $command = 'PHPRUN_CACHE=' . escapeshellarg($this->cacheRoot) . ' ' . escapeshellarg($this->binary);

        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        exec($command . ' 2>&1', $output, $status);

        return ['status' => $status, 'output' => implode("\n", $output)];
    }

    private function fixture(string $name): string
    {
        return dirname(__DIR__) . '/fixtures/' . $name;
    }

    /**
     * Invoke the binary capturing stdout and stderr separately.
     *
     * @param list<string> $arguments
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    private function invokeSeparated(array $arguments): array
    {
        $out = tempnam(sys_get_temp_dir(), 'phprun-out');
        $err = tempnam(sys_get_temp_dir(), 'phprun-err');

        $command = 'PHPRUN_CACHE=' . escapeshellarg($this->cacheRoot) . ' ' . escapeshellarg($this->binary);

        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        exec($command . ' >' . escapeshellarg($out) . ' 2>' . escapeshellarg($err), $ignored, $status);

        $stdout = (string) file_get_contents($out);
        $stderr = (string) file_get_contents($err);

        unlink($out);
        unlink($err);

        return ['status' => $status, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    public function testVersionGoesToStderrLeavingStdoutEmpty(): void
    {
        // phprun's own output must never reach stdout: stdout belongs to the
        // script being run, so a phprun script stays pipeable.
        $result = $this->invokeSeparated(['--version']);

        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('phprun ', $result['stderr']);
    }

    public function testScriptOutputIsTheOnlyThingOnStdout(): void
    {
        $result = $this->invokeSeparated([$this->fixture('plain.php'), 'alpha']);

        self::assertSame("plain:alpha\n", $result['stdout']);
        self::assertSame('', $result['stderr']);
    }

    #[Group('integration')]
    public function testComposerChatterNeverReachesStdout(): void
    {
        // This is the only test that asserts stdout is *exactly*
        // "loaded\nvendor-dir-set\n" through the real provisioning path, so it
        // catches phprun's own diagnostics (e.g. "resolving dependencies…")
        // leaking onto the script's stdout — a leak nothing else here covers.
        //
        // It does NOT pin SystemProcessRunner::run()'s stdout-to-stderr fd
        // mapping: Composer writes its install/update chatter to its own
        // stderr regardless of how run() wires fd 1, so a regression there
        // would not make this test fail. That mapping is pinned separately by
        // SystemProcessRunnerTest::testRunRedirectsTheCommandsStdoutToOurStderr.
        $result = $this->invokeSeparated([$this->fixture('with_dependency.php')]);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertSame("loaded\nvendor-dir-set\n", $result['stdout']);
        self::assertStringContainsString('resolving dependencies', $result['stderr']);
    }

    public function testRunsAScriptWithNoDependencies(): void
    {
        $result = $this->invoke([$this->fixture('plain.php'), 'alpha']);

        self::assertSame(0, $result['status']);
        self::assertStringContainsString('plain:alpha', $result['output']);
    }

    public function testTouchesNoCacheForAScriptWithNoDependencies(): void
    {
        $this->invoke([$this->fixture('plain.php')]);

        self::assertDirectoryDoesNotExist($this->cacheRoot);
    }

    public function testPropagatesAScriptExitCodeThroughTheHandoff(): void
    {
        $result = $this->invoke([$this->fixture('failing.php')]);

        self::assertSame(5, $result['status']);
        self::assertStringContainsString('failing fixture', $result['output']);
    }

    public function testReportsAMissingScript(): void
    {
        $result = $this->invoke(['/nope/missing.php']);

        self::assertSame(1, $result['status']);
        self::assertStringContainsString('no such script', $result['output']);
    }

    public function testClearCacheReportsTheRootItCleared(): void
    {
        mkdir($this->cacheRoot . '/abc', 0o755, true);

        $result = $this->invoke(['--clear-cache']);

        self::assertSame(0, $result['status']);
        self::assertStringContainsString($this->cacheRoot, $result['output']);
        self::assertDirectoryDoesNotExist($this->cacheRoot);
    }

    #[Group('integration')]
    public function testResolvesAndLoadsARealDependency(): void
    {
        $result = $this->invoke([$this->fixture('with_dependency.php')]);

        self::assertSame(0, $result['status'], $result['output']);
        self::assertStringContainsString('loaded', $result['output']);
        self::assertStringContainsString('vendor-dir-set', $result['output']);
    }

    #[Group('integration')]
    public function testReusesTheEnvironmentOnASecondRun(): void
    {
        $first = $this->invoke([$this->fixture('with_dependency.php')]);
        $second = $this->invoke([$this->fixture('with_dependency.php')]);

        self::assertSame(0, $first['status'], $first['output']);
        self::assertSame(0, $second['status'], $second['output']);

        // The first run resolves and says so; the second must not.
        self::assertStringContainsString('resolving dependencies', $first['output']);
        self::assertStringNotContainsString('resolving dependencies', $second['output']);
    }
}
