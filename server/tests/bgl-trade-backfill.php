<?php

/**
 * Writes the Background Life merchant deals stored before bgl.trade existed to core_context_event.
 *
 * It reads core_bgl_ledger for purchases and sales with a merchant that were
 * simulated or carried out by the game, and records each one as a bgl.trade
 * event through BglEconomy::recordTrade(), with the NPC and the merchant as its
 * only characters. A deal that already has a bgl.trade event (same ledger_id)
 * is skipped, so the script can run again. The game minute and place come from
 * the thought of the run that made the deal, or else from the NPC's position
 * at that game time. Market sales, work and refused deals are left out.
 *
 * Run from the project directory:
 *
 *   php tests/bgl-trade-backfill.php [--playthrough=<uuid> | --all] [--dry-run]
 *
 * Without options it works on the active playthrough.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\BglLedger;
use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\BglManager\BglEconomy;

require __DIR__ . '/../vendor/autoload.php';

$options = getopt('', ['playthrough:', 'all', 'dry-run']);
$dryRun = isset($options['dry-run']);
Database::boot();
$connection = Database::getEntityManager()->getConnection();

if (isset($options['all'])) {
    $playthroughs = array_map('strval', $connection->fetchFirstColumn('SELECT DISTINCT playthrough_id FROM core_bgl_ledger'));
} else {
    $playthrough = $options['playthrough'] ?? Playthrough::findActiveId();
    if (!is_string($playthrough) || $playthrough === '') {
        fwrite(STDERR, "No active playthrough. Usage: php tests/bgl-trade-backfill.php [--playthrough=<uuid> | --all] [--dry-run]\n");
        exit(2);
    }
    $playthroughs = [$playthrough];
}

$total = ['found' => 0, 'written' => 0, 'skipped' => 0];
foreach ($playthroughs as $playthroughId) {
    $rows = $connection->fetchAllAssociative(
        "SELECT l.* FROM core_bgl_ledger l
         WHERE l.playthrough_id = :playthrough AND l.action IN ('buy', 'sell') AND l.counterpart = 'merchant'
           AND l.merchant_character_id IS NOT NULL AND l.status IN (:statuses)
           AND NOT EXISTS (SELECT 1 FROM core_context_event e WHERE e.playthrough_id = l.playthrough_id
               AND e.event_type = 'bgl.trade' AND e.payload->>'ledger_id' = l.id::text)
         ORDER BY l.gamets, l.id",
        ['playthrough' => $playthroughId, 'statuses' => [BglLedger::SIMULATED, BglLedger::EXECUTED]],
        ['statuses' => \Doctrine\DBAL\ArrayParameterType::STRING]
    );
    foreach ($rows as $row) {
        $total['found']++;
        foreach (['id', 'character_id', 'gamets', 'count', 'gold_delta', 'merchant_character_id'] as $key) {
            $row[$key] = $row[$key] === null ? null : (int) $row[$key];
        }
        // The run's thought has the game minute and the place of the run that made the deal.
        $thought = $row['run_id'] === null ? false : $connection->fetchAssociative(
            "SELECT gametm, location_id FROM core_context_event WHERE playthrough_id = :playthrough AND event_type = 'bgl.thought'
             AND payload->>'run_id' = :run ORDER BY id LIMIT 1",
            ['playthrough' => $playthroughId, 'run' => (string) $row['run_id']]
        );
        $gametm = $thought === false ? 0 : (int) $thought['gametm'];
        $location = $thought !== false ? $thought['location_id']
            : (BglPosition::findPrevious($playthroughId, $row['character_id'], $row['gamets'])['location_id'] ?? null);
        $location = $location === null ? null : (int) $location;
        printf("%s ledger %d: %s %d %s (character %d, merchant %d, gamets %d)\n", $dryRun ? 'would write' : 'writing',
            $row['id'], $row['action'], $row['count'], $row['item_name'], $row['character_id'], $row['merchant_character_id'], $row['gamets']);
        if ($dryRun) {
            continue;
        }
        $before = (int) $connection->fetchOne("SELECT COUNT(*) FROM core_context_event WHERE event_type = 'bgl.trade' AND playthrough_id = :p",
            ['p' => $playthroughId]);
        BglEconomy::recordTrade($row, $row['gamets'], $gametm, $location);
        $after = (int) $connection->fetchOne("SELECT COUNT(*) FROM core_context_event WHERE event_type = 'bgl.trade' AND playthrough_id = :p",
            ['p' => $playthroughId]);
        if ($after > $before) {
            $total['written']++;
        } else {
            // recordTrade() skips a deal whose NPC or merchant CHIM no longer knows by name.
            $total['skipped']++;
            echo "  skipped: the NPC or the merchant is not in core_npc\n";
        }
    }
}

printf("%d deals found, %d written, %d skipped%s.\n", $total['found'], $total['written'], $total['skipped'], $dryRun ? ' (dry run, nothing written)' : '');
