<?php

/**
 * Provides application-facing operations for the Background Life ledger: deals proposed by NPCs and the server's verdict.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\BglDAO;
use Chim\Core\Entities\Base\AbstractBglLedger;

class BglLedger extends AbstractBglLedger
{
    public const SIMULATED = 'simulated';
    public const REFUSED = 'refused';
    // Real deals: waiting for the game, carried out, refused by the game, or with an outcome the game could not prove.
    public const PROPOSED = 'proposed';
    public const EXECUTED = 'executed';
    public const FAILED = 'failed';
    public const UNCERTAIN = 'uncertain';
    // Rows that count toward the caps and the anomaly guard: everything the server accepted.
    public const ACCEPTED = [self::SIMULATED, self::PROPOSED, self::EXECUTED, self::UNCERTAIN];

    /**
     * Stores the game's outcome of a real deal; false when the row was not waiting for the game any more.
     *
     * @param array<string, mixed>|null $transfer
     */
    public static function finish(int $id, string $status, ?string $refusal, ?array $transfer): bool
    {
        return BglDAO::finishLedger($id, $status, $refusal, $transfer);
    }

    /**
     * Notes on a proposed deal the standing order it fulfils, so the order closes once the game carries the deal out.
     */
    public static function noteOrder(int $id, int $orderId): bool
    {
        return BglDAO::noteLedgerOrder($id, $orderId);
    }

    /**
     * Returns the playthrough's real deals still waiting for the game, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function findProposed(string $playthroughId): array
    {
        return BglDAO::findProposedLedger($playthroughId);
    }

    /**
     * Sums the gold of simulated and pending deals: what the game does not hold yet.
     *
     * In real mode ($withSimulated false) only pending deals count: simulated ones never reach the game, so an NPC
     * switched from simulate to real must see the gold it really has.
     */
    public static function unappliedGold(string $playthroughId, int $characterId, bool $withSimulated = true): int
    {
        return BglDAO::sumUnappliedGold($playthroughId, $characterId, $withSimulated);
    }

    /**
     * Stores one row and returns its ID.
     *
     * @param array<string, mixed> $row
     */
    public static function insert(array $row): int
    {
        return BglDAO::insertLedger($row);
    }

    /**
     * Sums the NPC's accepted rows after a game time: the value it sold and its net gold change.
     *
     * @return array{trade: int, gold: int}
     */
    public static function sumSince(string $playthroughId, int $characterId, int $sinceGamets): array
    {
        return BglDAO::sumLedgerSince($playthroughId, $characterId, $sinceGamets);
    }

    /**
     * Sums the item counts the NPC sold in simulation or that wait for the game, by lower-cased item name: the game still holds them.
     *
     * In real mode ($withSimulated false) only pending sales count, as for unappliedGold().
     *
     * @return array<string, int>
     */
    public static function simulatedSold(string $playthroughId, int $characterId, bool $withSimulated = true): array
    {
        return BglDAO::sumSimulatedSold($playthroughId, $characterId, $withSimulated);
    }

    /**
     * Returns the NPC's newest rows, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function findRecent(string $playthroughId, int $characterId, int $limit): array
    {
        return BglDAO::findRecentLedger($playthroughId, $characterId, $limit);
    }

    /**
     * Returns the NPCs whose trading the anomaly guard stopped after a game time.
     *
     * @param list<int> $characterIds
     * @return list<int>
     */
    public static function findSuspended(string $playthroughId, array $characterIds, int $sinceGamets): array
    {
        return BglDAO::findSuspendedTraders($playthroughId, $characterIds, $sinceGamets);
    }
}
