<?php

/** Store the Studio library. Conditional writes protect shipped text and reject stale edits atomically. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final class TtsFillerDAO {
    private static Connection $connection;

    /** Follow the application database, including isolated test connections. */
    public static function configure(EntityManagerInterface $entityManager): void {
        self::$connection = $entityManager->getConnection();
    }

    /** Playback needs only active lines. Studio also shows disabled entries and their revisions. */
    public static function lines(bool $activeOnly = false): array {
        return self::$connection->fetchAllAssociative(
            'SELECT id, line, shipped, enabled, revision FROM core_tts_filler'
            . ($activeOnly ? ' WHERE enabled' : '') . ' ORDER BY id'
        );
    }

    /** Always insert a custom entry. The caller cannot choose its origin. */
    public static function add(string $line): void {
        self::$connection->insert('core_tts_filler', ['line' => $line]);
    }

    /** Only availability can change for a shipped line, even when a client fabricates the action. */
    public static function change(int $id, int $revision, string $action, string|bool|null $value): bool {
        $where = ' WHERE id = ? AND revision = ?';
        $affected = match ($action) {
            'toggle' => self::$connection->executeStatement(
                'UPDATE core_tts_filler SET enabled = ?, revision = revision + 1' . $where,
                [$value ? 'true' : 'false', $id, $revision]
            ),
            'edit' => self::$connection->executeStatement(
                'UPDATE core_tts_filler SET line = ?, revision = revision + 1' . $where . ' AND NOT shipped',
                [$value, $id, $revision]
            ),
            'delete' => self::$connection->executeStatement(
                'DELETE FROM core_tts_filler' . $where . ' AND NOT shipped', [$id, $revision]
            ),
        };
        return $affected === 1;
    }
}
