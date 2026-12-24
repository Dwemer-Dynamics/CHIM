<?php

/**
 * Represents the concrete CHIM server entity used by application code.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\ServerDAO;
use Chim\Core\Entities\Base\AbstractServer;
use DateTimeImmutable;

class Server extends AbstractServer
{
    /**
     * Finds a server by its database identifier.
     */
    public static function findById(int $id): ?AbstractServer
    {
        return ServerDAO::find($id);
    }

    /**
     * Returns all persisted servers.
     *
     * @return array<int, AbstractServer>
     */
    public static function listAll(): array
    {
        return ServerDAO::findAll();
    }

    /**
     * Returns the number of persisted servers.
     */
    public static function countAll(): int
    {
        return ServerDAO::count();
    }

    /**
     * Saves the outcome of a status check on this installation's server row.
     *
     * The row with the lowest id stands for this installation. A database
     * without one gets it here, named after its schema version, because
     * nothing else creates it yet.
     *
     * @param array<string, mixed> $report
     */
    public static function saveStatusCheck(string $status, ?string $schemaVersion, array $report): void
    {
        $servers = ServerDAO::findAll();
        usort($servers, static fn (AbstractServer $a, AbstractServer $b): int => $a->getId() <=> $b->getId());
        $server = $servers[0] ?? new AbstractServer($schemaVersion ?? 'unknown', 'local');

        $server->recordStatus($status, $schemaVersion, $report, new DateTimeImmutable());
        ServerDAO::save($server);
    }
}
