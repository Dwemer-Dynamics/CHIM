<?php

/** Prints chim's bounded support snapshot without starting the web app or database. */
declare(strict_types=1);

use Chim\Lib\ServerLogExport;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (($argv[1] ?? null) !== 'export' || $argc > 3
    || (isset($argv[2]) && preg_match('/^--id=[A-Za-z0-9_.:-]{1,80}$/D', $argv[2]) !== 1)) {
    fwrite(STDERR, "Usage: php bin/chim-diagnostics.php export [--id=CORRELATION_ID]\n");
    exit(2);
}
require __DIR__ . '/../vendor/autoload.php';
try {
    $id = isset($argv[2]) ? substr($argv[2], 5) : '';
    echo json_encode(ServerLogExport::collect($id), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
} catch (Throwable) {
    fwrite(STDERR, "Chim diagnostics are unavailable.\n");
    exit(1);
}
