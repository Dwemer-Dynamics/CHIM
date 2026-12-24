<?php

/**
 * Reads and writes an NPC's dynamic profile for the dynamic-biography worker, its refresh requests and its copies.
 *
 * The dynamic profile lives in core_npc.extended_data.dynamic_biography as one
 * document {"text", "profile", "event_gamets", "middle_term_key",
 * "updated_gamets"} (NpcDynamicBiography). It is a runtime key: saves copy it
 * to the per-playthrough runtime history and loads restore it, so it follows
 * the timeline of each playthrough. The authored columns are only read: no
 * statement here writes any column but extended_data, and only that key.
 *
 * Before each update the replaced document is copied to
 * core_npc_dynamic_profile_history for the active playthrough, so the last
 * update can be reverted; the newest MAX_COPIES per NPC and playthrough are
 * kept. "Update profile now" requests are rows of core_npc_biography_request.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\System\NpcDataKeys;
use Chim\Core\Entities\System\NpcDynamicBiography;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\ContextManager;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class NpcDynamicBiographyDAO
{
    // Copies kept per NPC and playthrough for revert.
    public const MAX_COPIES = 10;
    // The authored columns the worker shows the model and compares before it writes.
    private const AUTHORED_COLUMNS = ['core', 'npc_static_bio', 'personality', 'occupation', 'appearance', 'speechstyle', 'skills'];
    // Middle-term keys are the gamets of the last memory they include; anything else in that object is ignored.
    private const MIDDLE_TERM_KEY_SQL = "COALESCE((SELECT MAX(k::bigint) FROM jsonb_object_keys("
        . "CASE WHEN jsonb_typeof(n.extended_data->'middle_term_memory') = 'object' "
        . "THEN n.extended_data->'middle_term_memory' ELSE '{}'::jsonb END) k WHERE k ~ '^[0-9]+$'), -1)";

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Uses the shared EntityManager's connection for every statement.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Returns the NPCs whose dynamic profile is due, queued requests first, then the one waiting longest.
     *
     * An NPC qualifies when its effective Dynamic profile is on (the same
     * value a request uses), its profile is not locked, it is active and it
     * holds an actor link. It is due when a request for $playthroughId is
     * queued, or when its own middle-term summary is newer than the one its
     * last update read, or at least $minEvents lasting events it was present
     * for came after its last update. Except for a request, at least
     * $minIntervalGamets must have passed since that update, and at least
     * $minUpdateEvents events must have come: a newer summary alone is not
     * enough. requested says a request is queued, forced that it is a
     * "Force update", which the worker runs even with fewer events; pending
     * counts events up to the larger of both thresholds. Counted events are
     * a subset of what the update reads: spoken or without a dialogue status, not expiring, not
     * hidden, still allowed by that NPC's context include switches, and not
     * a private type that must never be written into lasting text. Memory
     * rows are not counted.
     *
     * @return list<array{character_id: int, name: string, requested: bool, forced: bool, pending: int}>
     */
    public static function findCandidates(string $playthroughId, int $nowGamets, int $minEvents, int $minUpdateEvents, int $minIntervalGamets, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'WITH npc AS (SELECT n.character_id, n.canonical_name, ' . self::documentIntSql('event_gamets') . ' AS cursor, '
            . self::documentIntSql('middle_term_key') . ' AS read_key, ' . self::MIDDLE_TERM_KEY_SQL . ' AS middle_key, '
            . self::documentIntSql('updated_gamets') . ' AS updated, r.requested_at, COALESCE(r.forced, FALSE) AS forced '
            . 'FROM core_npc n LEFT JOIN core_npc_biography_request r ON r.character_id = n.character_id AND r.playthrough_id = :playthrough '
            . 'WHERE ' . self::eligibleSql()
            . '), counted AS (SELECT npc.*, (SELECT COUNT(*) FROM (SELECT 1 FROM core_context_event e '
            . 'JOIN core_npc n ON n.character_id = npc.character_id WHERE ' . self::countableEventSql()
            . ' LIMIT GREATEST(CAST(:minEvents AS integer), CAST(:minUpdateEvents AS integer))) x) AS pending FROM npc) '
            . 'SELECT character_id, canonical_name, requested_at IS NOT NULL AS requested, forced, pending FROM counted '
            . 'WHERE requested_at IS NOT NULL OR ((middle_key > read_key OR pending >= CAST(:minEvents AS integer)) '
            . 'AND pending >= CAST(:minUpdateEvents AS integer) '
            . 'AND (updated < 0 OR CAST(:now AS bigint) - updated >= CAST(:interval AS bigint))) '
            . 'ORDER BY requested_at IS NULL, requested_at, updated, character_id LIMIT :limit',
            [
                'playthrough' => $playthroughId,
                'minEvents' => $minEvents,
                'minUpdateEvents' => $minUpdateEvents,
                'now' => $nowGamets,
                'interval' => $minIntervalGamets,
                'limit' => $limit,
            ]
        );

        return array_map(static fn (array $row): array => [
            'character_id' => (int) $row['character_id'],
            'name' => (string) $row['canonical_name'],
            'requested' => self::isTrue($row['requested']),
            'forced' => self::isTrue($row['forced']),
            'pending' => (int) $row['pending'],
        ], $rows);
    }

    /**
     * Captures one NPC's values inside the worker's capture transaction, or null when it no longer qualifies.
     *
     * Call it only from Playthrough::captureWorkerControl()'s reader. It
     * begins and ends no transaction of its own.
     *
     * @return array<string, mixed>|null
     */
    public static function captureWork(int $characterId, string $playthroughId): ?array
    {
        return self::lockState(self::connection(), $characterId, $playthroughId, false);
    }

    /**
     * Publishes a new document inside the worker's guarded publication; returns whether it was written.
     *
     * Call it only from Playthrough::withCurrentWorkerCapture(), which has
     * already checked that no save or load happened since the capture. The
     * NPC row is locked and must still qualify and hold exactly the captured
     * name, authored texts, Custom, field selection, stored document,
     * middle-term key and request state. Only then, in this order, the
     * replaced document is copied for revert, the new one is written, the
     * NPC's request is deleted and its copies beyond MAX_COPIES are removed.
     *
     * @param array<string, mixed> $work What captureWork() returned.
     * @param array<string, mixed> $document
     */
    public static function commitWork(array $work, string $playthroughId, array $document, int $updatedGamets): bool
    {
        $connection = self::connection();
        if ($work !== self::lockState($connection, $work['character_id'], $playthroughId, true)) {
            return false;
        }
        $key = ['playthrough' => $playthroughId, 'characterId' => $work['character_id']];
        $connection->executeStatement(
            'INSERT INTO core_npc_dynamic_profile_history (playthrough_id, character_id, updated_gamets, state_hash, state) '
            . 'SELECT :playthrough, n.character_id, :updated, md5(d.state::text), d.state FROM core_npc n '
            . "CROSS JOIN LATERAL (SELECT COALESCE(n.extended_data -> CAST(:documentKey AS text), 'null'::jsonb) AS state) d "
            . 'WHERE n.character_id = :characterId',
            $key + ['updated' => $updatedGamets, 'documentKey' => NpcDataKeys::EXTENDED_DYNAMIC_BIOGRAPHY]
        );
        // The conditions repeat what lockState() checked, so this statement alone can never write a locked or unflagged NPC.
        $updated = $connection->executeStatement(
            'UPDATE core_npc n SET extended_data = jsonb_set('
            . "CASE WHEN jsonb_typeof(n.extended_data) = 'object' THEN n.extended_data ELSE '{}'::jsonb END, "
            . 'ARRAY[CAST(:documentKey AS text)], CAST(:document AS jsonb)) '
            . 'WHERE n.character_id = :characterId AND n.lock_profile = 0 AND ' . self::dynamicSql() . ' '
            . "AND COALESCE(n.extended_data -> CAST(:documentKey AS text), 'null'::jsonb)::text = :stored",
            [
                'documentKey' => NpcDataKeys::EXTENDED_DYNAMIC_BIOGRAPHY,
                'document' => json_encode($document, JSON_THROW_ON_ERROR),
                'characterId' => $work['character_id'],
                'stored' => $work['stored'],
            ]
        );
        if ($updated !== 1) {
            // Nothing may stay half written: the caller's transaction is rolled back.
            throw new LogicException('The dynamic profile changed while it was being published.');
        }
        $connection->executeStatement('DELETE FROM core_npc_biography_request WHERE character_id = :characterId', ['characterId' => $work['character_id']]);
        self::pruneCopies($connection, $playthroughId, $work['character_id']);

        return true;
    }

    /**
     * Queues an "Update profile now" (or, $forced, "Force update") request for one NPC in a playthrough, replacing an older one; returns when it was asked.
     */
    public static function upsertRequest(int $characterId, string $playthroughId, bool $forced = false): string
    {
        return (string) self::connection()->fetchOne(
            'INSERT INTO core_npc_biography_request (character_id, playthrough_id, requested_at, forced) '
            . 'VALUES (:characterId, :playthrough, NOW(), :forced) '
            . 'ON CONFLICT (character_id) DO UPDATE SET playthrough_id = EXCLUDED.playthrough_id, requested_at = EXCLUDED.requested_at, '
            . 'forced = EXCLUDED.forced RETURNING requested_at',
            ['characterId' => $characterId, 'playthrough' => $playthroughId, 'forced' => $forced],
            ['forced' => ParameterType::BOOLEAN]
        );
    }

    /**
     * Returns whether the NPC's queued request for a playthrough is forced; false when none is queued.
     */
    public static function findRequestForced(int $characterId, string $playthroughId): bool
    {
        return self::isTrue(self::connection()->fetchOne(
            'SELECT forced FROM core_npc_biography_request WHERE character_id = :characterId AND playthrough_id = :playthrough',
            ['characterId' => $characterId, 'playthrough' => $playthroughId]
        ));
    }

    /**
     * Deletes an NPC's queued request that is not forced; returns whether one was deleted.
     *
     * The worker calls it when it skips a request for too few new events,
     * so a "Force update" asked meanwhile stays queued.
     */
    public static function dropUnforcedRequest(int $characterId, string $playthroughId): bool
    {
        return self::connection()->executeStatement(
            'DELETE FROM core_npc_biography_request WHERE character_id = :characterId AND playthrough_id = :playthrough AND NOT forced',
            ['characterId' => $characterId, 'playthrough' => $playthroughId]
        ) > 0;
    }

    /**
     * Counts the lasting events an NPC was present for since its last update, up to $limit, as findCandidates() counts them.
     */
    public static function countPendingEvents(int $characterId, string $playthroughId, int $limit): int
    {
        if ($limit < 1) {
            return 0;
        }

        return (int) self::connection()->fetchOne(
            'WITH npc AS (SELECT n.character_id, ' . self::documentIntSql('event_gamets') . ' AS cursor '
            . 'FROM core_npc n WHERE n.character_id = :characterId) '
            . 'SELECT COUNT(*) FROM (SELECT 1 FROM npc CROSS JOIN core_context_event e '
            . 'JOIN core_npc n ON n.character_id = npc.character_id WHERE ' . self::countableEventSql()
            . ' LIMIT CAST(:limit AS integer)) x',
            [
                'characterId' => $characterId,
                'playthrough' => $playthroughId,
                'limit' => $limit,
            ],
            ['characterId' => ParameterType::INTEGER]
        );
    }

    /**
     * Reads a PostgreSQL boolean without treating the text "f" as true.
     */
    private static function isTrue(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1';
    }

    /**
     * Returns when an NPC's request queued for a playthrough was asked, or null when none is queued.
     */
    public static function findRequest(int $characterId, string $playthroughId): ?string
    {
        $requestedAt = self::connection()->fetchOne(
            'SELECT requested_at FROM core_npc_biography_request WHERE character_id = :characterId AND playthrough_id = :playthrough',
            ['characterId' => $characterId, 'playthrough' => $playthroughId]
        );

        return $requestedAt === false || $requestedAt === null ? null : (string) $requestedAt;
    }

    /**
     * Returns the eligibility facts of one NPC and its stored document, or null when the NPC does not exist.
     *
     * metadata and profile_id are read with plain SQL, so no cached entity hides an edit.
     * dynamic_profile is the effective value (dynamicSql()), dynamic_own the
     * NPC's own column: null to inherit, else 0 or 1.
     *
     * @return array{dynamic_profile: bool, dynamic_own: ?int, locked: bool, active: bool, has_actor: bool, stored: string, metadata: mixed, profile_id: ?int}|null
     */
    public static function findStatus(int $characterId): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT n.metadata::text AS metadata, n.profile_id, n.dynamic_profile AS dynamic_own, '
            . self::dynamicSql() . " AS dynamic_profile, n.lock_profile, n.metadata->>'active' = 'true' AS active, "
            . 'EXISTS (SELECT 1 FROM core_npc_actor a WHERE a.character_id = n.character_id) AS has_actor, '
            . "COALESCE(n.extended_data -> CAST(:documentKey AS text), 'null'::jsonb)::text AS stored "
            . 'FROM core_npc n WHERE n.character_id = :characterId',
            [
                'characterId' => $characterId,
                'documentKey' => NpcDataKeys::EXTENDED_DYNAMIC_BIOGRAPHY,
            ]
        );
        if ($row === false) {
            return null;
        }
        $true = static fn (mixed $value): bool => $value === true || $value === 't' || $value === 1 || $value === '1';

        return [
            'dynamic_profile' => $true($row['dynamic_profile']),
            'dynamic_own' => $row['dynamic_own'] === null ? null : (int) $row['dynamic_own'],
            'locked' => (int) $row['lock_profile'] === 1,
            'active' => $true($row['active']),
            'has_actor' => $true($row['has_actor']),
            'stored' => (string) $row['stored'],
            'metadata' => is_string($row['metadata']) ? json_decode($row['metadata'], true) : null,
            'profile_id' => $row['profile_id'] === null ? null : (int) $row['profile_id'],
        ];
    }

    /**
     * Returns the newest copy of an NPC's dynamic profile in a playthrough, or null when none is kept.
     *
     * @return array{copy_id: int, updated_gamets: int, state: string}|null
     */
    public static function findLatestCopy(int $characterId, string $playthroughId): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT copy_id, updated_gamets, state::text AS state FROM core_npc_dynamic_profile_history '
            . 'WHERE playthrough_id = :playthrough AND character_id = :characterId ORDER BY updated_gamets DESC, copy_id DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'characterId' => $characterId]
        );

        return $row === false ? null : ['copy_id' => (int) $row['copy_id'], 'updated_gamets' => (int) $row['updated_gamets'], 'state' => (string) $row['state']];
    }

    /**
     * Counts the copies kept for an NPC in a playthrough.
     */
    public static function countCopies(int $characterId, string $playthroughId): int
    {
        return (int) self::connection()->fetchOne(
            'SELECT COUNT(*) FROM core_npc_dynamic_profile_history WHERE playthrough_id = :playthrough AND character_id = :characterId',
            ['playthrough' => $playthroughId, 'characterId' => $characterId]
        );
    }

    /**
     * Puts a document back on an NPC only while its stored document is still $expectedStored, and deletes the copy it came from.
     *
     * Call it inside a transaction that holds the active playthrough
     * (Playthrough::withActivePlaythrough()). The NPC row is locked first, so
     * a worker publication in progress is waited for, then compared. Returns
     * false, writing nothing, when the stored document changed, the copy is
     * gone or the profile is locked.
     *
     * @param array<string, mixed>|null $document Null removes the document.
     */
    public static function restoreCopy(int $characterId, int $copyId, string $expectedStored, ?array $document): bool
    {
        $connection = self::connection();
        $stored = $connection->fetchOne(
            "SELECT COALESCE(n.extended_data -> CAST(:documentKey AS text), 'null'::jsonb)::text FROM core_npc n "
            . 'WHERE n.character_id = :characterId AND n.lock_profile = 0 FOR UPDATE',
            ['characterId' => $characterId, 'documentKey' => NpcDataKeys::EXTENDED_DYNAMIC_BIOGRAPHY]
        );
        if ($stored !== $expectedStored) {
            return false;
        }
        $deleted = $connection->executeStatement(
            'DELETE FROM core_npc_dynamic_profile_history WHERE copy_id = :copyId AND character_id = :characterId',
            ['copyId' => $copyId, 'characterId' => $characterId]
        );
        if ($deleted !== 1) {
            return false;
        }
        $connection->executeStatement(
            $document === null
                ? "UPDATE core_npc n SET extended_data = n.extended_data - CAST(:documentKey AS text) "
                    . "WHERE n.character_id = :characterId AND jsonb_typeof(n.extended_data) = 'object'"
                : 'UPDATE core_npc n SET extended_data = jsonb_set('
                    . "CASE WHEN jsonb_typeof(n.extended_data) = 'object' THEN n.extended_data ELSE '{}'::jsonb END, "
                    . 'ARRAY[CAST(:documentKey AS text)], CAST(:document AS jsonb)) WHERE n.character_id = :characterId',
            ['documentKey' => NpcDataKeys::EXTENDED_DYNAMIC_BIOGRAPHY, 'characterId' => $characterId]
                + ($document === null ? [] : ['document' => json_encode($document, JSON_THROW_ON_ERROR)])
        );

        return true;
    }

    /**
     * Returns the newest core_llm_request_log ID, 0 when the log is empty.
     */
    public static function latestLogId(): int
    {
        return (int) self::connection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM core_llm_request_log');
    }

    /**
     * Returns, for each named call of one NPC's update, the newest log row after $afterLogId with that purpose and correlation.
     *
     * @param list<string> $calls
     * @return array<string, int>
     */
    public static function promptLogIds(int $characterId, array $calls, int $afterLogId, string $purpose): array
    {
        if ($calls === []) {
            return [];
        }
        $byCorrelation = [];
        foreach ($calls as $call) {
            $byCorrelation["npc:{$characterId}:{$call}"] = $call;
        }
        $rows = self::connection()->fetchAllKeyValue(
            'SELECT correlation_id, MAX(id) FROM core_llm_request_log WHERE id > :after AND purpose = :purpose '
            . 'AND correlation_id IN (:correlations) GROUP BY correlation_id',
            ['after' => $afterLogId, 'purpose' => $purpose, 'correlations' => array_keys($byCorrelation)],
            ['correlations' => ArrayParameterType::STRING]
        );
        $ids = [];
        foreach ($calls as $call) {
            $id = $rows["npc:{$characterId}:{$call}"] ?? null;
            if ($id !== null) {
                $ids[$call] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * Removes the copies of one NPC in a playthrough beyond the newest MAX_COPIES.
     */
    private static function pruneCopies(Connection $connection, string $playthroughId, int $characterId): void
    {
        $connection->executeStatement(
            'DELETE FROM core_npc_dynamic_profile_history WHERE playthrough_id = :playthrough AND character_id = :characterId '
            . 'AND copy_id NOT IN (SELECT copy_id FROM core_npc_dynamic_profile_history '
            . 'WHERE playthrough_id = :playthrough AND character_id = :characterId '
            . 'ORDER BY updated_gamets DESC, copy_id DESC LIMIT ' . self::MAX_COPIES . ')',
            ['playthrough' => $playthroughId, 'characterId' => $characterId]
        );
    }

    /**
     * Locks one NPC row and returns the values the worker builds on, or null when the NPC does not qualify.
     *
     * The row is locked for update when the caller is about to write it, and
     * shared otherwise. The NPC's Custom row, its assigned profile and the NPC defaults row are
     * then locked shared, in NpcDAO's order (character, profile, NPC
     * defaults): the editor writes the NPC row before Custom in one
     * transaction, so this order waits for an author's save in progress
     * instead of deadlocking with it, and no profile edit can change the
     * selection before the caller commits. Everything is read with plain SQL
     * after the locks, so no cached entity can hide a change. fields is the
     * effective selection and fields_source the level that decided it
     * (NpcDynamicBiography::resolveFields()); fields_profile_id is the
     * profile that level names while it decides. middle_term is the newest
     * middle-term summary and its key, requested whether a request for the
     * playthrough is queued and forced whether it is a "Force update". commitWork() compares the whole result, so an
     * author's edit, a new summary or a request queued or dropped during the
     * model calls voids the work.
     *
     * @return array<string, mixed>|null
     */
    private static function lockState(Connection $connection, int $characterId, string $playthroughId, bool $forUpdate): ?array
    {
        $locked = $connection->fetchOne(
            'SELECT 1 FROM core_npc n WHERE n.character_id = :characterId ' . ($forUpdate ? 'FOR UPDATE' : 'FOR SHARE'),
            ['characterId' => $characterId]
        );
        if ($locked === false) {
            return null;
        }
        $connection->fetchOne('SELECT 1 FROM core_npc_custom WHERE character_id = :characterId FOR SHARE', ['characterId' => $characterId]);
        $connection->fetchOne(
            'SELECT 1 FROM core_profiles p JOIN core_npc n ON p.id = n.profile_id '
            . 'WHERE n.character_id = :characterId AND p.settings_role IS NULL FOR SHARE OF p',
            ['characterId' => $characterId]
        );
        $connection->fetchOne('SELECT 1 FROM core_profiles WHERE settings_role = :role FOR SHARE', ['role' => ConfigManager::NPC_DEFAULTS_ROLE]);
        $connection->fetchOne('SELECT 1 FROM core_config_setting WHERE config_key = :profileKey FOR SHARE', ['profileKey' => NpcDynamicBiography::PROFILE_SETTING]);
        // The inherited Dynamic profile is read from the same profile rows, so its Global row is held too.
        $connection->fetchOne('SELECT 1 FROM core_config_setting WHERE config_key = :defaultKey FOR SHARE', ['defaultKey' => ConfigManager::BIOGRAPHY_DYNAMIC_NPC_DEFAULT]);
        $columns = implode(', ', array_map(static fn (string $column): string => "n.{$column}", self::AUTHORED_COLUMNS));
        $row = $connection->fetchAssociative(
            "SELECT n.canonical_name, {$columns}, n.goals::text AS goals, c.custom, "
            . '(n.metadata -> CAST(:fieldsKey AS text))::text AS own_fields, '
            . "p.id AS profile_id, (p.metadata -> 'settings' -> CAST(:profileKey AS text))::text AS profile_fields, "
            . "(SELECT d.metadata -> 'settings' -> CAST(:profileKey AS text) FROM core_profiles d WHERE d.settings_role = :role)::text AS defaults_fields, "
            . '(SELECT g.config_value FROM core_config_setting g WHERE g.config_key = CAST(:profileKey AS text))::text AS global_fields, '
            . "COALESCE(n.extended_data -> CAST(:key AS text), 'null'::jsonb)::text AS stored, "
            . self::MIDDLE_TERM_KEY_SQL . ' AS middle_key, '
            . 'EXISTS (SELECT 1 FROM core_npc_biography_request r WHERE r.character_id = n.character_id AND r.playthrough_id = :playthrough) AS requested, '
            . 'EXISTS (SELECT 1 FROM core_npc_biography_request r WHERE r.character_id = n.character_id AND r.playthrough_id = :playthrough AND r.forced) AS forced, '
            . '(SELECT jsonb_build_object(\'race\', a.race, \'gender\', a.gender, \'actor_class\', a.actor_class) FROM core_npc_actor a '
            . 'WHERE a.character_id = n.character_id ORDER BY a.plugin, a.refid LIMIT 1)::text AS actor '
            . 'FROM core_npc n LEFT JOIN core_npc_custom c ON c.character_id = n.character_id '
            . 'LEFT JOIN core_profiles p ON p.id = n.profile_id AND p.settings_role IS NULL '
            . 'WHERE n.character_id = :characterId AND ' . self::eligibleSql(),
            [
                'fieldsKey' => NpcDynamicBiography::METADATA_FIELDS,
                'profileKey' => NpcDynamicBiography::PROFILE_SETTING,
                'role' => ConfigManager::NPC_DEFAULTS_ROLE,
                'key' => NpcDataKeys::EXTENDED_DYNAMIC_BIOGRAPHY,
                'characterId' => $characterId,
                'playthrough' => $playthroughId,
            ]
        );
        if ($row === false) {
            return null;
        }
        $authored = ['goals' => $row['goals'], 'custom' => $row['custom']];
        foreach (self::AUTHORED_COLUMNS as $column) {
            $authored[$column] = $row[$column];
        }
        $middleKey = (int) $row['middle_key'];
        $middleText = $middleKey < 0 ? null : $connection->fetchOne(
            'SELECT n.extended_data -> \'middle_term_memory\' ->> CAST(:middleKey AS text) FROM core_npc n WHERE n.character_id = :characterId',
            ['middleKey' => (string) $middleKey, 'characterId' => $characterId]
        );
        $decode = static fn (mixed $json): mixed => is_string($json) ? json_decode($json, true) : null;
        [$profile, $profileId] = [null, null];
        if ($row['profile_id'] !== null) {
            $profileId = (int) $row['profile_id'];
            $profile = static fn (): mixed => $decode($row['profile_fields']);
        }
        $selection = NpcDynamicBiography::resolveFields(
            // -> gives SQL NULL only for an absent key; a stored JSON null is present and selects nothing.
            $row['own_fields'] !== null,
            $decode($row['own_fields']),
            $profile,
            static fn (): mixed => $decode($row['defaults_fields']),
            static fn (): mixed => $decode($row['global_fields'])
        );

        return [
            'character_id' => $characterId,
            'name' => (string) $row['canonical_name'],
            'authored' => $authored,
            'stored' => (string) $row['stored'],
            'document' => NpcDynamicBiography::documentOf($decode($row['stored'])),
            'actor' => $decode($row['actor']),
            'middle_term' => ['key' => $middleKey, 'text' => is_string($middleText) ? $middleText : null],
            'requested' => self::isTrue($row['requested']),
            'forced' => self::isTrue($row['forced']),
            'fields' => $selection['fields'],
            'fields_source' => $selection['source'],
            'fields_profile_id' => $selection['source'] === 'profile' ? $profileId : null,
        ];
    }

    /**
     * Returns the SQL condition for one event that can make NPC row "n" due and that the update may read.
     *
     * The event is in this playthrough, after the cursor on "npc", and the
     * NPC was present. Pending and cancelled lines, expiring lines and lines
     * hidden from history stay out. Private types that must never be written
     * into lasting text stay out (ContextEventType::NEVER_SUMMARIZED), which
     * drops recalled memories, an NPC's private Background Life thought, a
     * quest objective and an editor note. A type with a context include
     * switch counts only while that switch is on for this NPC, resolved as
     * ConfigManager resolves it. The caller joins core_npc as n.
     */
    private static function countableEventSql(): string
    {
        $never = implode(', ', array_map(
            static fn (ContextEventType $type): string => "'" . $type->value . "'",
            ContextEventType::NEVER_SUMMARIZED
        ));
        $switches = ContextManager::SPOKEN_SWITCHES + ContextManager::SWITCHED_EVENT_TYPES;
        $cases = '';
        foreach ($switches as $type => $key) {
            if (in_array($type, array_column(ContextEventType::NEVER_SUMMARIZED, 'value'), true)) {
                continue;
            }
            $cases .= " WHEN '{$type}' THEN " . self::resolvedBoolSql($key);
        }
        $switched = implode(', ', array_map(static fn (string $type): string => "'{$type}'", array_keys($switches)));

        return 'e.playthrough_id = :playthrough AND e.gamets > npc.cursor '
            . "AND (e.dialogue_status IS NULL OR e.dialogue_status = 'spoken') "
            . 'AND e.expires_gamets IS NULL '
            . "AND e.event_type NOT IN ({$never}) "
            . "AND e.payload->'show_in_history' IS DISTINCT FROM 'false'::jsonb "
            . "AND e.characters_present @> jsonb_build_array(jsonb_build_object('character_id', npc.character_id)) "
            . "AND (e.event_type NOT IN ({$switched}) OR CASE e.event_type{$cases} ELSE 'true' END = 'true')";
    }

    /**
     * Returns SQL for a boolean context switch of NPC n: 'true', 'false', or 'true' when every level leaves it open.
     *
     * Check NPC, assigned profile, NPC defaults and Global in order, skipping invalid values.
     */
    private static function resolvedBoolSql(string $key): string
    {

        return 'COALESCE('
            . SettingOverrideSql::boolOverride('n.metadata', $key) . ', '
            . '(SELECT ' . SettingOverrideSql::boolOverride('pp.metadata', $key) . ' FROM core_profiles pp '
            . 'WHERE pp.id = n.profile_id AND pp.settings_role IS NULL), '
            . '(SELECT ' . SettingOverrideSql::boolOverride('dd.metadata', $key) . " FROM core_profiles dd WHERE dd.settings_role = '"
            . ConfigManager::NPC_DEFAULTS_ROLE . "'), "
            . '(SELECT ' . SettingOverrideSql::boolValue('gg.config_value') . " FROM core_config_setting gg WHERE gg.config_key = '{$key}'), "
            . "'true')";
    }

    /**
     * Returns the SQL condition for "NPC n may have its dynamic profile updated".
     *
     * Dynamic profile must be on, the profile unlocked, the NPC active and
     * it holds a current actor link. The alias is fixed; no caller SQL is taken.
     */
    private static function eligibleSql(): string
    {
        return self::dynamicSql() . " AND n.lock_profile = 0 AND n.metadata->>'active' = 'true' "
            . 'AND EXISTS (SELECT 1 FROM core_npc_actor a WHERE a.character_id = n.character_id)';
    }

    /**
     * Returns the SQL condition for "NPC n has a dynamic profile", as ConfigManager resolves it.
     *
     * The NPC's own dynamic_profile decides when it is 0 or 1. NULL inherits
     * biography.dynamic.npc_default from its assigned profile, NPC defaults, Global, then off.
     * An invalid value at a level is skipped (SettingOverrideSql).
     */
    private static function dynamicSql(): string
    {
        $key = ConfigManager::BIOGRAPHY_DYNAMIC_NPC_DEFAULT;

        return '(CASE WHEN n.dynamic_profile IS NOT NULL THEN n.dynamic_profile = 1 ELSE COALESCE('
            . '(SELECT ' . SettingOverrideSql::boolOverride('pp.metadata', $key) . ' FROM core_profiles pp '
            . 'WHERE pp.id = n.profile_id AND pp.settings_role IS NULL), '
            . '(SELECT ' . SettingOverrideSql::boolOverride('dd.metadata', $key) . " FROM core_profiles dd WHERE dd.settings_role = '"
            . ConfigManager::NPC_DEFAULTS_ROLE . "'), "
            . '(SELECT ' . SettingOverrideSql::boolValue('gg.config_value') . " FROM core_config_setting gg WHERE gg.config_key = '{$key}'), "
            . "'false') = 'true' END)";
    }

    /**
     * Returns the SQL for one integer of row "n"'s document, or -1 when it is missing or not a number.
     */
    private static function documentIntSql(string $name): string
    {
        $value = "n.extended_data->'" . NpcDataKeys::EXTENDED_DYNAMIC_BIOGRAPHY . "'->'{$name}'";

        return "COALESCE(CASE WHEN jsonb_typeof({$value}) = 'number' THEN floor(({$value})::text::numeric)::bigint END, -1)";
    }

    /**
     * Returns the shared connection.
     *
     * @throws LogicException When Database::boot() has not been called.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException(
            'Database::boot() must be called before reading or writing dynamic biographies.'
        ))->getConnection();
    }
}
