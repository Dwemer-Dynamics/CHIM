<?php

/** Reads the recorded load order without changing plugin identities or manifest synchronization. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use RuntimeException;

final class LoadOrderReadDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Keeps counts and one bounded page in the same snapshot as an atomic manifest replacement. */
    public static function read(?array $page): array
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Load-order reads need their own transaction.');
        }
        return $connection->transactional(static function (Connection $connection) use ($page): array {
            $platform = $connection->getDatabasePlatform();
            if ($platform instanceof PostgreSQLPlatform) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (!$platform instanceof SQLitePlatform) {
                throw new RuntimeException('Load-order reads require PostgreSQL or SQLite.');
            }
            $counts = $connection->fetchAssociative("SELECT COUNT(*) AS stored, COALESCE(SUM(CASE WHEN formid_prefix <> '' THEN 1 ELSE 0 END),0) AS loaded FROM core_game_files");
            $total = (int) $counts['loaded'];
            $result = ['scope' => 'server_latest_manifest', 'total' => $total, 'retained' => (int) $counts['stored'] - $total];
            if ($page === null) {
                return $result;
            }
            $items = $connection->fetchAllAssociative("SELECT canonical_name, reported_name, is_light, compile_index, small_file_compile_index, formid_prefix FROM core_game_files WHERE formid_prefix <> '' ORDER BY is_light ASC, compile_index ASC, small_file_compile_index ASC, canonical_name ASC LIMIT :limit OFFSET :offset",
                $page, ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER]);
            foreach ($items as &$item) {
                $item['is_light'] = in_array($item['is_light'], [true, 1, '1', 't'], true);
                $item['compile_index'] = (int) $item['compile_index'];
                $item['small_file_compile_index'] = (int) $item['small_file_compile_index'];
            }
            unset($item);
            return [...$result, ...$page, 'items' => $items];
        });
    }
}
