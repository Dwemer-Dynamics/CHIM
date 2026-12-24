<?php

/**
 * Deletes one inactive playthrough (a "save" in the UI) and every row that belongs to it, in one transaction.
 *
 * The tables come from information_schema at run time: every base table of the current schema with a
 * playthrough_id column, ordered so a table that references another one is emptied first. KNOWN_TABLES is the
 * reviewed list of those tables; a guard test fails when the schema gains a playthrough table that is not in it, so
 * each new one is looked at before it ships. A table found at run time that is not in the list is still deleted and
 * reported under "unlisted". Where playthrough_id allows NULL (core_location keeps the shared catalog that way), only
 * this playthrough's rows go. Rows of tables without the column that cascade from these rows (timeline branch rows,
 * receipts) go with them through their foreign keys.
 *
 * The transaction takes the core_timeline_control row exclusively first, the lock every save, load and switch takes,
 * so a delete cannot interleave with one, and a lock timeout makes it fail instead of waiting behind a long write.
 * The active playthrough is refused. The row is read FOR UPDATE, and the confirmation must be its label (the save
 * name or character name, when a later migration adds them) or its short ID. The delete is recorded in
 * core_edit_audit under the active playthrough, because the audit row of the deleted one would go with it.
 * Everything here is database-only: the caller makes the safety backup before calling delete().
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Database;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;

final class PlaythroughDeleteDAO
{
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';

    // Characters of the short ID shown in the UI and accepted as the confirmation.
    public const SHORT_ID_LENGTH = 8;

    /**
     * Every table with a playthrough_id column on a fully migrated database, reviewed for this delete.
     *
     * core_location and core_assistant_conversation allow a NULL playthrough_id for shared rows; only this
     * playthrough's rows go. core_playthrough_copy and its recovery hold copies of this playthrough only.
     *
     * Add a new playthrough table here once you have checked that deleting its rows with the playthrough is right.
     */
    public const KNOWN_TABLES = [
        'core_action_offer_capture',
        'core_action_receipt',
        'core_ai_quest',
        'core_ai_quest_activation',
        'core_ai_quest_asset_sync',
        'core_ai_quest_definition',
        'core_assistant_conversation',
        'core_bard_song',
        'core_bgl_conversation',
        'core_bgl_encounter',
        'core_bgl_encounter_hold',
        'core_bgl_encounter_loot',
        'core_bgl_encounter_participant',
        'core_bgl_encounter_receipt',
        'core_bgl_encounter_transition',
        'core_bgl_history',
        'core_bgl_item_price',
        'core_bgl_ledger',
        'core_bgl_letter',
        'core_bgl_letter_courier_receipt',
        'core_bgl_merchant',
        'core_bgl_position',
        'core_bgl_run',
        'core_bgl_task',
        'core_character_creation',
        'core_combat_bark',
        'core_come_closer_issued',
        'core_companion_reading',
        'core_context_event',
        'core_director_moment',
        'core_director_scene_note',
        'core_director_scene_plan',
        'core_edit_audit',
        'core_plugin_actor_fact',
        'core_plugin_actor_state',
        'core_plugin_override',
        'core_plugin_request',
        'core_plugin_save_store',
        'core_game_milestone',
        'core_interact_run',
        'core_location',
        'core_location_state',
        'core_location_visited',
        'core_memory',
        'core_memory_recall_audit',
        'core_narrator_authored',
        'core_narrator_checkpoint',
        'core_narrator_definition',
        'core_narrator_diary',
        'core_narrator_diary_setting',
        'core_narrator_diary_target',
        'core_narrator_draft',
        'core_narrator_generation',
        'core_narrator_npc_action',
        'core_narrator_observed',
        'core_narrator_quest_comment',
        'core_narrator_quest_occurrence',
        'core_narrator_transcript',
        'core_narrator_welcome',
        'core_npc_biography_request',
        'core_npc_diary',
        'core_npc_dynamic_profile_history',
        'core_npc_greeting',
        'core_npc_perception',
        'core_npc_private_thought',
        'core_npc_plan',
        'core_npc_runtime',
        'core_npc_runtime_history',
        'core_npc_schedule',
        'core_npc_schedule_execution',
        'core_npc_schedule_occurrence',
        'core_npc_schedule_save_mark',
        'core_npc_script_trigger',
        'core_npc_sentiment_snapshot',
        'core_npc_sentiment_recalculation',
        'core_npc_task',
        'core_npc_task_destination_run',
        'core_npc_task_progress',
        'core_npc_task_save_mark',
        'core_npc_trigger_happening',
        'core_oghma_gameplay_contact',
        'core_oghma_gameplay_state',
        'core_oghma_rumor_scan',
        'core_oghma_update',
        'core_player_diary',
        'core_player_diary_receipt',
        'core_player_diary_setting',
        'core_playthrough_copy',
        'core_playthrough_copy_recovery',
        'core_save_point',
        'core_scene_note',
        'core_skyrim_stat_snapshot',
        'core_soulgaze_image',
        'core_timeline_branch',
        'core_vanilla_quest_decision',
        'core_vision_description',
        'core_wait_diary_job',
    ];

    /**
     * Reviewed playthrough tables whose rows outlive a deleted playthrough; delete() leaves them alone.
     *
     * core_character_creation holds Character Creator recipes for shared NPCs. Its playthrough_id only marks where the
     * NPC was placed, and the save files can still bring that placement back.
     */
    public const KEPT_TABLES = ['core_character_creation'];

    // How long the delete waits for a lock before it fails.
    private const LOCK_TIMEOUT = '10s';

    // Only the canonical lowercase form, as PlaythroughDAO accepts it.
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    // The longest confirmation read; a label is at most 80 characters.
    private const MAX_CONFIRM_LENGTH = 200;

    /**
     * Lists the inactive playthroughs with what deleting each one would lose, newest first.
     *
     * label here is the save name, else the character name, else "Save" and the short ID; the route replaces it with
     * the shared SaveLabel. The name columns are '' (and level and last_played_at null) on a database without them.
     *
     * @return list<array{playthrough_id: string, short_id: string, label: string, save_name: string, character_name: string,
     *     character_race: string, character_level: ?int, last_played_at: ?string, created_at: string, updated_at: string,
     *     last_gamets: ?int, events: int, memories: int, diaries: int, save_points: int}>
     */
    public static function inactive(): array
    {
        $connection = self::connection();
        $count = static function (string $table, string $alias) use ($connection): string {
            if ($connection->fetchOne('SELECT to_regclass(:table)', ['table' => $table]) === null) {
                return '0';
            }

            return "(SELECT COUNT(*) FROM {$table} {$alias} WHERE {$alias}.playthrough_id = p.playthrough_id)";
        };
        $events = $count('core_context_event', 'e');
        $memories = $count('core_memory', 'm');
        $diaries = $count('core_npc_diary', 'd') . ' + ' . $count('core_player_diary', 'pd');
        $savePoints = $count('core_save_point', 's');
        $lastEvent = $connection->fetchOne("SELECT to_regclass('core_context_event')") === null
            ? 'NULL'
            : '(SELECT MAX(e.gamets) FROM core_context_event e WHERE e.playthrough_id = p.playthrough_id)';
        $rows = $connection->fetchAllAssociative(<<<SQL
            SELECT to_jsonb(p) AS row_data, p.playthrough_id, p.created_at, p.updated_at,
                GREATEST(p.last_saved_gamets, p.last_loaded_gamets, {$lastEvent}) AS last_gamets,
                {$events} AS events, {$memories} AS memories, {$diaries} AS diaries, {$savePoints} AS save_points
            FROM core_playthrough p
            WHERE NOT p.active
            ORDER BY p.updated_at DESC, p.playthrough_id
            SQL);

        return array_map(static function (array $row): array {
            $data = json_decode((string) $row['row_data'], true, 16, JSON_THROW_ON_ERROR);
            $data = is_array($data) ? $data : [];
            $id = (string) $row['playthrough_id'];
            $level = $data['character_level'] ?? null;

            return [
                'playthrough_id' => $id,
                'short_id' => self::shortId($id),
                'label' => self::label($data, $id),
                'save_name' => is_string($data['save_name'] ?? null) ? $data['save_name'] : '',
                'character_name' => is_string($data['character_name'] ?? null) ? $data['character_name'] : '',
                'character_race' => is_string($data['character_race'] ?? null) ? $data['character_race'] : '',
                'character_level' => is_int($level) ? $level : null,
                'last_played_at' => is_string($data['last_played_at'] ?? null) ? $data['last_played_at'] : null,
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
                'last_gamets' => $row['last_gamets'] === null ? null : (int) $row['last_gamets'],
                'events' => (int) $row['events'],
                'memories' => (int) $row['memories'],
                'diaries' => (int) $row['diaries'],
                'save_points' => (int) $row['save_points'],
            ];
        }, $rows);
    }

    /**
     * Returns the ID of the active playthrough, or null when none is active.
     */
    public static function activeId(): ?string
    {
        $id = self::connection()->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');

        return $id === false ? null : (string) $id;
    }

    /**
     * Tells, without locking or changing anything, whether delete() would accept these values now.
     *
     * The route calls this before it makes the safety backup; delete() checks again under its lock.
     *
     * @return array{outcome: string, reason?: string, label?: string}
     * @throws InvalidArgumentException When the ID or confirmation is malformed.
     */
    public static function check(mixed $playthroughId, mixed $confirm): array
    {
        self::checkInput($playthroughId, $confirm);
        $connection = self::connection();
        $row = $connection->fetchAssociative(
            'SELECT to_jsonb(p) AS row_data, p.active FROM core_playthrough p WHERE p.playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );
        $refusal = self::refusal($connection, $row, $playthroughId, $confirm);
        if ($refusal !== null) {
            return ['outcome' => self::REJECTED, 'reason' => $refusal];
        }

        return ['outcome' => self::ACCEPTED, 'label' => self::label(self::rowData($row), $playthroughId)];
    }

    /**
     * Deletes one inactive playthrough and all its rows, after checking the typed confirmation.
     *
     * Refusals change nothing: not_found, active (the playthrough is the one playing now), confirm_mismatch, and
     * no_active_playthrough (there is no active playthrough to file the audit under).
     *
     * @return array{outcome: string, reason?: string, playthrough_id?: string, label?: string, tables?: array<string, int>,
     *     total?: int, unlisted?: list<string>, audit_id?: string}
     * @throws InvalidArgumentException When the ID or confirmation is malformed.
     */
    public static function delete(mixed $playthroughId, mixed $confirm, ?string $remoteAddress = null): array
    {
        self::checkInput($playthroughId, $confirm);

        return self::connection()->transactional(static function (Connection $connection) use ($playthroughId, $confirm, $remoteAddress): array {
            $connection->executeStatement("SET LOCAL lock_timeout = '" . self::LOCK_TIMEOUT . "'");
            // No timeline branch is open here: the archive triggers must not copy the deleted rows anywhere.
            $connection->fetchOne("SELECT set_config('chim.timeline_branch', '', true)");
            if ($connection->fetchOne('SELECT control_revision FROM core_timeline_control WHERE control_id = 1 FOR UPDATE') === false) {
                throw new RuntimeException('The core_timeline_control row is missing; run the database migrations first.');
            }
            $row = $connection->fetchAssociative(
                'SELECT to_jsonb(p) AS row_data, p.active FROM core_playthrough p WHERE p.playthrough_id = :playthrough FOR UPDATE',
                ['playthrough' => $playthroughId]
            );
            $refusal = self::refusal($connection, $row, $playthroughId, $confirm);
            if ($refusal !== null) {
                return ['outcome' => self::REJECTED, 'reason' => $refusal];
            }
            $data = self::rowData($row);
            $active = (string) $connection->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');

            $tables = self::tables($connection);
            $deleted = [];
            foreach ($tables as $table) {
                $count = $connection->executeStatement(
                    'DELETE FROM ' . $connection->quoteSingleIdentifier($table) . ' WHERE playthrough_id = :playthrough',
                    ['playthrough' => $playthroughId]
                );
                if ($count > 0) {
                    $deleted[$table] = $count;
                }
            }
            // Last, so the tables that reference a playthrough are already empty and nothing is counted twice.
            $deleted['core_playthrough'] = $connection->executeStatement(
                'DELETE FROM core_playthrough WHERE playthrough_id = :playthrough AND NOT active',
                ['playthrough' => $playthroughId]
            );
            arsort($deleted);
            $label = self::label($data, $playthroughId);
            $unlisted = array_values(array_diff($tables, self::KNOWN_TABLES));
            $after = ['deleted_playthrough_id' => $playthroughId, 'label' => $label, 'tables' => $deleted, 'total' => array_sum($deleted)];
            if ($unlisted !== []) {
                $after['unlisted'] = $unlisted;
            }
            $auditId = EditArchiveDAO::audit(
                $connection,
                (string) $active,
                EditArchiveDAO::CHANNEL_WEB,
                $remoteAddress,
                'save.delete',
                'save',
                [$playthroughId],
                self::auditBefore($data),
                $after
            );

            return [
                'outcome' => self::ACCEPTED,
                'playthrough_id' => $playthroughId,
                'label' => $label,
                'tables' => $deleted,
                'total' => array_sum($deleted),
                'unlisted' => $unlisted,
                'audit_id' => $auditId,
            ];
        });
    }

    /**
     * The tables of the current schema with a playthrough_id column, ordered so referencing tables come first.
     *
     * core_playthrough itself is left out; delete() removes it last. KEPT_TABLES are left out too. Names are checked
     * before use in SQL.
     *
     * @return list<string>
     */
    public static function tables(?Connection $connection = null): array
    {
        $connection ??= self::connection();
        $names = array_values(array_filter($connection->fetchFirstColumn(<<<'SQL'
            SELECT DISTINCT c.table_name FROM information_schema.columns c
            JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name
            WHERE c.table_schema = current_schema() AND c.column_name = 'playthrough_id' AND t.table_type = 'BASE TABLE'
                AND c.table_name <> 'core_playthrough'
            ORDER BY c.table_name
            SQL), static fn ($name): bool => is_string($name) && preg_match('/\A[a-z][a-z0-9_]*\z/', $name) === 1
                && !in_array($name, self::KEPT_TABLES, true)));
        // Each table with the tables it references (other than itself), among the playthrough tables.
        $references = array_fill_keys($names, []);
        foreach ($connection->fetchAllAssociative(<<<'SQL'
            SELECT DISTINCT child.relname AS child, parent.relname AS parent
            FROM pg_constraint k
            JOIN pg_class child ON child.oid = k.conrelid
            JOIN pg_class parent ON parent.oid = k.confrelid
            WHERE k.contype = 'f' AND child.relnamespace = current_schema()::regnamespace
                AND parent.relnamespace = current_schema()::regnamespace AND k.conrelid <> k.confrelid
            SQL) as $edge) {
            if (isset($references[$edge['child']], $references[$edge['parent']])) {
                $references[$edge['child']][] = (string) $edge['parent'];
            }
        }

        // A table goes once nothing left references it. A cycle (none today) falls back to name order.
        $ordered = [];
        $left = $references;
        while ($left !== []) {
            $referenced = array_merge(...array_values($left));
            $free = array_values(array_filter(array_keys($left), static fn (string $table): bool => !in_array($table, $referenced, true)));
            if ($free === []) {
                $free = [array_key_first($left)];
            }
            foreach ($free as $table) {
                $ordered[] = $table;
                unset($left[$table]);
            }
        }

        return $ordered;
    }

    /**
     * Refuses an ID that is not a canonical lowercase UUID, or an empty or overlong confirmation.
     *
     * @throws InvalidArgumentException
     */
    private static function checkInput(mixed $playthroughId, mixed $confirm): void
    {
        if (!is_string($playthroughId) || preg_match(self::UUID_PATTERN, $playthroughId) !== 1) {
            throw new InvalidArgumentException('The playthrough ID must be a lowercase UUID.');
        }
        if (!is_string($confirm) || trim($confirm) === '' || mb_strlen($confirm) > self::MAX_CONFIRM_LENGTH) {
            throw new InvalidArgumentException('Type the save name or its short ID to confirm the delete.');
        }
    }

    /**
     * Why the read playthrough row cannot be deleted with this confirmation, or null when it can.
     *
     * @param array<string, mixed>|false $row The row_data and active columns, or false when there is no such row.
     */
    private static function refusal(Connection $connection, array|false $row, string $playthroughId, string $confirm): ?string
    {
        if ($row === false) {
            return 'not_found';
        }
        if ((bool) $row['active']) {
            return 'active';
        }
        if (!self::confirmMatches(self::rowData($row), $playthroughId, $confirm)) {
            return 'confirm_mismatch';
        }
        if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE active') === false) {
            return 'no_active_playthrough';
        }

        return null;
    }

    /**
     * The core_playthrough row as an array, from its to_jsonb column.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function rowData(array $row): array
    {
        $data = json_decode((string) $row['row_data'], true, 16, JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }

    /**
     * The short ID shown in the UI: the first characters of the UUID.
     */
    public static function shortId(string $playthroughId): string
    {
        return substr($playthroughId, 0, self::SHORT_ID_LENGTH);
    }

    /**
     * The save's name for the delete section: the save name, else the character name, else "Save" and its short ID.
     *
     * The name columns come with a later migration; until then every save is shown by its short ID.
     *
     * @param array<string, mixed> $row The core_playthrough row as JSON.
     */
    private static function label(array $row, string $playthroughId): string
    {
        foreach (['save_name', 'character_name'] as $column) {
            $value = $row[$column] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return 'Save ' . self::shortId($playthroughId);
    }

    /**
     * Whether the typed confirmation is the save's short ID, full ID, save name or character name; case and outer spaces ignored.
     *
     * @param array<string, mixed> $row
     */
    private static function confirmMatches(array $row, string $playthroughId, string $confirm): bool
    {
        $typed = mb_strtolower(trim($confirm));
        $accepted = [self::shortId($playthroughId), $playthroughId, mb_strtolower(self::label($row, $playthroughId))];
        foreach (['save_name', 'character_name'] as $column) {
            $value = $row[$column] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $accepted[] = mb_strtolower(trim($value));
            }
        }

        return in_array($typed, $accepted, true);
    }

    /**
     * The playthrough facts kept in the audit row: its times and save marks, never its player text.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function auditBefore(array $row): array
    {
        $kept = [];
        foreach (['created_at', 'updated_at', 'last_saved_gamets', 'last_loaded_gamets', 'save_name', 'character_name'] as $column) {
            if (array_key_exists($column, $row)) {
                $kept[$column] = $row[$column];
            }
        }

        return $kept;
    }

    private static function connection(): Connection
    {
        return Database::getEntityManager()->getConnection();
    }
}
