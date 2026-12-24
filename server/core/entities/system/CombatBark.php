<?php

/**
 * Gives combat bark code the last admitted bark time of one playthrough, and the request a bark chain was decided with.
 *
 * It works on the shared Doctrine connection, so a write takes part in the
 * caller's active-playthrough transaction and commits or rolls back with the
 * queued bark it admitted. Writes go only through CombatBarkDAO; the mapped
 * columns add no second way to save the row.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\CombatBarkDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractCombatBark;
use DateTimeImmutable;

final class CombatBark extends AbstractCombatBark
{
    /**
     * Keeps the DAO bound to one playthrough; use open() to get one.
     */
    private function __construct(private readonly CombatBarkDAO $dao)
    {
    }

    /**
     * Opens the combat bark record of a playthrough inside the transaction the caller already started.
     */
    public static function open(string $playthrough): self
    {
        return new self(new CombatBarkDAO(Database::getEntityManager()->getConnection(), $playthrough));
    }

    /**
     * Returns when the last bark of the playthrough was admitted, or null when none was.
     */
    public function lastAdmitted(): ?DateTimeImmutable
    {
        return $this->dao->lastAdmitted();
    }

    /**
     * Stores the time of a bark just admitted.
     */
    public function recordAdmitted(DateTimeImmutable $moment): void
    {
        $this->dao->recordAdmitted($moment);
    }

    /**
     * Returns the request ID of the bark decided for this chain and session of the playthrough, or null.
     */
    public function requestId(string $chain, string $session): ?string
    {
        return $this->dao->requestId($chain, $session);
    }

    /** Resolve the other fighter under the same playthrough lock as admission. */
    public function partnerCharacter(array $input, DateTimeImmutable $now): ?int {
        return $this->dao->partnerCharacter($input, $now);
    }

    /**
     * Tells whether a bark of this playthrough and session is still queued, generating or waiting to be fetched.
     */
    public function hasLive(string $session, DateTimeImmutable $now): bool
    {
        return $this->dao->hasLive($session, $now);
    }
}
