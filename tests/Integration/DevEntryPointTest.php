<?php

declare(strict_types=1);

namespace Phprun\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class DevEntryPointTest extends TestCase
{
    private string $entryPoint;

    protected function setUp(): void
    {
        $this->entryPoint = dirname(__DIR__, 2) . '/tools/phprun';
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{status: int, output: string}
     */
    private function invoke(array $arguments): array
    {
        $command = escapeshellarg($this->entryPoint);

        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        exec($command . ' 2>&1', $output, $status);

        return ['status' => $status, 'output' => implode("\n", $output)];
    }

    public function testIsExecutable(): void
    {
        self::assertFileExists($this->entryPoint);
        self::assertTrue(is_executable($this->entryPoint), 'tools/phprun must be executable');
    }

    public function testReportsItsVersion(): void
    {
        $result = $this->invoke(['--version']);

        self::assertSame(0, $result['status']);
        self::assertStringContainsString('phprun ', $result['output']);
    }

    public function testPrintsUsageWithoutArguments(): void
    {
        $result = $this->invoke([]);

        self::assertSame(1, $result['status']);
        self::assertStringContainsString('usage: phprun', $result['output']);
    }

    public function testRunsAScriptWithNoDependencies(): void
    {
        $script = sys_get_temp_dir() . '/phprun-dev-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($script, "<?php\necho 'ran ', \$argv[1] ?? 'nothing', PHP_EOL;\n");

        $result = $this->invoke([$script, 'alpha']);

        unlink($script);

        self::assertSame(0, $result['status']);
        self::assertStringContainsString('ran alpha', $result['output']);
    }

    public function testPropagatesAScriptExitCode(): void
    {
        $script = sys_get_temp_dir() . '/phprun-dev-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($script, "<?php\nexit(4);\n");

        $result = $this->invoke([$script]);

        unlink($script);

        self::assertSame(4, $result['status']);
    }
}
