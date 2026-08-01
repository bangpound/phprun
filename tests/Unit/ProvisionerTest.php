<?php

declare(strict_types=1);

namespace Phprun\Tests\Unit;

use Phprun\Exception\PhprunException;
use Phprun\Manifest;
use Phprun\Provisioner;
use Phprun\Tests\Support\FakeProcessRunner;
use PHPUnit\Framework\TestCase;

final class ProvisionerTest extends TestCase
{
    private string $environment;

    /** @var resource */
    private $stderr;

    protected function setUp(): void
    {
        $this->environment = sys_get_temp_dir() . '/phprun-prov-' . bin2hex(random_bytes(6));
        $stderr = fopen('php://memory', 'w+');
        self::assertIsResource($stderr);
        $this->stderr = $stderr;
    }

    protected function tearDown(): void
    {
        fclose($this->stderr);

        if (is_dir($this->environment)) {
            exec('rm -rf ' . escapeshellarg($this->environment));
        }
    }

    private function manifest(): Manifest
    {
        $manifest = Manifest::fromSource(
            "<?php\n// /// composer\n// {\"require\":{\"a/b\":\"^1\"}}\n// ///\n",
        );

        self::assertNotNull($manifest);

        return $manifest;
    }

    /**
     * A fake Composer that creates the vendor tree a real one would.
     */
    private function successfulComposer(): FakeProcessRunner
    {
        $runner = new FakeProcessRunner('composer');
        $runner->onRun(static function (array $command, string $cwd): void {
            // A real Composer run against an existing vendor tree does not warn,
            // so the fake must not either.
            if (!is_dir($cwd . '/vendor')) {
                mkdir($cwd . '/vendor', 0o755, true);
            }

            file_put_contents($cwd . '/vendor/autoload.php', '<?php');
            file_put_contents($cwd . '/composer.lock', '{}');
        });

        return $runner;
    }

    private function stderrContents(): string
    {
        rewind($this->stderr);

        return (string) stream_get_contents($this->stderr);
    }

    public function testCreatesTheEnvironmentAndRunsUpdateWhenFresh(): void
    {
        $runner = $this->successfulComposer();

        $autoload = (new Provisioner($runner, false, $this->stderr))
            ->provision($this->manifest(), $this->environment);

        self::assertSame($this->environment . '/vendor/autoload.php', $autoload);
        self::assertFileExists($autoload);
        self::assertCount(1, $runner->runs);
        self::assertSame('update', $runner->runs[0]['command'][1]);
    }

    public function testPassesTheExpectedComposerFlags(): void
    {
        $runner = $this->successfulComposer();

        (new Provisioner($runner, false, $this->stderr))
            ->provision($this->manifest(), $this->environment);

        self::assertSame([
            '/usr/bin/composer',
            'update',
            '--no-interaction',
            '--no-progress',
            '--no-audit',
            '--working-dir',
            $this->environment,
        ], $runner->runs[0]['command']);
        self::assertSame($this->environment, $runner->runs[0]['cwd']);
    }

    public function testSkipsComposerEntirelyWhenTheAutoloaderExists(): void
    {
        mkdir($this->environment . '/vendor', 0o755, true);
        file_put_contents($this->environment . '/vendor/autoload.php', '<?php');

        $runner = $this->successfulComposer();

        (new Provisioner($runner, false, $this->stderr))
            ->provision($this->manifest(), $this->environment);

        self::assertSame([], $runner->runs);
        self::assertSame('', $this->stderrContents());
    }

    public function testRunsInstallWhenALockFileExists(): void
    {
        mkdir($this->environment, 0o755, true);
        file_put_contents($this->environment . '/composer.lock', '{}');

        $runner = $this->successfulComposer();

        (new Provisioner($runner, false, $this->stderr))
            ->provision($this->manifest(), $this->environment);

        self::assertSame('install', $runner->runs[0]['command'][1]);
    }

    public function testRefreshForcesUpdateEvenWithALockFile(): void
    {
        mkdir($this->environment, 0o755, true);
        file_put_contents($this->environment . '/composer.lock', '{}');

        $runner = $this->successfulComposer();

        (new Provisioner($runner, true, $this->stderr))
            ->provision($this->manifest(), $this->environment);

        self::assertSame('update', $runner->runs[0]['command'][1]);
    }

    public function testRefreshReresolvesEvenWhenTheAutoloaderExists(): void
    {
        mkdir($this->environment . '/vendor', 0o755, true);
        file_put_contents($this->environment . '/vendor/autoload.php', '<?php');

        $runner = $this->successfulComposer();

        (new Provisioner($runner, true, $this->stderr))
            ->provision($this->manifest(), $this->environment);

        self::assertCount(1, $runner->runs);
    }

    public function testWritesComposerJsonFromTheManifest(): void
    {
        $runner = $this->successfulComposer();

        (new Provisioner($runner, false, $this->stderr))
            ->provision($this->manifest(), $this->environment);

        self::assertStringEqualsFile(
            $this->environment . '/composer.json',
            $this->manifest()->toJson(),
        );
    }

    public function testAnnouncesResolutionOnTheGivenStream(): void
    {
        (new Provisioner($this->successfulComposer(), false, $this->stderr))
            ->provision($this->manifest(), $this->environment);

        self::assertStringContainsString('resolving dependencies', $this->stderrContents());
    }

    public function testPropagatesAComposerFailureExitCode(): void
    {
        $runner = new FakeProcessRunner('composer');
        $runner->failRunsWith(2);

        $this->expectException(PhprunException::class);
        $this->expectExceptionMessage('composer update failed (exit 2)');

        try {
            (new Provisioner($runner, false, $this->stderr))
                ->provision($this->manifest(), $this->environment);
        } catch (PhprunException $e) {
            self::assertSame(2, $e->exitCode());

            throw $e;
        }
    }

    public function testFailsWhenComposerSucceedsButWritesNoAutoloader(): void
    {
        $runner = new FakeProcessRunner('composer');

        try {
            (new Provisioner($runner, false, $this->stderr))
                ->provision($this->manifest(), $this->environment);

            self::fail('expected provision() to raise');
        } catch (PhprunException $e) {
            self::assertSame('composer update failed (exit 0)', $e->getMessage());
            // The message reports Composer's status; the exit code is normalized
            // to 1, because a failure that exits 0 reads as success to the shell.
            self::assertSame(1, $e->exitCode());
        }
    }

    public function testTheLockIsFreeAfterAFailedInstallation(): void
    {
        $runner = new FakeProcessRunner('composer');
        $runner->failRunsWith(2);

        try {
            (new Provisioner($runner, false, $this->stderr))
                ->provision($this->manifest(), $this->environment);

            self::fail('expected provision() to raise');
        } catch (PhprunException) {
            // expected — the point of this test is what happens afterward
        }

        // flock() is per open-file-description, so this second handle genuinely
        // contends with the one provision() opened.
        $lock = fopen($this->environment . '/.lock', 'c');
        self::assertIsResource($lock);

        self::assertTrue(
            flock($lock, LOCK_EX | LOCK_NB),
            'a failed installation must not leave the environment lock held',
        );

        flock($lock, LOCK_UN);
        fclose($lock);
    }

    public function testFallsBackToComposerPhar(): void
    {
        $runner = new FakeProcessRunner('composer.phar');
        $runner->onRun(static function (array $command, string $cwd): void {
            // A real Composer run against an existing vendor tree does not warn,
            // so the fake must not either.
            if (!is_dir($cwd . '/vendor')) {
                mkdir($cwd . '/vendor', 0o755, true);
            }

            file_put_contents($cwd . '/vendor/autoload.php', '<?php');
        });

        (new Provisioner($runner, false, $this->stderr))
            ->provision($this->manifest(), $this->environment);

        self::assertSame('/usr/bin/composer.phar', $runner->runs[0]['command'][0]);
    }

    public function testFailsWhenComposerIsNotOnPath(): void
    {
        $this->expectException(PhprunException::class);
        $this->expectExceptionMessage('composer not found on PATH');

        (new Provisioner(new FakeProcessRunner(), false, $this->stderr))
            ->provision($this->manifest(), $this->environment);
    }
}
