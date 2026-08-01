<?php

declare(strict_types=1);

namespace Phprun\Tests\Integration;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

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
        // Build against an isolated copy of the tree, not the real src/: a
        // suite interrupted between writing the stray file and cleaning it up
        // would otherwise leave it behind, breaking every subsequent
        // `make build` until someone works out why, and a concurrent phpunit
        // run (a watch loop, an IDE runner) could race the same file.
        $temporaryRoot = sys_get_temp_dir() . '/phprun-build-test-' . bin2hex(random_bytes(6));

        try {
            $this->copyDirectory($this->root . '/src', $temporaryRoot . '/src');

            file_put_contents(
                $temporaryRoot . '/src/StrayForBuildTest.php',
                "<?php\n\ndeclare(strict_types=1);\n\nnamespace Phprun;\n",
            );

            $build = $this->shell(
                escapeshellarg(PHP_BINARY) . ' '
                    . escapeshellarg($this->root . '/build/build.php') . ' '
                    . escapeshellarg($temporaryRoot),
            );

            self::assertSame(1, $build['status'], 'an unlisted source file must fail the build');
            self::assertStringContainsString('StrayForBuildTest.php', $build['output']);
        } finally {
            $this->removeDirectory($temporaryRoot);
        }
    }

    private function copyDirectory(string $from, string $to): void
    {
        mkdir($to, 0o755, true);

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        /** @var SplFileInfo $entry */
        foreach ($entries as $entry) {
            $target = $to . '/' . substr($entry->getPathname(), strlen($from) + 1);

            if ($entry->isDir()) {
                if (!is_dir($target)) {
                    mkdir($target, 0o755, true);
                }
            } else {
                copy($entry->getPathname(), $target);
            }
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        exec('rm -rf ' . escapeshellarg($directory));
    }
}
