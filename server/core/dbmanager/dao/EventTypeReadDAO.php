<?php

/** Counts recorded event types within one existing playthrough, without reading payloads. */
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

final class EventTypeReadDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Keeps totals and the bounded group page in the same read-only snapshot. */
    public static function read(string $playthrough, int $limit, int $offset): array
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Event type reads need their own transaction.');
        }
        return $connection->transactional(static function (Connection $connection) use ($playthrough, $limit, $offset): array {
            $platform = $connection->getDatabasePlatform();
            if ($platform instanceof PostgreSQLPlatform) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (!$platform instanceof SQLitePlatform) {
                throw new RuntimeException('Event type reads require PostgreSQL or SQLite.');
            }
            if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ?', [$playthrough]) === false) {
                throw EditError::notFound('The selected playthrough does not exist.');
            }
            $counts = $connection->fetchAssociative('SELECT COUNT(*) AS events, COUNT(DISTINCT event_type) AS types FROM core_context_event WHERE playthrough_id = ?', [$playthrough]);
            $items = $connection->fetchAllAssociative('SELECT event_type, COUNT(*) AS event_count FROM core_context_event WHERE playthrough_id = :playthrough GROUP BY event_type ORDER BY event_count DESC, event_type ASC LIMIT :limit OFFSET :offset',
                ['playthrough' => $playthrough, 'limit' => $limit, 'offset' => $offset],
                ['playthrough' => ParameterType::STRING, 'limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER]);
            foreach ($items as &$item) {
                $item['event_count'] = (int) $item['event_count'];
            }
            unset($item);
            return ['scope' => 'playthrough', 'playthrough_id' => $playthrough, 'total_events' => (int) $counts['events'],
                'total' => (int) $counts['types'], 'limit' => $limit, 'offset' => $offset, 'items' => $items];
        });
    }
}
