<?php

/**
 * Answers one NPC script model call (decide or ask) in the background and writes the answer for the script.
 *
 *   php bin/npc-script-ask.php <ask id>
 *
 * The npc-plan worker launches it (NpcScriptAsks::start) and reads the answer on a later run.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Managers\NpcPlanManager\NpcScriptAsks;

if (PHP_SAPI !== 'cli' || $argc !== 2) {
    fwrite(STDERR, "Usage: php bin/npc-script-ask.php <ask id>\n");
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

$asks = new NpcScriptAsks();
$request = $asks->request($argv[1]);
if ($request === null) {
    exit(0);
}
Database::boot();
$asks->store($argv[1], NpcScriptAsks::answer($request));
