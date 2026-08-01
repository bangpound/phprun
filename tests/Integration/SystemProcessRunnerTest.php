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
}
