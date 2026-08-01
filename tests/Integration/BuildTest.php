<?php

declare(strict_types=1);

namespace Phprun\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class BuildTest extends TestCase
{
    private string $root;
    private string $binary;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->binary = $this->root . '/bin/phprun';
    }

    /**
     * @return array{status: int, output: string}
     */
    private function shell(string $command): array
    {
        exec($command . ' 2>&1', $output, $status);

        return ['status' => $status, 'output' => implode("\n", $output)];
    }

    public function testBuildProducesAnExecutableBinary(): void
    {
        $build = $this->shell(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->root . '/build/build.php'),
        );

        self::assertSame(0, $build['status'], $build['output']);
        self::assertFileExists($this->binary);
        self::assertTrue(is_executable($this->binary), 'bin/phprun must be executable');
    }

    public function testBuiltBinaryHasNoSyntaxErrors(): void
    {
        $lint = $this->shell(
            escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($this->binary),
        );

        self::assertSame(0, $lint['status'], $lint['output']);
    }

    public function testBuiltBinaryCarriesAShebang(): void
    {
        $first = strtok((string) file_get_contents($this->binary), "\n");

        self::assertSame('#!/usr/bin/env php', $first);
    }

    public function testBuiltBinaryRequiresNothingAtRuntime(): void
    {
        $contents = (string) file_get_contents($this->binary);

        // Provisioner legitimately contains the *string* "vendor/autoload.php" —
        // it builds that path for the script it is about to run. So search for
        // actual load statements, not for a path that appears as runtime data.
        self::assertDoesNotMatchRegularExpression(
            '/^\s*(require|include)(_once)?\b/m',
            $contents,
        );
    }

    public function testBuiltBinaryRunsWithNoVendorDirectoryInSight(): void
    {
        // The real proof of zero runtime dependencies: copy the binary somewhere
        // with no vendor/, no composer.json, and no autoloader anywhere, and run
        // it. If it carried a hidden dependency this would fail.
        $isolated = sys_get_temp_dir() . '/phprun-isolated-' . bin2hex(random_bytes(6));
        mkdir($isolated, 0o755, true);
        copy($this->binary, $isolated . '/phprun');
        chmod($isolated . '/phprun', 0o755);

        exec(escapeshellarg($isolated . '/phprun') . ' --version 2>&1', $output, $status);

        unlink($isolated . '/phprun');
        rmdir($isolated);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertStringContainsString('phprun ', implode("\n", $output));
    }

    public function testBuiltBinaryReportsItsVersion(): void
    {
        $result = $this->shell(escapeshellarg($this->binary) . ' --version');

        self::assertSame(0, $result['status']);
        self::assertStringContainsString('phprun ', $result['output']);
    }

    public function testBuildRejectsASourceFileMissingFromTheList(): void
    {
        $stray = $this->root . '/src/StrayForBuildTest.php';
        file_put_contents($stray, "<?php\n\ndeclare(strict_types=1);\n\nnamespace Phprun;\n");

        $build = $this->shell(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->root . '/build/build.php'),
        );

        unlink($stray);

        self::assertSame(1, $build['status'], 'an unlisted source file must fail the build');
        self::assertStringContainsString('StrayForBuildTest.php', $build['output']);
    }
}
