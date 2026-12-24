<?php

/**
 * Prints an NPC's inventory, read either from the database or from the running game.
 *
 * Run from the project directory:
 *
 *   php tests/npc-inventory-example.php <npc> [--source=db|game] [--timeout=3000] [--json]
 *
 * <npc> is a character_id or an NPC name. --source=db (the default) reads the
 * inventory stored for the NPC (Npc::findInventory). --source=game asks the
 * game through notify-server's internal /rpc endpoint
 * (Npc::fetchInventoryFromGame), so notify-server and the game must be
 * running with a save loaded. --json prints the raw result instead of a table.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\NpcDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Managers\GameRpc\GameRpcException;

require __DIR__ . '/../vendor/autoload.php';

// getopt() stops at the first positional argument, so the options are read by hand.
$options = [];
$npcArgument = null;
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/s', $argument, $match) === 1) {
        $options[$match[1]] = $match[2] ?? true;
    } elseif ($npcArgument === null) {
        $npcArgument = $argument;
    }
}
$source = $options['source'] ?? 'db';
if ($npcArgument === null || !in_array($source, ['db', 'game'], true)) {
    fwrite(STDERR, "Usage: php tests/npc-inventory-example.php <character_id|name> [--source=db|game] [--timeout=3000] [--json]\n");
    exit(2);
}

Database::boot();

$npc = findNpc($npcArgument);
if ($npc === null || $npc->getCharacterId() === null) {
    fwrite(STDERR, "NPC not found: {$npcArgument}\n");
    exit(1);
}
$characterId = $npc->getCharacterId();
echo "NPC #{$characterId} {$npc->getCanonicalName()} (source: {$source})\n";

if ($source === 'db') {
    $inventory = Npc::findInventory($characterId);
    if ($inventory === null) {
        echo "No inventory is stored for this NPC yet.\n";
        exit(0);
    }
} else {
    $timeoutMs = isset($options['timeout']) ? (int) $options['timeout'] : Npc::DEFAULT_GAME_TIMEOUT_MS;
    $started = microtime(true);
    try {
        $inventory = Npc::fetchInventoryFromGame($characterId, $timeoutMs);
    } catch (GameRpcException|InvalidArgumentException $exception) {
        fwrite(STDERR, get_class($exception) . ': ' . $exception->getMessage() . "\n");
        exit(1);
    }
    printf("The game answered in %d ms.\n", (int) round((microtime(true) - $started) * 1000));
}

if (isset($options['json'])) {
    echo json_encode($inventory, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}
printInventory($inventory);

/**
 * Finds an NPC by character_id or, case-insensitively, by name.
 */
function findNpc(string $argument): ?object
{
    if (ctype_digit($argument)) {
        return NpcDAO::find((int) $argument);
    }
    foreach (NpcDAO::findAll() as $candidate) {
        if (strcasecmp($candidate->getCanonicalName(), $argument) === 0) {
            return $candidate;
        }
    }

    return null;
}

/**
 * Prints the items as a table, equipped ones marked with *, followed by gold and the item count.
 *
 * @param array<string, mixed> $inventory
 */
function printInventory(array $inventory): void
{
    $items = is_array($inventory['items'] ?? null) ? $inventory['items'] : [];
    printf("%-1s %-40s %-5s %6s %7s %7s  %-8s %s\n", '', 'Name', 'Type', 'Count', 'Value', 'Weight', 'rid', 'Plugin');
    foreach ($items as $item) {
        printf(
            "%-1s %-40s %-5s %6d %7d %7.1f  %-8s %s\n",
            ($item['equipped'] ?? false) === true ? '*' : '',
            mb_strimwidth((string) ($item['name'] ?? ''), 0, 40, '…'),
            (string) ($item['type'] ?? ''),
            (int) ($item['count'] ?? 0),
            (int) ($item['value'] ?? 0),
            (float) ($item['weight'] ?? 0),
            (string) ($item['rid'] ?? ''),
            (string) ($item['plugin'] ?? '')
        );
    }
    printf("Gold: %d · %d item stack(s)%s\n", (int) ($inventory['gold'] ?? 0), count($items), ($inventory['truncated'] ?? false) === true ? ' (truncated)' : '');
}
