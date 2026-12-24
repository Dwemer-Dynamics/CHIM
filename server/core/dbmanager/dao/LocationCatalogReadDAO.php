<?php

/** Projects shared and selected-playthrough location identities without resolving runtime references. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Editor\EditError;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use RuntimeException;

final class LocationCatalogReadDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Applies ownership before both counting and paging, in one read-only snapshot. */
    public static function read(?string $playthrough, ?array $page): array
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Location catalog reads need their own transaction.');
        }
        return $connection->transactional(static function (Connection $connection) use ($playthrough, $page): array {
            $platform = $connection->getDatabasePlatform();
            if ($platform instanceof PostgreSQLPlatform) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (!$platform instanceof SQLitePlatform) {
                throw new RuntimeException('Location catalog reads require PostgreSQL or SQLite.');
            }
            $parameters = [];
            $types = [];
            $where = "(playthrough_id IS NULL AND kind IN ('game', 'curated'))";
            if ($playthrough !== null) {
                if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ?', [$playthrough]) === false) {
                    throw EditError::notFound('The selected playthrough does not exist.');
                }
                $where .= " OR (kind = 'player' AND playthrough_id = :playthrough)";
                $parameters['playthrough'] = $playthrough;
                $types['playthrough'] = ParameterType::STRING;
            }
            $result = ['scope' => $playthrough === null ? 'shared' : 'playthrough_visible', 'playthrough_id' => $playthrough,
                'total' => (int) $connection->fetchOne('SELECT COUNT(*) FROM core_location WHERE ' . $where, $parameters, $types)];
            if ($page === null) {
                return $result;
            }
            $items = $connection->fetchAllAssociative('SELECT location_id, name, kind, plugin, baseid, playthrough_id FROM core_location WHERE ' . $where . ' ORDER BY name ASC, location_id ASC LIMIT :limit OFFSET :offset',
                [...$parameters, ...$page], [...$types, 'limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER]);
            foreach ($items as &$item) {
                $item['location_id'] = (string) $item['location_id'];
            }
            unset($item);
            return [...$result, ...$page, 'items' => $items];
        });
    }
}
