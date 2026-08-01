<?php

// /// composer
// {
//   "require": { "psr/log": "^3.0" }
// }
// ///

declare(strict_types=1);

echo interface_exists(Psr\Log\LoggerInterface::class) ? 'loaded' : 'missing', PHP_EOL;
echo getenv('PHPRUN_VENDOR_DIR') !== false ? 'vendor-dir-set' : 'vendor-dir-unset', PHP_EOL;
