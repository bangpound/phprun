<?php

declare(strict_types=1);

namespace Phprun\Tests\Unit;

use Phprun\Application;
use Phprun\Tests\Support\FakeProcessRunner;
use PHPUnit\Framework\TestCase;

final class ApplicationTest extends TestCase
{
    private string $workspace;
    private string $cacheRoot;

    /** @var resource */
    private $stderr;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir() . '/phprun-app-' . bin2hex(random_bytes(6));
        $this->cacheRoot = $this->workspace . '/cache';
        mkdir($this->workspace, 0o755, true);

        $stderr = fopen('php://memory', 'w+');
        self::assertIsResource($stderr);
        $this->stderr = $stderr;
    }

    protected function tearDown(): void
    {
        fclose($this->stderr);
        exec('rm -rf ' . escapeshellarg($this->workspace));
    }

    /**
     * @param array<string, string> $extraEnv
     */
    private function application(FakeProcessRunner $runner, array $extraEnv = []): Application
    {
        return new Application(
            $runner,
            ['PHPRUN_CACHE' => $this->cacheRoot] + $extraEnv,
            $this->stderr,
        );
    }

    private function writeScript(string $name, string $contents): string
    {
        $path = $this->workspace . '/' . $name;
        file_put_contents($path, $contents);

        // Application canonicalizes the script path with realpath(). On macOS the
        // temp dir sits behind /var -> /private/var, so an unresolved path here
        // would compare two spellings of the same file and fail.
        $resolved = realpath($path);
        self::assertNotFalse($resolved, "could not resolve {$path}");

        return $resolved;
    }

    private function stderrContents(): string
    {
        rewind($this->stderr);

        return (string) stream_get_contents($this->stderr);
    }

    private function composerThatSucceeds(): FakeProcessRunner
    {
        $runner = new FakeProcessRunner('composer');
        $runner->onRun(static function (array $command, string $cwd): void {
            // A real Composer run against an existing vendor tree does not
            // warn, so the fake must not either. phpunit.xml.dist sets
            // failOnWarning, so an unguarded mkdir here fails the suite.
            if (!is_dir($cwd . '/vendor')) {
                mkdir($cwd . '/vendor', 0o755, true);
            }
            file_put_contents($cwd . '/vendor/autoload.php', '<?php');
        });

        return $runner;
    }

    public function testClearCacheRemovesTheTreeWithoutSpawningAnything(): void
    {
        mkdir($this->cacheRoot . '/abc/vendor', 0o755, true);
        file_put_contents($this->cacheRoot . '/abc/vendor/autoload.php', '<?php');

        $runner = new FakeProcessRunner();

        self::assertSame(0, $this->application($runner)->run(['phprun', '--clear-cache']));

        self::assertDirectoryDoesNotExist($this->cacheRoot);
        self::assertSame([], $runner->runs);
        self::assertSame([], $runner->executions);
        self::assertStringContainsString('cleared ' . $this->cacheRoot, $this->stderrContents());
    }

    public function testVersionReportsOnStderrAndSucceeds(): void
    {
        self::assertSame(0, $this->application(new FakeProcessRunner())->run(['phprun', '--version']));

        self::assertStringContainsString('phprun ' . Application::VERSION, $this->stderrContents());
    }

    public function testWithoutArgumentsPrintsUsage(): void
    {
        self::assertSame(1, $this->application(new FakeProcessRunner())->run(['phprun']));

        self::assertStringContainsString('usage: phprun <script.php>', $this->stderrContents());
    }

    public function testReportsAMissingScript(): void
    {
        $status = $this->application(new FakeProcessRunner())->run(['phprun', '/nope/missing.php']);

        self::assertSame(1, $status);
        self::assertStringContainsString('no such script: /nope/missing.php', $this->stderrContents());
    }

    public function testReadsAnEmptyScriptFileSuccessfully(): void
    {
        // An empty file is falsy as a string; the old script reported it as
        // unreadable. It has no metadata block, so it must simply run.
        $script = $this->writeScript('empty.php', '');
        $runner = new FakeProcessRunner();

        self::assertSame(0, $this->application($runner)->run(['phprun', $script]));

        self::assertStringNotContainsString('cannot read', $this->stderrContents());
        self::assertCount(1, $runner->executions);
    }

    public function testRunsAScriptWithoutABlockDirectly(): void
    {
        $script = $this->writeScript('plain.php', "<?php\necho 'hi';\n");
        $runner = new FakeProcessRunner();

        self::assertSame(0, $this->application($runner)->run(['phprun', $script]));

        self::assertSame(
            [PHP_BINARY, '-f', $script, '--'],
            $runner->executions[0]['command'],
        );
        self::assertSame([], $runner->runs);
    }

    public function testPassesTrailingArgumentsThrough(): void
    {
        $script = $this->writeScript('plain.php', "<?php\n");
        $runner = new FakeProcessRunner();

        $this->application($runner)->run(['phprun', $script, '--flag', 'value']);

        self::assertSame(
            [PHP_BINARY, '-f', $script, '--', '--flag', 'value'],
            $runner->executions[0]['command'],
        );
    }

    public function testPrependsTheAutoloaderForAScriptWithABlock(): void
    {
        $script = $this->writeScript(
            'deps.php',
            "<?php\n// /// composer\n// {\"require\":{\"a/b\":\"^1\"}}\n// ///\necho 'hi';\n",
        );
        $runner = $this->composerThatSucceeds();

        self::assertSame(0, $this->application($runner)->run(['phprun', $script]));

        $command = $runner->executions[0]['command'];

        self::assertSame(PHP_BINARY, $command[0]);
        self::assertSame('-d', $command[1]);
        self::assertStringStartsWith('auto_prepend_file=' . $this->cacheRoot . '/', $command[2]);
        self::assertStringEndsWith('/vendor/autoload.php', $command[2]);
        self::assertSame(['-f', $script, '--'], array_slice($command, 3));
    }

    public function testExportsTheVendorDirectoryToTheChildEnvironment(): void
    {
        $script = $this->writeScript(
            'deps.php',
            "<?php\n// /// composer\n// {\"require\":{\"a/b\":\"^1\"}}\n// ///\n",
        );

        $runner = $this->composerThatSucceeds();
        $this->application($runner)->run(['phprun', $script]);

        $env = $runner->executions[0]['env'];

        self::assertArrayHasKey('PHPRUN_VENDOR_DIR', $env);
        self::assertStringStartsWith($this->cacheRoot . '/', $env['PHPRUN_VENDOR_DIR']);
        self::assertStringEndsWith('/vendor', $env['PHPRUN_VENDOR_DIR']);
        self::assertSame(
            str_replace('auto_prepend_file=', '', $runner->executions[0]['command'][2]),
            $env['PHPRUN_VENDOR_DIR'] . '/autoload.php',
        );
    }

    public function testHonoursPhprunRefresh(): void
    {
        $script = $this->writeScript(
            'deps.php',
            "<?php\n// /// composer\n// {\"require\":{\"a/b\":\"^1\"}}\n// ///\n",
        );

        $runner = $this->composerThatSucceeds();
        $application = $this->application($runner, ['PHPRUN_REFRESH' => '1']);

        $application->run(['phprun', $script]);
        $application->run(['phprun', $script]);

        // Without PHPRUN_REFRESH the second run would reuse the autoloader.
        self::assertCount(2, $runner->runs);
    }

    public function testReusesAnExistingEnvironmentOnASecondRun(): void
    {
        $script = $this->writeScript(
            'deps.php',
            "<?php\n// /// composer\n// {\"require\":{\"a/b\":\"^1\"}}\n// ///\n",
        );

        $runner = $this->composerThatSucceeds();
        $application = $this->application($runner);

        $application->run(['phprun', $script]);
        $application->run(['phprun', $script]);

        self::assertCount(1, $runner->runs);
        self::assertCount(2, $runner->executions);
    }

    public function testReportsAMalformedMetadataBlock(): void
    {
        $script = $this->writeScript('bad.php', "<?php\n// /// composer\n// { nope\n// ///\n");

        $status = $this->application(new FakeProcessRunner('composer'))->run(['phprun', $script]);

        self::assertSame(1, $status);
        self::assertStringContainsString('metadata block is not valid JSON', $this->stderrContents());
    }
}
