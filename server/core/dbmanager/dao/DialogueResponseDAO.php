<?php

/** Reads recorded provider responses joined to their originating dialogue timeline. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use RuntimeException;

final class DialogueResponseDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    /** Uses only the database connection owned by Database. */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Filters in SQL before returning any preview or checking a detail's log ID; each row carries its rating, if any. */
    public static function page(string $scope, int $limit, int $offset, ?string $logId): ?array
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ?', [$scope]) === false) {
            return null;
        }
        ['timeline' => $timeline, 'message' => $message] = self::scopeSql($connection);
        $from = ' FROM core_llm_request_log l JOIN core_dialogue_request d ON l.correlation_id = d.request_id'
            . ' LEFT JOIN core_reply_rating r ON r.log_id = l.id'
            . " WHERE {$timeline} = :scope";
        $parameters = ['scope' => $scope];
        if ($logId !== null) {
            $from .= ' AND l.id = :log_id';
            $parameters['log_id'] = $logId;
        }
        $total = (int) $connection->fetchOne('SELECT COUNT(*)' . $from, $parameters);
        $items = $connection->fetchAllAssociative(
            'SELECT CAST(l.id AS TEXT) AS log_id, l.created_at, l.status AS generation_status, l.purpose, l.model,'
            . ' l.duration_ms, d.request_id, l.connector_id,'
            // A replay shares its original's dialogue request but was never sent to the game.
            . " CASE WHEN l.replay_of_id IS NULL THEN d.status ELSE 'not_sent' END AS dialogue_status,"
            . ' CAST(l.replay_of_id AS TEXT) AS replay_of_id, r.rating,'
            . " SUBSTR(COALESCE({$message}, l.response_content, ''), 1, 400) AS response_preview"
            . $from . ' ORDER BY l.created_at DESC, l.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            $parameters
        );
        foreach ($items as &$item) {
            $item['log_id'] = (string) $item['log_id'];
            $item['created_at'] = (new DateTimeImmutable($item['created_at']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
            $item['duration_ms'] = $item['duration_ms'] === null ? null : (int) $item['duration_ms'];
            $item['connector_id'] = $item['connector_id'] === null ? null : (int) $item['connector_id'];
            $item['rating'] = $item['rating'] === null ? null : (int) $item['rating'];
        }
        unset($item);

        return ['playthrough_id' => $scope, 'items' => $items, 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    /**
     * Returns the SQL that reads a dialogue request's playthrough and a log entry's parsed message.
     *
     * Both are JSON reads, written differently by PostgreSQL and SQLite. Other
     * reads of the same join use this, so they apply the same playthrough rule.
     *
     * @return array{timeline: string, message: string}
     */
    public static function scopeSql(Connection $connection): array
    {
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform) {
            return ['timeline' => "d.request_payload->>'playthrough_id'", 'message' => "l.response_data->>'message'"];
        }
        if ($platform instanceof SQLitePlatform) {
            return ['timeline' => "json_extract(d.request_payload, '$.playthrough_id')", 'message' => "json_extract(l.response_data, '$.message')"];
        }

        throw new RuntimeException('Dialogue response reads require PostgreSQL or SQLite.');
    }
}
