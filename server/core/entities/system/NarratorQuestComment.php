<?php

/**
 * Gives quest comment code the shared cooldown, in-flight reservation and considered objectives of one playthrough.
 *
 * It works on the shared Doctrine connection, so a call made inside the
 * caller's active-playthrough transaction commits or rolls back with it.
 * Writes go only through NarratorQuestCommentDAO; the mapped columns add no
 * second way to save the rows.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NarratorQuestCommentDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractNarratorQuestComment;

final class NarratorQuestComment extends AbstractNarratorQuestComment
{
    /**
     * Keeps the DAO bound to one playthrough; use open() to get one.
     */
    private function __construct(private readonly NarratorQuestCommentDAO $dao)
    {
    }

    /**
     * Opens the quest comment record of a playthrough on the shared connection.
     */
    public static function open(string $playthrough): self
    {
        return new self(new NarratorQuestCommentDAO(Database::getEntityManager()->getConnection(), $playthrough));
    }

    /**
     * Tells whether the quest comment tables exist on this installation.
     */
    public function available(): bool
    {
        return $this->dao->available();
    }

    /**
     * Records the canonical objective in a checked state as considered; false when it already was.
     *
     * @param array{plugin: string, baseid: string, objective_index: int, instance_id: int} $objective
     */
    public function recordOccurrence(string $state, array $objective): bool
    {
        return $this->dao->recordOccurrence($state, $objective);
    }

    /**
     * Locks the record and tells whether a comment is in flight or the cooldown runs.
     *
     * @return array{busy: bool, cooling: bool}
     */
    public function state(int $cooldownMinutes, int $leaseSeconds): array
    {
        return $this->dao->state($cooldownMinutes, $leaseSeconds);
    }

    /**
     * Reserves the single in-flight comment; false when another holds a live lease or the cooldown runs.
     */
    public function reserve(string $ticket, int $cooldownMinutes, int $leaseSeconds): bool
    {
        return $this->dao->reserve($ticket, $cooldownMinutes, $leaseSeconds);
    }

    /**
     * Starts the cooldown and frees the reservation while $ticket holds a live lease; true when it did.
     */
    public function commented(string $ticket, int $leaseSeconds): bool
    {
        return $this->dao->commented($ticket, $leaseSeconds);
    }

    /**
     * Frees the reservation $ticket still holds, leaving the cooldown as it was.
     */
    public function release(string $ticket): void
    {
        $this->dao->release($ticket);
    }
}
