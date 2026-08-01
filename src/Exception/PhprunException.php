<?php

declare(strict_types=1);

namespace Phprun\Exception;

use RuntimeException;

/**
 * A failure that should terminate phprun with a specific exit code.
 */
final class PhprunException extends RuntimeException
{
    private int $exitCode;

    public function __construct(string $message, int $exitCode = 1)
    {
        parent::__construct($message);

        // A failure must never exit zero; callers that forward another
        // process's status can legitimately hand us a zero.
        $this->exitCode = $exitCode > 0 ? $exitCode : 1;
    }

    public function exitCode(): int
    {
        return $this->exitCode;
    }
}
