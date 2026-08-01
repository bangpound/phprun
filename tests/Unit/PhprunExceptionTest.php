<?php

declare(strict_types=1);

namespace Phprun\Tests\Unit;

use Phprun\Exception\PhprunException;
use PHPUnit\Framework\TestCase;

final class PhprunExceptionTest extends TestCase
{
    public function testDefaultsToExitCodeOne(): void
    {
        $exception = new PhprunException('boom');

        self::assertSame('boom', $exception->getMessage());
        self::assertSame(1, $exception->exitCode());
    }

    public function testPreservesAnExplicitExitCode(): void
    {
        self::assertSame(7, (new PhprunException('boom', 7))->exitCode());
    }

    public function testNormalizesZeroToOne(): void
    {
        self::assertSame(1, (new PhprunException('boom', 0))->exitCode());
    }

    public function testNormalizesNegativeToOne(): void
    {
        self::assertSame(1, (new PhprunException('boom', -3))->exitCode());
    }
}
