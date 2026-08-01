<?php

declare(strict_types=1);

namespace Phprun\Tests\Integration;

use Phprun\Process\SystemProcessRunner;
use PHPUnit\Framework\TestCase;

final class SystemProcessRunnerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phprun-runner-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    public function testReturnsTheCommandExitStatus(): void
    {
        self::assertSame(3, (new SystemProcessRunner())->run(['sh', '-c', 'exit 3'], $this->directory));
    }

    public function testRunsInTheGivenWorkingDirectory(): void
    {
        (new SystemProcessRunner())->run(['sh', '-c', 'pwd > where.txt'], $this->directory);

        self::assertSame(
            realpath($this->directory),
            trim((string) file_get_contents($this->directory . '/where.txt')),
        );
    }

    public function testLocatesABinaryOnPath(): void
    {
        $path = (new SystemProcessRunner())->locate('sh');

        self::assertNotNull($path);
        self::assertStringEndsWith('/sh', $path);
    }

    public function testReturnsNullForAnUnknownBinary(): void
    {
        self::assertNull((new SystemProcessRunner())->locate('phprun-definitely-not-a-binary'));
    }

    public function testExecuteHandsOverTheProcessAndPreservesTheExitCode(): void
    {
        $helper = dirname(__DIR__) . '/fixtures/exec_helper.php';

        $status = (new SystemProcessRunner())->run([PHP_BINARY, $helper], $this->directory);

        self::assertSame(9, $status);
    }

    /**
     * run() writes STDIN/STDOUT/STDERR of the *calling* process, so proving
     * fd 1 lands on our stderr (not our stdout) requires observing those
     * real file descriptors from outside — hence a wrapper script run as a
     * subprocess with its own two streams captured separately.
     *
     * This exists because the Composer-chatter assertion in
     * BuiltBinaryTest::testComposerChatterNeverReachesStdout does not
     * actually exercise this fd mapping: Composer writes its progress
     * output to its own stderr regardless of how run() wires fd 1
     * (verified with `composer update ... >out 2>err`, which leaves `out`
     * empty). This test pins the fd mapping directly instead.
     */
    public function testRunRedirectsTheCommandsStdoutToOurStderr(): void
    {
        $wrapper = tempnam(sys_get_temp_dir(), 'phprun-runner-wrapper') . '.php';
        $out = tempnam(sys_get_temp_dir(), 'phprun-runner-out');
        $err = tempnam(sys_get_temp_dir(), 'phprun-runner-err');

        file_put_contents($wrapper, sprintf(
            "<?php\nrequire %s;\n(new \\Phprun\\Process\\SystemProcessRunner())->run(%s, %s);\n",
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            var_export([PHP_BINARY, '-r', 'fwrite(STDOUT, "child-stdout\n"); fwrite(STDERR, "child-stderr\n");'], true),
            var_export($this->directory, true),
        ));

        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($wrapper)
            . ' >' . escapeshellarg($out) . ' 2>' . escapeshellarg($err);

        exec($command, $ignored, $status);

        $stdout = (string) file_get_contents($out);
        $stderr = (string) file_get_contents($err);

        unlink($wrapper);
        unlink($out);
        unlink($err);

        self::assertSame(0, $status);
        self::assertStringNotContainsString(
            'child-stdout',
            $stdout,
            "the child's stdout must not leak onto our own stdout",
        );
        self::assertStringContainsString('child-stdout', $stderr);
        self::assertStringContainsString('child-stderr', $stderr);
    }
}
