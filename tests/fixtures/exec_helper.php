<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Hands this process over to a PHP one-liner that exits 9. If handover works,
// the caller sees 9. If it silently failed, the caller sees something else.
$runner = new Phprun\Process\SystemProcessRunner();

exit($runner->execute([PHP_BINARY, '-r', 'exit(9);'], ['PHPRUN_MARKER' => 'set']));
