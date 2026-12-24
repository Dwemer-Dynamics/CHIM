<?php

declare(strict_types=1);

namespace Chim\Managers\McpAdapter;

use Chim\Core\DbManager\Database;

/** The installation-wide access mode, outside the settings and preset catalogs. */
enum McpPolicy: string
{
    case Off = 'off';
    case ReadOnly = 'read-only';
    case ReadWrite = 'read-write';

    /** Reads the installation policy for this request and defaults to off if the row is absent. */
    public static function read(): self
    {
        $mode = Database::getEntityManager()->getConnection()->fetchOne(
            'SELECT access_mode FROM mcp_access_policy WHERE policy_id = 1'
        );

        return is_string($mode) ? (self::tryFrom($mode) ?? self::Off) : self::Off;
    }

    /** Replaces the complete mode in a single database write for the administrator command. */
    public function save(): void
    {
        Database::getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO mcp_access_policy (policy_id, access_mode) VALUES (1, ?) '
            . 'ON CONFLICT (policy_id) DO UPDATE SET access_mode = EXCLUDED.access_mode',
            [$this->value]
        );
    }
}
