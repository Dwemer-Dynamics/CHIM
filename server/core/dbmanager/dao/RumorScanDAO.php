<?php

/**
 * Reads one game day of a playthrough for the daily rumor scanner, and records each scanned day.
 *
 * The scanner (RumorScannerWorker) scans the newest finished game day that
 * had events: the newest day before the one of the playthrough's newest
 * event. core_oghma_rumor_scan
 * holds one marker per playthrough and scanned day,
 * pointing at the day's last event, so a load that discards that event drops
 * the marker and the day is scanned again. Every read is bounded.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class RumorScanDAO
{
    private const GAME_DAY = 10000000;
    // The event types a day's log is built from; others never make a rumor.
    private const EVENT_TYPES = ['dialogue', 'menu_dialogue', 'player.action', 'npc.action', 'bgl.conversation', 'location'];
    // How far back a live rumor the model sees may have been written: the longest severity lifetime.
    private const RUMOR_DAYS = 90;

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application's EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Returns the newest finished game day of a playthrough that had events (any day before the one of its newest
     * event) with its last event, or null when that day, or a later one, is scanned already.
     *
     * After a sleep of several days only that newest day is scanned; the days before it never are.
     *
     * @return array{day: int, event_id: int, gamets: int, gametm: int}|null
     */
    public static function dayToScan(string $playthroughId): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT e.id, e.gamets, e.gametm, e.gamets / ' . self::GAME_DAY . ' AS day FROM core_context_event e '
            . 'WHERE e.playthrough_id = :playthrough AND e.gamets < (SELECT MAX(n.gamets) / ' . self::GAME_DAY . ' * ' . self::GAME_DAY
            . ' FROM core_context_event n WHERE n.playthrough_id = :playthrough) ORDER BY e.gamets DESC, e.gametm DESC, e.id DESC LIMIT 1',
            ['playthrough' => $playthroughId]
        );
        if ($row === false || self::connection()->fetchOne(
            'SELECT 1 FROM core_oghma_rumor_scan WHERE playthrough_id = :playthrough AND game_day >= :day LIMIT 1',
            ['playthrough' => $playthroughId, 'day' => (int) $row['day']]
        ) !== false) {
            return null;
        }

        return ['day' => (int) $row['day'], 'event_id' => (int) $row['id'], 'gamets' => (int) $row['gamets'], 'gametm' => (int) $row['gametm']];
    }

    /**
     * Returns a game day's events the log is built from, oldest first, at most $limit, with the place's name. Of the
     * actions only $actions are read, so weapons, spells and items never crowd out the rest of the day.
     *
     * @param list<string> $actions
     * @return list<array{id: int, event_type: string, gamets: int, dialogue_status: ?string, characters_present: string,
     *     payload: string, place: ?string}>
     */
    public static function dayEvents(string $playthroughId, int $day, array $actions, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT e.id, e.event_type, e.gamets, e.dialogue_status, e.characters_present, e.payload, l.name AS place FROM core_context_event e '
            . 'LEFT JOIN core_location l ON l.location_id = e.location_id WHERE e.playthrough_id = :playthrough '
            . "AND e.event_type IN ('" . implode("', '", self::EVENT_TYPES) . "') AND e.gamets >= :from AND e.gamets < :to "
            . "AND (e.event_type NOT IN ('player.action', 'npc.action') OR e.payload ->> 'action' IN (:actions)) "
            . 'ORDER BY e.gamets, e.gametm, e.id LIMIT :limit',
            ['playthrough' => $playthroughId, 'from' => $day * self::GAME_DAY, 'to' => ($day + 1) * self::GAME_DAY, 'actions' => $actions, 'limit' => $limit],
            ['actions' => ArrayParameterType::STRING]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'event_type' => (string) $row['event_type'],
            'gamets' => (int) $row['gamets'],
            'dialogue_status' => $row['dialogue_status'] === null ? null : (string) $row['dialogue_status'],
            'characters_present' => (string) $row['characters_present'],
            'payload' => (string) $row['payload'],
            'place' => $row['place'] === null ? null : (string) $row['place'],
        ], $rows);
    }

    /**
     * Returns a game day's finished Background Life fights, oldest first, at most $limit: who fought, the result and
     * whether someone died.
     *
     * @return list<array{gamets: int, initiator: string, target: string, result: ?string, died: bool}>
     */
    public static function dayFights(string $playthroughId, int $day, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT e.gamets, a.canonical_name AS initiator, b.canonical_name AS target, e.result, '
            . "EXISTS (SELECT 1 FROM core_bgl_encounter_participant p WHERE p.encounter_id = e.encounter_id AND p.applied_outcome = 'dead') AS died "
            . 'FROM core_bgl_encounter e JOIN core_npc a ON a.character_id = e.initiator_character_id '
            . 'JOIN core_npc b ON b.character_id = e.target_character_id WHERE e.playthrough_id = :playthrough '
            . "AND e.state IN ('applied', 'loot_pending', 'complete') AND e.gamets >= :from AND e.gamets < :to ORDER BY e.gamets, e.encounter_id LIMIT :limit",
            ['playthrough' => $playthroughId, 'from' => $day * self::GAME_DAY, 'to' => ($day + 1) * self::GAME_DAY, 'limit' => $limit]
        );

        return array_map(static fn (array $row): array => [
            'gamets' => (int) $row['gamets'],
            'initiator' => (string) $row['initiator'],
            'target' => (string) $row['target'],
            'result' => $row['result'] === null ? null : (string) $row['result'],
            'died' => (bool) $row['died'],
        ], $rows);
    }

    /**
     * Returns the rumors going around at the end of a game day: live (active or pending, with a lifetime, unexpired
     * then), written in the RUMOR_DAYS before it, one per happening, the newest $limit, oldest first.
     *
     * @return list<array{update_id: int, text: string}>
     */
    public static function liveRumors(string $playthroughId, int $day, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            "SELECT update_id, basic_text FROM (SELECT DISTINCT ON (COALESCE(f.provenance ->> 'event_key', f.update_id::text)) f.update_id, f.basic_text "
            . "FROM core_oghma_update f WHERE f.playthrough_id = :playthrough AND f.gameplay_kind = 'fact' AND f.status IN ('active', 'pending') "
            . 'AND f.expires_gamets IS NOT NULL AND f.gamets >= :from AND f.gamets < :to AND ' . OghmaGameplayDAO::liveSql('f', ':to')
            . " ORDER BY COALESCE(f.provenance ->> 'event_key', f.update_id::text), f.update_id) d ORDER BY update_id DESC LIMIT :limit",
            ['playthrough' => $playthroughId, 'from' => max(0, $day - self::RUMOR_DAYS) * self::GAME_DAY, 'to' => ($day + 1) * self::GAME_DAY, 'limit' => $limit]
        );

        return array_reverse(array_map(static fn (array $row): array => ['update_id' => (int) $row['update_id'], 'text' => (string) $row['basic_text']], $rows));
    }

    /**
     * Returns a place by its shown name (ignoring case) with its hold's name, or null when the catalog has none.
     *
     * @return array{name: string, hold: ?string}|null
     */
    public static function placeNamed(string $name): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT l.name, h.name AS hold FROM core_location l LEFT JOIN core_location h ON h.location_id = l.hold_location_id '
            . 'WHERE lower(l.name) = lower(:name) ORDER BY l.location_id LIMIT 1',
            ['name' => $name]
        );

        return $row === false ? null : ['name' => (string) $row['name'], 'hold' => $row['hold'] === null ? null : (string) $row['hold']];
    }

    /**
     * Records that a game day was scanned; false when another run recorded it first.
     */
    public static function addMarker(string $playthroughId, int $day, int $eventId, int $rumors): bool
    {
        return self::connection()->executeStatement(
            'INSERT INTO core_oghma_rumor_scan (playthrough_id, game_day, event_id, rumors) VALUES (:playthrough, :day, :event, :rumors) '
            . 'ON CONFLICT DO NOTHING',
            ['playthrough' => $playthroughId, 'day' => $day, 'event' => $eventId, 'rumors' => $rumors]
        ) === 1;
    }

    /**
     * Returns the connection behind the shared EntityManager.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
    }
}
