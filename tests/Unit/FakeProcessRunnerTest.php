<?php

declare(strict_types=1);

namespace Phprun\Tests\Unit;

use Phprun\Tests\Support\FakeProcessRunner;
use PHPUnit\Framework\TestCase;

final class FakeProcessRunnerTest extends TestCase
{
    public function testRecordsRunsWithTheirWorkingDirectory(): void
    {
        $runner = new FakeProcessRunner();

        self::assertSame(0, $runner->run(['composer', 'update'], '/tmp/env'));

        self::assertSame(
            [['command' => ['composer', 'update'], 'cwd' => '/tmp/env']],
            $runner->runs,
        );
    }

    public function testRecordsExecutionsWithTheirEnvironment(): void
    {
        $runner = new FakeProcessRunner();

        self::assertSame(0, $runner->execute(['php', '-f', 'x.php'], ['HOME' => '/home/x']));

        self::assertSame(
            [['command' => ['php', '-f', 'x.php'], 'env' => ['HOME' => '/home/x']]],
            $runner->executions,
        );
    }

    public function testLocatesOnlyTheBinariesItWasGiven(): void
    {
        $runner = new FakeProcessRunner('composer');

        self::assertSame('/usr/bin/composer', $runner->locate('composer'));
        self::assertNull($runner->locate('composer.phar'));
    }

    public function testReportsAScriptedFailureExitCode(): void
    {
        $runner = new FakeProcessRunner();
        $runner->failRunsWith(9);

        self::assertSame(9, $runner->run(['composer', 'update'], '/tmp/env'));
    }

    public function testPerformsTheConfiguredSideEffectOnRun(): void
    {
        $directory = sys_get_temp_dir() . '/phprun-fake-' . bin2hex(random_bytes(6));
        mkdir($directory, 0o755, true);

        $runner = new FakeProcessRunner();
        $runner->onRun(static function (array $command, string $cwd): void {
            file_put_contents($cwd . '/marker', implode(' ', $command));
        });

        $runner->run(['composer', 'update'], $directory);

        self::assertStringEqualsFile($directory . '/marker', 'composer update');

        unlink($directory . '/marker');
        rmdir($directory);
    }
}
