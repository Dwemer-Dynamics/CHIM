<?php

/** Prepare a fresh or backed-up CHIM database while writers are stopped. */
declare(strict_types=1);

use Chim\Managers\ServerStatus\ServerStatus;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../managers/ServerStatus/ServerStatus.php';
try {
    $applied = ServerStatus::runPendingMigrations();
    printf("CHIM database ready. Applied %d migration%s and synchronized bundled content.\n", count($applied), count($applied) === 1 ? "" : "s");
} catch (Throwable $error) {
    fwrite(STDERR, "CHIM database preparation failed: " . $error->getMessage() . "\n");
    exit(1);
}
