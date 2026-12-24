<?php

/**
 * Provides application-facing operations for Background Life letters, between NPCs and the player.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\BglDAO;
use Chim\Core\DbManager\Dao\BglLetterDAO;
use Chim\Core\Entities\Base\AbstractBglLetter;

class BglLetter extends AbstractBglLetter
{
    // Receipt states, as BglLetterDAO stores them.
    public const REQUESTED = BglLetterDAO::REQUESTED;
    public const COLLECTED = BglLetterDAO::COLLECTED;
    public const RECEIVED = BglLetterDAO::RECEIVED;

    /**
     * Stores one letter and returns its ID; a null author or recipient is the player.
     *
     * @param array{playthrough_id: string, gamets: int, author_character_id: ?int, recipient_character_id: ?int,
     *     title: string, body: string, run_id: ?int, in_reply_to?: ?int} $row
     */
    public static function insert(array $row): int
    {
        return BglDAO::insertLetter($row);
    }

    /**
     * Returns the game time of the newest letter the NPC wrote, or null.
     */
    public static function findLastGametsBy(string $playthroughId, int $characterId): ?int
    {
        return BglDAO::findLastLetterGamets($playthroughId, $characterId);
    }

    /**
     * Returns up to $limit letters not yet copied to long-term memory, oldest first.
     *
     * @return list<array{id: int, author_character_id: ?int, recipient_character_id: ?int, gamets: int, title: string, body: string}>
     */
    public static function findNotInMemory(string $playthroughId, string $sourceType, int $limit): array
    {
        return BglDAO::findLettersNotInMemory($playthroughId, $sourceType, $limit);
    }

    /**
     * Stores a letter the player wrote to an NPC and returns its ID; the courier collects it later.
     *
     * @param array{playthrough_id: string, gamets: int, recipient_character_id: int, title: string, body: string,
     *     in_reply_to: ?int, fee: int} $row
     */
    public static function insertFromPlayer(array $row): int
    {
        return BglLetterDAO::insertPlayerLetter($row);
    }

    /**
     * Returns one letter of the playthrough, or null.
     *
     * @return array{id: int, author_character_id: ?int, recipient_character_id: ?int, gamets: int, title: string, body: string}|null
     */
    public static function find(string $playthroughId, int $letterId): ?array
    {
        return BglLetterDAO::findLetter($playthroughId, $letterId);
    }

    /**
     * Tells whether a letter of the playthrough already has this title.
     */
    public static function titleTaken(string $playthroughId, string $title): bool
    {
        return BglLetterDAO::titleTaken($playthroughId, $title);
    }

    /**
     * Tells whether a letter from the player to this NPC is still waiting for the courier.
     */
    public static function hasLetterAwaitingCourier(string $playthroughId, int $characterId): bool
    {
        return BglLetterDAO::hasLetterAwaitingCourier($playthroughId, $characterId);
    }

    /**
     * Counts the letters the player wrote after the given game time.
     */
    public static function countFromPlayerSince(string $playthroughId, int $gamets): int
    {
        return BglLetterDAO::countPlayerLettersSince($playthroughId, $gamets);
    }

    /**
     * Returns the player's letters the courier has not collected yet, oldest first.
     *
     * @return list<array{id: int, recipient_character_id: int, recipient: string, fee: int, requested_seconds: ?int}>
     */
    public static function findAwaitingCourier(string $playthroughId, int $gamets, int $limit): array
    {
        return BglLetterDAO::findAwaitingCourier($playthroughId, $gamets, $limit);
    }

    /**
     * Returns the collected letters that have arrived by now and were not received yet, oldest first, skipping $offset.
     *
     * @return list<array{id: int, recipient_character_id: int, due_gamets: int}>
     */
    public static function findDueDeliveries(string $playthroughId, int $gamets, int $delayGamets, int $limit, int $offset = 0): array
    {
        return BglLetterDAO::findDueDeliveries($playthroughId, $gamets, $delayGamets, $limit, $offset);
    }

    /**
     * Records one courier receipt in the active load; false when the load changed or it was already there.
     */
    public static function addReceipt(string $playthroughId, string $sessionId, int $letterId, int $gamets, string $state): bool
    {
        return BglLetterDAO::addReceipt($playthroughId, $sessionId, $letterId, $gamets, $state);
    }

    /**
     * Returns the letters from the player this NPC received and has not answered yet, oldest first.
     *
     * @return list<array{id: int, title: string, body: string, received_gamets: int}>
     */
    public static function findUnansweredFromPlayer(string $playthroughId, int $characterId, int $gamets, int $limit = 3): array
    {
        return BglLetterDAO::findUnansweredFromPlayer($playthroughId, $characterId, $gamets, $limit);
    }

    /**
     * Returns the letters from the player this NPC received after a game time, answered or not, newest first.
     *
     * @return list<array{id: int, title: string, body: string, received_gamets: int}>
     */
    public static function findRecentFromPlayer(string $playthroughId, int $characterId, int $gamets, int $sinceGamets, int $limit = 3): array
    {
        return BglLetterDAO::findRecentFromPlayer($playthroughId, $characterId, $gamets, $sinceGamets, $limit);
    }

    /**
     * Returns the letters between the player and this NPC not yet talked through face to face, newest first.
     *
     * @return list<array{id: int, from_player: bool, gamets: int, title: string, body: string, status: string}>
     */
    public static function findCorrespondence(string $playthroughId, int $characterId, int $gamets, int $windowGamets, int $limit = 6): array
    {
        return BglLetterDAO::findCorrespondence($playthroughId, $characterId, $gamets, $windowGamets, $limit);
    }

    /**
     * Marks letters as discussed face to face at this game time; returns how many were new.
     *
     * @param list<int> $letterIds
     */
    public static function markDiscussed(string $playthroughId, string $sessionId, array $letterIds, int $gamets): int
    {
        return BglLetterDAO::markDiscussed($playthroughId, $sessionId, $letterIds, $gamets);
    }

    /**
     * Marks the NPC letter the player just read, found by its title; returns its ID, or null when none matches.
     */
    public static function markReadByTitle(string $playthroughId, string $sessionId, string $title, int $gamets): ?int
    {
        return BglLetterDAO::markReadByTitle($playthroughId, $sessionId, $title, $gamets);
    }
}
