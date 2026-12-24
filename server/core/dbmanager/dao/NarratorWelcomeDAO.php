<?php

/** Claims narrator welcomes inside the active-playthrough transaction. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;

final class NarratorWelcomeDAO
{
    public function __construct(private readonly Connection $db, private readonly string $playthrough)
    {
    }

    /**
     * Admit one welcome for this load when the previous one was for another load at least $minutes ago, by database time.
     *
     * The single row of the playthrough is written or locked by this statement, so concurrent claims wait and then see it.
     */
    public function claim(string $session, int $minutes): bool
    {
        return $this->db->executeStatement(
            'INSERT INTO core_narrator_welcome (playthrough_id, session_id, admitted_at) VALUES (?, ?, NOW()) '
            . 'ON CONFLICT (playthrough_id) DO UPDATE SET session_id = EXCLUDED.session_id, admitted_at = EXCLUDED.admitted_at '
            . 'WHERE core_narrator_welcome.session_id <> EXCLUDED.session_id '
            . 'AND core_narrator_welcome.admitted_at <= EXCLUDED.admitted_at - make_interval(mins => ?)',
            [$this->playthrough, $session, $minutes]
        ) === 1;
    }
}
