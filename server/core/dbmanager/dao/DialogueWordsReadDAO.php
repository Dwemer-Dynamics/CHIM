<?php

/** Reads only the newest bounded dialogue text sample owned by one timeline. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Editor\EditError;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use RuntimeException;

final class DialogueWordsReadDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Refuses an oversized or malformed complete sample before transferring its text into PHP. */
    public static function read(string $playthrough): array
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Dialogue word reads need their own transaction.');
        }
        return $connection->transactional(static function (Connection $connection) use ($playthrough): array {
            $platform = $connection->getDatabasePlatform();
            if ($platform instanceof PostgreSQLPlatform) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                $text = "e.payload->>'text'";
                $valid = "jsonb_typeof(e.payload->'text') = 'string'";
                $bytes = 'octet_length(' . $text . ')';
            } elseif ($platform instanceof SQLitePlatform) {
                $text = "json_extract(e.payload, '$.text')";
                $valid = "json_type(e.payload, '$.text') = 'text'";
                $bytes = 'length(CAST(' . $text . ' AS BLOB))';
            } else {
                throw new RuntimeException('Dialogue word reads require PostgreSQL or SQLite.');
            }
            if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ?', [$playthrough]) === false) {
                throw EditError::notFound('The selected playthrough does not exist.');
            }
            $sample = "WITH selected AS (SELECT id, recorded_at FROM core_context_event WHERE playthrough_id = ? AND event_type IN ('dialogue', 'ambient_dialogue', 'menu_dialogue') ORDER BY recorded_at DESC, id ASC LIMIT 10000) ";
            $join = ' FROM selected s JOIN core_context_event e ON e.id = s.id';
            $counts = $connection->fetchAssociative($sample . 'SELECT COUNT(*) AS lines, COALESCE(SUM(' . $bytes . '), 0) AS bytes, COALESCE(SUM(CASE WHEN ' . $valid . ' THEN 0 ELSE 1 END), 0) AS invalid' . $join, [$playthrough]);
            if ((int) $counts['invalid'] !== 0) {
                throw EditError::conflict('The complete dialogue sample contains missing or non-text lines. No partial word counts are returned.');
            }
            if ((int) $counts['bytes'] > 8388608) {
                throw EditError::conflict('The complete dialogue sample exceeds the 8 MiB processing limit. No partial word counts are returned.');
            }
            return ['sampled_lines' => (int) $counts['lines'], 'sample_bytes' => (int) $counts['bytes'],
                'texts' => $connection->fetchFirstColumn($sample . 'SELECT ' . $text . $join . ' ORDER BY s.recorded_at DESC, s.id ASC', [$playthrough])];
        });
    }
}
