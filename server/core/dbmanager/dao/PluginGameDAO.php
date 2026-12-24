<?php

/**
 * Reads and writes what plugins send to the game: push rows (core_plugin_request) and NPC overrides (core_plugin_override),
 * and the actor state facts the game sets (core_plugin_actor_state).
 *
 * A push row records one game() call of a plugin with the load session it
 * was meant for. Its status says where it is: scheduled (a delayed push not yet
 * sent), sent, dropped (never reached the game), used (a turn the game asked
 * for), or the result the game reported for an action. Override rows are the
 * overrides on in one load session; a later session never reads them.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class PluginGameDAO
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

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
     * Stores one push row.
     *
     * @param array{request_id: string, plugin_id: string, kind: string, playthrough_id: string, session_id: string,
     *     character_id: ?int, action: ?string, params: array<string, mixed>, status: string, created_at: DateTimeImmutable,
     *     due_at: DateTimeImmutable} $row
     */
    public static function insertRequest(array $row): void
    {
        self::connection()->executeStatement(
            'INSERT INTO core_plugin_request (request_id, plugin_id, kind, playthrough_id, session_id, character_id, action, '
            . 'params, status, created_at, due_at) VALUES (:request, :plugin, :kind, :playthrough, :session, :character, :action, '
            . 'CAST(:params AS JSONB), :status, :created, :due)',
            [
                'request' => $row['request_id'],
                'plugin' => $row['plugin_id'],
                'kind' => $row['kind'],
                'playthrough' => $row['playthrough_id'],
                'session' => $row['session_id'],
                'character' => $row['character_id'],
                'action' => $row['action'],
                'params' => json_encode((object) $row['params'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                'status' => $row['status'],
                'created' => self::time($row['created_at']),
                'due' => self::time($row['due_at']),
            ]
        );
    }

    /**
     * Counts a plugin's pushes of one kind created since a moment, for its rate.
     *
     * A turn the game asked for (source "request") is paced by the game, so it never counts.
     */
    public static function countSince(string $pluginId, string $kind, DateTimeImmutable $since): int
    {
        return (int) self::connection()->fetchOne(
            'SELECT COUNT(*) FROM core_plugin_request WHERE plugin_id = :plugin AND kind = :kind AND created_at >= :since '
            . "AND COALESCE(params->'server'->>'source', '') <> 'request'",
            ['plugin' => $pluginId, 'kind' => $kind, 'since' => self::time($since)]
        );
    }

    /**
     * Returns the turns that can no longer end on their own: sent and never asked for before $sentBefore, or taken and
     * never finished before $usedBefore. At most $limit, oldest first, with params decoded.
     *
     * @return list<array<string, mixed>>
     */
    public static function unfinishedTurns(DateTimeImmutable $sentBefore, DateTimeImmutable $usedBefore, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            "SELECT * FROM core_plugin_request WHERE kind = 'turn' AND ((status = 'sent' AND created_at < :sent) "
            . "OR (status = 'used' AND completed_at < :used)) ORDER BY created_at LIMIT " . max(1, $limit),
            ['sent' => self::time($sentBefore), 'used' => self::time($usedBefore)]
        );

        return array_map(self::decode(...), $rows);
    }

    /**
     * Returns one NPC's finished action pushes of one load session since a moment, newest first, at most $limit.
     *
     * Only the owners and actions named are read, so a plugin's own PHP actions stay out. The target and item
     * are read back from the args_json the game received.
     *
     * @param list<string> $owners
     * @param list<string> $actions
     * @return list<array{owner: string, action: string, status: string, detail: ?string, target: string, item: string, created_at: DateTimeImmutable}>
     */
    public static function recentActionResults(
        string $playthroughId,
        string $sessionId,
        int $characterId,
        DateTimeImmutable $since,
        array $owners,
        array $actions,
        int $limit,
    ): array {
        if ($owners === [] || $actions === []) {
            return [];
        }
        $rows = self::connection()->fetchAllAssociative(
            "SELECT plugin_id, action, status, detail, params->'wire'->>'args_json' AS args, created_at FROM core_plugin_request "
            . "WHERE kind = 'action' AND playthrough_id = :playthrough AND session_id = :session AND character_id = :character "
            . "AND created_at >= :since AND status IN ('succeeded', 'failed', 'skipped', 'expired') "
            . 'AND plugin_id IN (:owners) AND action IN (:actions) ORDER BY created_at DESC LIMIT ' . max(1, min(16, $limit)),
            ['playthrough' => $playthroughId, 'session' => $sessionId, 'character' => $characterId, 'since' => self::time($since),
                'owners' => $owners, 'actions' => $actions],
            ['owners' => ArrayParameterType::STRING, 'actions' => ArrayParameterType::STRING]
        );
        $found = [];
        foreach ($rows as $row) {
            $args = json_decode((string) ($row['args'] ?? ''), true);
            $found[] = [
                'owner' => (string) $row['plugin_id'],
                'action' => (string) $row['action'],
                'status' => (string) $row['status'],
                'detail' => $row['detail'] === null ? null : (string) $row['detail'],
                'target' => is_array($args) && is_string($args['target'] ?? null) ? $args['target'] : '',
                'item' => is_array($args) && is_string($args['item'] ?? null) ? $args['item'] : '',
                'created_at' => (new DateTimeImmutable((string) $row['created_at']))->setTimezone(new DateTimeZone('UTC')),
            ];
        }

        return $found;
    }

    /**
     * Returns when a plugin last ran one action for one NPC, or for any NPC when $characterId is null, or null.
     *
     * A push that never reached the game does not count. $playthroughId, when given, keeps one playthrough's pushes;
     * $finishedOnly keeps only those the game ran (succeeded or failed), so a question the player cancelled does not.
     */
    public static function lastActionAt(
        string $pluginId,
        string $action,
        ?int $characterId,
        ?string $playthroughId = null,
        bool $finishedOnly = false,
    ): ?DateTimeImmutable {
        $value = self::connection()->fetchOne(
            "SELECT MAX(created_at) FROM core_plugin_request WHERE kind = 'action' AND plugin_id = :plugin "
            . 'AND action = :action ' . ($characterId === null ? '' : 'AND character_id = :character ')
            . ($playthroughId === null ? '' : 'AND playthrough_id = :playthrough ')
            . ($finishedOnly ? "AND status IN ('succeeded', 'failed')" : "AND status <> 'dropped'"),
            ['plugin' => $pluginId, 'action' => $action] + ($characterId === null ? [] : ['character' => $characterId])
                + ($playthroughId === null ? [] : ['playthrough' => $playthroughId])
        );

        return is_string($value) ? new DateTimeImmutable($value) : null;
    }

    /**
     * Returns one push row, with params decoded, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function findRequest(string $requestId): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT * FROM core_plugin_request WHERE request_id = :request',
            ['request' => $requestId]
        );

        return $row === false ? null : self::decode($row);
    }

    /**
     * Moves a push row to a new status when it is still in one of $from; returns whether it moved.
     *
     * The update is a single statement, so of two callers racing for the same row only one moves it.
     *
     * @param list<string> $from
     */
    public static function moveRequest(string $requestId, array $from, string $status, ?string $detail, DateTimeImmutable $now): bool
    {
        return self::connection()->executeStatement(
            'UPDATE core_plugin_request SET status = :status, detail = :detail, completed_at = :now '
            . 'WHERE request_id = :request AND status IN (:from)',
            ['status' => $status, 'detail' => $detail, 'now' => self::time($now), 'request' => $requestId, 'from' => $from],
            ['from' => ArrayParameterType::STRING]
        ) === 1;
    }

    /**
     * Takes the delayed pushes that are due and marks them sent; the caller delivers them, or moves them to dropped.
     *
     * Rows locked by another worker are skipped, so each row is handed out once.
     *
     * @return list<array<string, mixed>>
     */
    public static function takeDue(DateTimeImmutable $now, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            "UPDATE core_plugin_request SET status = 'sent' WHERE request_id IN ("
            . "SELECT request_id FROM core_plugin_request WHERE status = 'scheduled' AND due_at <= :now "
            . 'ORDER BY due_at LIMIT ' . max(1, $limit) . ' FOR UPDATE SKIP LOCKED) RETURNING *',
            ['now' => self::time($now)]
        );

        return array_map(self::decode(...), $rows);
    }

    /**
     * Counts the delayed pushes that are due now.
     */
    public static function countDue(DateTimeImmutable $now): int
    {
        return (int) self::connection()->fetchOne(
            "SELECT COUNT(*) FROM core_plugin_request WHERE status = 'scheduled' AND due_at <= :now",
            ['now' => self::time($now)]
        );
    }

    /**
     * Drops scheduled pushes of every session but the given one, and removes finished rows older than a moment.
     *
     * A load or a new playthrough changes the session, so a held push never reaches another save. Returns the rows dropped.
     */
    public static function tidy(?string $currentSession, DateTimeImmutable $now, DateTimeImmutable $removeBefore): int
    {
        $connection = self::connection();
        $dropped = $connection->executeStatement(
            "UPDATE core_plugin_request SET status = 'dropped', detail = 'load_changed', completed_at = :now "
            . "WHERE status = 'scheduled' AND (CAST(:session AS UUID) IS NULL OR session_id <> CAST(:session AS UUID))",
            ['now' => self::time($now), 'session' => $currentSession]
        );
        $connection->executeStatement(
            "DELETE FROM core_plugin_request WHERE status <> 'scheduled' AND created_at < :before",
            ['before' => self::time($removeBefore)]
        );

        return $dropped;
    }

    /**
     * Tells whether a plugin letter still kept for this playthrough has this title, ignoring case.
     */
    public static function letterTitleTaken(string $playthroughId, string $title): bool
    {
        return self::connection()->fetchOne(
            "SELECT 1 FROM core_plugin_request WHERE kind = 'letter' AND playthrough_id = :playthrough "
            . "AND lower(params->'wire'->>'title') = lower(:title) LIMIT 1",
            ['playthrough' => $playthroughId, 'title' => $title]
        ) !== false;
    }

    /**
     * Turns on one override for an NPC in a load session, replacing the same scope's value for that key.
     */
    public static function beginOverride(
        string $playthroughId,
        string $sessionId,
        string $scopeId,
        int $characterId,
        string $key,
        string $value,
        string $source,
        ?string $pluginId,
        DateTimeImmutable $now,
    ): void {
        self::connection()->executeStatement(
            'INSERT INTO core_plugin_override (playthrough_id, session_id, scope_id, character_id, override_key, value, source, '
            . 'plugin_id, created_at) VALUES (:playthrough, :session, :scope, :character, :key, :value, :source, :plugin, :now) '
            . 'ON CONFLICT (session_id, scope_id, character_id, override_key) DO UPDATE SET value = EXCLUDED.value, '
            . 'source = EXCLUDED.source, plugin_id = EXCLUDED.plugin_id, created_at = EXCLUDED.created_at',
            [
                'playthrough' => $playthroughId, 'session' => $sessionId, 'scope' => $scopeId, 'character' => $characterId,
                'key' => $key, 'value' => $value, 'source' => $source, 'plugin' => $pluginId, 'now' => self::time($now),
            ]
        );
    }

    /**
     * Ends every override of one scope in a load session; returns how many ended.
     */
    public static function endOverride(string $sessionId, string $scopeId): int
    {
        return self::connection()->executeStatement(
            'DELETE FROM core_plugin_override WHERE session_id = :session AND scope_id = :scope',
            ['session' => $sessionId, 'scope' => $scopeId]
        );
    }

    /**
     * Ends every override of a load session, as a cell change in game does; returns how many ended.
     */
    public static function clearOverrides(string $sessionId): int
    {
        return self::connection()->executeStatement(
            'DELETE FROM core_plugin_override WHERE session_id = :session',
            ['session' => $sessionId]
        );
    }

    /**
     * Returns the overrides on in the active playthrough's current load session, for some NPCs or all.
     *
     * @param list<int>|null $characterIds Null reads every NPC.
     * @return list<array{character_id: int, override_key: string, value: string, scope_id: string, source: string}>
     */
    public static function activeOverrides(?array $characterIds = null): array
    {
        if ($characterIds === []) {
            return [];
        }
        $sql = 'SELECT o.character_id, o.override_key, o.value, o.scope_id, o.source FROM core_plugin_override o '
            . 'JOIN core_playthrough p ON p.playthrough_id = o.playthrough_id AND p.active AND p.companion_comment_session = o.session_id';
        $parameters = [];
        $types = [];
        if ($characterIds !== null) {
            $sql .= ' WHERE o.character_id IN (:characters)';
            $parameters['characters'] = array_values($characterIds);
            $types['characters'] = ArrayParameterType::INTEGER;
        }
        $rows = self::connection()->fetchAllAssociative($sql . ' ORDER BY o.created_at', $parameters, $types);

        return array_map(static fn (array $row): array => [
            'character_id' => (int) $row['character_id'],
            'override_key' => (string) $row['override_key'],
            'value' => (string) $row['value'],
            'scope_id' => (string) $row['scope_id'],
            'source' => (string) $row['source'],
        ], $rows);
    }

    /**
     * Stores one actor state fact for a load session, replacing the same actor's fact under the same key.
     *
     * Expired facts of the session are removed first, so the table only holds live ones.
     */
    public static function setActorState(
        string $playthroughId,
        string $sessionId,
        string $rid,
        string $key,
        string $text,
        DateTimeImmutable $expiresAt,
        DateTimeImmutable $now,
    ): void {
        $connection = self::connection();
        $connection->executeStatement(
            'DELETE FROM core_plugin_actor_state WHERE session_id = :session AND expires_at <= :now',
            ['session' => $sessionId, 'now' => self::time($now)]
        );
        $connection->executeStatement(
            'INSERT INTO core_plugin_actor_state (playthrough_id, session_id, rid, state_key, text, expires_at, updated_at) '
            . 'VALUES (:playthrough, :session, :rid, :key, :text, :expires, :now) '
            . 'ON CONFLICT (session_id, rid, state_key) DO UPDATE SET text = EXCLUDED.text, expires_at = EXCLUDED.expires_at, '
            . 'updated_at = EXCLUDED.updated_at',
            [
                'playthrough' => $playthroughId, 'session' => $sessionId, 'rid' => $rid, 'key' => $key, 'text' => $text,
                'expires' => self::time($expiresAt), 'now' => self::time($now),
            ]
        );
    }

    /**
     * Stores one actor fact until it is cleared, for the whole playthrough, replacing the same actor's fact under the
     * same key. A timed fact under that key in this load session is removed, so one key has one fact.
     */
    public static function setActorFact(string $playthroughId, string $sessionId, string $rid, string $key, string $text, DateTimeImmutable $now): void
    {
        $connection = self::connection();
        $connection->executeStatement(
            'DELETE FROM core_plugin_actor_state WHERE session_id = :session AND rid = :rid AND state_key = :key',
            ['session' => $sessionId, 'rid' => $rid, 'key' => $key]
        );
        $connection->executeStatement(
            'INSERT INTO core_plugin_actor_fact (playthrough_id, rid, state_key, text, updated_at) '
            . 'VALUES (:playthrough, :rid, :key, :text, :now) '
            . 'ON CONFLICT (playthrough_id, rid, state_key) DO UPDATE SET text = EXCLUDED.text, updated_at = EXCLUDED.updated_at',
            ['playthrough' => $playthroughId, 'rid' => $rid, 'key' => $key, 'text' => $text, 'now' => self::time($now)]
        );
    }

    /**
     * Removes one actor's fact under one key: the timed one of the load session and the one kept until cleared.
     * Returns how many were removed.
     */
    public static function clearActorState(string $playthroughId, string $sessionId, string $rid, string $key): int
    {
        $connection = self::connection();

        return $connection->executeStatement(
            'DELETE FROM core_plugin_actor_state WHERE session_id = :session AND rid = :rid AND state_key = :key',
            ['session' => $sessionId, 'rid' => $rid, 'key' => $key]
        ) + $connection->executeStatement(
            'DELETE FROM core_plugin_actor_fact WHERE playthrough_id = :playthrough AND rid = :rid AND state_key = :key',
            ['playthrough' => $playthroughId, 'rid' => $rid, 'key' => $key]
        );
    }

    /**
     * Removes one key from every actor of a playthrough: the timed facts of the load session and the ones kept until
     * cleared. Returns how many were removed.
     */
    public static function clearActorStateForAll(string $playthroughId, string $sessionId, string $key): int
    {
        $connection = self::connection();

        return $connection->executeStatement(
            'DELETE FROM core_plugin_actor_state WHERE session_id = :session AND state_key = :key',
            ['session' => $sessionId, 'key' => $key]
        ) + $connection->executeStatement(
            'DELETE FROM core_plugin_actor_fact WHERE playthrough_id = :playthrough AND state_key = :key',
            ['playthrough' => $playthroughId, 'key' => $key]
        );
    }

    /**
     * Returns the live facts about some actors: the timed ones of one load session and the playthrough's facts kept
     * until cleared, oldest change first.
     *
     * @param list<string> $rids
     * @return list<array{rid: string, state_key: string, text: string}>
     */
    public static function actorStates(string $playthroughId, string $sessionId, array $rids, DateTimeImmutable $now): array
    {
        if ($rids === []) {
            return [];
        }
        $rows = self::connection()->fetchAllAssociative(
            'SELECT rid, state_key, text, updated_at FROM core_plugin_actor_state WHERE session_id = :session AND rid IN (:rids) '
            . 'AND expires_at > :now '
            . 'UNION ALL SELECT rid, state_key, text, updated_at FROM core_plugin_actor_fact '
            . 'WHERE playthrough_id = :playthrough AND rid IN (:rids) ORDER BY updated_at, state_key',
            ['session' => $sessionId, 'playthrough' => $playthroughId, 'rids' => array_values($rids), 'now' => self::time($now)],
            ['rids' => ArrayParameterType::STRING]
        );

        return array_map(static fn (array $row): array => [
            'rid' => (string) $row['rid'],
            'state_key' => (string) $row['state_key'],
            'text' => (string) $row['text'],
        ], $rows);
    }

    /**
     * Decodes the params of a fetched push row.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $row['params'] = is_string($row['params'] ?? null) ? json_decode($row['params'], true, 32, JSON_THROW_ON_ERROR) : [];
        $row['character_id'] = $row['character_id'] === null ? null : (int) $row['character_id'];

        return $row;
    }

    /**
     * Formats a moment for a timestamp column, in UTC.
     */
    private static function time(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }

    /**
     * Returns the database connection of the configured DAO.
     *
     * @throws LogicException When Database::boot() has not configured the DAO.
     */
    private static function connection(): Connection
    {
        $instance = self::$instance ?? throw new LogicException(
            'PluginGameDAO must be configured through Database::boot() before use.'
        );

        return $instance->entityManager->getConnection();
    }
}
