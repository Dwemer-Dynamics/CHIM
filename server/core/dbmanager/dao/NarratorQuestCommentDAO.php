<?php

/** Admits narrator and NPC quest comments of one playthrough with atomic statements on the shared connection. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class NarratorQuestCommentDAO
{
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(private readonly Connection $db, private readonly string $playthrough)
    {
    }

    /**
     * Tells whether both quest comment tables exist, so a missing migration refuses admission without failing the caller's transaction.
     */
    public function available(): bool
    {
        return $this->db->fetchOne(
            "SELECT to_regclass('core_narrator_quest_comment') IS NOT NULL AND to_regclass('core_narrator_quest_occurrence') IS NOT NULL"
        ) === true;
    }

    /**
     * Records the objective in the given state as considered; false when this playthrough already had it.
     *
     * The caller has already checked $state against the displayed, completed and failed states.
     *
     * @param array{plugin: string, baseid: string, objective_index: int, instance_id: int} $objective
     */
    public function recordOccurrence(string $state, array $objective): bool
    {
        return $this->db->executeStatement(
            'INSERT INTO core_narrator_quest_occurrence (playthrough_id, objective_state, plugin, baseid, objective_index, instance_id, seen_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, NOW()) ON CONFLICT DO NOTHING',
            [$this->playthrough, $state, $objective['plugin'], $objective['baseid'], $objective['objective_index'], $objective['instance_id']]
        ) === 1;
    }

    /**
     * Locks the playthrough's row and tells whether a comment is in flight or the cooldown runs, by database time.
     *
     * @return array{busy: bool, cooling: bool}
     */
    public function state(int $cooldownMinutes, int $leaseSeconds): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT COALESCE(ticket IS NOT NULL AND reserved_at > NOW() - make_interval(secs => ?), FALSE) AS busy, '
            . 'COALESCE(commented_at > NOW() - make_interval(mins => ?), FALSE) AS cooling '
            . 'FROM core_narrator_quest_comment WHERE playthrough_id = ? FOR UPDATE',
            [$leaseSeconds, $cooldownMinutes, $this->playthrough]
        );

        return ['busy' => ($row['busy'] ?? false) === true, 'cooling' => ($row['cooling'] ?? false) === true];
    }

    /**
     * Reserves the one in-flight comment under $ticket when none holds a live lease and the cooldown has passed.
     *
     * The single row is written or locked by this statement, so concurrent reservations wait and then see it.
     *
     * @throws InvalidArgumentException When $ticket is not a lowercase UUID.
     */
    public function reserve(string $ticket, int $cooldownMinutes, int $leaseSeconds): bool
    {
        self::checkTicket($ticket);

        return $this->db->executeStatement(
            'INSERT INTO core_narrator_quest_comment (playthrough_id, ticket, reserved_at) VALUES (?, CAST(? AS UUID), NOW()) '
            . 'ON CONFLICT (playthrough_id) DO UPDATE SET ticket = EXCLUDED.ticket, reserved_at = EXCLUDED.reserved_at '
            . 'WHERE (core_narrator_quest_comment.ticket IS NULL '
            . 'OR core_narrator_quest_comment.reserved_at <= EXCLUDED.reserved_at - make_interval(secs => ?)) '
            . 'AND (core_narrator_quest_comment.commented_at IS NULL '
            . 'OR core_narrator_quest_comment.commented_at <= EXCLUDED.reserved_at - make_interval(mins => ?))',
            [$this->playthrough, $ticket, $leaseSeconds, $cooldownMinutes]
        ) === 1;
    }

    /**
     * Starts the cooldown and frees the reservation, only while $ticket still holds a live lease; true when it did.
     *
     * A ticket whose lease ran out, or that a newer reservation replaced,
     * changes nothing, so a generation that outlived its lease cannot start a
     * cooldown or claim a comment another admission now owns.
     *
     * @throws InvalidArgumentException When $ticket is not a lowercase UUID.
     */
    public function commented(string $ticket, int $leaseSeconds): bool
    {
        self::checkTicket($ticket);

        return $this->db->executeStatement(
            'UPDATE core_narrator_quest_comment SET commented_at = NOW(), ticket = NULL, reserved_at = NULL '
            . 'WHERE playthrough_id = ? AND ticket = CAST(? AS UUID) AND reserved_at > NOW() - make_interval(secs => ?)',
            [$this->playthrough, $ticket, $leaseSeconds]
        ) === 1;
    }

    /**
     * Frees the reservation $ticket still holds, without starting the cooldown.
     *
     * @throws InvalidArgumentException When $ticket is not a lowercase UUID.
     */
    public function release(string $ticket): void
    {
        self::checkTicket($ticket);
        $this->db->executeStatement(
            'UPDATE core_narrator_quest_comment SET ticket = NULL, reserved_at = NULL WHERE playthrough_id = ? AND ticket = CAST(? AS UUID)',
            [$this->playthrough, $ticket]
        );
    }

    /**
     * Refuses a malformed ticket before PostgreSQL's cast would fail and abort the caller's transaction.
     */
    private static function checkTicket(string $ticket): void
    {
        if (preg_match(self::UUID_PATTERN, $ticket) !== 1) {
            throw new InvalidArgumentException('A quest comment ticket must be a lowercase UUID.');
        }
    }
}
