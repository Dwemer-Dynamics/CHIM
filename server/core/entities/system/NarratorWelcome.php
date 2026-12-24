<?php

/**
 * Gives narrator code the welcome record of one playthrough.
 *
 * It works on the shared Doctrine connection, so a claim takes part in the
 * caller's active-playthrough transaction and commits or rolls back with it.
 * Claims go only through NarratorWelcomeDAO; the mapped columns add no second way to save the row.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NarratorWelcomeDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractNarratorWelcome;

final class NarratorWelcome extends AbstractNarratorWelcome
{
    /**
     * Keeps the DAO bound to one playthrough; use open() to get one.
     */
    private function __construct(private readonly NarratorWelcomeDAO $dao)
    {
    }

    /**
     * Opens the welcome record of a playthrough inside the transaction the caller already started.
     */
    public static function open(string $playthrough): self
    {
        return new self(new NarratorWelcomeDAO(Database::getEntityManager()->getConnection(), $playthrough));
    }

    /**
     * Admits the single welcome of this load once the cooldown since the last admitted one has passed; false otherwise.
     */
    public function claim(string $session, int $minutes): bool
    {
        return $this->dao->claim($session, $minutes);
    }
}
