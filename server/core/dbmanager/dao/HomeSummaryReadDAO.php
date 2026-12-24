<?php

/**
 * Reads one bounded Home summary from persisted rows of the active timeline.
 *
 * Counts and the latest published diary share one read-only snapshot. Draft
 * diary claims, private memories, source lists and receipts are not read.
 * Fields with no authoritative store stay null and are named in unavailable.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Lib\PlayerName;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use RuntimeException;

final class HomeSummaryReadDAO
{
    public const PREVIEW_CHARS = 400;

    /** Stable reasons for fields this read refuses to invent. */
    private const UNAVAILABLE = [
        'events.items_found' => 'no_itemfound_observation_contract',
        'events.distinct_books' => 'book_read_events_are_not_a_title_catalog',
    ];

    private static ?EntityManagerInterface $entityManager = null;

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Returns the stable summary, or refuses a missing or inactive timeline before reading other stores. */
    public static function read(string $playthrough, bool $showDiary): array
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Home summary reads need their own transaction.');
        }

        return $connection->transactional(static function (Connection $connection) use ($playthrough, $showDiary): array {
            $platform = $connection->getDatabasePlatform();
            $postgres = $platform instanceof PostgreSQLPlatform;
            if ($postgres) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (!$platform instanceof SQLitePlatform) {
                throw new RuntimeException('Home summary reads require PostgreSQL or SQLite.');
            }
            $player = $connection->fetchAssociative(
                'SELECT active, companion_comment_session FROM core_playthrough WHERE playthrough_id = ?',
                [$playthrough]
            );
            if ($player === false) {
                throw EditError::notFound('The selected playthrough does not exist.');
            }
            if (!self::isTrue($player['active'])) {
                throw EditError::conflict('The playthrough is not the active timeline.');
            }

            $action = $postgres ? "payload ->> 'action'" : "json_extract(payload, '$.action')";
            $reason = $postgres ? "context_metadata ->> 'reason'" : "json_extract(context_metadata, '$.reason')";
            $events = $connection->fetchAssociative(
                'SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN event_type = ? THEN 1 ELSE 0 END), 0) AS book_read '
                . ", COALESCE(SUM(CASE WHEN event_type IN ('npc.action', 'player.action') AND {$action} IN ('died', 'killed') THEN 1 ELSE 0 END), 0) AS death "
                . ", COALESCE(SUM(CASE WHEN event_type = 'dialogue' AND {$reason} = 'player_input' THEN 1 ELSE 0 END), 0) AS player_input "
                . 'FROM core_context_event WHERE playthrough_id = ?',
                ['book.read', $playthrough]
            );
            $memory = (int) $connection->fetchOne(
                "SELECT COUNT(*) FROM core_memory WHERE playthrough_id = ? AND owner_character_id IS NULL AND status = 'active'",
                [$playthrough]
            );
            $canReadDiary = $showDiary && is_string($player['companion_comment_session']) && $player['companion_comment_session'] !== '';
            $diaryCount = !$canReadDiary ? null : (int) $connection->fetchOne(
                "SELECT COUNT(*) FROM core_player_diary WHERE playthrough_id = ? AND status = 'written'",
                [$playthrough]
            );
            $latest = $canReadDiary ? $connection->fetchAssociative(
                'SELECT id, trigger_kind, gamets, gametm, written_at, text FROM core_player_diary '
                . "WHERE playthrough_id = ? AND status = 'written' ORDER BY gamets DESC, gametm DESC, id DESC LIMIT 1",
                [$playthrough]
            ) : false;
            $activeSql = $postgres
                ? "jsonb_typeof(metadata) = 'object' AND metadata ->> 'active' = 'true' "
                    . "AND (metadata -> 'settings' ->> 'bgl.enabled') IN ('true', '1')"
                : "json_type(metadata) = 'object' AND json_extract(metadata, '$.active') IN ('true', 1) "
                    . "AND CAST(json_extract(metadata, '$.settings.\"bgl.enabled\"') AS TEXT) IN ('true', '1')";
            $roster = (int) $connection->fetchOne('SELECT COUNT(*) FROM core_npc WHERE ' . $activeSql);
            $supplied = (int) $connection->fetchOne('SELECT COUNT(*) FROM core_oghma_article');
            $custom = (int) $connection->fetchOne('SELECT COUNT(*) FROM core_oghma_custom');

            return [
                'scope' => 'active_playthrough',
                'playthrough_id' => $playthrough,
                'player' => [
                    'name' => PlayerName::configured() ?: null,
                ],
                'bgl_roster' => [
                    'scope' => 'server_active_enabled_npcs',
                    'playthrough_scoped' => false,
                    'count' => $roster,
                ],
                'oghma' => [
                    'scope' => 'server_catalog_and_custom',
                    'playthrough_scoped' => false,
                    'supplied_articles' => $supplied,
                    'custom_rows' => $custom,
                ],
                'diary' => [
                    'scope' => 'published_player_entries',
                    'eligible_count' => $diaryCount,
                    'latest' => $latest === false ? null : self::diaryPreview($latest),
                ],
                'memory' => [
                    'scope' => 'playthrough_public_records',
                    'count' => $memory,
                ],
                'events' => [
                    'scope' => 'playthrough_current_rows',
                    'total' => (int) $events['total'],
                    'book_read' => (int) $events['book_read'],
                    'death' => (int) $events['death'],
                    'items_found' => null,
                    'player_input' => (int) $events['player_input'],
                    'distinct_books' => null,
                ],
                'unavailable' => self::UNAVAILABLE,
            ];
        });
    }

    /** Returns one published entry without its sources, digest, receipt or connector. */
    private static function diaryPreview(array $row): array
    {
        $text = (string) $row['text'];
        $preview = mb_substr($text, 0, self::PREVIEW_CHARS);

        return [
            'id' => (string) $row['id'],
            'trigger' => (string) $row['trigger_kind'],
            'gamets' => (string) $row['gamets'],
            'gametm' => (string) $row['gametm'],
            'written_at' => (new DateTimeImmutable((string) $row['written_at']))
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.uP'),
            'text_preview' => $preview,
            'text_truncated' => mb_strlen($text) > self::PREVIEW_CHARS,
        ];
    }

    /** Reads a PostgreSQL or SQLite boolean as the drivers return it. */
    private static function isTrue(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1' || $value === 'true';
    }
}
