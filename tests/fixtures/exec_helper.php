<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Hands this process over to a PHP one-liner that exits 9. If handover works,
// the caller sees 9. If it silently failed, the caller sees something else.
//
// The fixture merges the current environment with PHPRUN_MARKER because PHP_BINARY
// may be a version-manager shim (like phpenv) that needs PATH to locate the real
// PHP binary. This is exactly how a real caller (Application) builds the environment:
// by passing a complete, explicit array to execute().
$runner = new Phprun\Process\SystemProcessRunner();

exit($runner->execute(
    [PHP_BINARY, '-r', 'exit(9);'],
    array_merge(getenv(), ['PHPRUN_MARKER' => 'set']),
));
