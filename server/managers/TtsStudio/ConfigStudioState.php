<?php

declare(strict_types=1);

namespace Chim\Managers\TtsStudio;

use Chim\Core\DbManager\Dao\ConfigSettingDAO;
use Chim\Core\DbManager\Database;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use DomainException;

/**
 * Stores Studio documents through ConfigSettingDAO, the same table as other global settings.
 */
final class ConfigStudioState implements StudioStateStore
{
    /** Holds one lock for cloud mutations and their ledger update across workers. */
    public function locked(callable $operation): mixed
    {
        $connection = Database::getEntityManager()->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return $operation();
        }
        $lock = 1875340951;
        if ((int) $connection->fetchOne('SELECT CASE WHEN pg_try_advisory_lock(?) THEN 1 ELSE 0 END', [$lock]) !== 1) {
            throw new DomainException('studio_busy');
        }
        try {
            return $operation();
        } finally {
            $connection->fetchOne('SELECT pg_advisory_unlock(?)', [$lock]);
        }
    }

    public function read(string $key): mixed
    {
        return ConfigSettingDAO::find($key)?->getValue();
    }

    public function write(string $key, mixed $value): void
    {
        ConfigSettingDAO::update($key, $value, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }
}
