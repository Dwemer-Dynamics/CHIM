<?php

/**
 * Provides persistence for Background Life: the roster read from NPC settings, position samples and their timeline.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class BglDAO
{
    // The NPC setting that puts an NPC on the roster, read straight from its metadata.
    private const ENABLED_KEY = 'bgl.enabled';
    // The metadata key that records an NPC Background Life added automatically; such an NPC is never added again.
    public const AUTO_ENROLL_MARKER = 'bgl_auto_enroll';
    // Internal marker, not a Settings entry. Letters created before it stay stored.
    public const COURIER_CAPABILITY_KEY = 'bgl.letter.courier_capability_at';
    private const COURIER_CAPABILITY_FORMAT = 'Y-m-d\TH:i:s.uP';

    private static ?self $instance = null;

    /**
     * Creates a DAO connected to the shared EntityManager.
     */
    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Configures the shared DAO instance.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Returns the active NPCs whose own settings turn Background Life on, with their name, oldest first.
     *
     * The setting is stored as true or "1" by the editors; anything else is off.
     *
     * @return list<array{character_id: int, name: string}>
     */
    public static function findRoster(): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            "SELECT character_id, canonical_name AS name FROM core_npc "
            . "WHERE jsonb_typeof(metadata) = 'object' AND metadata ->> 'active' = 'true' "
            . "AND (metadata -> 'settings' ->> :key) IN ('true', '1') ORDER BY character_id",
            ['key' => self::ENABLED_KEY]
        );

        return array_map(static fn (array $row): array => [
            'character_id' => (int) $row['character_id'],
            'name' => (string) $row['name'],
        ], $rows);
    }

    /**
     * Returns the active NPCs automatic enrollment may add, with their observation count, lowest ID first.
     *
     * An NPC qualifies when its own settings hold no bgl.enabled value at all
     * (on or off: either is the user's decision), it was never enrolled
     * automatically before (metadata.bgl_auto_enroll), none of its actors has
     * a race matching $excludedRacePattern (a PostgreSQL regular expression
     * matched against the lower-cased race with camel case split into words),
     * it said at least one spoken line to the player in the playthrough
     * (ContextEventDAO::repliedToPlayerSql()), and it shares at least
     * $minEvents observations of $eventTypes with the player there: events
     * with the player and the NPC both in characters_present (any role, a
     * nearby NPC witnesses the player's line or action), or with the NPC in
     * the player's party (ContextEventDAO::observationCountsSql(true)).
     * The native data has no death state, so none is checked. One
     * statement, read only.
     *
     * @param array<int, string> $eventTypes
     * @return list<array{character_id: int, name: string, events: int, promotion: bool, drive: bool}>
     */
    public static function findAutoEnrollCandidates(
        string $playthroughId,
        array $eventTypes,
        int $minEvents,
        string $excludedRacePattern,
        int $limit,
        bool $observe,
        ?int $driveMinimum
    ): array {
        [$parameters, $types] = ContextEventDAO::observationParameters($playthroughId, $eventTypes, null);
        // Filter both transitions before the limit so qualified NPCs never crowd out later IDs.
        $eligible = $observe ? '(' . self::autoEnrollableSql() . ')' : 'FALSE';
        if ($driveMinimum !== null) {
            $eligible .= ' OR (' . self::promotableSql() . ' AND s.observed >= :driveMinimum)';
            $parameters['driveMinimum'] = $driveMinimum;
            $parameters['playthrough'] = $playthroughId;
        }
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            "SELECT n.character_id, n.canonical_name AS name, s.observed, jsonb_exists(n.metadata, 'bgl_auto_enroll') AS promotion FROM core_npc n "
            . 'JOIN (' . ContextEventDAO::observationCountsSql(true) . ') s ON s.character_id = n.character_id '
            . 'WHERE (' . $eligible . ') '
            . 'AND ' . ContextEventDAO::repliedToPlayerSql('n.character_id') . ' '
            . 'AND NOT EXISTS (SELECT 1 FROM core_npc_actor a WHERE a.character_id = n.character_id AND a.race IS NOT NULL '
            . "AND lower(regexp_replace(a.race, '([a-z])([A-Z])', CAST(:raceSplit AS text), 'g')) ~ CAST(:excludedRaces AS text)) "
            . 'AND s.observed >= :minEvents ORDER BY n.character_id LIMIT :limit',
            $parameters + [
                // WolfRace reads "wolf race": a word break before each capital that follows a small letter.
                'raceSplit' => '\1 \2',
                'excludedRaces' => $excludedRacePattern, 'minEvents' => $minEvents, 'limit' => $limit,
            ],
            $types + ['minEvents' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => [
            'character_id' => (int) $row['character_id'],
            'name' => (string) $row['name'],
            'events' => (int) $row['observed'],
            'promotion' => (bool) $row['promotion'],
            'drive' => $driveMinimum !== null && (int) $row['observed'] >= $driveMinimum,
        ], $rows);
    }

    /**
     * Turns Background Life on for an NPC automatic enrollment may still add; returns whether this call did it.
     *
     * One conditional UPDATE rechecks the gates of findAutoEnrollCandidates()
     * that live on the NPC row (active, no bgl.enabled value of its own, never
     * enrolled automatically) and writes the setting with the marker
     * metadata.bgl_auto_enroll = {playthrough_id, gamets, events}, so a racing
     * run, an editor or a user who decided meanwhile always wins and the NPC
     * is added at most once. Only those two keys change; the rest of the
     * metadata is kept as it is in the row.
     */
    public static function autoEnroll(int $characterId, string $playthroughId, ?int $gamets, int $events, bool $promotion, bool $drive): bool
    {
        if ($promotion) {
            // Never write bgl.control. A concurrent personal choice must win even after the count was read.
            return $drive && self::getInstance()->connection()->executeStatement(
                "UPDATE core_npc n SET metadata = jsonb_set(n.metadata, '{bgl_auto_enroll,drive_events}', to_jsonb(CAST(:events AS integer))) "
                . 'WHERE n.character_id = :character AND ' . self::promotableSql(),
                ['events' => $events, 'character' => $characterId, 'playthrough' => $playthroughId, 'driveMinimum' => $events]
            ) === 1;
        }
        $data = ['playthrough_id' => $playthroughId, 'gamets' => $gamets, 'events' => $events];
        if ($drive) {
            $data['drive_events'] = $events;
        }
        $marker = json_encode($data, JSON_THROW_ON_ERROR);
        $updated = self::getInstance()->connection()->executeStatement(
            "UPDATE core_npc n SET metadata = jsonb_set(n.metadata, '{settings}', "
            . "COALESCE(n.metadata -> 'settings', '{}'::jsonb) || jsonb_build_object(CAST(:key AS text), true), true) "
            . '|| jsonb_build_object(CAST(:marker_key AS text), CAST(:marker AS jsonb)) '
            . 'WHERE n.character_id = :character AND ' . self::autoEnrollableSql(),
            ['key' => self::ENABLED_KEY, 'marker_key' => self::AUTO_ENROLL_MARKER, 'marker' => $marker, 'character' => $characterId]
        );

        return $updated === 1;
    }

    /** Only revisit an automatic enrollment in this playthrough when the higher threshold is still unmet. */
    private static function promotableSql(): string {
        return "n.metadata->>'active' = 'true' AND n.metadata->'settings'->'bgl.enabled' = 'true'::jsonb "
            . "AND NOT jsonb_exists(n.metadata->'settings', 'bgl.control') "
            . "AND n.metadata->'bgl_auto_enroll'->>'playthrough_id' = :playthrough "
            . "AND COALESCE(n.metadata->'bgl_auto_enroll'->'drive_events', '0'::jsonb) < to_jsonb(CAST(:driveMinimum AS integer)) ";
    }

    /**
     * Returns the SQL condition, on core_npc n and followed by a space, for "automatic enrollment may still add this NPC".
     */
    private static function autoEnrollableSql(): string
    {
        $key = "'" . self::ENABLED_KEY . "'";
        $marker = "'" . self::AUTO_ENROLL_MARKER . "'";

        return "jsonb_typeof(n.metadata) = 'object' AND n.metadata ->> 'active' = 'true' "
            . "AND COALESCE(jsonb_typeof(n.metadata -> 'settings'), 'object') = 'object' "
            . "AND NOT jsonb_exists(COALESCE(n.metadata -> 'settings', '{}'::jsonb), {$key}) "
            . "AND NOT jsonb_exists(n.metadata, {$marker}) ";
    }

    /**
     * Stores one resolved position sample.
     *
     * @param array<string, mixed> $row Column values of core_bgl_position, package as an array or null.
     */
    public static function insertPosition(array $row): int
    {
        $connection = self::getInstance()->connection();
        $row['package'] = $row['package'] === null ? null : json_encode($row['package'], JSON_THROW_ON_ERROR);

        return (int) $connection->fetchOne(
            'INSERT INTO core_bgl_position (playthrough_id, character_id, gamets, source, loaded, interior, '
            . 'worldspace_plugin, worldspace_baseid, cell_plugin, cell_baseid, x, y, z, reported_location_plugin, '
            . 'reported_location_baseid, package, location_id, map_worldspace_id, map_x, map_y, confidence, flag, created_at) '
            . 'VALUES (:playthrough_id, :character_id, :gamets, :source, :loaded, :interior, :worldspace_plugin, '
            . ':worldspace_baseid, :cell_plugin, :cell_baseid, :x, :y, :z, :reported_location_plugin, '
            . ':reported_location_baseid, CAST(:package AS JSONB), :location_id, :map_worldspace_id, :map_x, :map_y, '
            . ':confidence, :flag, NOW()) RETURNING id',
            $row,
            ['loaded' => 'boolean', 'interior' => 'boolean']
        );
    }

    /**
     * Returns the NPC's newest sample at or before a game time, with what the jump check needs, or null.
     *
     * @return array{gamets: int, map_worldspace_id: ?int, map_x: ?float, map_y: ?float}|null
     */
    public static function findPreviousPosition(string $playthroughId, int $characterId, int $gamets): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT gamets, location_id, map_worldspace_id, map_x, map_y FROM core_bgl_position '
            . 'WHERE playthrough_id = :playthrough AND character_id = :character AND gamets <= :gamets '
            . 'ORDER BY gamets DESC, id DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'gamets' => $gamets]
        );
        if ($row === false) {
            return null;
        }

        return [
            'gamets' => (int) $row['gamets'],
            'location_id' => $row['location_id'] === null ? null : (int) $row['location_id'],
            'map_worldspace_id' => $row['map_worldspace_id'] === null ? null : (int) $row['map_worldspace_id'],
            'map_x' => $row['map_x'] === null ? null : (float) $row['map_x'],
            'map_y' => $row['map_y'] === null ? null : (float) $row['map_y'],
        ];
    }

    /**
     * Returns each NPC's newest sample in the playthrough, by character ID; NPCs without one are left out.
     *
     * @param list<int> $characterIds
     * @return array<int, array<string, mixed>>
     */
    public static function findRecentlySeen(string $playthroughId, int $limit): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT p.character_id, n.canonical_name AS name FROM core_bgl_position p '
            . 'JOIN core_npc n ON n.character_id = p.character_id '
            . 'WHERE p.playthrough_id = :playthrough '
            . 'GROUP BY p.character_id, n.canonical_name ORDER BY MAX(p.gamets) DESC, p.character_id LIMIT :limit',
            ['playthrough' => $playthroughId, 'limit' => $limit],
            ['limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => [
            'character_id' => (int) $row['character_id'], 'name' => (string) $row['name'],
        ], $rows);
    }

    public static function findLatestPositions(string $playthroughId, array $characterIds): array
    {
        if ($characterIds === []) {
            return [];
        }
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT DISTINCT ON (character_id) id, character_id, gamets, source, loaded, interior, '
            . 'worldspace_plugin, worldspace_baseid, cell_plugin, cell_baseid, x, y, z, '
            . 'reported_location_plugin, reported_location_baseid, location_id, map_worldspace_id, map_x, map_y, '
            . 'confidence, flag, package FROM core_bgl_position '
            . 'WHERE playthrough_id = :playthrough AND character_id IN (:characters) '
            . 'ORDER BY character_id, gamets DESC, id DESC',
            ['playthrough' => $playthroughId, 'characters' => $characterIds],
            ['characters' => ArrayParameterType::INTEGER]
        );
        $latest = [];
        foreach ($rows as $row) {
            $row['package'] = is_string($row['package']) ? json_decode($row['package'], true) : null;
            $latest[(int) $row['character_id']] = $row;
        }

        return $latest;
    }

    /**
     * Returns the newest game time recorded for the playthrough's context, or null when nothing is recorded yet.
     */
    public static function findNewestGamets(string $playthroughId): ?int
    {
        $value = self::getInstance()->connection()->fetchOne(
            'SELECT MAX(gamets) FROM core_context_event WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );

        return $value === null || $value === false ? null : (int) $value;
    }

    /**
     * Returns the NPCs the schedule runner is moving in the active load: actor, phase and when the trip set off.
     *
     * Only live execution rows of the playthrough's current load session
     * count. Rows without an actor and rows that send nothing to the game
     * (blocked, travel_no_marker) are left out.
     *
     * @return list<array{character_id: int, plugin: string, refid: string, phase: string, travel_starts_at: int}>
     */
    public static function findScheduledActors(string $playthroughId): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            "SELECT e.character_id, e.execution->'actor'->>'plugin' AS plugin, e.execution->'actor'->>'refid' AS refid, "
            . "e.execution->>'phase' AS phase, (e.execution->'occurrence'->>'travel_starts_at')::bigint AS travel_starts_at "
            . 'FROM core_npc_schedule_execution e '
            . 'JOIN core_playthrough p ON p.playthrough_id = e.playthrough_id AND p.active AND e.session_id = p.companion_comment_session '
            . "WHERE e.playthrough_id = :playthrough AND e.execution->>'phase' NOT IN ('blocked', 'travel_no_marker') "
            . "AND COALESCE(e.execution->'actor'->>'plugin', '') <> '' AND COALESCE(e.execution->'actor'->>'refid', '') <> '' "
            . "AND e.execution->'occurrence'->>'travel_starts_at' IS NOT NULL",
            ['playthrough' => $playthroughId]
        );

        return array_map(static fn (array $row): array => [
            'character_id' => (int) $row['character_id'], 'plugin' => (string) $row['plugin'], 'refid' => (string) $row['refid'],
            'phase' => (string) $row['phase'], 'travel_starts_at' => (int) $row['travel_starts_at'],
        ], $rows);
    }

    /**
     * Returns the playthrough's newest known moment, {gamets, gametm}, or null when nothing is recorded yet.
     *
     * It is the newest context event or the newest position sample, whichever is later, and at least just after the save
     * point last loaded.
     *
     * @return array{gamets: int, gametm: int}|null
     */
    public static function findNewestMoment(string $playthroughId): ?array
    {
        $connection = self::getInstance()->connection();
        $row = $connection->fetchAssociative(
            'SELECT gamets, gametm FROM core_context_event WHERE playthrough_id = :playthrough '
            . 'ORDER BY gamets DESC, gametm DESC LIMIT 1',
            ['playthrough' => $playthroughId]
        );
        // Position samples carry the game time too, and arrive while the player does nothing the context records.
        $position = $connection->fetchOne(
            'SELECT MAX(gamets) FROM core_bgl_position WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );
        $moment = $row === false ? null : ['gamets' => (int) $row['gamets'], 'gametm' => (int) $row['gametm']];
        if ($position !== null && $position !== false && ($moment === null || (int) $position > $moment['gamets'])) {
            $moment = ['gamets' => (int) $position, 'gametm' => 0];
        }
        // Right after a load the newest event left is from before the save point. A row written then must still be later
        // than that save point, or a second load of the same save keeps it although it belongs to a future that was dropped.
        $loaded = $connection->fetchOne(
            'SELECT last_loaded_gamets FROM core_playthrough WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );
        if ($moment !== null && $loaded !== null && $loaded !== false && (int) $loaded >= $moment['gamets']) {
            $moment = ['gamets' => (int) $loaded + 1, 'gametm' => $moment['gametm']];
        }

        return $moment;
    }

    /**
     * Returns the newest finished slot of each NPC's scheduled runs, by character ID and then mode.
     *
     * Only runs with status done count, so an invalid answer does not use up its slot.
     *
     * @param list<int> $characterIds
     * @return array<int, array<string, int>>
     */
    public static function findDoneSlots(string $playthroughId, array $characterIds): array
    {
        if ($characterIds === []) {
            return [];
        }
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            "SELECT character_id, mode, MAX(slot) AS slot FROM core_bgl_run WHERE playthrough_id = :playthrough "
            . "AND character_id IN (:characters) AND trigger = 'schedule' AND status = 'done' GROUP BY character_id, mode",
            ['playthrough' => $playthroughId, 'characters' => $characterIds],
            ['characters' => ArrayParameterType::INTEGER]
        );
        $slots = [];
        foreach ($rows as $row) {
            $slots[(int) $row['character_id']][(string) $row['mode']] = (int) $row['slot'];
        }

        return $slots;
    }

    /**
     * Returns each NPC's newest run, by character ID, as {gamets, status, trigger, error}.
     *
     * @param list<int> $characterIds
     * @return array<int, array{gamets: int, status: string, trigger: string, error: ?string}>
     */
    public static function findLastRuns(string $playthroughId, array $characterIds): array
    {
        if ($characterIds === []) {
            return [];
        }
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT DISTINCT ON (character_id) character_id, gamets, status, trigger, error FROM core_bgl_run '
            . 'WHERE playthrough_id = :playthrough AND character_id IN (:characters) ORDER BY character_id, id DESC',
            ['playthrough' => $playthroughId, 'characters' => $characterIds],
            ['characters' => ArrayParameterType::INTEGER]
        );
        $runs = [];
        foreach ($rows as $row) {
            $runs[(int) $row['character_id']] = [
                'gamets' => (int) $row['gamets'],
                'status' => (string) $row['status'],
                'trigger' => (string) $row['trigger'],
                'error' => $row['error'] === null ? null : (string) $row['error'],
            ];
        }

        return $runs;
    }

    /**
     * Stores one run and returns its ID.
     *
     * @param array{playthrough_id: string, character_id: int, gamets: int, slot: int, mode: string, trigger: string,
     *     status: string, thought: ?string, error: ?string} $row
     */
    public static function insertRun(array $row): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'INSERT INTO core_bgl_run (playthrough_id, character_id, gamets, slot, mode, trigger, status, thought, error, created_at) '
            . 'VALUES (:playthrough_id, :character_id, :gamets, :slot, :mode, :trigger, :status, :thought, :error, NOW()) RETURNING id',
            $row
        );
    }

    /**
     * Returns the NPC's newest inner thoughts, newest first, as {gamets, text}.
     *
     * @return list<array{gamets: int, text: string}>
     */
    public static function findRecentThoughts(string $playthroughId, int $characterId, int $limit): array
    {
        return self::texts(
            "SELECT gamets, thought AS text FROM core_bgl_run WHERE playthrough_id = :playthrough AND character_id = :character "
            . "AND status = 'done' AND thought IS NOT NULL ORDER BY gamets DESC, id DESC LIMIT :limit",
            $playthroughId,
            $characterId,
            $limit
        );
    }

    /**
     * Returns the NPC's newest written diary entries of any source (core_npc_diary), newest first, as {gamets, text}.
     *
     * @return list<array{gamets: int, text: string}>
     */
    public static function findRecentDiary(string $playthroughId, int $characterId, int $limit): array
    {
        return self::texts(
            "SELECT gamets, text FROM core_npc_diary WHERE status = 'written' AND playthrough_id = :playthrough AND character_id = :character "
            . 'ORDER BY gamets DESC, id DESC LIMIT :limit',
            $playthroughId,
            $characterId,
            $limit
        );
    }

    /**
     * Returns the game time of the newest letter the NPC wrote, or null when it wrote none.
     */
    public static function findLastLetterGamets(string $playthroughId, int $characterId): ?int
    {
        $value = self::getInstance()->connection()->fetchOne(
            'SELECT MAX(gamets) FROM core_bgl_letter WHERE playthrough_id = :playthrough AND author_character_id = :character',
            ['playthrough' => $playthroughId, 'character' => $characterId]
        );

        return $value === null || $value === false ? null : (int) $value;
    }

    /**
     * Stores one Background Life diary entry (a written core_npc_diary row of source background_life) and returns its ID.
     *
     * @param array{playthrough_id: string, character_id: int, gamets: int, run_id: ?int, location_id: ?int, text: string} $row
     */
    public static function insertDiary(array $row): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'INSERT INTO core_npc_diary (playthrough_id, character_id, source, status, gamets, gametm, run_id, location_id, text, '
            . "started_at, written_at) VALUES (:playthrough_id, :character_id, 'background_life', 'written', GREATEST(CAST(:gamets AS bigint), 0), 0, "
            . ':run_id, :location_id, :text, NOW(), NOW()) RETURNING id',
            $row
        );
    }

    /**
     * Stores one letter and returns its ID; a null author or recipient is the player.
     *
     * in_reply_to names the letter this one answers; left out, it answers none.
     *
     * @param array{playthrough_id: string, gamets: int, author_character_id: ?int, recipient_character_id: ?int,
     *     title: string, body: string, run_id: ?int, in_reply_to?: ?int} $row
     */
    public static function insertLetter(array $row): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'INSERT INTO core_bgl_letter (playthrough_id, gamets, author_character_id, recipient_character_id, title, body, '
            . "delivery, run_id, in_reply_to, created_at) VALUES (:playthrough_id, :gamets, :author_character_id, :recipient_character_id, "
            . ":title, :body, 'stored', :run_id, :in_reply_to, NOW()) RETURNING id",
            $row + ['in_reply_to' => null]
        );
    }

    /**
     * Records the moment courier handoff became available, once.
     *
     * A later call keeps the first timestamp. Letters created earlier stay stored.
     * Passing $at is for a test that must include letters it inserts afterwards.
     */
    public static function noteCourierCapability(?string $at = null): string
    {
        $connection = self::getInstance()->connection();
        $existing = self::storedCourierCapability($connection);
        if ($existing !== null) {
            return $existing;
        }
        if ($at === null) {
            $raw = $connection->fetchOne('SELECT clock_timestamp()');
            $at = $raw instanceof \DateTimeInterface ? $raw->format(self::COURIER_CAPABILITY_FORMAT) : (is_string($raw) ? $raw : 'now');
        }
        $stamp = (new DateTimeImmutable($at))->setTimezone(new DateTimeZone('UTC'))->format(self::COURIER_CAPABILITY_FORMAT);
        $connection->executeStatement(
            'INSERT INTO core_config_setting (config_key, config_value, updated_at) '
            . 'VALUES (:key, CAST(:value AS jsonb), NOW()) ON CONFLICT (config_key) DO NOTHING',
            ['key' => self::COURIER_CAPABILITY_KEY, 'value' => json_encode($stamp, JSON_THROW_ON_ERROR)]
        );

        return self::storedCourierCapability($connection) ?? $stamp;
    }

    /**
     * Returns the stored courier capability time, or null before the first note.
     */
    private static function storedCourierCapability(Connection $connection): ?string
    {
        $stored = $connection->fetchOne(
            'SELECT config_value FROM core_config_setting WHERE config_key = :key',
            ['key' => self::COURIER_CAPABILITY_KEY]
        );
        if (!is_string($stored) || $stored === '') {
            return null;
        }
        $decoded = json_decode($stored, true);
        if (is_string($decoded) && $decoded !== '') {
            $stored = $decoded;
        }
        try {
            $parsed = new DateTimeImmutable($stored);
        } catch (\Exception) {
            return null;
        }

        return $parsed->setTimezone(new DateTimeZone('UTC'))->format(self::COURIER_CAPABILITY_FORMAT);
    }

    /**
     * Selects undelivered outbound letters in the active load. A queued letter is observed before another handoff.
     *
     * A letter created before noteCourierCapability() is included only while it already has a queued receipt
     * in this load. The letter row stays delivery stored. A repeated receipt is not a second row.
     *
     * @return list<array{id: int, author_character_id: int, title: string, body: string, queued: bool}>
     */
    public static function courierWork(string $playthroughId, string $sessionId, int $gamets, int $limit): array
    {
        $since = self::storedCourierCapability(self::getInstance()->connection());
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT l.id, l.author_character_id, l.title, l.body, q.letter_id IS NOT NULL AS queued FROM core_bgl_letter l '
            . 'JOIN core_playthrough p ON p.playthrough_id = l.playthrough_id AND p.active AND p.companion_comment_session = :session '
            . "LEFT JOIN core_bgl_letter_courier_receipt q ON q.letter_id = l.id AND q.state = 'queued' AND q.gamets <= :gamets "
            . 'WHERE l.playthrough_id = :playthrough AND l.gamets <= :gamets AND l.author_character_id IS NOT NULL '
            . "AND l.recipient_character_id IS NULL AND l.delivery = 'stored' "
            . 'AND octet_length(l.title) BETWEEN 1 AND 480 AND octet_length(l.body) BETWEEN 1 AND 16000 '
            . "AND NOT EXISTS (SELECT 1 FROM core_bgl_letter_courier_receipt d WHERE d.letter_id = l.id AND d.state = 'delivered' AND d.gamets <= :gamets) "
            . 'AND (q.letter_id IS NOT NULL OR (CAST(:since AS timestamptz) IS NOT NULL AND l.created_at >= CAST(:since AS timestamptz))) '
            . 'ORDER BY queued DESC, l.gamets, l.id LIMIT :limit',
            ['playthrough' => $playthroughId, 'session' => $sessionId, 'gamets' => $gamets, 'since' => $since, 'limit' => max(1, min(20, $limit))],
            ['gamets' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'author_character_id' => (int) $row['author_character_id'],
            'title' => (string) $row['title'], 'body' => (string) $row['body'],
            'queued' => $row['queued'] === true || $row['queued'] === 1 || $row['queued'] === '1' || $row['queued'] === 't',
        ], $rows);
    }

    /** Records a verified outbound courier receipt in the active load. */
    public static function acknowledgeCourier(string $playthroughId, string $sessionId, int $letterId, int $gamets, string $state): bool
    {
        if ($letterId < 1 || $gamets < 0 || !in_array($state, ['queued', 'delivered'], true)) {
            throw new InvalidArgumentException('Invalid courier receipt.');
        }
        $result = PlaythroughDAO::withActivePlaythrough($playthroughId, static function () use ($playthroughId, $sessionId, $letterId, $gamets, $state): bool {
            if (!PlaythroughDAO::companionCommentSessionMatches($playthroughId, $sessionId)) {
                return false;
            }
            $connection = self::getInstance()->connection();
            return $connection->executeStatement(
                'INSERT INTO core_bgl_letter_courier_receipt (letter_id, playthrough_id, session_id, gamets, state) '
                . 'SELECT l.id, l.playthrough_id, :session, :gamets, :state FROM core_bgl_letter l '
                . 'WHERE l.playthrough_id = :playthrough AND l.id = :letter AND l.gamets <= :gamets '
                . 'AND l.author_character_id IS NOT NULL AND l.recipient_character_id IS NULL '
                . "AND (:state = 'queued' OR EXISTS (SELECT 1 FROM core_bgl_letter_courier_receipt q "
                . "WHERE q.letter_id = l.id AND q.state = 'queued' AND q.gamets <= :gamets)) "
                . 'ON CONFLICT (letter_id, state) DO NOTHING',
                ['playthrough' => $playthroughId, 'session' => $sessionId, 'letter' => $letterId, 'gamets' => $gamets, 'state' => $state],
                ['letter' => ParameterType::INTEGER, 'gamets' => ParameterType::INTEGER],
            ) === 1;
        });

        return $result['outcome'] === PlaythroughDAO::ACCEPTED && $result['result'] === true;
    }

    /**
     * Queues a manual run of an NPC unless one is already pending; returns the task ID and whether it is new.
     *
     * @return array{id: int, created: bool}
     */
    public static function addManualRun(string $playthroughId, int $characterId, int $gamets): array
    {
        $connection = self::getInstance()->connection();

        return $connection->transactional(static function (Connection $connection) use ($playthroughId, $characterId, $gamets): array {
            // One pending manual run per NPC is enough; two clicks must not cost two LLM calls.
            $connection->executeStatement('SELECT pg_advisory_xact_lock(hashtext(:key))', ['key' => "bgl-task:{$characterId}"]);
            $existing = $connection->fetchOne(
                "SELECT id FROM core_bgl_task WHERE playthrough_id = :playthrough AND character_id = :character "
                . "AND kind = 'manual_run' AND state = 'pending' ORDER BY id LIMIT 1",
                ['playthrough' => $playthroughId, 'character' => $characterId]
            );
            if ($existing !== false) {
                return ['id' => (int) $existing, 'created' => false];
            }
            $id = (int) $connection->fetchOne(
                "INSERT INTO core_bgl_task (playthrough_id, character_id, gamets, kind, args, state, created_at) "
                . "VALUES (:playthrough, :character, :gamets, 'manual_run', '{}'::jsonb, 'pending', NOW()) RETURNING id",
                ['playthrough' => $playthroughId, 'character' => $characterId, 'gamets' => $gamets]
            );

            return ['id' => $id, 'created' => true];
        });
    }

    /**
     * Returns the playthrough's pending manual runs, oldest first, as {id, character_id}.
     *
     * @return list<array{id: int, character_id: int}>
     */
    public static function findPendingManualRuns(string $playthroughId): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            "SELECT id, character_id FROM core_bgl_task WHERE playthrough_id = :playthrough AND kind = 'manual_run' "
            . "AND state = 'pending' ORDER BY id",
            ['playthrough' => $playthroughId]
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'character_id' => (int) $row['character_id']], $rows);
    }

    /**
     * Queues a letter request unless one is already pending; returns the task ID and whether it is new.
     *
     * The same per-NPC lock as a manual run serializes the click. The kinds stay separate, so a pending Run now does not swallow the letter.
     *
     * @return array{id: int, created: bool}
     */
    public static function addLetterRequest(string $playthroughId, int $characterId, int $gamets): array
    {
        $connection = self::getInstance()->connection();

        return $connection->transactional(static function (Connection $connection) use ($playthroughId, $characterId, $gamets): array {
            $connection->executeStatement('SELECT pg_advisory_xact_lock(hashtext(:key))', ['key' => "bgl-task:{$characterId}"]);
            $existing = $connection->fetchOne(
                "SELECT id FROM core_bgl_task WHERE playthrough_id = :playthrough AND character_id = :character "
                . "AND kind = 'letter' AND state = 'pending' ORDER BY id LIMIT 1",
                ['playthrough' => $playthroughId, 'character' => $characterId]
            );
            if ($existing !== false) {
                return ['id' => (int) $existing, 'created' => false];
            }
            $id = (int) $connection->fetchOne(
                "INSERT INTO core_bgl_task (playthrough_id, character_id, gamets, kind, args, state, created_at) "
                . "VALUES (:playthrough, :character, :gamets, 'letter', '{}'::jsonb, 'pending', NOW()) RETURNING id",
                ['playthrough' => $playthroughId, 'character' => $characterId, 'gamets' => $gamets]
            );

            return ['id' => $id, 'created' => true];
        });
    }

    /**
     * Returns the playthrough's pending letter requests, oldest first, as {id, character_id}.
     *
     * @return list<array{id: int, character_id: int}>
     */
    public static function findPendingLetterRequests(string $playthroughId): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            "SELECT id, character_id FROM core_bgl_task WHERE playthrough_id = :playthrough AND kind = 'letter' "
            . "AND state = 'pending' ORDER BY id",
            ['playthrough' => $playthroughId]
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'character_id' => (int) $row['character_id']], $rows);
    }

    /**
     * Returns the NPC's open standing orders, oldest first, as {id, gamets, text}.
     *
     * @return list<array{id: int, gamets: int, text: string}>
     */
    public static function findOpenOrders(string $playthroughId, int $characterId): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            "SELECT id, gamets, args ->> 'text' AS text FROM core_bgl_task WHERE playthrough_id = :playthrough "
            . "AND character_id = :character AND kind = 'order' AND state = 'pending' ORDER BY gamets, id",
            ['playthrough' => $playthroughId, 'character' => $characterId]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'gamets' => (int) $row['gamets'], 'text' => (string) $row['text'],
        ], $rows);
    }

    /**
     * Stores a standing order the player gave an NPC and returns its ID.
     */
    public static function addOrder(string $playthroughId, int $characterId, int $gamets, string $text): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            "INSERT INTO core_bgl_task (playthrough_id, character_id, gamets, kind, args, state, created_at) "
            . "VALUES (:playthrough, :character, :gamets, 'order', CAST(:args AS JSONB), 'pending', NOW()) RETURNING id",
            ['playthrough' => $playthroughId, 'character' => $characterId, 'gamets' => $gamets,
                'args' => json_encode(['text' => $text, 'source' => 'player'], JSON_THROW_ON_ERROR)]
        );
    }

    /**
     * Closes open orders of one NPC as done or cancelled; IDs of other NPCs or closed orders are ignored.
     *
     * @param list<int> $taskIds
     */
    public static function finishOrders(int $characterId, array $taskIds, string $state): int
    {
        if ($taskIds === []) {
            return 0;
        }

        return (int) self::getInstance()->connection()->executeStatement(
            "UPDATE core_bgl_task SET state = :state, done_at = NOW() WHERE id IN (:ids) AND character_id = :character "
            . "AND kind = 'order' AND state = 'pending'",
            ['state' => $state, 'ids' => $taskIds, 'character' => $characterId],
            ['ids' => ArrayParameterType::INTEGER]
        );
    }

    /**
     * Plants a thought in an NPC: cancels its pending inception, if any, and stores the new one; returns its ID.
     *
     * One pending inception per NPC: the newest text is the one the next run follows.
     */
    public static function addInception(string $playthroughId, int $characterId, int $gamets, string $text): int
    {
        $connection = self::getInstance()->connection();

        return $connection->transactional(static function (Connection $connection) use ($playthroughId, $characterId, $gamets, $text): int {
            $connection->executeStatement('SELECT pg_advisory_xact_lock(hashtext(:key))', ['key' => "bgl-task:{$characterId}"]);
            $connection->executeStatement(
                "UPDATE core_bgl_task SET state = 'cancelled', done_at = NOW() WHERE playthrough_id = :playthrough "
                . "AND character_id = :character AND kind = 'inception' AND state = 'pending'",
                ['playthrough' => $playthroughId, 'character' => $characterId]
            );

            return (int) $connection->fetchOne(
                "INSERT INTO core_bgl_task (playthrough_id, character_id, gamets, kind, args, state, created_at) "
                . "VALUES (:playthrough, :character, :gamets, 'inception', CAST(:args AS JSONB), 'pending', NOW()) RETURNING id",
                ['playthrough' => $playthroughId, 'character' => $characterId, 'gamets' => $gamets,
                    'args' => json_encode(['text' => $text, 'source' => 'ui'], JSON_THROW_ON_ERROR)]
            );
        });
    }

    /**
     * Returns the pending inceptions of the playthrough by character ID, as {id, gamets, text}; the newest wins.
     *
     * @param list<int>|null $characterIds Null for every NPC.
     * @return array<int, array{id: int, gamets: int, text: string}>
     */
    public static function findPendingInceptions(string $playthroughId, ?array $characterIds = null): array
    {
        if ($characterIds === []) {
            return [];
        }
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            "SELECT id, character_id, gamets, args ->> 'text' AS text FROM core_bgl_task WHERE playthrough_id = :playthrough "
            . "AND kind = 'inception' AND state = 'pending'" . ($characterIds === null ? '' : ' AND character_id IN (:ids)') . ' ORDER BY id',
            ['playthrough' => $playthroughId, 'ids' => $characterIds ?? []],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $inceptions = [];
        foreach ($rows as $row) {
            $inceptions[(int) $row['character_id']] = ['id' => (int) $row['id'], 'gamets' => (int) $row['gamets'], 'text' => (string) $row['text']];
        }

        return $inceptions;
    }

    /**
     * Marks a pending inception as followed by a run, keeping the run's ID in its args; false when it was not pending any more.
     */
    public static function finishInception(int $taskId, int $runId): bool
    {
        return self::getInstance()->connection()->executeStatement(
            "UPDATE core_bgl_task SET state = 'done', done_at = NOW(), args = args || jsonb_build_object('run_id', CAST(:run AS INT)) "
            . "WHERE id = :id AND kind = 'inception' AND state = 'pending'",
            ['run' => $runId, 'id' => $taskId]
        ) === 1;
    }

    /**
     * Marks a pending letter request done, keeping the letter and the run that wrote it; false when it was not pending.
     */
    public static function finishLetter(int $taskId, int $letterId, int $runId): bool
    {
        return self::getInstance()->connection()->executeStatement(
            "UPDATE core_bgl_task SET state = 'done', done_at = NOW(), "
            . "args = args || jsonb_build_object('letter_id', CAST(:letter AS INT), 'run_id', CAST(:run AS INT)) "
            . "WHERE id = :id AND kind = 'letter' AND state = 'pending'",
            ['letter' => $letterId, 'run' => $runId, 'id' => $taskId]
        ) === 1;
    }

    /**
     * Closes a pending task as done or cancelled; false when it was not pending any more.
     */
    public static function finishTask(int $taskId, string $state): bool
    {
        return self::getInstance()->connection()->executeStatement(
            "UPDATE core_bgl_task SET state = :state, done_at = NOW() WHERE id = :id AND state = 'pending'",
            ['state' => $state, 'id' => $taskId]
        ) === 1;
    }

    /**
     * Counts the LLM requests whose purpose starts with $purposePrefix sent in the last $seconds real seconds.
     */
    public static function countLlmRequests(string $purposePrefix, int $seconds): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'SELECT COUNT(*) FROM core_llm_request_log WHERE starts_with(purpose, :prefix) '
            . 'AND created_at >= NOW() - make_interval(secs => :seconds)',
            ['prefix' => $purposePrefix, 'seconds' => $seconds]
        );
    }

    /**
     * Counts the runs of an NPC stored in the last $seconds real seconds, whatever their outcome.
     */
    public static function countRecentRuns(int $characterId, int $seconds): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'SELECT COUNT(*) FROM core_bgl_run WHERE character_id = :character AND created_at >= NOW() - make_interval(secs => :seconds)',
            ['character' => $characterId, 'seconds' => $seconds]
        );
    }

    /**
     * Returns the playthrough's thoughts, diary entries and letters, newest first, for the UI.
     *
     * Each entry is {kind: thought|diary|letter, id, character_id, gamets, text}, a letter also with title, recipient and delivery;
     * a deal (kind deal) is a ledger row with its columns instead of a text, a move (kind move) a drive row of
     * core_bgl_history (action, args, reason, status, rejection_reason), and an inception (kind inception) a planted
     * thought with its status (pending, done or cancelled).
     *
     * @return list<array<string, mixed>>
     */
    /**
     * Stores one conversation between a roster NPC and someone near it, and returns its ID.
     *
     * @param array<string, mixed> $row
     */
    public static function insertConversation(array $row): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'INSERT INTO core_bgl_conversation (playthrough_id, gamets, character_id, partner_character_id, partner_name, partner_plugin, '
            . 'partner_refid, location_id, kind, ledger_id, lines, summary, created_at) VALUES (:playthrough, :gamets, :character, :partner, '
            . ':name, :plugin, :refid, :location, :kind, :ledger, CAST(:lines AS JSONB), :summary, NOW()) RETURNING id',
            [
                'playthrough' => $row['playthrough_id'], 'gamets' => $row['gamets'], 'character' => $row['character_id'],
                'partner' => $row['partner_character_id'], 'name' => $row['partner_name'], 'plugin' => $row['partner_plugin'],
                'refid' => $row['partner_refid'], 'location' => $row['location_id'], 'kind' => $row['kind'], 'ledger' => $row['ledger_id'],
                'lines' => json_encode($row['lines'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'summary' => $row['summary'],
            ]
        );
    }

    /**
     * Stores the merchants the game listed; a merchant already stored keeps its goods, gold and character_id.
     *
     * @param list<array<string, mixed>> $merchants
     */
    public static function storeListedMerchants(string $playthroughId, array $merchants): int
    {
        $connection = self::getInstance()->connection();
        $stored = 0;
        foreach ($merchants as $merchant) {
            $stored += (int) $connection->executeStatement(
                'INSERT INTO core_bgl_merchant (playthrough_id, plugin, refid, name, location_id, faction_name, hours_start, hours_end, '
                . 'buys_stolen, buys_non_stolen, listed_at, updated_at) VALUES (:playthrough, :plugin, :refid, :name, :location, :faction, '
                . ':start, :end, :stolen, :unstolen, NOW(), NOW()) ON CONFLICT (playthrough_id, plugin, refid) DO UPDATE SET '
                . 'name = EXCLUDED.name, location_id = COALESCE(EXCLUDED.location_id, core_bgl_merchant.location_id), '
                . 'faction_name = EXCLUDED.faction_name, hours_start = EXCLUDED.hours_start, hours_end = EXCLUDED.hours_end, '
                . 'buys_stolen = EXCLUDED.buys_stolen, buys_non_stolen = EXCLUDED.buys_non_stolen, listed_at = NOW(), updated_at = NOW()',
                self::merchantParams($playthroughId, $merchant)
                    + ['faction' => $merchant['faction_name'] ?? null],
                ['stolen' => ParameterType::BOOLEAN, 'unstolen' => ParameterType::BOOLEAN]
            );
        }

        return $stored;
    }

    /**
     * Deletes one merchant of the catalog, with its goods; returns how many rows were deleted.
     */
    public static function deleteMerchant(string $playthroughId, string $plugin, string $refid): int
    {
        return (int) self::getInstance()->connection()->executeStatement(
            'DELETE FROM core_bgl_merchant WHERE playthrough_id = :playthrough AND plugin = :plugin AND refid = :refid',
            ['playthrough' => $playthroughId, 'plugin' => $plugin, 'refid' => $refid]
        );
    }

    /**
     * Stores what one merchant held when read, creating its row when the game had not listed it yet.
     *
     * @param array<string, mixed> $merchant
     */
    public static function storeReadMerchant(string $playthroughId, array $merchant, int $gamets): void
    {
        self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_bgl_merchant (playthrough_id, plugin, refid, name, character_id, location_id, hours_start, hours_end, '
            . 'buys_stolen, buys_non_stolen, goods, gold, goods_gamets, updated_at) VALUES (:playthrough, :plugin, :refid, :name, '
            . 'CAST(:character AS INT), :location, :start, :end, :stolen, :unstolen, CAST(:goods AS JSONB), :gold, :gamets, NOW()) '
            . 'ON CONFLICT (playthrough_id, plugin, refid) DO UPDATE SET '
            . 'character_id = COALESCE(EXCLUDED.character_id, core_bgl_merchant.character_id), '
            . 'location_id = COALESCE(core_bgl_merchant.location_id, EXCLUDED.location_id), '
            . 'hours_start = EXCLUDED.hours_start, hours_end = EXCLUDED.hours_end, buys_stolen = EXCLUDED.buys_stolen, '
            . 'buys_non_stolen = EXCLUDED.buys_non_stolen, goods = EXCLUDED.goods, gold = EXCLUDED.gold, '
            . 'goods_gamets = EXCLUDED.goods_gamets, updated_at = NOW()',
            self::merchantParams($playthroughId, $merchant) + [
                'character' => $merchant['character_id'] ?? null,
                'goods' => json_encode(array_values($merchant['goods']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'gold' => $merchant['gold'], 'gamets' => $gamets,
            ],
            ['stolen' => ParameterType::BOOLEAN, 'unstolen' => ParameterType::BOOLEAN]
        );
    }

    /**
     * Notes the character_id of a merchant of the catalog.
     */
    public static function noteMerchantCharacter(string $playthroughId, string $plugin, string $refid, int $characterId): void
    {
        self::getInstance()->connection()->executeStatement(
            'UPDATE core_bgl_merchant SET character_id = :character, updated_at = NOW() '
            . 'WHERE playthrough_id = :playthrough AND plugin = :plugin AND refid = :refid',
            ['character' => $characterId, 'playthrough' => $playthroughId, 'plugin' => $plugin, 'refid' => $refid]
        );
    }

    /**
     * Returns the playthrough's merchant catalog, by name.
     *
     * @return list<array<string, mixed>>
     */
    public static function findMerchants(string $playthroughId): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT plugin, refid, name, character_id, location_id, faction_name, hours_start, hours_end, buys_stolen, buys_non_stolen, '
            . 'goods, gold, goods_gamets FROM core_bgl_merchant WHERE playthrough_id = :playthrough ORDER BY name, id',
            ['playthrough' => $playthroughId]
        );

        return array_map(static fn (array $row): array => [
            'plugin' => (string) $row['plugin'],
            'refid' => (string) $row['refid'],
            'name' => (string) $row['name'],
            'character_id' => $row['character_id'] === null ? null : (int) $row['character_id'],
            'location_id' => $row['location_id'] === null ? null : (int) $row['location_id'],
            'faction_name' => $row['faction_name'] === null ? null : (string) $row['faction_name'],
            'hours' => $row['hours_start'] === null || $row['hours_end'] === null
                ? null : ['start' => (int) $row['hours_start'], 'end' => (int) $row['hours_end']],
            'buys_stolen' => (bool) $row['buys_stolen'],
            'buys_non_stolen' => (bool) $row['buys_non_stolen'],
            'goods' => $row['goods'] === null ? null : self::merchantGoods((string) $row['goods']),
            'gold' => $row['gold'] === null ? null : (int) $row['gold'],
            'goods_gamets' => $row['goods_gamets'] === null ? null : (int) $row['goods_gamets'],
        ], $rows);
    }

    /**
     * Reads a merchant's stored goods: older rows hold a list of names, newer ones entries with name, count and value
     * (and plugin and baseid when the game named the owning plugin). Both come back as entries; an unusable one is left out.
     *
     * @return list<array{name: string, count: ?int, value: ?int, plugin?: string, baseid?: string}>
     */
    private static function merchantGoods(string $json): array
    {
        $goods = [];
        foreach ((array) json_decode($json, true, 4, JSON_THROW_ON_ERROR) as $good) {
            if (is_string($good)) {
                $goods[] = ['name' => $good, 'count' => null, 'value' => null];
            } elseif (is_array($good) && is_string($good['name'] ?? null)) {
                $goods[] = ['name' => $good['name'], 'count' => is_int($good['count'] ?? null) ? $good['count'] : null,
                    'value' => is_int($good['value'] ?? null) ? $good['value'] : null]
                    + (is_string($good['plugin'] ?? null) && is_string($good['baseid'] ?? null) ? ['plugin' => $good['plugin'], 'baseid' => $good['baseid']] : []);
            }
        }

        return $goods;
    }

    /**
     * Stores item values in the playthrough's price cache in one statement; a key already cached takes the new name, value and game time.
     *
     * @param list<array{plugin: string, baseid: string, name: string, value: int}> $prices Distinct keys.
     */
    public static function storeItemPrices(string $playthroughId, array $prices, int $gamets): void
    {
        if ($prices === []) {
            return;
        }
        $rows = [];
        $params = ['playthrough' => $playthroughId, 'gamets' => $gamets];
        foreach (array_values($prices) as $index => $price) {
            $rows[] = "(:playthrough, :plugin{$index}, :baseid{$index}, :name{$index}, :value{$index}, :gamets, NOW())";
            $params += ["plugin{$index}" => $price['plugin'], "baseid{$index}" => $price['baseid'], "name{$index}" => $price['name'],
                "value{$index}" => $price['value']];
        }
        self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_bgl_item_price (playthrough_id, plugin, baseid, name, value, gamets, updated_at) VALUES ' . implode(', ', $rows)
            . ' ON CONFLICT (playthrough_id, plugin, baseid) DO UPDATE SET name = EXCLUDED.name, value = EXCLUDED.value, '
            . 'gamets = EXCLUDED.gamets, updated_at = NOW()',
            $params
        );
    }

    /**
     * Returns the newest cached value of items with these names, by lower-cased name.
     *
     * @param list<string> $names
     * @return array<string, int>
     */
    public static function findItemPricesByName(string $playthroughId, array $names): array
    {
        $names = array_values(array_unique(array_map('mb_strtolower', $names)));
        if ($names === []) {
            return [];
        }
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT DISTINCT ON (LOWER(name)) LOWER(name) AS name, value FROM core_bgl_item_price '
            . 'WHERE playthrough_id = :playthrough AND LOWER(name) IN (:names) ORDER BY LOWER(name), gamets DESC, updated_at DESC',
            ['playthrough' => $playthroughId, 'names' => $names],
            ['names' => ArrayParameterType::STRING]
        );
        $values = [];
        foreach ($rows as $row) {
            $values[(string) $row['name']] = (int) $row['value'];
        }

        return $values;
    }

    /**
     * Returns the seconds since the game last listed the playthrough's merchants, or null when it never did.
     */
    public static function merchantsListedAgoSeconds(string $playthroughId): ?int
    {
        $value = self::getInstance()->connection()->fetchOne(
            'SELECT EXTRACT(EPOCH FROM (NOW() - MAX(listed_at))) FROM core_bgl_merchant WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );

        return $value === null || $value === false ? null : (int) $value;
    }

    /**
     * Returns the parameters one merchant row shares between a listing and a read.
     *
     * @param array<string, mixed> $merchant
     * @return array<string, mixed>
     */
    private static function merchantParams(string $playthroughId, array $merchant): array
    {
        return [
            'playthrough' => $playthroughId, 'plugin' => $merchant['plugin'], 'refid' => $merchant['refid'],
            'name' => $merchant['name'], 'location' => $merchant['location_id'] ?? null,
            'start' => $merchant['hours']['start'] ?? null, 'end' => $merchant['hours']['end'] ?? null,
            'stolen' => ($merchant['buys_stolen'] ?? false) === true, 'unstolen' => ($merchant['buys_non_stolen'] ?? true) === true,
        ];
    }

    /**
     * Returns the game time of the newest conversation between two people, in either direction, or null.
     *
     * A partner known only by its actor reference matches rows that stored the same reference.
     */
    public static function findLastConversationBetween(string $playthroughId, int $characterId, ?int $partnerCharacterId,
        ?string $partnerPlugin, ?string $partnerRefid): ?int
    {
        $value = self::getInstance()->connection()->fetchOne(
            'SELECT MAX(gamets) FROM core_bgl_conversation WHERE playthrough_id = :playthrough AND ('
            . '(character_id = :character AND (partner_character_id = CAST(:partner AS INT) '
            . 'OR (CAST(:plugin AS TEXT) IS NOT NULL AND partner_plugin = CAST(:plugin AS TEXT) AND partner_refid = CAST(:refid AS TEXT)))) '
            . 'OR (CAST(:partner AS INT) IS NOT NULL AND character_id = CAST(:partner AS INT) AND partner_character_id = :character))',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'partner' => $partnerCharacterId,
                'plugin' => $partnerPlugin, 'refid' => $partnerRefid]
        );

        return $value === null || $value === false ? null : (int) $value;
    }

    /**
     * Returns the character IDs of the people an NPC has met or dealt with in the playthrough, itself left out.
     *
     * A person counts when they were in characters_present of a context event
     * the NPC was in too (a line, an action or a talk near both), when the two
     * had a Background Life conversation or exchanged a letter, or when either
     * has a relationship toward the other (core_npc_sentiment_snapshot). One
     * statement, read only.
     *
     * @return list<int>
     */
    public static function findAcquaintances(string $playthroughId, int $characterId): array
    {
        $rows = self::getInstance()->connection()->fetchFirstColumn(
            'SELECT DISTINCT other FROM ('
            . "SELECT CAST(p.value ->> 'character_id' AS INT) AS other FROM core_context_event e "
            . "CROSS JOIN LATERAL jsonb_array_elements(e.characters_present) p "
            . "WHERE e.playthrough_id = :playthrough AND jsonb_typeof(e.characters_present) = 'array' "
            . 'AND e.characters_present @> CAST(:present AS jsonb) '
            . "AND jsonb_typeof(p.value) = 'object' AND (p.value ->> 'character_id') ~ '^[0-9]+$' "
            . 'UNION SELECT partner_character_id FROM core_bgl_conversation WHERE playthrough_id = :playthrough AND character_id = :character '
            . 'UNION SELECT character_id FROM core_bgl_conversation WHERE playthrough_id = :playthrough AND partner_character_id = :character '
            . 'UNION SELECT recipient_character_id FROM core_bgl_letter WHERE playthrough_id = :playthrough AND author_character_id = :character '
            . 'UNION SELECT author_character_id FROM core_bgl_letter WHERE playthrough_id = :playthrough AND recipient_character_id = :character '
            . "UNION SELECT target_character_id FROM core_npc_sentiment_snapshot WHERE playthrough_id = :playthrough AND target_kind = 'npc' "
            . 'AND source_character_id = :character '
            . "UNION SELECT source_character_id FROM core_npc_sentiment_snapshot WHERE playthrough_id = :playthrough AND target_kind = 'npc' "
            . 'AND target_character_id = :character'
            . ') known WHERE other IS NOT NULL AND other <> :character ORDER BY other',
            ['playthrough' => $playthroughId, 'character' => $characterId,
                'present' => json_encode([['character_id' => $characterId]], JSON_THROW_ON_ERROR)],
            ['character' => ParameterType::INTEGER]
        );

        return array_map('intval', $rows);
    }

    public static function findJournal(string $playthroughId, ?int $characterId, int $limit): array
    {
        $connection = self::getInstance()->connection();
        $parameters = ['playthrough' => $playthroughId, 'character' => $characterId, 'limit' => $limit];
        $filter = 'AND (CAST(:character AS INT) IS NULL OR %s = CAST(:character AS INT))';
        $entries = [];
        foreach ($connection->fetchAllAssociative(
            "SELECT id, character_id, gamets, thought, created_at FROM core_bgl_run WHERE playthrough_id = :playthrough AND status = 'done' "
            . 'AND thought IS NOT NULL ' . sprintf($filter, 'character_id') . ' ORDER BY gamets DESC, id DESC LIMIT :limit',
            $parameters
        ) as $row) {
            $entries[] = ['kind' => 'thought', 'id' => (int) $row['id'], 'character_id' => (int) $row['character_id'],
                'gamets' => (int) $row['gamets'], 'text' => (string) $row['thought'], 'created_at' => self::isoTime($row['created_at']), 'stored_at' => self::microTime($row['created_at'])];
        }
        // Every written diary entry of the NPC, whatever wrote it (source: requested, after_wait, after_sleep or
        // background_life), as the diary book lists them; a running request has no text yet and is left out.
        foreach ($connection->fetchAllAssociative(
            'SELECT id, character_id, gamets, location_id, source, text, written_at AS created_at FROM core_npc_diary '
            . "WHERE status = 'written' AND playthrough_id = :playthrough "
            . sprintf($filter, 'character_id') . ' ORDER BY gamets DESC, id DESC LIMIT :limit',
            $parameters
        ) as $row) {
            $entries[] = ['kind' => 'diary', 'id' => (int) $row['id'], 'character_id' => (int) $row['character_id'],
                'gamets' => (int) $row['gamets'], 'text' => (string) $row['text'], 'source' => (string) $row['source'],
                'location_id' => $row['location_id'] === null ? null : (int) $row['location_id'], 'created_at' => self::isoTime($row['created_at']), 'stored_at' => self::microTime($row['created_at'])];
        }
        foreach ($connection->fetchAllAssociative(
            'SELECT id, author_character_id, recipient_character_id, gamets, title, body, delivery, in_reply_to, fee, created_at, '
            . '(SELECT r.state FROM core_bgl_letter_courier_receipt r WHERE r.letter_id = l.id AND r.playthrough_id = l.playthrough_id '
            . "AND r.state IN ('queued', 'delivered') ORDER BY CASE WHEN r.state = 'delivered' THEN 0 ELSE 1 END LIMIT 1) AS courier_state, "
            // The letter's progress in one word, from its receipts: see letterStatus().
            . "(SELECT string_agg(r.state, ',') FROM core_bgl_letter_courier_receipt r WHERE r.letter_id = l.id) AS receipts, "
            . "(SELECT " . BglLetterDAO::answered('l', 'rc') . " FROM core_bgl_letter_courier_receipt rc "
            . "WHERE rc.letter_id = l.id AND rc.state = 'received') AS answered FROM core_bgl_letter l "
            . 'WHERE playthrough_id = :playthrough AND (CAST(:character AS INT) IS NULL OR author_character_id = CAST(:character AS INT) '
            . 'OR recipient_character_id = CAST(:character AS INT)) ORDER BY gamets DESC, id DESC LIMIT :limit',
            $parameters
        ) as $row) {
            $courier = $row['courier_state'] === null ? [] : ['courier_state' => $row['courier_state']];
            $receipts = $row['receipts'] === null ? [] : explode(',', (string) $row['receipts']);
            $answered = $row['answered'] === true || $row['answered'] === 1 || $row['answered'] === '1' || $row['answered'] === 't';
            $entries[] = $courier + ['kind' => 'letter', 'id' => (int) $row['id'],
                'character_id' => $row['author_character_id'] === null ? null : (int) $row['author_character_id'],
                'recipient_character_id' => $row['recipient_character_id'] === null ? null : (int) $row['recipient_character_id'],
                'gamets' => (int) $row['gamets'], 'title' => (string) $row['title'], 'text' => (string) $row['body'],
                'delivery' => (string) $row['delivery'],
                'letter_status' => self::letterStatus($row['author_character_id'] === null, $receipts, $answered),
                'in_reply_to' => $row['in_reply_to'] === null ? null : (int) $row['in_reply_to'],
                'fee' => (int) $row['fee'], 'created_at' => self::isoTime($row['created_at']), 'stored_at' => self::microTime($row['created_at'])];
        }
        foreach ($connection->fetchAllAssociative(
            'SELECT * FROM core_bgl_ledger WHERE playthrough_id = :playthrough '
            . sprintf($filter, 'character_id') . ' ORDER BY gamets DESC, id DESC LIMIT :limit',
            $parameters
        ) as $row) {
            $entries[] = ['kind' => 'deal', 'created_at' => self::isoTime($row['created_at']), 'stored_at' => self::microTime($row['created_at'])] + self::ledgerRow($row);
        }
        foreach ($connection->fetchAllAssociative(
            "SELECT * FROM core_bgl_history WHERE playthrough_id = :playthrough AND action IN ('travel', 'stay', 'release') "
            . sprintf($filter, 'character_id') . ' ORDER BY gamets DESC, id DESC LIMIT :limit',
            $parameters
        ) as $row) {
            $entries[] = ['kind' => 'move', 'created_at' => self::isoTime($row['created_at']), 'stored_at' => self::microTime($row['created_at'])] + self::historyRow($row);
        }
        foreach ($connection->fetchAllAssociative(
            'SELECT id, character_id, partner_character_id, partner_name, gamets, location_id, kind, ledger_id, lines, summary, created_at '
            . 'FROM core_bgl_conversation WHERE playthrough_id = :playthrough AND (CAST(:character AS INT) IS NULL '
            . 'OR character_id = CAST(:character AS INT) OR partner_character_id = CAST(:character AS INT)) ORDER BY gamets DESC, id DESC LIMIT :limit',
            $parameters
        ) as $row) {
            $entries[] = ['kind' => 'conversation', 'id' => (int) $row['id'], 'character_id' => (int) $row['character_id'],
                'partner_character_id' => $row['partner_character_id'] === null ? null : (int) $row['partner_character_id'],
                'partner_name' => (string) $row['partner_name'], 'gamets' => (int) $row['gamets'],
                'location_id' => $row['location_id'] === null ? null : (int) $row['location_id'], 'occasion' => (string) $row['kind'],
                'ledger_id' => $row['ledger_id'] === null ? null : (int) $row['ledger_id'],
                'lines' => json_decode((string) $row['lines'], true) ?: [], 'text' => (string) $row['summary'],
                'created_at' => self::isoTime($row['created_at']), 'stored_at' => self::microTime($row['created_at'])];
        }
        foreach ($connection->fetchAllAssociative(
            "SELECT id, character_id, gamets, state, args ->> 'text' AS text, created_at FROM core_bgl_task WHERE playthrough_id = :playthrough "
            . "AND kind = 'inception' " . sprintf($filter, 'character_id') . ' ORDER BY gamets DESC, id DESC LIMIT :limit',
            $parameters
        ) as $row) {
            $entries[] = ['kind' => 'inception', 'id' => (int) $row['id'], 'character_id' => (int) $row['character_id'],
                'gamets' => (int) $row['gamets'], 'text' => (string) $row['text'], 'status' => (string) $row['state'],
                'created_at' => self::isoTime($row['created_at']), 'stored_at' => self::microTime($row['created_at'])];
        }
        // Use only game receipts that survived the save cut, including a witnessed injury from an interrupted fight.
        foreach ($connection->fetchAllAssociative(
            "SELECT e.encounter_id, e.initiator_character_id, e.target_character_id, a.canonical_name AS attacker, "
            . 'b.canonical_name AS defender, MAX(r.gamets) AS gamets, '
            . "MAX(r.detail) FILTER (WHERE r.kind = 'outcome' AND r.subject_key = e.initiator_character_id::text) AS attack_result, "
            . "MAX(r.detail) FILTER (WHERE r.kind = 'outcome' AND r.subject_key = e.target_character_id::text) AS defense_result, "
            . "SUM(CASE WHEN r.kind = 'loot' THEN r.detail::int ELSE 0 END) AS taken "
            . 'FROM core_bgl_encounter e JOIN core_bgl_encounter_receipt r ON r.encounter_id = e.encounter_id '
            . 'JOIN core_npc a ON a.character_id = e.initiator_character_id JOIN core_npc b ON b.character_id = e.target_character_id '
            . "WHERE e.playthrough_id = :playthrough AND r.status = 'applied' "
            . 'AND (CAST(:character AS INT) IS NULL OR CAST(:character AS INT) IN (e.initiator_character_id, e.target_character_id)) '
            . 'GROUP BY e.encounter_id, a.canonical_name, b.canonical_name ORDER BY gamets DESC, e.encounter_id DESC LIMIT :limit',
            $parameters
        ) as $row) {
            $entries[] = ['kind' => 'encounter', 'id' => (int) $row['encounter_id'],
                'character_id' => $characterId ?? (int) $row['initiator_character_id'], 'gamets' => (int) $row['gamets'],
                'text' => sprintf('%s attacked %s. %s (%s), %s (%s).', $row['attacker'], $row['defender'],
                    $row['attacker'], str_replace('_', ' ', $row['attack_result'] ?? 'unconfirmed'),
                    $row['defender'], str_replace('_', ' ', $row['defense_result'] ?? 'unconfirmed'))
                    . ((int) $row['taken'] > 0 ? ' Items taken: ' . $row['taken'] . '.' : ''),
                'created_at' => null, 'stored_at' => 0];
        }
        // IDs of different tables do not compare: within one game time the entries follow the order things happened, newest first
        // like the rest: the inception the run followed, the thought, then what it decided (deals and moves, a chain's in turn),
        // the conversations after it, and the diary and letter written at the end of the answer.
        $rank = ['inception' => 0, 'thought' => 1, 'deal' => 2, 'move' => 3, 'conversation' => 4, 'diary' => 5, 'letter' => 6, 'encounter' => 7];
        // Within one game time the real time of storing comes first, to the microsecond: everything one run stores shares its
        // transaction's time, so each NPC's run stays together, and a chain's steps and conversations come after it.
        usort($entries, static fn (array $a, array $b): int => [$b['gamets'], $b['stored_at'], $rank[$b['kind']], $b['id']]
            <=> [$a['gamets'], $a['stored_at'], $rank[$a['kind']], $a['id']]);
        $entries = array_map(static function (array $entry): array {
            unset($entry['stored_at']);

            return $entry;
        }, $entries);

        return array_slice($entries, 0, $limit);
    }

    /**
     * Returns a stored time in microseconds since the epoch, for ordering (a float would lose them); 0 when there is none.
     */
    private static function microTime(mixed $value): int
    {
        return is_string($value) && $value !== '' ? (int) (new \DateTimeImmutable($value))->format('Uu') : 0;
    }

    /**
     * Returns a stored timestamp as ISO 8601 with its offset, so a browser shows it in its own time zone.
     */
    private static function isoTime(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? (new \DateTimeImmutable($value))->format(DATE_ATOM) : null;
    }

    /**
     * Stores one ledger row and returns its ID.
     *
     * @param array<string, mixed> $row
     */
    public static function insertLedger(array $row): int
    {
        $columns = ['playthrough_id', 'character_id', 'gamets', 'run_id', 'action', 'status', 'counterpart', 'item_name', 'item_rid',
            'count', 'unit_price', 'gold_delta', 'gold_before', 'item_count_before', 'reason', 'refusal', 'merchant_character_id', 'transfer'];
        $values = [];
        foreach ($columns as $column) {
            $values[$column] = $row[$column] ?? match ($column) {
                'counterpart' => 'market',
                'gold_delta' => 0,
                default => null,
            };
        }
        $values['transfer'] = $values['transfer'] === null ? null : json_encode($values['transfer'], JSON_THROW_ON_ERROR);

        return (int) self::getInstance()->connection()->fetchOne(
            'INSERT INTO core_bgl_ledger (' . implode(', ', $columns) . ', created_at) VALUES (:'
            . implode(', :', array_diff($columns, ['transfer'])) . ', CAST(:transfer AS JSONB), NOW()) RETURNING id',
            $values
        );
    }

    /**
     * Stores the game's outcome of a real deal that was waiting for it; false when it was not waiting any more.
     *
     * @param array<string, mixed>|null $transfer
     */
    public static function finishLedger(int $id, string $status, ?string $refusal, ?array $transfer): bool
    {
        return self::getInstance()->connection()->executeStatement(
            "UPDATE core_bgl_ledger SET status = :status, refusal = :refusal, transfer = CAST(:transfer AS JSONB) WHERE id = :id AND status = 'proposed'",
            ['status' => $status, 'refusal' => $refusal, 'id' => $id,
                'transfer' => $transfer === null ? null : json_encode($transfer, JSON_THROW_ON_ERROR)]
        ) === 1;
    }

    /**
     * Notes on a proposed deal the standing order it fulfils; false when the row is not proposed.
     */
    public static function noteLedgerOrder(int $id, int $orderId): bool
    {
        return self::getInstance()->connection()->executeStatement(
            "UPDATE core_bgl_ledger SET transfer = COALESCE(transfer, '{}'::jsonb) || jsonb_build_object('order', CAST(:order AS INT)) "
            . "WHERE id = :id AND status = 'proposed'",
            ['order' => $orderId, 'id' => $id]
        ) === 1;
    }

    /**
     * Returns the playthrough's real deals still waiting for the game, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function findProposedLedger(string $playthroughId): array
    {
        return array_map(self::ledgerRow(...), self::getInstance()->connection()->fetchAllAssociative(
            "SELECT * FROM core_bgl_ledger WHERE playthrough_id = :playthrough AND status = 'proposed' ORDER BY gamets, id",
            ['playthrough' => $playthroughId]
        ));
    }

    /**
     * Sums the gold of an NPC's simulated and pending deals, which the game's inventory does not show yet.
     */
    public static function sumUnappliedGold(string $playthroughId, int $characterId, bool $withSimulated = true): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            "SELECT COALESCE(SUM(gold_delta), 0) FROM core_bgl_ledger WHERE playthrough_id = :playthrough AND character_id = :character "
            . ($withSimulated ? "AND status IN ('simulated', 'proposed')" : "AND status = 'proposed'"),
            ['playthrough' => $playthroughId, 'character' => $characterId]
        );
    }

    /**
     * Sums an NPC's accepted ledger rows after a game time: the value it sold and its net gold change.
     *
     * @return array{trade: int, gold: int}
     */
    public static function sumLedgerSince(string $playthroughId, int $characterId, int $sinceGamets): array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            // Sales and purchases both count as trade; every accepted row (simulated, pending, carried out, uncertain) counts.
            "SELECT COALESCE(SUM(CASE WHEN action IN ('sell', 'buy') THEN count * unit_price ELSE 0 END), 0) AS trade, "
            . 'COALESCE(SUM(gold_delta), 0) AS gold FROM core_bgl_ledger '
            . "WHERE playthrough_id = :playthrough AND character_id = :character AND status IN ('simulated', 'proposed', 'executed', 'uncertain') "
            . 'AND gamets > :since',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'since' => $sinceGamets]
        );

        return ['trade' => (int) ($row['trade'] ?? 0), 'gold' => (int) ($row['gold'] ?? 0)];
    }

    /**
     * Sums the item counts the NPC sold in simulation, by lower-cased item name, over the whole playthrough.
     *
     * @return array<string, int>
     */
    public static function sumSimulatedSold(string $playthroughId, int $characterId, bool $withSimulated = true): array
    {
        $sold = [];
        foreach (self::getInstance()->connection()->fetchAllAssociative(
            "SELECT LOWER(item_name) AS item, COALESCE(SUM(count), 0) AS sold FROM core_bgl_ledger "
            // A pending real sale has not left the game's inventory yet either.
            . "WHERE playthrough_id = :playthrough AND character_id = :character AND action = 'sell' "
            . ($withSimulated ? "AND status IN ('simulated', 'proposed') " : "AND status = 'proposed' ")
            . 'GROUP BY LOWER(item_name)',
            ['playthrough' => $playthroughId, 'character' => $characterId]
        ) as $row) {
            $sold[(string) $row['item']] = (int) $row['sold'];
        }

        return $sold;
    }

    /**
     * Returns the NPC's newest ledger rows, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function findRecentLedger(string $playthroughId, int $characterId, int $limit): array
    {
        return array_map(self::ledgerRow(...), self::getInstance()->connection()->fetchAllAssociative(
            'SELECT * FROM core_bgl_ledger WHERE playthrough_id = :playthrough AND character_id = :character '
            . 'ORDER BY gamets DESC, id DESC LIMIT :limit',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'limit' => $limit]
        ));
    }

    /**
     * Returns the NPCs whose trading the anomaly guard stopped after a game time, as character IDs.
     *
     * @param list<int> $characterIds
     * @return list<int>
     */
    public static function findSuspendedTraders(string $playthroughId, array $characterIds, int $sinceGamets): array
    {
        if ($characterIds === []) {
            return [];
        }

        return array_map('intval', self::getInstance()->connection()->fetchFirstColumn(
            'SELECT DISTINCT character_id FROM core_bgl_ledger WHERE playthrough_id = :playthrough AND character_id IN (:ids) '
            . "AND status = 'refused' AND refusal = 'anomaly' AND gamets > :since ORDER BY character_id",
            ['playthrough' => $playthroughId, 'ids' => $characterIds, 'since' => $sinceGamets],
            ['ids' => ArrayParameterType::INTEGER]
        ));
    }

    /**
     * Returns a ledger row with its numbers as integers.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function ledgerRow(array $row): array
    {
        foreach (['id', 'character_id', 'gamets', 'run_id', 'count', 'unit_price', 'gold_delta', 'gold_before', 'item_count_before',
            'merchant_character_id'] as $key) {
            $row[$key] = ($row[$key] ?? null) === null ? null : (int) $row[$key];
        }
        $row['transfer'] = is_string($row['transfer'] ?? null) ? json_decode($row['transfer'], true) : ($row['transfer'] ?? null);
        unset($row['playthrough_id'], $row['created_at']);

        return $row;
    }

    /**
     * Returns up to $limit written NPC diary entries, of any source, not yet copied to core_memory under $sourceType, oldest first.
     *
     * @return list<array{id: int, character_id: int, gamets: int, gametm: int, location_id: ?int, source: string, text: string}>
     */
    public static function findDiaryNotInMemory(string $playthroughId, string $sourceType, int $limit): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT d.id, d.character_id, d.gamets, d.gametm, d.location_id, d.source, d.text FROM core_npc_diary d '
            . "WHERE d.status = 'written' AND d.playthrough_id = :playthrough AND NOT EXISTS (SELECT 1 FROM core_memory m "
            . 'WHERE m.playthrough_id = d.playthrough_id AND m.source_type = :type AND m.source_key = CAST(d.id AS TEXT)) '
            . 'ORDER BY d.gamets, d.id LIMIT :limit',
            ['playthrough' => $playthroughId, 'type' => $sourceType, 'limit' => $limit]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'character_id' => (int) $row['character_id'],
            'gamets' => (int) $row['gamets'],
            'gametm' => (int) $row['gametm'],
            'location_id' => $row['location_id'] === null ? null : (int) $row['location_id'],
            'source' => (string) $row['source'],
            'text' => (string) $row['text'],
        ], $rows);
    }

    /**
     * Names how far a letter has come, from its receipts.
     *
     * A letter from the player is awaiting_courier, in_transit, received or answered (the NPC wrote back).
     * A letter from an NPC is stored, queued (a courier carries it), delivered or read.
     *
     * @param list<string> $receipts
     */
    private static function letterStatus(bool $fromPlayer, array $receipts, bool $answered): string
    {
        if ($fromPlayer) {
            return match (true) {
                in_array('received', $receipts, true) => $answered ? 'answered' : 'received',
                in_array('collected', $receipts, true) => 'in_transit',
                default => 'awaiting_courier',
            };
        }

        return match (true) {
            in_array('read', $receipts, true) => 'read',
            in_array('delivered', $receipts, true) => 'delivered',
            in_array('queued', $receipts, true) => 'queued',
            default => 'stored',
        };
    }

    /**
     * Returns up to $limit letters not yet copied to core_memory under $sourceType, oldest first.
     *
     * @return list<array{id: int, author_character_id: ?int, recipient_character_id: ?int, gamets: int, title: string, body: string}>
     */
    public static function findLettersNotInMemory(string $playthroughId, string $sourceType, int $limit): array
    {
        // A letter from the player becomes a memory only once its NPC received it, at the time it arrived.
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT * FROM (SELECT l.id, l.author_character_id, l.recipient_character_id, COALESCE(r.gamets, l.gamets) AS gamets, '
            . 'l.title, l.body FROM core_bgl_letter l '
            . "LEFT JOIN core_bgl_letter_courier_receipt r ON r.letter_id = l.id AND r.state = 'received' "
            . 'WHERE l.playthrough_id = :playthrough AND (l.author_character_id IS NOT NULL OR r.letter_id IS NOT NULL) '
            . 'AND NOT EXISTS (SELECT 1 FROM core_memory m '
            . 'WHERE m.playthrough_id = l.playthrough_id AND m.source_type = :type AND m.source_key = CAST(l.id AS TEXT))) AS letters '
            . 'ORDER BY gamets, id LIMIT :limit',
            ['playthrough' => $playthroughId, 'type' => $sourceType, 'limit' => $limit]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'author_character_id' => $row['author_character_id'] === null ? null : (int) $row['author_character_id'],
            'recipient_character_id' => $row['recipient_character_id'] === null ? null : (int) $row['recipient_character_id'],
            'gamets' => (int) $row['gamets'],
            'title' => (string) $row['title'],
            'body' => (string) $row['body'],
        ], $rows);
    }

    /**
     * Runs a text query of one NPC with a limit and returns its rows as {gamets, text}.
     *
     * @return list<array{gamets: int, text: string}>
     */
    private static function texts(string $sql, string $playthroughId, int $characterId, int $limit): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            $sql,
            ['playthrough' => $playthroughId, 'character' => $characterId, 'limit' => $limit]
        );

        return array_map(static fn (array $row): array => ['gamets' => (int) $row['gamets'], 'text' => (string) $row['text']], $rows);
    }

    /**
     * Stores one Background Life log row and returns its ID.
     *
     * @param array{playthrough_id: string, character_id: int, gamets: int, action: string, args: array<string, mixed>,
     *     reason: ?string, status: string, rejection_reason: ?string} $row
     */
    public static function insertHistory(array $row): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'INSERT INTO core_bgl_history (playthrough_id, character_id, gamets, action, args, reason, status, rejection_reason, created_at) '
            . 'VALUES (:playthrough_id, :character_id, :gamets, :action, CAST(:args AS JSONB), :reason, :status, :rejection_reason, NOW()) RETURNING id',
            [
                'playthrough_id' => $row['playthrough_id'],
                'character_id' => $row['character_id'],
                'gamets' => $row['gamets'],
                'action' => $row['action'],
                'args' => json_encode((object) $row['args'], JSON_THROW_ON_ERROR),
                'reason' => $row['reason'] ?? null,
                'status' => $row['status'],
                'rejection_reason' => $row['rejection_reason'] ?? null,
            ]
        );
    }

    /**
     * Sets a log row's status, rejection reason and args; false when the row is gone (a load trimmed it).
     *
     * @param array<string, mixed> $args
     */
    public static function updateHistory(int $id, string $status, ?string $rejectionReason, array $args, ?string $expectedStatus = null): bool
    {
        $params = ['id' => $id, 'status' => $status, 'rejection' => $rejectionReason, 'args' => json_encode((object) $args, JSON_THROW_ON_ERROR)];
        if ($expectedStatus !== null) {
            $params['expected_status'] = $expectedStatus;
        }
        return self::getInstance()->connection()->executeStatement(
            'UPDATE core_bgl_history SET status = :status, rejection_reason = :rejection, args = CAST(:args AS JSONB) WHERE id = :id'
            . ($expectedStatus === null ? '' : ' AND status = :expected_status'),
            $params
        ) > 0;
    }

    /**
     * Stores a drive outcome only while this row is still that NPC's current drive and still holds $previousAssignmentId.
     *
     * $previousAssignmentId null means the row has no assignment yet. A newer assignment token, or a newer drive row,
     * makes this a no-op so a late game answer cannot replace it.
     *
     * @param array<string, mixed> $args
     */
    public static function finishCurrentDrive(int $id, string $playthroughId, int $characterId, string $status,
        ?string $rejectionReason, array $args, ?string $expectedStatus, ?string $previousAssignmentId): bool
    {
        $params = [
            'id' => $id,
            'playthrough' => $playthroughId,
            'character' => $characterId,
            'status' => $status,
            'rejection' => $rejectionReason,
            'args' => json_encode((object) $args, JSON_THROW_ON_ERROR),
        ];
        $tokenSql = " AND (args #>> '{assignment,assignment_id}') IS NULL";
        if ($previousAssignmentId !== null) {
            $params['old_token'] = $previousAssignmentId;
            $tokenSql = " AND args #>> '{assignment,assignment_id}' = :old_token";
        }
        if ($expectedStatus !== null) {
            $params['expected_status'] = $expectedStatus;
        }

        return self::getInstance()->connection()->executeStatement(
            'UPDATE core_bgl_history SET status = :status, rejection_reason = :rejection, args = CAST(:args AS JSONB) '
            . 'WHERE id = :id' . ($expectedStatus === null ? '' : ' AND status = :expected_status') . $tokenSql
            . ' AND id = (' . self::currentDriveSql() . ')',
            $params
        ) === 1;
    }

    /**
     * Marks one stored assignment prompt-eligible only while the row is still current and the tuple is unchanged.
     *
     * The token, actor, mode, target, slot and load must all still be the ones the list just matched.
     * A different token is left alone.
     */
    public static function retainAssignment(int $id, string $playthroughId, int $characterId, string $token,
        string $actorRid, string $mode, string $targetRid, int $slot, string $sessionId): bool
    {
        return self::getInstance()->connection()->executeStatement(
            "UPDATE core_bgl_history SET args = jsonb_set(args, '{assignment,listed}', 'true'::jsonb, false) "
            . "WHERE id = :id AND status = 'executed' AND args #>> '{assignment,assignment_id}' = :token "
            . "AND args #>> '{assignment,playthrough_id}' = :playthrough AND args #>> '{assignment,session_id}' = :session "
            . "AND args #>> '{assignment,actor_rid}' = :actor AND args #>> '{assignment,mode}' = :mode "
            . "AND args #>> '{assignment,target_rid}' = :target AND args #>> '{assignment,slot}' = :slot "
            . 'AND id = (' . self::currentDriveSql() . ')',
            [
                'id' => $id, 'playthrough' => $playthroughId, 'character' => $characterId, 'token' => $token,
                'session' => $sessionId, 'actor' => $actorRid, 'mode' => $mode, 'target' => $targetRid, 'slot' => (string) $slot,
            ]
        ) === 1;
    }

    /**
     * Removes one assignment only while the row is still current and still holds that exact token.
     *
     * A newer token on this row, or a newer drive row, is not cleared.
     */
    public static function clearAssignment(int $id, string $playthroughId, int $characterId, string $token): bool
    {
        return self::getInstance()->connection()->executeStatement(
            "UPDATE core_bgl_history SET args = args - 'assignment' "
            . "WHERE id = :id AND args #>> '{assignment,assignment_id}' = :token AND id = (" . self::currentDriveSql() . ')',
            ['id' => $id, 'playthrough' => $playthroughId, 'character' => $characterId, 'token' => $token]
        ) === 1;
    }

    /**
     * Returns the row a prompt may consider, in the same read as the active load, or null.
     *
     * Failed drives are included so a newer ordinary drive that reached the game and failed hides an older proof.
     * Proposed and executed rows stay in the same order. The reconciliation selector does not use this read.
     *
     * @return array<string, mixed>|null
     */
    public static function findPromptDrive(string $playthroughId, string $sessionId, int $characterId): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT h.id, h.character_id, h.gamets, h.action, h.args, h.reason, h.status, h.rejection_reason '
            . 'FROM core_playthrough p JOIN LATERAL ('
            . 'SELECT id, character_id, gamets, action, args, reason, status, rejection_reason FROM core_bgl_history '
            . 'WHERE playthrough_id = p.playthrough_id AND character_id = :character '
            . "AND action IN ('travel', 'stay', 'release') AND status IN ('proposed', 'executed', 'failed') "
            . 'ORDER BY gamets DESC, id DESC LIMIT 1'
            . ') h ON TRUE WHERE p.active AND p.playthrough_id = :playthrough AND p.companion_comment_session = :session',
            ['playthrough' => $playthroughId, 'session' => $sessionId, 'character' => $characterId]
        );

        return $row === false ? null : self::historyRow($row);
    }

    /** The newest current drive row of one NPC. Bound with :playthrough and :character. */
    private static function currentDriveSql(): string
    {
        return 'SELECT id FROM core_bgl_history WHERE playthrough_id = :playthrough AND character_id = :character '
            . "AND action IN ('travel', 'stay', 'release') AND status IN ('proposed', 'executed') "
            . 'ORDER BY gamets DESC, id DESC LIMIT 1';
    }

    /** Claims a dialogue proposal exactly once before dispatching its game call. */
    public static function claimDialogueDrive(int $id, string $requestId): bool
    {
        return self::getInstance()->connection()->executeStatement(
            "UPDATE core_bgl_history SET args = args || '{\"dialogue_start_claimed\":true}'::jsonb "
            . "WHERE id = :id AND status = 'proposed' AND args #>> '{dialogue,request_id}' = :request "
            . "AND (args ->> 'dialogue_start_claimed') IS NULL",
            ['id' => $id, 'request' => $requestId]
        ) === 1;
    }

    /** Reads the latest issued dialogue home trip without counting ordinary Background Life travel. */
    public static function latestDialogueDriveGamets(string $playthroughId, int $characterId, int $gamets): ?int
    {
        $value = self::getInstance()->connection()->fetchOne(
            "SELECT gamets FROM core_bgl_history WHERE playthrough_id = :playthrough AND character_id = :character "
            . "AND action = 'travel' AND status IN ('proposed', 'executed', 'failed') "
            . "AND (args ->> 'return_home') = 'true' AND (args #>> '{dialogue,request_id}') IS NOT NULL "
            . 'AND gamets <= :gamets ORDER BY gamets DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'gamets' => $gamets]
        );

        return $value === false ? null : (int) $value;
    }

    /**
     * Returns each NPC's newest log row among $actions with a status of $statuses, by character ID.
     *
     * @param list<string> $actions
     * @param list<string> $statuses
     * @return array<int, array<string, mixed>>
     */
    public static function findLatestHistory(string $playthroughId, array $actions, array $statuses): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT DISTINCT ON (character_id) * FROM core_bgl_history '
            . 'WHERE playthrough_id = :playthrough AND action IN (:actions) AND status IN (:statuses) '
            . 'ORDER BY character_id, gamets DESC, id DESC',
            ['playthrough' => $playthroughId, 'actions' => $actions, 'statuses' => $statuses],
            ['actions' => ArrayParameterType::STRING, 'statuses' => ArrayParameterType::STRING]
        );
        $latest = [];
        foreach ($rows as $row) {
            $latest[(int) $row['character_id']] = self::historyRow($row);
        }

        return $latest;
    }

    /**
     * Returns the playthrough's newest log rows, newest first, optionally of one NPC.
     *
     * @return list<array<string, mixed>>
     */
    public static function findRecentHistory(string $playthroughId, ?int $characterId, int $limit): array
    {
        return array_map(self::historyRow(...), self::getInstance()->connection()->fetchAllAssociative(
            'SELECT * FROM core_bgl_history WHERE playthrough_id = :playthrough '
            . 'AND (CAST(:character AS INT) IS NULL OR character_id = CAST(:character AS INT)) ORDER BY gamets DESC, id DESC LIMIT :limit',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'limit' => $limit]
        ));
    }

    /**
     * Returns a log row with its numbers as integers and its args decoded.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function historyRow(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['character_id'] = (int) $row['character_id'];
        $row['gamets'] = (int) $row['gamets'];
        $args = is_string($row['args']) ? json_decode($row['args'], true) : $row['args'];
        $row['args'] = is_array($args) ? $args : [];
        unset($row['playthrough_id'], $row['created_at']);

        return $row;
    }

    /**
     * Runs $work in one transaction, joining one the caller already holds.
     */
    public static function transactional(callable $work): mixed
    {
        return self::getInstance()->connection()->transactional(static fn (): mixed => $work());
    }

    /**
     * Returns the database connection behind the shared EntityManager.
     */
    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    /**
     * Returns the configured DAO.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException(
            'Database::boot() must be called before using Background Life data.'
        );
    }
}
