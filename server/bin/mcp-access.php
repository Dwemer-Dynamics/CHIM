<?php

/** Reads or sets the installation's MCP access from a local administrator shell. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Managers\McpAdapter\McpPolicy;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!extension_loaded('posix')) {
    fwrite(STDERR, "The MCP administrator command requires the PHP POSIX extension.\n");
    exit(1);
}
if (posix_geteuid() !== 0) {
    fwrite(STDERR, "Run this command as a local administrator.\n");
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

$command = $argv[1] ?? '';
$mode = McpPolicy::tryFrom($command);
if ($argc !== 2 || ($command !== 'status' && $mode === null)) {
    fwrite(STDERR, "Usage: sudo php bin/mcp-access.php {status|off|read-only|read-write}\n");
    exit(2);
}

try {
    Database::boot();
    $mode?->save();
    fwrite(STDOUT, ($mode ?? McpPolicy::read())->value . PHP_EOL);
} catch (Throwable) {
    fwrite(STDERR, "Could not access the MCP policy. Check the server database and migrations.\n");
    exit(1);
}
