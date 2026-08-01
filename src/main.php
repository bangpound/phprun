<?php

declare(strict_types=1);

use Phprun\Application;
use Phprun\Process\SystemProcessRunner;

/** @var list<string> $argv */
exit((new Application(new SystemProcessRunner(), getenv(), STDERR))->run($argv));
