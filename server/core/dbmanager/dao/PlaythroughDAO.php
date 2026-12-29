<?php

/**
 * Keeps NPC data and context events on a single timeline: copies NPC states at each save and restores them on load.
 *
 * Everything here is written in PostgreSQL SQL so NPC data never passes
 * through PHP, which keeps saving fast. Each save or load runs in one
 * transaction and locks the single core_timeline_control row first, so saves,
 * loads and the first activation of a playthrough cannot interleave, even
 * before any playthrough exists. Each applied change advances control_revision,
 * which background workers compare to drop results computed before it. The
 * ordinary dialogue path keeps no load fence or receipt: stale results after a load are
 * dropped by the DLL, which compares the session_id echoed on them. The
 * player background is the exception: an edit locks only its own playthrough
 * row and checks the background revision, and saves, loads and switches
 * never write it. NPC task definitions are authored the same way; only their
 * progress follows the timeline, through a mark each save records. Those
 * marks, the NPC runtime history and the save points are kept per playthrough,
 * so a switch leaves them in place and a later load of that playthrough
 * rewinds to them. The live core_npc row is the active playthrough's runtime
 * on top of the shared authored profile. Leaving a playthrough parks that
 * runtime; a save that returns projects the park, and a load returns the
 * history at the loaded time. A published come_closer and toast are cut the
 * same way as a context event: rows after the save or load point of that
 * playthrough go, including when a load switches to it.
 * Background Life encounter evidence follows that cut. A load, a switch, or a
 * save that discards a later game time also releases an in-flight outcome or
 * loot without recording a native success.
 * A rollback that removes at least a configured span of recorded game time
 * moves the removed rows into a timeline branch (core_timeline_branch and
 * core_timeline_branch_row) instead of dropping them. The live tables end up
 * exactly as a plain cut leaves them; the player then keeps or deletes the
 * branch, and nothing waits for that answer. A later load of a save the
 * branch holds puts it back (returnToBranch). Editor deletes are kept as branches
 * too (cause 'edit', EditArchiveDAO); the rollback list, limit and answers leave them out.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Lib\Logger;
use Chim\Lib\PlayerName;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class PlaythroughDAO
{
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';

    // In-game time units per game day, as the DLL computes gamets (GameDaysPassed x 10,000,000).
    // The same value as WorldManager::GAMETS_PER_DAY; repeated because the data layer does not depend on managers.
    public const GAMETS_PER_DAY = 10000000;
    // How many timeline branches each playthrough keeps when none is configured; older ones are purged.
    public const DEFAULT_KEPT_BRANCHES = 10;
    // How many records of deleted (already purged) branches each playthrough keeps for the page.
    private const KEPT_DISCARDED_RECORDS = 20;
    // The answers a timeline branch accepts.
    public const BRANCH_KEEP = 'keep';
    public const BRANCH_DELETE = 'delete';

    // The longest player background, in characters (Unicode code points).
    public const BACKGROUND_MAX_LENGTH = 10000;
    // The longest player speech style, in characters (Unicode code points).
    public const SPEECH_STYLE_MAX_LENGTH = 1400;
    // The longest player appearance, in characters (Unicode code points); the column's check holds the same limit.
    public const APPEARANCE_MAX_LENGTH = 1400;

    // The playthrough columns a background read or write returns; the speech style, audience and appearance are added only when asked for.
    private const BACKGROUND_SELECT = 'playthrough_id, player_background, background_revision, background_updated_at';
    // The optional values a background write may carry, by view key, with the column each one is stored in.
    private const BACKGROUND_OPTIONAL_COLUMNS = [
        'speech_style' => 'player_speech_style',
        'bio_known_by_all' => 'player_bio_known_by_all',
        'appearance' => 'player_appearance',
    ];

    // Generated extended_data keys that follow the playthrough. Every other extended_data key stays on the shared NPC row.
    private const RUNTIME_EXTENDED_KEYS = "('middle_term_memory', 'dynamic_biography', 'state', 'inventory', 'factions')";

    // Only the canonical lowercase form; PostgreSQL would also accept braces, upper case or no dashes.
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    // The longest save name, in characters (Unicode code points); the column's check holds the same limit.
    public const SAVE_NAME_MAX_LENGTH = 80;
    // The "player" keys of a save or load signal, with the column each one is stored in.
    private const PLAYER_COLUMNS = [
        'name' => 'character_name',
        'race' => 'character_race',
        'voice_type' => 'character_voice_type',
        'level' => 'character_level',
        'location' => 'last_location',
        'save_file' => 'last_save_file',
    ];

    // Playthrough tables a copy carries besides NPC runtime, history and save points: what happened and what NPCs
    // know. Logs, queues, per-load leases, rebuildable caches and the copies themselves stay out.
    private const COPY_TABLES = [
        'core_context_event', 'core_memory', 'core_npc_diary', 'core_player_diary', 'core_player_diary_receipt',
        'core_player_diary_setting', 'core_npc_private_thought', 'core_physical_observation', 'core_npc_dynamic_profile_history',
        'core_npc_task_progress', 'core_npc_task_save_mark', 'core_npc_schedule_save_mark', 'core_npc_schedule_occurrence',
        'core_ai_quest', 'core_ai_quest_definition', 'core_ai_quest_activation', 'core_game_milestone', 'core_vanilla_quest_decision',
        'core_oghma_update', 'core_oghma_gameplay_state', 'core_oghma_gameplay_contact', 'core_oghma_rumor_scan',
        'core_bgl_history', 'core_bgl_run', 'core_bgl_task', 'core_bgl_letter', 'core_bgl_letter_courier_receipt', 'core_bgl_ledger',
        'core_bgl_conversation', 'core_bgl_encounter', 'core_bgl_encounter_receipt', 'core_bgl_encounter_transition', 'core_bgl_merchant',
        'core_narrator_checkpoint', 'core_narrator_transcript', 'core_narrator_quest_comment', 'core_narrator_quest_occurrence',
        'core_narrator_observed', 'core_location_visited', 'core_location_state', 'core_character_creation',
        'core_narrator_diary',
        'core_plugin_save_store', 'core_plugin_actor_state', 'core_plugin_actor_fact',
    ];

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
        // With no player_name configured, the player is called by the character name the game reported for the active save.
        PlayerName::readGameNameWith(static fn (): mixed => self::getInstance()->connection()
            ->fetchOne('SELECT character_name FROM core_playthrough WHERE active'));
    }

    /**
     * Returns the voice type the game reported for this playthrough's character, or '' when it never did or there is no such playthrough.
     */
    public static function findCharacterVoiceType(string $playthroughId): string
    {
        $voice = self::getInstance()->connection()->fetchOne(
            'SELECT character_voice_type FROM core_playthrough WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );

        return is_string($voice) ? $voice : '';
    }

    /**
     * Returns the character name the game reported for this playthrough, or '' when it never did or there is no such playthrough.
     */
    public static function findCharacterName(string $playthroughId): string
    {
        $name = self::getInstance()->connection()->fetchOne(
            'SELECT character_name FROM core_playthrough WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );

        return is_string($name) ? $name : '';
    }

    /**
     * Returns the ID of the active playthrough, or null before the first save or load.
     */
    public static function findActiveId(): ?string
    {
        $id = self::getInstance()->connection()->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');

        return $id === false ? null : (string) $id;
    }

    /**
     * Records a save: copies changed NPC states and keeps the newest $keptSaves save points.
     *
     * The control row is locked exclusively for the whole save, and its
     * revision moves on, so a background worker that captured the previous
     * revision drops its result.
     *
     * A save at a game time well before rows already recorded is a missed
     * load: when the rows it cuts span at least $archiveGap game time units,
     * they are archived as a timeline branch (0 turns that off).
     *
     * $newGame marks the signal of a new game, which has no save yet: the
     * playthrough becomes active, but no save point or NPC copy is recorded.
     *
     * @return array{outcome: string, switched: bool, started: bool, copied: int, branch: ?array<string, mixed>}
     */
    public static function recordSave(
        string $playthroughId,
        int $gamets,
        int $keptSaves,
        ?string $session = null,
        int $archiveGap = 0,
        int $keptBranches = self::DEFAULT_KEPT_BRANCHES,
        ?array $player = null,
        bool $newGame = false,
    ): array {
        $dao = self::getInstance();

        return $dao->connection()->transactional(static function () use ($dao, $playthroughId, $gamets, $keptSaves, $session, $archiveGap, $keptBranches, $player, $newGame): array {
            $revision = $dao->lockControl(true);
            $result = $dao->saveRows($playthroughId, $gamets, $keptSaves, $session, $archiveGap, $keptBranches, $newGame);
            $dao->writePlayed($playthroughId, $player);
            if ($result['started'] || $result['switched']) {
                $dao->writeCompanionCommentSession($playthroughId, $session);
            }
            $dao->writeControl($revision + 1);

            return ['outcome' => self::ACCEPTED] + $result;
        });
    }

    /**
     * Stamps last_played_at and stores the reported character values; runs inside a save's or load's transaction.
     *
     * Only the keys $player carries are written; a missing key keeps the stored value.
     *
     * @param array<string, string|int>|null $player Validated values from SaveSignal, keyed as in PLAYER_COLUMNS.
     */
    private function writePlayed(string $playthroughId, ?array $player): void
    {
        $assignments = ['last_played_at = NOW()'];
        $parameters = ['playthrough' => $playthroughId];
        foreach (self::PLAYER_COLUMNS as $key => $column) {
            if (array_key_exists($key, $player ?? [])) {
                $assignments[] = "{$column} = :{$key}";
                $parameters[$key] = $player[$key];
            }
        }
        $this->connection()->executeStatement(
            'UPDATE core_playthrough SET ' . implode(', ', $assignments) . ' WHERE playthrough_id = :playthrough',
            $parameters
        );
    }

    /**
     * Sets or clears the player's own name for a save, active or not; writes only save_name.
     *
     * The name is trimmed; an empty name clears it. At most SAVE_NAME_MAX_LENGTH characters, no control characters.
     *
     * @return array{playthrough_id: string, save_name: ?string}
     * @throws InvalidArgumentException When the ID or the name is invalid.
     * @throws RuntimeException With code 404 when no such playthrough exists.
     */
    public static function renameSave(mixed $playthroughId, mixed $saveName): array
    {
        $dao = self::getInstance();
        $dao->checkPlaythroughId($playthroughId, 'playthrough_id');
        if (!is_string($saveName) || preg_match('//u', $saveName) !== 1) {
            throw new InvalidArgumentException('save_name must be UTF-8 text.');
        }
        $saveName = trim($saveName);
        if (mb_strlen($saveName, 'UTF-8') > self::SAVE_NAME_MAX_LENGTH) {
            throw new InvalidArgumentException('save_name holds at most ' . self::SAVE_NAME_MAX_LENGTH . ' characters.');
        }
        if (preg_match('/[\p{Cc}]/u', $saveName) === 1) {
            throw new InvalidArgumentException('save_name cannot hold control characters.');
        }
        $stored = $saveName === '' ? null : $saveName;
        $changed = $dao->connection()->executeStatement(
            'UPDATE core_playthrough SET save_name = :name WHERE playthrough_id = :playthrough',
            ['name' => $stored, 'playthrough' => $playthroughId]
        );
        if ($changed === 0) {
            throw new RuntimeException('No such save.', 404);
        }

        return ['playthrough_id' => $playthroughId, 'save_name' => $stored];
    }

    /**
     * Returns the latest game time each playthrough reached: its newest context event, save or load.
     *
     * Each lookup reads one entry of the (playthrough_id, gamets) event index.
     *
     * @param list<string> $playthroughIds
     * @return array<string, int|null> Playthrough ID => greatest gamets, null when nothing was recorded.
     */
    public static function latestGamets(array $playthroughIds): array
    {
        if ($playthroughIds === []) {
            return [];
        }
        $rows = self::getInstance()->connection()->fetchAllKeyValue(
            'SELECT p.playthrough_id::text, GREATEST(p.last_saved_gamets, p.last_loaded_gamets, ('
            . 'SELECT e.gamets FROM core_context_event e WHERE e.playthrough_id = p.playthrough_id ORDER BY e.gamets DESC LIMIT 1'
            . ')) FROM core_playthrough p WHERE p.playthrough_id IN (:ids)',
            ['ids' => $playthroughIds],
            ['ids' => ArrayParameterType::STRING]
        );
        $latest = [];
        foreach ($rows as $id => $gamets) {
            $latest[(string) $id] = $gamets === null ? null : (int) $gamets;
        }

        return $latest;
    }

    /**
     * Restores NPCs to the loaded save point and discards everything after it.
     * A retry with the same session and game time on the active playthrough does neither.
     *
     * $cancelPending runs inside the same transaction, so cancelled dialogue
     * and restored NPCs are committed or rolled back together. The control
     * revision moves on like for a save.
     *
     * When the rows after the point span at least $archiveGap game time units,
     * they are archived as a pending timeline branch instead of dropped
     * (0 turns that off); the result names it under "branch".
     *
     * A load of a save that a kept or unanswered branch holds returns to that
     * timeline first (returnToBranch): the result then names the branch put
     * back under "returned", and "branch" is the timeline that load left.
     *
     * @param (callable(): int)|null $cancelPending Cancels pending dialogue in the database and returns how many messages it cancelled.
     * @return array{outcome: string, switched: bool, started: bool, deleted: int, reset: int, restored: int, known_point: bool, events_discarded: int, messages_cancelled: int, duplicate?: bool, branch: ?array<string, mixed>, returned?: array<string, mixed>}
     */
    public static function restoreLoad(
        string $playthroughId,
        int $gamets,
        ?callable $cancelPending = null,
        ?string $session = null,
        int $archiveGap = 0,
        int $keptBranches = self::DEFAULT_KEPT_BRANCHES,
        ?array $player = null,
    ): array {
        $dao = self::getInstance();

        return $dao->connection()->transactional(static function () use ($dao, $playthroughId, $gamets, $cancelPending, $session, $archiveGap, $keptBranches, $player): array {
            $revision = $dao->lockControl(true);
            // A save can activate this session before its first load reaches us. Only a completed load counts.
            if ($session !== null && $dao->connection()->fetchOne(
                'SELECT 1 FROM core_playthrough WHERE playthrough_id = :playthrough AND active '
                . 'AND last_loaded_session = :session AND last_loaded_gamets = :gamets',
                ['playthrough' => $playthroughId, 'session' => $session, 'gamets' => $gamets]
            ) !== false) {
                return [
                    'outcome' => self::ACCEPTED, 'duplicate' => true, 'switched' => false, 'started' => false,
                    'deleted' => 0, 'reset' => 0, 'restored' => 0, 'known_point' => false,
                    'events_discarded' => 0, 'messages_cancelled' => 0, 'branch' => null,
                ];
            }
            $return = $dao->returnToBranch($playthroughId, $gamets, $session, $archiveGap, $keptBranches);
            $result = $dao->restoreRows($playthroughId, $gamets, $session, $archiveGap, $keptBranches);
            if ($return !== null) {
                // The first cut made the switch, and the timeline it left is the one the player is asked about.
                $result['switched'] = $return['left']['switched'];
                $result['started'] = $return['left']['started'];
                $result['events_discarded'] += $return['left']['events_discarded'];
                $result['branch'] = $return['left']['branch'] ?? $result['branch'];
                $result['returned'] = $return['branch'];
            }
            $dao->writePlayed($playthroughId, $player);
            $dao->writeCompanionCommentSession($playthroughId, $session);
            $result['messages_cancelled'] = $cancelPending === null ? 0 : $cancelPending();
            $dao->writeControl($revision + 1);

            return ['outcome' => self::ACCEPTED] + $result;
        });
    }

    /**
     * Captures one playthrough as a copy: NPC runtime, history and save points, the COPY_TABLES rows and the player's own text.
     *
     * Everything is read in one statement under the shared timeline lock, so a
     * save or load cannot land halfway. Rows keep their ids; memory embeddings
     * and generated search columns are left out and rebuilt after a restore.
     */
    public static function copyNpcRuntime(string $playthroughId): ?string
    {
        $dao = self::getInstance();
        $dao->checkPlaythroughId($playthroughId);

        return $dao->connection()->transactional(static function (Connection $connection) use ($dao, $playthroughId): ?string {
            $dao->lockControl(false);
            $runtime = $dao->npcRuntimeSql('n');
            $tables = [];
            foreach ($dao->copyTables($connection) as $table => $key) {
                $order = implode(', ', array_map(static fn (string $column): string => 'x."' . $column . '"', $key));
                $tables[] = "jsonb_build_object('{$table}', COALESCE((SELECT jsonb_agg(to_jsonb(x) - 'embedding_384' - 'embedding_768' - 'search_fts' "
                    . "ORDER BY {$order}) FROM {$table} x WHERE x.playthrough_id = p.playthrough_id), '[]'::jsonb))";
            }
            $tableSql = $tables === [] ? "'{}'::jsonb" : implode(' || ', $tables);
            $copy = $connection->fetchOne(<<<SQL
                SELECT jsonb_build_object(
                    'version', 2, 'playthrough_id', p.playthrough_id,
                    'last_saved_gamets', p.last_saved_gamets, 'last_loaded_gamets', p.last_loaded_gamets,
                    'runtime', COALESCE(CASE WHEN p.active THEN (
                        SELECT jsonb_agg(jsonb_build_object('character_id', n.character_id, 'state', {$runtime}) ORDER BY n.character_id)
                        FROM core_npc n
                    ) ELSE (
                        SELECT jsonb_agg(jsonb_build_object('character_id', r.character_id, 'state', r.state) ORDER BY r.character_id)
                        FROM core_npc_runtime r WHERE r.playthrough_id = p.playthrough_id
                    ) END, '[]'::jsonb),
                    'history', COALESCE((
                        SELECT jsonb_agg(to_jsonb(h) - 'playthrough_id' - 'state_hash' ORDER BY h.character_id, h.saved_gamets)
                        FROM core_npc_runtime_history h WHERE h.playthrough_id = p.playthrough_id
                    ), '[]'::jsonb),
                    'save_points', COALESCE((
                        SELECT jsonb_agg(jsonb_build_object('gamets', s.gamets, 'created_at', s.created_at) ORDER BY s.gamets)
                        FROM core_save_point s WHERE s.playthrough_id = p.playthrough_id
                    ), '[]'::jsonb),
                    'player', jsonb_build_object('player_background', p.player_background, 'player_speech_style', p.player_speech_style,
                        'player_bio_known_by_all', p.player_bio_known_by_all, 'player_appearance', p.player_appearance),
                    'tables', {$tableSql}
                )
                FROM core_playthrough p WHERE p.playthrough_id = :playthrough
                SQL, ['playthrough' => $playthroughId]);

            return $copy === false ? null : (string) $copy;
        });
    }

    /**
     * Replaces an inactive playthrough with a server-created copy of that same playthrough.
     *
     * The copy is sent to the database once and read from a temporary table,
     * so a large one is never decoded in PHP. A version 2 copy carries its own
     * save points, marks and COPY_TABLES rows, so it replaces them all and can
     * be restored whatever was saved since. A version 1 copy holds only NPC
     * runtime, history and save points, and is restored only while the
     * playthrough's save points still match it exactly. Returns false when the
     * playthrough is active or a version 1 copy no longer matches. A row whose
     * parent is gone (a deleted NPC, for example) throws the database's
     * foreign key violation and nothing changes.
     *
     * @throws InvalidArgumentException When the copy is not one of this playthrough.
     */
    public static function restoreNpcRuntime(string $playthroughId, string $copy): bool
    {
        $dao = self::getInstance();
        $dao->checkPlaythroughId($playthroughId);

        return $dao->connection()->transactional(static function (Connection $connection) use ($dao, $playthroughId, $copy): bool {
            $dao->lockControl(true);
            $connection->executeStatement('CREATE TEMPORARY TABLE IF NOT EXISTS chim_restore_copy (doc JSONB NOT NULL) ON COMMIT DROP');
            $connection->executeStatement('DELETE FROM chim_restore_copy');
            $connection->executeStatement('INSERT INTO chim_restore_copy (doc) VALUES (CAST(:copy AS jsonb))', ['copy' => $copy]);
            $header = $connection->fetchAssociative(<<<'SQL'
                SELECT doc ->> 'version' AS version, doc ->> 'playthrough_id' AS playthrough_id,
                    COALESCE(jsonb_typeof(doc -> 'runtime') = 'array' AND jsonb_typeof(doc -> 'history') = 'array'
                        AND jsonb_typeof(doc -> 'save_points') = 'array', FALSE) AS lists,
                    COALESCE(jsonb_typeof(doc -> 'tables') = 'object' AND jsonb_typeof(doc -> 'player') = 'object', FALSE) AS story,
                    jsonb_array_length(CASE WHEN jsonb_typeof(doc -> 'save_points') = 'array' THEN doc -> 'save_points' ELSE '[]'::jsonb END) AS points
                FROM chim_restore_copy
                SQL);
            $version = $header['version'] ?? null;
            if (($version !== '1' && $version !== '2') || $header['playthrough_id'] !== $playthroughId
                || !self::storedBoolean($header['lists'], 'lists') || ($version === '2' && !self::storedBoolean($header['story'], 'story'))) {
                throw new InvalidArgumentException('The playthrough copy does not match the selected playthrough.');
            }
            if ($connection->fetchOne(
                'SELECT 1 FROM core_playthrough WHERE playthrough_id = :playthrough AND NOT active FOR UPDATE',
                ['playthrough' => $playthroughId]
            ) === false) {
                return false;
            }
            $parameters = ['playthrough' => $playthroughId];
            if ($version === '1') {
                // Save points also witness the task and schedule marks. A version 1 copy cannot revive a pruned or replaced point.
                $points = $connection->fetchAssociative(<<<'SQL'
                    SELECT COUNT(*) AS matched,
                        (SELECT COUNT(*) FROM core_save_point WHERE playthrough_id = :playthrough) AS stored
                    FROM chim_restore_copy c CROSS JOIN LATERAL jsonb_to_recordset(c.doc -> 'save_points') AS copy(gamets bigint, created_at timestamp)
                    JOIN core_save_point s ON s.playthrough_id = :playthrough AND s.gamets = copy.gamets AND s.created_at = copy.created_at
                    SQL, $parameters);
                $count = (int) $header['points'];
                if ($count === 0 || (int) $points['matched'] !== $count || (int) $points['stored'] !== $count) {
                    return false;
                }
            }

            foreach (['core_npc_runtime', 'core_npc_runtime_history', 'core_save_point'] as $table) {
                $connection->executeStatement("DELETE FROM {$table} WHERE playthrough_id = :playthrough", $parameters);
            }
            $runtime = $dao->historyRuntimeSql('data.state');
            $connection->executeStatement(<<<SQL
                INSERT INTO core_npc_runtime (playthrough_id, character_id, state_hash, state)
                SELECT :playthrough, character_id, md5(({$runtime})::text), {$runtime}
                FROM chim_restore_copy c CROSS JOIN LATERAL jsonb_to_recordset(c.doc -> 'runtime') AS data(character_id integer, state jsonb)
                SQL, $parameters);
            $connection->executeStatement(<<<SQL
                INSERT INTO core_npc_runtime_history (playthrough_id, character_id, saved_gamets, state_hash, state)
                SELECT :playthrough, character_id, saved_gamets, md5(({$runtime})::text), {$runtime}
                FROM chim_restore_copy c CROSS JOIN LATERAL jsonb_to_recordset(c.doc -> 'history') AS data(character_id integer, saved_gamets bigint, state jsonb)
                SQL, $parameters);
            $connection->executeStatement(<<<'SQL'
                INSERT INTO core_save_point (playthrough_id, gamets, created_at)
                SELECT :playthrough, gamets, created_at
                FROM chim_restore_copy c CROSS JOIN LATERAL jsonb_to_recordset(c.doc -> 'save_points') AS data(gamets bigint, created_at timestamp)
                SQL, $parameters);
            if ($version === '2') {
                $dao->restoreCopyTables($connection, $playthroughId);
            }
            $connection->executeStatement(<<<'SQL'
                UPDATE core_playthrough SET
                    last_saved_gamets = (c.doc ->> 'last_saved_gamets')::bigint,
                    last_loaded_gamets = (c.doc ->> 'last_loaded_gamets')::bigint,
                    last_loaded_session = NULL,
                    updated_at = NOW()
                FROM chim_restore_copy c
                WHERE playthrough_id = :playthrough
                SQL, $parameters);

            return true;
        });
    }

    /**
     * Returns the COPY_TABLES of this schema, parents first, each with the primary key its rows are ordered by.
     *
     * A listed table that does not exist (yet), or has no playthrough_id column in this schema, is skipped, so an older
     * or newer schema still copies the rest.
     *
     * @return array<string, list<string>>
     */
    private function copyTables(Connection $connection): array
    {
        $keys = [];
        foreach ($connection->fetchAllAssociative(<<<'SQL'
            SELECT c.relname AS table_name, a.attname AS column_name
            FROM pg_class c JOIN pg_index i ON i.indrelid = c.oid AND i.indisprimary
            CROSS JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k(attnum, position)
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = k.attnum
            WHERE c.relnamespace = current_schema()::regnamespace AND c.relname IN (:tables)
                AND EXISTS (SELECT 1 FROM pg_attribute t WHERE t.attrelid = c.oid AND t.attname = 'playthrough_id' AND NOT t.attisdropped)
            ORDER BY c.relname, k.position
            SQL, ['tables' => self::COPY_TABLES], ['tables' => ArrayParameterType::STRING]) as $row) {
            $keys[(string) $row['table_name']][] = (string) $row['column_name'];
        }
        $ordered = [];
        foreach (EditArchiveDAO::parentsFirst($connection, array_values(array_intersect(self::COPY_TABLES, array_keys($keys)))) as $table) {
            $ordered[$table] = $keys[$table];
        }

        return $ordered;
    }

    /**
     * Replaces the playthrough's COPY_TABLES rows and player text with those of the copy in chim_restore_copy.
     *
     * Children are deleted before parents and inserted after them. Rows that
     * point at a row of their own table (memory reinforcement, Oghma replies,
     * narrator checkpoint and transcript chains) go in by level, parents first;
     * a row whose parent never comes is inserted last so the database refuses it.
     */
    private function restoreCopyTables(Connection $connection, string $playthroughId): void
    {
        $tables = $this->copyTables($connection);
        foreach (array_reverse(array_keys($tables)) as $table) {
            $connection->executeStatement("DELETE FROM {$table} WHERE playthrough_id = :playthrough", ['playthrough' => $playthroughId]);
        }
        foreach ($tables as $table => $key) {
            $list = implode(', ', array_map(static fn (string $c): string => '"' . $c . '"', EditArchiveDAO::insertableColumns($connection, $table)));
            $source = "SELECT r.* FROM chim_restore_copy c CROSS JOIN LATERAL jsonb_populate_recordset(NULL::{$table}, c.doc -> 'tables' -> '{$table}') r";
            $links = $connection->fetchAllAssociative(<<<'SQL'
                SELECT (SELECT string_agg(a.attname, ',' ORDER BY k.n) FROM unnest(c.conkey) WITH ORDINALITY k(attnum, n)
                        JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.attnum) AS child,
                    (SELECT string_agg(a.attname, ',' ORDER BY k.n) FROM unnest(c.confkey) WITH ORDINALITY k(attnum, n)
                        JOIN pg_attribute a ON a.attrelid = c.confrelid AND a.attnum = k.attnum) AS parent
                FROM pg_constraint c
                WHERE c.contype = 'f' AND c.conrelid = c.confrelid AND c.conrelid = CAST(:table AS regclass)
                SQL, ['table' => $table]);
            if ($links === []) {
                $connection->executeStatement("INSERT INTO {$table} ({$list}) OVERRIDING SYSTEM VALUE SELECT {$list} FROM ({$source}) r");
                continue;
            }
            $keyMatch = implode(' AND ', array_map(static fn (string $c): string => "x.\"{$c}\" = r.\"{$c}\"", $key));
            $ready = [];
            foreach ($links as $link) {
                $child = explode(',', (string) $link['child']);
                $match = implode(' AND ', array_map(static fn (string $p, string $c): string => "y.\"{$p}\" = r.\"{$c}\"", explode(',', (string) $link['parent']), $child));
                $ready[] = '(' . implode(' OR ', array_map(static fn (string $c): string => "r.\"{$c}\" IS NULL", $child))
                    . " OR EXISTS (SELECT 1 FROM {$table} y WHERE {$match}))";
            }
            $pending = "FROM ({$source}) r WHERE NOT EXISTS (SELECT 1 FROM {$table} x WHERE {$keyMatch})";
            do {
                $inserted = $connection->executeStatement(
                    "INSERT INTO {$table} ({$list}) OVERRIDING SYSTEM VALUE SELECT {$list} {$pending} AND " . implode(' AND ', $ready)
                );
            } while ($inserted > 0);
            $connection->executeStatement("INSERT INTO {$table} ({$list}) OVERRIDING SYSTEM VALUE SELECT {$list} {$pending}");
        }
        $connection->executeStatement(<<<'SQL'
            UPDATE core_playthrough p SET
                player_background = r.player_background, player_speech_style = r.player_speech_style,
                player_bio_known_by_all = r.player_bio_known_by_all, player_appearance = r.player_appearance,
                background_revision = p.background_revision + 1, background_updated_at = NOW()
            FROM chim_restore_copy c CROSS JOIN LATERAL jsonb_populate_record(NULL::core_playthrough, c.doc -> 'player') r
            WHERE p.playthrough_id = :playthrough
            SQL, ['playthrough' => $playthroughId]);
    }

    /**
     * Runs a bounded database change only while the given playthrough is the active one.
     *
     * The active playthrough row is locked shared until the change commits,
     * so a save or load, which updates that row, waits for it. Dialogue writers can
     * also serialize with each other. A playthrough
     * that is not active is refused with inactive_playthrough and nothing
     * runs; the active playthrough is only compared, never used instead of
     * the given one. The change must only touch the database: no network,
     * provider or game calls inside.
     *
     * @template T
     * @param callable(): T $mutation
     * @return array{outcome: string, result?: T, reason?: string}
     */
    public static function withActivePlaythrough(string $playthroughId, callable $mutation, bool $serializeDialogue = false): array
    {
        $dao = self::getInstance();

        return $dao->connection()->transactional(static function () use ($dao, $playthroughId, $mutation, $serializeDialogue): array {
            $lock = $serializeDialogue ? ' FOR NO KEY UPDATE' : ' FOR SHARE';
            $active = $dao->connection()->fetchOne(
                'SELECT 1 FROM core_playthrough WHERE playthrough_id = :playthrough AND active' . $lock,
                ['playthrough' => $playthroughId]
            );
            if ($active === false) {
                return ['outcome' => self::REJECTED, 'reason' => 'inactive_playthrough'];
            }

            return ['outcome' => self::ACCEPTED, 'result' => $mutation()];
        });
    }

    /**
     * Reads the control revision and active playthrough a background worker captures before it calls a provider, with its bounded inputs.
     *
     * $reader, when given, runs in the same short transaction right after the
     * control row is locked (shared), so the inputs it reads and locks belong
     * to exactly these values; it gets them as its argument and its result is
     * returned under "input". It must only read the database. The transaction
     * ends before the caller's provider call, so no lock is held across it.
     *
     * @param (callable(array<string, mixed>): mixed)|null $reader
     * @return array{control_revision: int, playthrough_id: ?string, input?: mixed}
     */
    public static function captureWorkerControl(?callable $reader = null): array
    {
        $dao = self::getInstance();

        return $dao->connection()->transactional(static function () use ($dao, $reader): array {
            $control = $dao->readControl($dao->lockControl(false));

            return $reader === null ? $control : $control + ['input' => $reader($control)];
        });
    }

    /**
     * Reads the timeline and the active playthrough's existing load session under one shared control lock.
     *
     * The session is the one already stored. This does not create one. A missing or malformed session is null,
     * so the caller can keep the unscoped drive behavior. The returned session_id is checked again by
     * withCurrentWorkerCapture(), including when it is null.
     *
     * @return array{control_revision: int, playthrough_id: ?string, session_id: ?string}
     */
    public static function captureTimelineSession(): array
    {
        $dao = self::getInstance();

        return $dao->connection()->transactional(static function () use ($dao): array {
            $control = $dao->readControl($dao->lockControl(false));

            return $control + ['session_id' => $dao->activeLoadSession($control['playthrough_id'])];
        });
    }

    /**
     * Returns the active playthrough's stored load session when it is a lowercase UUID, or null.
     *
     * Null means there is no session to name on a drive. A value that is not a lowercase UUID is treated
     * the same way, so it is never sent as a scope.
     */
    private function activeLoadSession(mixed $playthroughId): ?string
    {
        if (!is_string($playthroughId)) {
            return null;
        }
        $session = $this->connection()->fetchOne(
            'SELECT companion_comment_session FROM core_playthrough WHERE playthrough_id = :playthrough AND active',
            ['playthrough' => $playthroughId]
        );

        return is_string($session) && preg_match(self::UUID_PATTERN, $session) === 1 ? $session : null;
    }

    /**
     * Runs a worker's bounded database publication only while the values it captured still hold.
     *
     * The control revision and the active playthrough must be unchanged, so
     * any save, load or switch since the capture makes the result stale; it
     * is then skipped, not retried. The shared control lock is held until the
     * publication commits, so a save or load waits only for that database
     * work. The publication must only touch the database, and must not begin,
     * commit or roll back a transaction of its own.
     *
     * @template T
     * @param array<string, mixed> $captured The values captureWorkerControl() returned.
     * @param callable(): T $publication
     * @return array{outcome: string, result?: T, reason?: string, control: array{control_revision: int, playthrough_id: ?string}}
     */
    public static function withCurrentWorkerCapture(array $captured, callable $publication): array
    {
        $dao = self::getInstance();

        return $dao->connection()->transactional(static function () use ($dao, $captured, $publication): array {
            $control = $dao->readControl($dao->lockControl(false));
            if ($control['control_revision'] !== $captured['control_revision'] || $control['playthrough_id'] !== $captured['playthrough_id']) {
                return ['outcome' => self::REJECTED, 'reason' => 'stale_load', 'control' => $control];
            }
            // A capture that also read the load session publishes only while that same session is still current.
            if (array_key_exists('session_id', $captured) && $dao->activeLoadSession($control['playthrough_id']) !== $captured['session_id']) {
                return ['outcome' => self::REJECTED, 'reason' => 'stale_load', 'control' => $control];
            }

            return ['outcome' => self::ACCEPTED, 'result' => $publication(), 'control' => $control];
        });
    }

    /**
     * Returns the player background of exactly this playthrough, or null when the playthrough is unknown.
     *
     * The playthrough does not need to be the active one, and an unknown ID is
     * never replaced by the active playthrough or created. With
     * $withSpeechStyle the same single read also returns speech_style, and
     * with $withAudience bio_known_by_all (a boolean; false means private),
     * and with $withAppearance appearance (the player's written physical
     * description, as stored); without them the result keeps its original
     * four keys.
     *
     * @return array{playthrough_id: string, background: string, revision: int, updated_at: ?string, speech_style?: string, bio_known_by_all?: bool, appearance?: string}|null
     * @throws InvalidArgumentException When the ID is not a canonical lowercase UUID.
     */
    public static function readBackground(
        mixed $playthroughId,
        bool $withSpeechStyle = false,
        bool $withAudience = false,
        bool $withAppearance = false,
    ): ?array {
        $dao = self::getInstance();
        $dao->checkPlaythroughId($playthroughId);
        $optional = array_keys(array_filter([
            'speech_style' => $withSpeechStyle,
            'bio_known_by_all' => $withAudience,
            'appearance' => $withAppearance,
        ]));
        $row = $dao->connection()->fetchAssociative(
            'SELECT ' . self::backgroundColumns($optional) . ' FROM core_playthrough WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );

        return $row === false ? null : $dao->backgroundView($row, $optional);
    }

    /**
     * Replaces the player background of exactly this playthrough when $expectedRevision is still its revision.
     *
     * Only the playthrough row is locked, never the control row, so an edit
     * cannot deadlock with a save or load: it never waits for anything they
     * hold. FOR NO KEY UPDATE lets rows that reference the playthrough, such
     * as save points, be inserted meanwhile; a save of this playthrough still
     * waits for the edit, because it updates the row. Under that lock: an unknown
     * playthrough is refused with not_found and nothing is created; another
     * revision is refused with stale_revision, even for the same text; the
     * same text is accepted without any change; other text is stored as
     * written, and the revision and change time move on. Only the three
     * background columns are written, so the speech style, the audience
     * (bio_known_by_all) and the appearance are kept as they are. Invalid input throws before the
     * database is touched. The result keeps its original shape, without
     * speech_style, bio_known_by_all or appearance.
     *
     * @return array{outcome: string, changed?: bool, reason?: string, background?: array{playthrough_id: string, background: string, revision: int, updated_at: ?string}}
     * @throws InvalidArgumentException When the ID, the text or the revision is invalid.
     */
    public static function updateBackground(mixed $playthroughId, mixed $background, mixed $expectedRevision): array
    {
        return self::getInstance()->writeBackground($playthroughId, $background, $expectedRevision, []);
    }

    /**
     * Replaces the player background and speech style together when $expectedRevision is still the background revision.
     *
     * The same lock, checks and refusals as updateBackground(). The speech
     * style is checked like the background, with its own limit, and null is
     * refused. Nothing is written when both texts are already stored; a
     * change to either one, the style alone included, moves the shared
     * revision and change time on. Every view in the result has speech_style.
     *
     * @return array{outcome: string, changed?: bool, reason?: string, background?: array{playthrough_id: string, background: string, revision: int, updated_at: ?string, speech_style: string}}
     * @throws InvalidArgumentException When the ID, either text or the revision is invalid.
     */
    public static function updateBackgroundAndSpeechStyle(
        mixed $playthroughId,
        mixed $background,
        mixed $speechStyle,
        mixed $expectedRevision,
    ): array {
        return self::getInstance()->writeBackground($playthroughId, $background, $expectedRevision, ['speech_style' => $speechStyle]);
    }

    /**
     * Replaces the player background together with any of its optional values when $expectedRevision is still its revision.
     *
     * $optional may hold speech_style (text, checked as in
     * updateBackgroundAndSpeechStyle()), bio_known_by_all (exactly true or
     * false: whether eligible NPCs may know the background) and appearance
     * (text of at most APPEARANCE_MAX_LENGTH characters, checked as the speech
     * style and stored as written). A value left out
     * keeps what is stored and is absent from the result views; each given one
     * is present in every view of the result, a stale one included. The same
     * lock, checks and refusals as updateBackground(). Nothing is written when
     * the background and every given value are already stored; a change to any
     * one of them, the audience alone included, moves the shared revision and
     * change time on in the same statement.
     *
     * @param array<string, mixed> $optional
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the ID, an optional key or value, or the revision is invalid.
     */
    public static function updateBackgroundWith(mixed $playthroughId, mixed $background, mixed $expectedRevision, array $optional): array
    {
        return self::getInstance()->writeBackground($playthroughId, $background, $expectedRevision, $optional);
    }

    /**
     * Runs one revision-checked background write, with only the optional values given in $optional.
     *
     * @param array<string, mixed> $optional
     * @return array<string, mixed>
     */
    private function writeBackground(mixed $playthroughId, mixed $background, mixed $expectedRevision, array $optional): array
    {
        $this->checkPlaythroughId($playthroughId);
        self::checkAuthoredText($background, 'player background', self::BACKGROUND_MAX_LENGTH);
        $unknown = array_diff(array_keys($optional), array_keys(self::BACKGROUND_OPTIONAL_COLUMNS));
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown player background value: ' . implode(', ', $unknown) . '.');
        }
        if (array_key_exists('speech_style', $optional)) {
            self::checkAuthoredText($optional['speech_style'], 'player speech style', self::SPEECH_STYLE_MAX_LENGTH);
        }
        if (array_key_exists('appearance', $optional)) {
            self::checkAuthoredText($optional['appearance'], 'player appearance', self::APPEARANCE_MAX_LENGTH);
        }
        if (array_key_exists('bio_known_by_all', $optional) && !is_bool($optional['bio_known_by_all'])) {
            throw new InvalidArgumentException('bio_known_by_all must be true or false.');
        }
        if (!is_int($expectedRevision) || $expectedRevision < 0) {
            throw new InvalidArgumentException('The expected background revision must be a non-negative integer.');
        }

        $dao = $this;
        $keys = array_keys($optional);

        return $this->connection()->transactional(static function () use ($dao, $playthroughId, $background, $expectedRevision, $optional, $keys): array {
            $connection = $dao->connection();
            $row = $connection->fetchAssociative(
                'SELECT ' . self::backgroundColumns($keys) . ' FROM core_playthrough WHERE playthrough_id = :playthrough FOR NO KEY UPDATE',
                ['playthrough' => $playthroughId]
            );
            if ($row === false) {
                return ['outcome' => self::REJECTED, 'reason' => 'not_found'];
            }
            $current = $dao->backgroundView($row, $keys);
            if ($current['revision'] !== $expectedRevision) {
                return ['outcome' => self::REJECTED, 'reason' => 'stale_revision', 'background' => $current];
            }
            $unchanged = $current['background'] === $background;
            foreach ($optional as $key => $value) {
                $unchanged = $unchanged && $current[$key] === $value;
            }
            if ($unchanged) {
                return ['outcome' => self::ACCEPTED, 'changed' => false, 'background' => $current];
            }
            // The column is a BIGINT, whose largest value is PHP_INT_MAX; refuse instead of failing in SQL.
            if ($current['revision'] === PHP_INT_MAX) {
                return ['outcome' => self::REJECTED, 'reason' => 'revision_exhausted', 'background' => $current];
            }

            $assignments = 'player_background = :background, ';
            $parameters = ['background' => $background, 'playthrough' => $playthroughId];
            $types = [];
            foreach ($optional as $key => $value) {
                $assignments .= self::BACKGROUND_OPTIONAL_COLUMNS[$key] . " = :{$key}, ";
                $parameters[$key] = $value;
                if (is_bool($value)) {
                    $types[$key] = ParameterType::BOOLEAN;
                }
            }
            $updated = $connection->fetchAssociative(
                'UPDATE core_playthrough SET ' . $assignments
                . 'background_revision = background_revision + 1, background_updated_at = NOW() '
                . 'WHERE playthrough_id = :playthrough '
                . 'RETURNING ' . self::backgroundColumns($keys),
                $parameters,
                $types
            );

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'background' => $dao->backgroundView($updated, $keys)];
        });
    }

    /**
     * Lists the columns a background view is built from, with only the optional values named in $optional.
     *
     * @param list<string> $optional
     */
    private static function backgroundColumns(array $optional): string
    {
        $columns = self::BACKGROUND_SELECT;
        foreach (self::BACKGROUND_OPTIONAL_COLUMNS as $key => $column) {
            if (in_array($key, $optional, true)) {
                $columns .= ', ' . $column;
            }
        }

        return $columns;
    }

    /**
     * Turns a stored PostgreSQL boolean into a PHP boolean; anything but a known boolean form is refused, never guessed.
     *
     * @throws RuntimeException When the value is not a boolean form the driver returns.
     */
    private static function storedBoolean(mixed $value, string $column): bool
    {
        return match (true) {
            $value === true, $value === 't', $value === 'true', $value === 1, $value === '1' => true,
            $value === false, $value === 'f', $value === 'false', $value === 0, $value === '0' => false,
            default => throw new RuntimeException("The stored {$column} is not a boolean."),
        };
    }

    /**
     * Requires authored playthrough text: a UTF-8 string without NUL of at most $maxLength characters; null is refused.
     *
     * @throws InvalidArgumentException When the value is not such text.
     */
    private static function checkAuthoredText(mixed $text, string $label, int $maxLength): void
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException("The {$label} must be valid UTF-8 text.");
        }
        if (str_contains($text, "\0")) {
            throw new InvalidArgumentException("The {$label} must not contain NUL characters.");
        }
        if (mb_strlen($text, 'UTF-8') > $maxLength) {
            throw new InvalidArgumentException("The {$label} must be at most {$maxLength} characters long.");
        }
    }

    /** Reads the exact session while the caller owns the active playthrough lock. */
    public static function companionCommentSessionMatches(string $playthrough, string $session): bool
    {
        return self::getInstance()->connection()->fetchOne(
            'SELECT companion_comment_session FROM core_playthrough WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthrough]
        ) === $session;
    }

    /** Returns the load session recorded for the playthrough, or null when none is; read it under the control lock. */
    public static function findCompanionCommentSession(string $playthrough): ?string
    {
        $session = self::getInstance()->connection()->fetchOne(
            'SELECT companion_comment_session FROM core_playthrough WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthrough]
        );

        return is_string($session) ? $session : null;
    }

    /**
     * Returns the active playthrough with the load session last recorded for it, in one read without a lock.
     *
     * Null before the first save or load, or while the active row names no session.
     *
     * @return array{playthrough_id: string, session_id: string}|null
     */
    public static function findActiveSession(): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT playthrough_id, companion_comment_session FROM core_playthrough WHERE active'
        );
        if ($row === false || $row['companion_comment_session'] === null) {
            return null;
        }

        return ['playthrough_id' => (string) $row['playthrough_id'], 'session_id' => (string) $row['companion_comment_session']];
    }

    /** Replaces the automatic comment witness only when the active load changes. */
    private function writeCompanionCommentSession(string $playthrough, ?string $session): void
    {
        $this->connection()->executeStatement(
            'UPDATE core_playthrough SET companion_comment_session = :session WHERE playthrough_id = :playthrough',
            ['session' => $session, 'playthrough' => $playthrough]
        );
    }

    /**
     * Copies the NPCs that changed since their last copy to the history of this save point.
     *
     * History or save points at or after this point, and context events after
     * it, belong to a future that was discarded without a load signal reaching
     * the server, so they are removed. Afterwards only the newest $keptSaves
     * save points remain.
     *
     * @return array{switched: bool, started: bool, copied: int, branch: ?array<string, mixed>}
     */
    private function saveRows(string $playthroughId, int $gamets, int $keptSaves, ?string $session, int $archiveGap, int $keptBranches, bool $newGame): array
    {
        $connection = $this->connection();
        ['switched' => $switched, 'started' => $started] = $this->activate($playthroughId);
        if ($switched) {
            // The parked runtime is this playthrough's last live state. A playthrough with none starts empty.
            $this->projectStoredRuntime($playthroughId);
            $this->discardDynamicProfileRequests();
        }
        // A new game has no save on disk to come back to, and its clock may still hold the previous game's time.
        if ($newGame) {
            return ['switched' => $switched, 'started' => $started, 'copied' => 0, 'branch' => null];
        }

        $scope = ['playthrough' => $playthroughId, 'gamets' => $gamets];
        $branch = $this->openBranch($playthroughId, $gamets, 'save', $session, $archiveGap);
        $connection->executeStatement(
            'DELETE FROM core_npc_runtime_history WHERE playthrough_id = :playthrough AND saved_gamets >= :gamets',
            $scope
        );
        $this->discardDynamicProfileCopiesAfter($playthroughId, $gamets);
        $connection->executeStatement(
            'DELETE FROM core_save_point WHERE playthrough_id = :playthrough AND gamets >= :gamets',
            $scope
        );
        $this->lockScheduleCharacters($playthroughId, $gamets);
        $this->discardEventsAfter($playthroughId, $gamets);
        ComeCloserIssuedDAO::rewind($playthroughId, $gamets);
        NpcGreetingDAO::rewind($playthroughId, $gamets);
        PluginDataDAO::rewindSaveStore($playthroughId, $gamets);
        $runtime = $this->npcRuntimeSql('n');
        $copied = $connection->executeStatement(
            'INSERT INTO core_npc_runtime_history (playthrough_id, character_id, saved_gamets, state_hash, state) '
            . "SELECT :playthrough, n.character_id, :gamets, md5(({$runtime})::text), {$runtime} FROM core_npc n "
            . "WHERE md5(({$runtime})::text) IS DISTINCT FROM ("
            . 'SELECT h.state_hash FROM core_npc_runtime_history h WHERE h.playthrough_id = :playthrough AND h.character_id = n.character_id '
            . 'ORDER BY h.saved_gamets DESC LIMIT 1)',
            $scope
        );
        // The actor map (core_npc_actor) stays global. npc.add keeps it, and a load does not rewind it.
        $connection->executeStatement(
            'INSERT INTO core_save_point (playthrough_id, gamets, created_at) VALUES (:playthrough, :gamets, NOW())',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        $this->markTaskProgress($playthroughId, $gamets, $keptSaves, $switched);
        $this->markScheduleOutcomes($playthroughId, $gamets, $keptSaves, $switched);
        (new BglEncounterDAO($connection))->cutForSave($playthroughId, $gamets, $switched);
        $branchView = $this->closeBranch($branch, $playthroughId, $keptBranches);
        $connection->executeStatement(
            'UPDATE core_playthrough SET last_saved_gamets = :gamets, updated_at = NOW() WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        $this->prune($playthroughId, $keptSaves);

        return ['switched' => $switched, 'started' => $started, 'copied' => (int) $copied, 'branch' => $branchView];
    }

    /**
     * Returns NPCs to their state at the loaded save point and discards everything after it.
     *
     * NPCs created after the point are kept for their authored data and actor
     * links, so meeting the same placed actor again reuses its owner; without
     * an earlier copy they lose only their activation and generated documents
     * from after the point. Actor links (core_npc_actor) are never rewound:
     * a refid, above all a runtime (FF) one, may name another actor after a
     * load, so the current links stay and npc.add corrects them when the
     * actors appear. Hard-deleted owners are not recreated. The others get
     * the runtime of their latest copy at or before the point. Authored
     * columns, metadata.settings and any other extended_data key stay as they
     * are now. An NPC with no such copy keeps its current runtime, except when
     * the load switches playthrough: the previous playthrough's runtime is
     * parked first, and an NPC this playthrough has not saved starts from an
     * empty runtime. Context events after the point of this playthrough are
     * deleted. NPC task progress is rewound either way.
     *
     * @return array{switched: bool, started: bool, deleted: int, reset: int, restored: int, known_point: bool, events_discarded: int, branch: ?array<string, mixed>}
     */
    private function restoreRows(string $playthroughId, int $gamets, ?string $session, int $archiveGap, int $keptBranches): array
    {
        $connection = $this->connection();
        ['switched' => $switched, 'started' => $started] = $this->activate($playthroughId);
        // Opened before the first cut so every row it removes, cascades included, is captured.
        $branch = $this->openBranch($playthroughId, $gamets, 'load', $session, $archiveGap);
        $knownPoint = $connection->fetchOne(
            'SELECT 1 FROM core_save_point WHERE playthrough_id = :playthrough AND gamets <= :gamets LIMIT 1',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        ) !== false;

        // Later NPCs are kept now; deleted stays in the result, always 0, for callers that read it.
        $deleted = 0;
        if ($switched) {
            $this->clearRuntimeProjection();
        }
        $runtime = $this->historyRuntimeSql('l.state');
        $current = $this->npcRuntimeSql('n');
        $restored = (int) $connection->executeStatement(
            'UPDATE core_npc n SET ' . $this->runtimeAssignment('l.runtime')
            . ' FROM (SELECT DISTINCT ON (character_id) character_id, ' . $runtime . ' AS runtime FROM core_npc_runtime_history l '
            . 'WHERE l.playthrough_id = :playthrough AND l.saved_gamets <= :gamets ORDER BY character_id, saved_gamets DESC) l '
            . "WHERE n.character_id = l.character_id AND md5(({$current})::text) IS DISTINCT FROM md5(l.runtime::text)",
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        // Keep shared owners but clear runtime state that did not exist at this point.
        $future = "jsonb_build_object('created_gamets', n.created_gamets, "
            . "'metadata', jsonb_build_object('active', false), 'extended_data', '{}'::jsonb)";
        $reset = (int) $connection->executeStatement(
            'UPDATE core_npc n SET ' . $this->runtimeAssignment("({$future})")
            . ' WHERE n.created_gamets > :gamets AND NOT EXISTS ('
            . 'SELECT 1 FROM core_npc_runtime_history h WHERE h.playthrough_id = :playthrough '
            . 'AND h.character_id = n.character_id AND h.saved_gamets <= :gamets)'
            . " AND (({$current} - 'gamets_last_updated' - 'plugins_data') IS DISTINCT FROM ({$future})"
            . ' OR n.gamets_last_updated IS NOT NULL OR n.plugins_data IS NOT NULL)',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );

        $connection->executeStatement(
            'DELETE FROM core_npc_runtime_history WHERE playthrough_id = :playthrough AND saved_gamets > :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        $this->discardDynamicProfileCopiesAfter($playthroughId, $gamets);
        // A queued "Update profile now" was asked for a moment the load left; it is dropped, never carried over.
        $this->discardDynamicProfileRequests();
        $connection->executeStatement(
            'DELETE FROM core_save_point WHERE playthrough_id = :playthrough AND gamets > :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        $this->lockScheduleCharacters($playthroughId, $gamets);
        $eventsDiscarded = $this->discardEventsAfter($playthroughId, $gamets);
        $this->discardRequestedDiariesAfterSave($playthroughId, $gamets);
        $connection->executeStatement(
            "UPDATE core_context_event SET dialogue_status = 'cancelled', updated_at = NOW() "
            . "WHERE playthrough_id = :playthrough AND event_type = 'dialogue' AND dialogue_status = 'pending'",
            ['playthrough' => $playthroughId]
        );
        // NPC task marks are kept per playthrough across switches, so switching back to an earlier save rewinds its task progress too.
        $this->rewindTaskProgress($playthroughId, $gamets);
        $this->rewindScheduleOutcomes($playthroughId, $gamets);
        (new BglEncounterDAO($connection))->cutForLoad($playthroughId, $gamets);
        // Come-closer issues follow the loaded playthrough even when the load switches to it.
        ComeCloserIssuedDAO::rewind($playthroughId, $gamets);
        // A load drops every outstanding greeting lease, then cuts audible claims after this point.
        NpcGreetingDAO::rewind($playthroughId, $gamets);
        // Plugins' save-aware stores go back to the values they had at this point.
        PluginDataDAO::rewindSaveStore($playthroughId, $gamets);
        // Leases are per load, not timeline content, so they are dropped after the branch is closed.
        $branchView = $this->closeBranch($branch, $playthroughId, $keptBranches);
        NpcGreetingDAO::dropLeases($playthroughId);

        $connection->executeStatement(
            'UPDATE core_playthrough SET last_loaded_gamets = :gamets, last_loaded_session = :session, updated_at = NOW() '
            . 'WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId, 'gamets' => $gamets, 'session' => $session]
        );

        return [
            'switched' => $switched,
            'started' => $started,
            'deleted' => $deleted,
            'reset' => $reset,
            'restored' => $restored,
            'known_point' => $knownPoint,
            'events_discarded' => $eventsDiscarded,
            'branch' => $branchView,
        ];
    }

    /**
     * Puts a kept or unanswered rollback branch back when the player loads one of its saves; returns null for any other load.
     *
     * The archive holds the save points the rollback cut, with the exact game
     * time the DLL sends back when such a save is loaded, so a load at one of
     * them that no live save point matches belongs to that branch. The live
     * timeline must still hold the branch's starting save point; a later cut
     * before it removed that save point, and returning would leave a gap.
     * The rows after the start (the timeline played since) are cut first, by
     * the same rules as any load, so a long one is archived as a pending
     * branch in turn. The archived rows then go back with their own ids and
     * the branch becomes 'restored'; the caller's load to $gamets follows.
     * When a row cannot go back, everything here is undone and the load runs
     * as a plain one.
     *
     * @return array{branch: array<string, mixed>, left: array<string, mixed>}|null
     */
    private function returnToBranch(string $playthroughId, int $gamets, ?string $session, int $archiveGap, int $keptBranches): ?array
    {
        $connection = $this->connection();
        $scope = ['playthrough' => $playthroughId, 'gamets' => $gamets];
        if ($connection->fetchOne('SELECT 1 FROM core_save_point WHERE playthrough_id = :playthrough AND gamets = :gamets', $scope) !== false) {
            return null;
        }
        $branch = $connection->fetchAssociative(<<<'SQL'
            SELECT b.* FROM core_timeline_branch b
            WHERE b.playthrough_id = :playthrough AND b.cause IN ('load', 'save') AND b.status IN ('pending', 'kept')
                AND b.from_gamets < :gamets
                AND EXISTS (SELECT 1 FROM core_timeline_branch_row r WHERE r.branch_id = b.branch_id
                    AND r.table_name = 'core_save_point' AND r.row_data ->> 'gamets' = CAST(:gamets AS text))
                AND EXISTS (SELECT 1 FROM core_save_point s WHERE s.playthrough_id = b.playthrough_id AND s.gamets = b.from_gamets)
            ORDER BY b.created_at DESC, b.branch_id LIMIT 1 FOR UPDATE OF b
            SQL, $scope);
        if ($branch === false) {
            return null;
        }
        $branchId = (string) $branch['branch_id'];
        $connection->executeStatement('SAVEPOINT timeline_return');
        try {
            // Marked kept first, so the branch limit of the cut below never purges it.
            $connection->executeStatement("UPDATE core_timeline_branch SET status = 'kept' WHERE branch_id = :branch", ['branch' => $branchId]);
            $left = $this->restoreRows($playthroughId, (int) $branch['from_gamets'], $session, $archiveGap, $keptBranches);
            EditArchiveDAO::putBack($connection, $branchId);
            $returned = $connection->fetchAssociative(
                "UPDATE core_timeline_branch SET status = 'restored', decided_at = NOW() WHERE branch_id = :branch RETURNING *",
                ['branch' => $branchId]
            );
            $connection->executeStatement('RELEASE SAVEPOINT timeline_return');
        } catch (EditArchiveConflict|ConstraintViolationException $exception) {
            $connection->executeStatement('ROLLBACK TO SAVEPOINT timeline_return');
            Logger::log(Logger::WARN, 'SaveState', sprintf(
                'Timeline branch %s holds the loaded save at gamets %d but could not be put back (%s); the load runs as a plain one.',
                $branchId,
                $gamets,
                $exception::class
            ));

            return null;
        }

        return ['branch' => self::branchView($returned), 'left' => $left];
    }

    /**
     * Starts archiving the rows a rollback to $gamets is about to cut, when they span at least $archiveGap; returns the branch id or null.
     *
     * The span runs from $gamets to the newest context event or memory after
     * it. Nothing after the point, or a span under the threshold, means a
     * plain cut. Otherwise a pending branch is created and the transaction's
     * chim.timeline_branch setting names it, so the archive trigger copies
     * every row deleted from a timeline table until closeBranch().
     */
    private function openBranch(string $playthroughId, int $gamets, string $cause, ?string $session, int $archiveGap): ?string
    {
        if ($archiveGap <= 0) {
            return null;
        }
        $connection = $this->connection();
        $scope = ['playthrough' => $playthroughId, 'gamets' => $gamets];
        $newest = $connection->fetchOne(<<<'SQL'
            SELECT GREATEST(
                (SELECT MAX(gamets) FROM core_context_event WHERE playthrough_id = :playthrough AND gamets > :gamets),
                (SELECT MAX(gamets) FROM core_memory WHERE playthrough_id = :playthrough AND gamets > :gamets))
            SQL, $scope);
        if ($newest === null || $newest === false || (int) $newest - $gamets < $archiveGap) {
            return null;
        }
        $branch = (string) $connection->fetchOne(
            'INSERT INTO core_timeline_branch (branch_id, playthrough_id, from_gamets, to_gamets, cause, session_id) '
            . 'VALUES (gen_random_uuid(), :playthrough, :gamets, :newest, :cause, :session) RETURNING branch_id',
            $scope + ['newest' => (int) $newest, 'cause' => $cause, 'session' => $session]
        );
        $connection->fetchOne("SELECT set_config('chim.timeline_branch', :branch, true)", ['branch' => $branch]);

        return $branch;
    }

    /**
     * Stops archiving, records what the branch holds and keeps the playthrough's newest $keptBranches unanswered branches.
     *
     * Returns the branch view, or null when there was no branch or it captured
     * nothing (it is then removed).
     *
     * @return array<string, mixed>|null
     */
    private function closeBranch(?string $branch, string $playthroughId, int $keptBranches): ?array
    {
        if ($branch === null) {
            return null;
        }
        $connection = $this->connection();
        $connection->fetchOne("SELECT set_config('chim.timeline_branch', '', true)");
        $counts = array_map('intval', $connection->fetchAllKeyValue(
            'SELECT table_name, COUNT(*) FROM core_timeline_branch_row WHERE branch_id = :branch GROUP BY table_name ORDER BY table_name',
            ['branch' => $branch]
        ));
        if ($counts === []) {
            $connection->executeStatement('DELETE FROM core_timeline_branch WHERE branch_id = :branch', ['branch' => $branch]);

            return null;
        }
        $row = $connection->fetchAssociative(
            'UPDATE core_timeline_branch SET summary = CAST(:summary AS jsonb) WHERE branch_id = :branch RETURNING *',
            ['summary' => json_encode($counts, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT), 'branch' => $branch]
        );
        // Only unanswered branches count against the limit: a branch the player chose to keep is never purged, and a
        // deleted one holds no rows.
        $connection->executeStatement(
            'DELETE FROM core_timeline_branch WHERE playthrough_id = :playthrough AND branch_id IN ('
            . "SELECT branch_id FROM core_timeline_branch WHERE playthrough_id = :playthrough AND cause <> 'edit' AND status = 'pending' "
            . 'ORDER BY created_at DESC, branch_id OFFSET :keep)',
            ['playthrough' => $playthroughId, 'keep' => max(1, $keptBranches)]
        );
        // The records of deleted branches are kept for the page, up to a bound of their own.
        $connection->executeStatement(
            'DELETE FROM core_timeline_branch WHERE playthrough_id = :playthrough AND branch_id IN ('
            . "SELECT branch_id FROM core_timeline_branch WHERE playthrough_id = :playthrough AND cause <> 'edit' AND status = 'discarded' "
            . 'ORDER BY created_at DESC, branch_id OFFSET :keep)',
            ['playthrough' => $playthroughId, 'keep' => self::KEPT_DISCARDED_RECORDS]
        );

        return self::branchView($row);
    }

    /**
     * Lists the newest timeline branches of every playthrough, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function listTimelineBranches(int $limit = 50): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT b.*, p.active FROM core_timeline_branch b JOIN core_playthrough p USING (playthrough_id) '
            . "WHERE b.cause <> 'edit' "
            . 'ORDER BY b.created_at DESC, b.branch_id LIMIT :limit',
            ['limit' => max(1, min(200, $limit))]
        );

        return array_map(static fn (array $row): array => self::branchView($row) + ['active' => self::storedBoolean($row['active'], 'active')], $rows);
    }

    /**
     * Keeps or deletes a timeline branch; only its archived rows change, never the live timeline.
     *
     * keep marks it kept; delete purges its rows and marks it discarded. The
     * same answer again is accepted unchanged. A discarded branch cannot be
     * kept again (refused with discarded). With $playthroughId the branch
     * must belong to it (refused with not_found otherwise).
     *
     * @return array{outcome: string, reason?: string, changed?: bool, branch?: array<string, mixed>}
     * @throws InvalidArgumentException When the id or the decision is invalid.
     */
    public static function decideTimelineBranch(mixed $branchId, mixed $decision, ?string $playthroughId = null): array
    {
        $dao = self::getInstance();
        $dao->checkPlaythroughId($branchId, 'branch');
        if ($playthroughId !== null) {
            $dao->checkPlaythroughId($playthroughId);
        }
        if ($decision !== self::BRANCH_KEEP && $decision !== self::BRANCH_DELETE) {
            throw new InvalidArgumentException('The decision must be keep or delete.');
        }

        return $dao->connection()->transactional(static function (Connection $connection) use ($branchId, $decision, $playthroughId): array {
            $row = $connection->fetchAssociative(
                "SELECT * FROM core_timeline_branch WHERE branch_id = :branch AND cause <> 'edit' FOR UPDATE",
                ['branch' => $branchId]
            );
            if ($row === false || ($playthroughId !== null && (string) $row['playthrough_id'] !== $playthroughId)) {
                return ['outcome' => self::REJECTED, 'reason' => 'not_found'];
            }
            $target = $decision === self::BRANCH_KEEP ? 'kept' : 'discarded';
            if ($row['status'] === $target) {
                return ['outcome' => self::ACCEPTED, 'changed' => false, 'branch' => self::branchView($row)];
            }
            if ($row['status'] === 'discarded') {
                return ['outcome' => self::REJECTED, 'reason' => 'discarded', 'branch' => self::branchView($row)];
            }
            // A branch the player went back to is the live timeline again; it holds nothing to keep or delete.
            if ($row['status'] === 'restored') {
                return ['outcome' => self::REJECTED, 'reason' => 'restored', 'branch' => self::branchView($row)];
            }
            if ($target === 'discarded') {
                $connection->executeStatement('DELETE FROM core_timeline_branch_row WHERE branch_id = :branch', ['branch' => $branchId]);
            }
            $updated = $connection->fetchAssociative(
                'UPDATE core_timeline_branch SET status = :status, decided_at = NOW() WHERE branch_id = :branch RETURNING *',
                ['status' => $target, 'branch' => $branchId]
            );

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'branch' => self::branchView($updated)];
        });
    }

    /**
     * Describes one stored timeline branch for the DLL and the web page.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function branchView(array $row): array
    {
        $summary = is_string($row['summary']) ? json_decode($row['summary'], true, 4, JSON_THROW_ON_ERROR) : (array) $row['summary'];
        $from = (int) $row['from_gamets'];
        $to = (int) $row['to_gamets'];

        return [
            'branch_id' => (string) $row['branch_id'],
            'playthrough_id' => (string) $row['playthrough_id'],
            'cause' => (string) $row['cause'],
            'status' => (string) $row['status'],
            'from_gamets' => $from,
            'to_gamets' => $to,
            'days' => round(($to - $from) / self::GAMETS_PER_DAY, 2),
            'events' => (int) ($summary['core_context_event'] ?? 0),
            'memories' => (int) ($summary['core_memory'] ?? 0),
            'rows' => array_sum(array_map('intval', $summary)),
            'tables' => array_map('intval', $summary),
            'created_at' => (string) $row['created_at'],
            'decided_at' => $row['decided_at'] === null ? null : (string) $row['decided_at'],
        ];
    }

    /**
     * Locks the single control row and returns its revision.
     *
     * The row is created by the migration; when it is missing the schema is
     * not ready, and the server refuses to go on rather than restart the
     * revision from zero.
     *
     * @throws RuntimeException When the control row is missing.
     */
    private function lockControl(bool $exclusive): int
    {
        $revision = $this->connection()->fetchOne(
            'SELECT control_revision FROM core_timeline_control WHERE control_id = 1 ' . ($exclusive ? 'FOR UPDATE' : 'FOR SHARE')
        );
        if ($revision === false) {
            throw new RuntimeException('The core_timeline_control row is missing; run the database migrations before saving or loading.');
        }

        return (int) $revision;
    }

    /**
     * Returns the locked control revision with the active playthrough; call it with the control row locked.
     *
     * @return array{control_revision: int, playthrough_id: ?string}
     */
    private function readControl(int $revision): array
    {
        // Every change of the active playthrough happens under the control lock, so this read matches the revision.
        $active = $this->connection()->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');

        return ['control_revision' => $revision, 'playthrough_id' => $active === false ? null : (string) $active];
    }

    /**
     * Writes the new control revision; call it with the control row locked exclusively.
     */
    private function writeControl(int $revision): void
    {
        $this->connection()->executeStatement(
            'UPDATE core_timeline_control SET control_revision = :revision, updated_at = NOW() WHERE control_id = 1',
            ['revision' => $revision]
        );
    }

    /**
     * Refuses anything but a canonical lowercase UUID, without trimming or changing its case.
     *
     * @throws InvalidArgumentException When the ID is not one.
     */
    private function checkPlaythroughId(mixed $playthroughId, string $label = 'playthrough'): void
    {
        if (!is_string($playthroughId) || preg_match(self::UUID_PATTERN, $playthroughId) !== 1) {
            throw new InvalidArgumentException("The {$label} ID must be a lowercase UUID.");
        }
    }

    /**
     * Describes a playthrough's background from its row, with only the optional values named in $optional.
     *
     * @param array<string, mixed> $row
     * @param list<string> $optional
     * @return array{playthrough_id: string, background: string, revision: int, updated_at: ?string, speech_style?: string, bio_known_by_all?: bool, appearance?: string}
     */
    private function backgroundView(array $row, array $optional = []): array
    {
        $view = [
            'playthrough_id' => (string) $row['playthrough_id'],
            'background' => (string) $row['player_background'],
            'revision' => (int) $row['background_revision'],
            // Stored without a zone in UTC (Database runs sessions in UTC); sent with its zone, so browsers show local time.
            'updated_at' => $row['background_updated_at'] === null ? null
                : str_replace(' ', 'T', (string) $row['background_updated_at']) . 'Z',
        ];
        // The keys are added in a fixed order, whatever order they were asked in.
        if (in_array('speech_style', $optional, true)) {
            $view['speech_style'] = (string) $row['player_speech_style'];
        }
        if (in_array('bio_known_by_all', $optional, true)) {
            $view['bio_known_by_all'] = self::storedBoolean($row['player_bio_known_by_all'], 'player_bio_known_by_all');
        }
        if (in_array('appearance', $optional, true)) {
            $view['appearance'] = (string) $row['player_appearance'];
        }

        return $view;
    }

    /**
     * Makes the playthrough the active one; tells whether that replaced another one and whether it was seen for the first time.
     *
     * Switching parks the live runtime under the playthrough that is leaving.
     * Its history and save points stay. The caller then either projects that
     * park (a save) or restores the loaded history (a load). Authored NPC
     * columns and global settings are not moved.
     *
     * @return array{switched: bool, started: bool}
     */
    private function activate(string $playthroughId): array
    {
        $connection = $this->connection();
        $active = $connection->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active FOR UPDATE');
        if ($active !== false && (string) $active === $playthroughId) {
            return ['switched' => false, 'started' => false];
        }

        if ($active !== false) {
            $this->parkRuntime((string) $active);
            $connection->executeStatement('UPDATE core_playthrough SET active = FALSE, updated_at = NOW() WHERE active');
        }
        // xmax is 0 only on a row this statement inserted, so it tells a new playthrough from a known one.
        $inserted = $connection->fetchOne(
            'INSERT INTO core_playthrough (playthrough_id, active, created_at, updated_at) VALUES (:playthrough, TRUE, NOW(), NOW()) '
            . 'ON CONFLICT (playthrough_id) DO UPDATE SET active = TRUE, updated_at = NOW() RETURNING (xmax = 0)',
            ['playthrough' => $playthroughId]
        );

        return ['switched' => $active !== false, 'started' => (bool) $inserted];
    }

    /**
     * Deletes the playthrough's context events, long-term memories, quest milestones and dynamic Oghma appends after a game time.
     *
     * Returns how many context events were deleted. Rows of other
     * playthroughs are left alone.
     */
    private function discardEventsAfter(string $playthroughId, int $gamets): int
    {
        // Background Life samples, runs, letters, courier receipts, tasks, ledger rows and conversations, and NPC diary entries of any source, after the save point describe a future that did not happen.
        // Courier receipts go first: one can be newer than the letter it belongs to, and deleting that letter cascades to every receipt of it.
        foreach (['core_bgl_position', 'core_bgl_history', 'core_bgl_run', 'core_npc_diary', 'core_bgl_letter_courier_receipt', 'core_bgl_letter', 'core_bgl_task', 'core_bgl_ledger',
            'core_bgl_conversation'] as $table) {
            $this->connection()->executeStatement(
                "DELETE FROM {$table} WHERE playthrough_id = :playthrough AND gamets > :gamets",
                ['playthrough' => $playthroughId, 'gamets' => $gamets]
            );
        }
        // Long-term memories belong to the same discarded future as the events they came from.
        $this->connection()->executeStatement(
            'DELETE FROM core_memory WHERE playthrough_id = :playthrough AND gamets > :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        // A meeting decided later is decided again on this timeline; its memory and event went with the rows above.
        $this->connection()->executeStatement(
            'UPDATE core_npc_schedule SET meeting_outcome = NULL, meeting_outcome_at = NULL '
            . 'WHERE playthrough_id = :playthrough AND meeting_outcome_at > :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        // Quest milestones reached later did not happen on this timeline; their Oghma appends go with them (cascade),
        // as does any other game-made append after this point. A fact the player added by hand (source manual) is
        // their own decision, not a game event, so it stays through a rollback.
        $this->connection()->executeStatement(
            'DELETE FROM core_game_milestone WHERE playthrough_id = :playthrough AND gamets > :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        $this->connection()->executeStatement(
            "DELETE FROM core_oghma_update WHERE playthrough_id = :playthrough AND gamets > :gamets AND source <> 'manual'",
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        // An append that also required a stage reached later loses its support with it.
        QuestMilestoneDAO::dropUnsupported($this->connection(), $playthroughId);

        return (int) $this->connection()->executeStatement(
            'DELETE FROM core_context_event WHERE playthrough_id = :playthrough AND gamets > :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
    }

    /**
     * Deletes requested NPC diaries started after the loaded save was made, and the memories copied from them.
     *
     * A requested diary carries the game time of its newest source line, not of the moment it was asked for,
     * so asking for one after saving leaves an entry discardEventsAfter() keeps. The save point recorded at
     * exactly $gamets tells when that save was made; an entry started later belongs to the discarded future.
     * Nothing is deleted when no save point was recorded at $gamets.
     */
    private function discardRequestedDiariesAfterSave(string $playthroughId, int $gamets): void
    {
        // A narrator can write about older events after the save, even at the same game time.
        $this->connection()->executeStatement(
            'DELETE FROM core_narrator_diary WHERE playthrough_id = :playthrough AND (gamets > :gamets OR written_at > '
            . '(SELECT MAX(created_at) FROM core_save_point WHERE playthrough_id = :playthrough AND gamets = :gamets))',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        $scope = ['playthrough' => $playthroughId, 'gamets' => $gamets, 'requested' => 'requested', 'memory' => 'npc_diary'];
        $this->connection()->executeStatement(
            'WITH saved AS (SELECT MAX(created_at) AS at FROM core_save_point WHERE playthrough_id = :playthrough AND gamets = :gamets), '
            . 'gone AS (DELETE FROM core_npc_diary d USING saved WHERE d.playthrough_id = :playthrough AND d.source = :requested '
            . 'AND saved.at IS NOT NULL AND d.started_at > saved.at RETURNING d.id) '
            . 'DELETE FROM core_memory m USING gone WHERE m.playthrough_id = :playthrough AND m.source_type = :memory '
            . 'AND m.source_key = gone.id::text',
            $scope
        );
    }

    /**
     * Keeps the newest $keptSaves save points and the history needed to restore each of them.
     *
     * An NPC unchanged for a long time has its only copy at an old save, and
     * that copy is still its state at every newer save. So for each NPC the
     * latest copy at or before the oldest kept save point survives.
     */
    private function prune(string $playthroughId, int $keptSaves): void
    {
        $connection = $this->connection();
        $oldestKept = $connection->fetchOne(
            'SELECT gamets FROM core_save_point WHERE playthrough_id = :playthrough ORDER BY gamets DESC LIMIT 1 OFFSET :skip',
            ['playthrough' => $playthroughId, 'skip' => $keptSaves - 1]
        );
        if ($oldestKept === false) {
            return;
        }

        $connection->executeStatement(
            'DELETE FROM core_save_point WHERE playthrough_id = :playthrough AND gamets < :oldest',
            ['playthrough' => $playthroughId, 'oldest' => $oldestKept]
        );
        $connection->executeStatement(
            'DELETE FROM core_npc_runtime_history h WHERE h.playthrough_id = :playthrough AND h.saved_gamets < :oldest AND EXISTS ('
            . 'SELECT 1 FROM core_npc_runtime_history k WHERE k.playthrough_id = h.playthrough_id AND k.character_id = h.character_id '
            . 'AND k.saved_gamets > h.saved_gamets AND k.saved_gamets <= :oldest)',
            ['playthrough' => $playthroughId, 'oldest' => $oldestKept]
        );
    }

    /**
     * Records the NPC task progress mark of this save and keeps the playthrough's newest $keptSaves marks.
     *
     * Completions are written under the shared control lock this save holds
     * exclusively, so the highest number now is exactly what the save holds.
     * Marks at or after $gamets belong to a discarded future of this timeline,
     * as for save points; marks of other playthroughs are left alone, so
     * their retention is the one of their own last save.
     *
     * A save that switches to this playthrough follows a load the server
     * never saw, so which save the game loaded is unknown. So does a save of
     * the same playthrough at a game time before one of its retained marks:
     * game time only goes back through a load, and a seen load would have
     * dropped that mark. Either way the progress is first rewound as for a
     * load at $gamets (rewindTaskProgress()): what is above the newest
     * retained mark at or before it was in no save the server recorded and
     * goes. This is not the loaded save's exact state: if the game loaded an
     * older save, completions up to that mark stay, and a completion made
     * after the missed load goes too. A missed load followed by a save at the
     * same game time as a retained mark, or later than every retained mark,
     * cannot be told from no load at all and is not rewound.
     */
    private function markTaskProgress(string $playthroughId, int $gamets, int $keptSaves, bool $switched): void
    {
        $connection = $this->connection();
        $missedLoad = !$switched && $connection->fetchOne(
            'SELECT 1 FROM core_npc_task_save_mark WHERE playthrough_id = :playthrough AND gamets > :gamets LIMIT 1',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        ) !== false;
        if ($switched || $missedLoad) {
            $this->rewindTaskProgress($playthroughId, $gamets);
        }
        $connection->executeStatement(
            'DELETE FROM core_npc_task_save_mark WHERE playthrough_id = :playthrough AND gamets >= :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        $connection->executeStatement(
            'INSERT INTO core_npc_task_save_mark (playthrough_id, gamets, progress_watermark) '
            . 'SELECT :playthrough, :gamets, COALESCE(MAX(progress_seq), 0) FROM core_npc_task_progress WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        // A NULL bound, while there are fewer marks than kept saves, deletes nothing. Retention, not a rollback, so never archived.
        $this->withoutArchive(static fn () => $connection->executeStatement(
            'DELETE FROM core_npc_task_save_mark WHERE playthrough_id = :playthrough AND gamets < ('
            . 'SELECT gamets FROM core_npc_task_save_mark WHERE playthrough_id = :playthrough ORDER BY gamets DESC LIMIT 1 OFFSET :skip)',
            ['playthrough' => $playthroughId, 'skip' => $keptSaves - 1]
        ));
    }

    /**
     * Runs a delete that is not part of the rollback cut while a branch is open, without archiving what it removes.
     */
    private function withoutArchive(callable $work): void
    {
        $connection = $this->connection();
        $branch = (string) $connection->fetchOne("SELECT current_setting('chim.timeline_branch', true)");
        if ($branch === '') {
            $work();

            return;
        }
        $connection->fetchOne("SELECT set_config('chim.timeline_branch', '', true)");
        $work();
        // A failure above rolls the transaction back, setting included, so the setting is only restored after success.
        $connection->fetchOne("SELECT set_config('chim.timeline_branch', :branch, true)", ['branch' => $branch]);
    }

    /**
     * Rewinds the playthrough's NPC task progress to the save loaded at $gamets, and drops the marks after it.
     *
     * The exact mark of ($playthroughId, $gamets) is used when it is retained;
     * otherwise (a save the server never heard of, or one pruned by
     * retention) the newest earlier one, and with none every completion of
     * the playthrough goes. That can reopen a task the save had complete, but
     * may retain a completion from a different branch when the target mark is missing. Marks after $gamets
     * describe a discarded future: a later completion takes a higher number,
     * so leaving them would let loading such a save keep it. Authored task
     * definitions and withdrawals (core_npc_task) are not save state and stay.
     */
    private function rewindTaskProgress(string $playthroughId, int $gamets): void
    {
        $connection = $this->connection();
        $connection->executeStatement(
            'DELETE FROM core_npc_task_progress WHERE playthrough_id = :playthrough AND progress_seq > COALESCE(('
            . 'SELECT m.progress_watermark FROM core_npc_task_save_mark m WHERE m.playthrough_id = :playthrough '
            . 'AND m.gamets <= :gamets ORDER BY m.gamets DESC LIMIT 1), 0)',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        $connection->executeStatement(
            'DELETE FROM core_npc_task_save_mark WHERE playthrough_id = :playthrough AND gamets > :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
    }

    /** Captures NPC routines and closed schedule outcomes. Open dispatches are never restored as authority. */
    private function markScheduleOutcomes(string $playthroughId, int $gamets, int $keptSaves, bool $switched): void
    {
        $db = $this->connection();
        $scope = ['playthrough' => $playthroughId, 'gamets' => $gamets];
        if ($switched || $db->fetchOne(
            'SELECT 1 FROM core_npc_schedule_save_mark WHERE playthrough_id = :playthrough AND gamets > :gamets LIMIT 1',
            $scope
        ) !== false) {
            $this->rewindScheduleOutcomes($playthroughId, $gamets);
        }
        $db->executeStatement(
            'INSERT INTO core_npc_schedule_save_mark (playthrough_id, gamets, outcomes, routines) '
            . "SELECT :playthrough, :gamets, COALESCE(jsonb_agg(to_jsonb(o)), '[]'::jsonb), "
            . "(SELECT COALESCE(jsonb_agg(to_jsonb(s)), '[]'::jsonb) FROM core_npc_schedule s "
            . "WHERE s.playthrough_id = :playthrough AND s.origin <> 'author') "
            . "FROM core_npc_schedule_occurrence o WHERE playthrough_id = :playthrough AND state IN ('arrived', 'missed') "
            . 'ON CONFLICT (playthrough_id, gamets) DO UPDATE SET outcomes = EXCLUDED.outcomes, routines = EXCLUDED.routines',
            $scope
        );
        $db->executeStatement(
            'DELETE FROM core_npc_schedule_save_mark WHERE playthrough_id = :playthrough AND gamets < ('
            . 'SELECT gamets FROM core_npc_schedule_save_mark WHERE playthrough_id = :playthrough ORDER BY gamets DESC LIMIT 1 OFFSET :skip)',
            ['playthrough' => $playthroughId, 'skip' => $keptSaves - 1]
        );
    }

    /**
     * Takes, lowest ID first, the schedule lock of every character whose schedule rows this save or load will touch.
     *
     * Runs before the first statement that writes core_npc_schedule (the meeting outcome reset in discardEventsAfter),
     * so the transaction holds every character lock before any schedule row lock, like every meetup writer. The set is
     * the one rewindScheduleOutcomes() locks (non-author rows and the snapshot's routines) plus the characters whose
     * meeting was decided after the point; its own lock calls then re-enter locks already held.
     */
    private function lockScheduleCharacters(string $playthroughId, int $gamets): void
    {
        $db = $this->connection();
        $characters = array_map('intval', $db->fetchFirstColumn(
            "SELECT DISTINCT character_id FROM core_npc_schedule WHERE playthrough_id = :playthrough "
            . "AND (origin <> 'author' OR meeting_outcome_at > :gamets) "
            . "UNION SELECT DISTINCT (r->>'character_id')::bigint FROM core_npc_schedule_save_mark m "
            . 'CROSS JOIN LATERAL jsonb_array_elements(m.routines) r WHERE m.playthrough_id = :playthrough AND m.gamets = :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        ));
        sort($characters);
        $dao = new NpcScheduleDAO($db);
        foreach ($characters as $character) {
            $dao->lockCharacter($character);
        }
    }

    /** Restores only the identified save's closed outcomes and invalidates all open tokens for that playthrough. */
    private function rewindScheduleOutcomes(string $playthroughId, int $gamets): void
    {
        $db = $this->connection();
        $scope = ['playthrough' => $playthroughId, 'gamets' => $gamets];
        // A meeting outcome decided at or before the load point keeps its event and memory (discardEventsAfter keeps
        // both), so it survives a snapshot taken before it was decided; otherwise the meeting would be decided twice.
        // It is the same appointment while the meeting terms match, whatever the revision: a later rename or switch-off
        // keeps the outcome in write(), so it keeps it here too.
        $decided = [];
        foreach ($db->fetchAllAssociative(
            'SELECT schedule_id, meeting_outcome, meeting_outcome_at, ' . implode(', ', NpcScheduleDAO::MEETING_TERMS) . "
               FROM core_npc_schedule
              WHERE playthrough_id = ? AND origin <> 'author' AND meeting_outcome IS NOT NULL AND meeting_outcome_at <= ?",
            [$playthroughId, $gamets]
        ) as $row) {
            $decided[(int) $row['schedule_id']] = $row;
        }
        $routines = $db->fetchOne('SELECT routines FROM core_npc_schedule_save_mark WHERE playthrough_id = ? AND gamets = ?',
            [$playthroughId, $gamets]);
        $dao = new NpcScheduleDAO($db);
        $routines = json_decode($routines ?: '[]', true, 32, JSON_THROW_ON_ERROR);
        // Every character lock before any row lock, lowest ID first like every meetup writer: the NPCs whose rows the
        // DELETE below removes and those the snapshot restores. A writer holding a character's lock has then finished
        // its row locks before the load touches that character's rows, so a load never waits on one in a cycle; the
        // per-routine calls below re-enter locks this transaction already holds.
        $characters = array_map('intval', $db->fetchFirstColumn(
            "SELECT DISTINCT character_id FROM core_npc_schedule WHERE playthrough_id = ? AND origin <> 'author'",
            [$playthroughId]
        ));
        foreach ($routines as $routine) {
            $characters[] = (int) $routine['character_id'];
        }
        $characters = array_values(array_unique($characters));
        sort($characters);
        foreach ($characters as $character) {
            $dao->lockCharacter($character);
        }
        // A later player edit wins over a saved NPC routine, including time conflicts.
        $db->executeStatement("DELETE FROM core_npc_schedule WHERE playthrough_id = :playthrough AND origin <> 'author'",
            ['playthrough' => $playthroughId]);
        foreach ($routines as $routine) {
            $routine['recurrence'] ??= 'daily';
            $kept = $decided[(int) $routine['schedule_id']] ?? null;
            if ($kept !== null && ($routine['meeting_outcome'] ?? null) === null) {
                $same = true;
                foreach (NpcScheduleDAO::MEETING_TERMS as $term) {
                    $same = $same && (isset($kept[$term]) ? (string) $kept[$term] : null)
                        === (isset($routine[$term]) ? (string) $routine[$term] : null);
                }
                if ($same) {
                    $routine['meeting_outcome'] = $kept['meeting_outcome'];
                    $routine['meeting_outcome_at'] = (int) $kept['meeting_outcome_at'];
                }
            }
            $character = $routine['character_id'];
            $dao->lockCharacter($character);
            $current = $dao->listForCharacter($playthroughId, $character);
            if (count($current) >= NpcScheduleDAO::MAX_PER_CHARACTER) {
                continue;
            }
            foreach ($current as $existing) {
                if ($existing['schedule_id'] === $routine['schedule_id']) {
                    continue 2;
                }
                if ($existing['enabled'] && $routine['enabled'] &&
                    \Chim\Managers\ScheduleManager\ScheduleClock::overlaps($routine, $existing)) {
                    $routine['enabled'] = false;
                }
            }
            $db->executeStatement('INSERT INTO core_npc_schedule SELECT * FROM jsonb_populate_record(NULL::core_npc_schedule, ?::jsonb)',
                [json_encode($routine, JSON_THROW_ON_ERROR)]);
        }
        // A restored meetup half whose other half was not restored (skipped, or switched off for an overlap) or is off
        // would set off alone and count a no-show: it is switched off too. Its rows' locks are held from above.
        $db->executeStatement(
            "UPDATE core_npc_schedule s SET enabled = FALSE, revision = s.revision + 1
              WHERE s.playthrough_id = :playthrough AND s.origin <> 'author' AND s.enabled AND s.meet_link IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM core_npc_schedule p WHERE p.playthrough_id = s.playthrough_id
                    AND p.character_id = s.meet_partner_id AND p.meet_link = s.meet_link AND p.enabled)",
            ['playthrough' => $playthroughId]
        );
        $db->executeStatement('DELETE FROM core_npc_schedule_occurrence WHERE playthrough_id = :playthrough', ['playthrough' => $playthroughId]);
        $db->executeStatement(
            'INSERT INTO core_npc_schedule_occurrence SELECT outcome.* FROM core_npc_schedule_save_mark m '
            . 'CROSS JOIN LATERAL jsonb_populate_recordset(NULL::core_npc_schedule_occurrence, m.outcomes) outcome '
            . 'WHERE m.playthrough_id = :playthrough AND m.gamets = :gamets',
            $scope
        );
        $db->executeStatement(
            'DELETE FROM core_npc_schedule_save_mark WHERE playthrough_id = :playthrough AND gamets > :gamets',
            $scope
        );
    }

    /**
     * Deletes the dynamic profile copies of one playthrough made after a game time: they belong to a discarded future.
     *
     * A copy made exactly at the point stays, so the update just before a
     * save can still be reverted after loading that save.
     */
    private function discardDynamicProfileCopiesAfter(string $playthroughId, int $gamets): void
    {
        $this->connection()->executeStatement(
            'DELETE FROM core_npc_dynamic_profile_history WHERE playthrough_id = :playthrough AND updated_gamets > :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
    }

    /**
     * Drops every queued "Update profile now" request; a load or a playthrough switch never carries one over.
     */
    private function discardDynamicProfileRequests(): void
    {
        $this->connection()->executeStatement('DELETE FROM core_npc_biography_request');
    }

    /**
     * Returns the SQL jsonb of the runtime fields on one core_npc alias.
     *
     * Authored columns, metadata.settings and metadata.voice_type_rid are left
     * out. A missing generated document is simply absent from extended_data.
     */
    private function npcRuntimeSql(string $alias): string
    {
        return 'jsonb_build_object('
            . "'created_gamets', {$alias}.created_gamets, 'gamets_last_updated', {$alias}.gamets_last_updated, "
            . "'metadata', jsonb_strip_nulls(jsonb_build_object("
            . "'active', CASE WHEN jsonb_typeof({$alias}.metadata) = 'object' THEN {$alias}.metadata->'active' ELSE NULL END, "
            . "'activation_reason', CASE WHEN jsonb_typeof({$alias}.metadata) = 'object' THEN {$alias}.metadata->'activation_reason' ELSE NULL END)), "
            . "'extended_data', (SELECT COALESCE(jsonb_object_agg(e.key, e.value), '{}'::jsonb) FROM jsonb_each("
            . "CASE WHEN jsonb_typeof({$alias}.extended_data) = 'object' THEN {$alias}.extended_data ELSE '{}'::jsonb END) e "
            . 'WHERE e.key IN ' . self::RUNTIME_EXTENDED_KEYS . '), '
            . "'plugins_data', CASE WHEN jsonb_typeof({$alias}.plugins_data) = 'object' THEN {$alias}.plugins_data ELSE 'null'::jsonb END)";
    }

    /**
     * Returns only approved runtime keys from a persisted document.
     *
     * The same filter protects shared profile values even if a copied row contains extra keys.
     */
    private function historyRuntimeSql(string $state): string
    {
        $runtime = 'jsonb_build_object('
            . "'created_gamets', {$state}->'created_gamets', 'gamets_last_updated', {$state}->'gamets_last_updated', "
            . "'metadata', jsonb_strip_nulls(jsonb_build_object("
            . "'active', {$state}->'metadata'->'active', 'activation_reason', {$state}->'metadata'->'activation_reason')), "
            . "'extended_data', (SELECT COALESCE(jsonb_object_agg(e.key, e.value), '{}'::jsonb) FROM jsonb_each("
            . "CASE WHEN jsonb_typeof({$state}->'extended_data') = 'object' THEN {$state}->'extended_data' ELSE '{}'::jsonb END) e "
            . 'WHERE e.key IN ' . self::RUNTIME_EXTENDED_KEYS . '), '
            . "'plugins_data', CASE WHEN jsonb_typeof({$state}->'plugins_data') = 'object' THEN {$state}->'plugins_data' ELSE 'null'::jsonb END)";

        return $runtime;
    }

    /**
     * Returns the SET list that writes a runtime jsonb onto core_npc n.
     *
     * metadata.settings and extended_data keys outside the runtime list are kept.
     */
    private function runtimeAssignment(string $runtime): string
    {
        return "created_gamets = CASE WHEN {$runtime}->'created_gamets' IS NULL OR jsonb_typeof({$runtime}->'created_gamets') = 'null' THEN NULL "
            . "ELSE ({$runtime}->>'created_gamets')::bigint END, "
            . "gamets_last_updated = CASE WHEN {$runtime}->'gamets_last_updated' IS NULL OR jsonb_typeof({$runtime}->'gamets_last_updated') = 'null' THEN NULL "
            . "ELSE ({$runtime}->>'gamets_last_updated')::numeric END, "
            . "metadata = ((CASE WHEN jsonb_typeof(n.metadata) = 'object' THEN n.metadata ELSE '{}'::jsonb END) - 'active' - 'activation_reason') "
            . "|| COALESCE({$runtime}->'metadata', '{}'::jsonb), "
            . "extended_data = ((CASE WHEN jsonb_typeof(n.extended_data) = 'object' THEN n.extended_data ELSE '{}'::jsonb END) "
            . "- 'middle_term_memory' - 'dynamic_biography' - 'state' - 'inventory' - 'factions') "
            . "|| COALESCE({$runtime}->'extended_data', '{}'::jsonb), "
            . "plugins_data = CASE WHEN jsonb_typeof({$runtime}->'plugins_data') = 'object' THEN {$runtime}->'plugins_data' ELSE NULL END";
    }

    /**
     * Stores the live runtime under one playthrough so a later return can project it.
     */
    private function parkRuntime(string $playthroughId): void
    {
        $runtime = $this->npcRuntimeSql('n');
        $this->connection()->executeStatement(
            'INSERT INTO core_npc_runtime (playthrough_id, character_id, state_hash, state) '
            . "SELECT :playthrough, n.character_id, md5(({$runtime})::text), {$runtime} FROM core_npc n "
            . 'ON CONFLICT (playthrough_id, character_id) DO UPDATE SET state_hash = EXCLUDED.state_hash, state = EXCLUDED.state '
            . 'WHERE core_npc_runtime.state_hash IS DISTINCT FROM EXCLUDED.state_hash',
            ['playthrough' => $playthroughId]
        );
    }

    /**
     * Puts a playthrough's parked runtime onto core_npc, and clears NPCs it has never parked.
     */
    private function projectStoredRuntime(string $playthroughId): void
    {
        $current = $this->npcRuntimeSql('n');
        $stored = $this->historyRuntimeSql('r.state');
        $this->connection()->executeStatement(
            'UPDATE core_npc n SET ' . $this->runtimeAssignment('r.runtime')
            . ' FROM (SELECT character_id, ' . $stored . ' AS runtime, state_hash FROM core_npc_runtime r '
            . 'WHERE r.playthrough_id = :playthrough) r '
            . "WHERE n.character_id = r.character_id AND md5(({$current})::text) IS DISTINCT FROM md5(r.runtime::text)",
            ['playthrough' => $playthroughId]
        );
        $this->clearRuntimeProjection(
            'NOT EXISTS (SELECT 1 FROM core_npc_runtime r WHERE r.playthrough_id = :playthrough AND r.character_id = n.character_id)',
            ['playthrough' => $playthroughId]
        );
    }

    /**
     * Removes per-playthrough runtime from the live NPC rows, leaving authored data and settings.
     *
     * $where restricts the rows. It is a fixed fragment from this class, not a caller value.
     *
     * @param array<string, mixed> $parameters
     */
    private function clearRuntimeProjection(string $where = 'TRUE', array $parameters = []): void
    {
        $this->connection()->executeStatement(
            'UPDATE core_npc n SET created_gamets = NULL, gamets_last_updated = NULL, '
            . "metadata = CASE WHEN jsonb_typeof(n.metadata) = 'object' THEN n.metadata - 'active' - 'activation_reason' ELSE n.metadata END, "
            . "extended_data = CASE WHEN jsonb_typeof(n.extended_data) = 'object' THEN n.extended_data "
            . "- 'middle_term_memory' - 'dynamic_biography' - 'state' - 'inventory' - 'factions' ELSE n.extended_data END, "
            . "plugins_data = NULL WHERE ({$where}) AND ("
            . 'n.created_gamets IS NOT NULL OR n.gamets_last_updated IS NOT NULL OR n.plugins_data IS NOT NULL '
            . "OR jsonb_exists_any(n.metadata, ARRAY['active', 'activation_reason']) "
            . "OR jsonb_exists_any(n.extended_data, ARRAY['middle_term_memory', 'dynamic_biography', 'state', 'inventory', 'factions']))",
            $parameters
        );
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
            'Database::boot() must be called before saving or restoring playthroughs.'
        );
    }
}
