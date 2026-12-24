<?php

/**
 * Keeps what an editor deletes as an undoable timeline branch, and writes the edit audit.
 *
 * A delete opens a core_timeline_branch with cause 'edit' and sets
 * chim.timeline_branch for the rest of the statement batch, so the archive
 * trigger of every timeline table copies each removed row, cascades included,
 * into core_timeline_branch_row. Memory embeddings and
 * the generated search column are not archived; a restored memory is embedded
 * again by the memory-embedding worker.
 *
 * Undo puts the archived rows back with their own ids, parents first, in one
 * transaction: every row must come back, or nothing does. A rollback that has
 * since rewound the game past a deleted event refuses the undo (rewound),
 * because restoring it would bring back a future the loaded save never had.
 * Serial counters never move back, so a restored id is never handed out again.
 * A foreign key that was set to null by the delete (an ingest receipt, for
 * example) is not linked again.
 *
 * Edit branches are kept for RETENTION_DAYS and at most RETENTION_COUNT per
 * playthrough; older ones are purged when a newer delete is made. Audit rows
 * outlive their branch (branch_id becomes null).
 *
 * Every method that changes rows expects the caller's transaction and locks.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Database;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConstraintViolationException;
use RuntimeException;

final class EditArchiveDAO
{
    public const CAUSE = 'edit';
    public const CHANNEL_WEB = 'web';
    public const CHANNEL_GAME = 'game';
    public const CHANNEL_MCP = 'mcp';
    // A server plugin, through core()->events() or core()->memories().
    public const CHANNEL_PLUGIN = 'plugin';
    public const CHANNELS = [self::CHANNEL_WEB, self::CHANNEL_GAME, self::CHANNEL_MCP, self::CHANNEL_PLUGIN];

    // How long, and how many, deletes stay undoable per playthrough.
    public const RETENTION_DAYS = 30;
    public const RETENTION_COUNT = 200;

    // Longest client address kept in the audit.
    private const MAX_ADDRESS = 64;

    /**
     * Deletes the given events of one playthrough, and the listed diary entries, as one undoable edit branch.
     *
     * The events must already be locked by the caller. Diary entries that
     * point at a deleted event through a foreign key go with it by cascade and
     * are archived too; $diaryIds names the ones that only list it, so they
     * are removed explicitly. Returns the branch view, with the audit id.
     *
     * @param list<int> $eventIds
     * @param array{npc?: list<int>, player?: list<int>} $diaryIds
     * @return array<string, mixed>
     */
    public static function deleteEvents(
        Connection $connection,
        string $playthroughId,
        array $eventIds,
        string $channel,
        ?string $remoteAddress,
        string $action,
        array $diaryIds = []
    ): array {
        if ($eventIds === []) {
            throw new RuntimeException('Nothing to delete.');
        }
        self::checkChannel($channel);
        $span = $connection->fetchAssociative(
            'SELECT MIN(gamets) AS low, MAX(gamets) AS high, COUNT(*) AS n FROM core_context_event '
            . 'WHERE playthrough_id = :playthrough AND id IN (:ids)',
            ['playthrough' => $playthroughId, 'ids' => $eventIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
        if ($span === false || (int) $span['n'] !== count($eventIds)) {
            throw new RuntimeException('The events to delete changed.');
        }
        $session = $connection->fetchOne(
            'SELECT companion_comment_session FROM core_playthrough WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );
        $branch = (string) $connection->fetchOne(
            'INSERT INTO core_timeline_branch (branch_id, playthrough_id, from_gamets, to_gamets, cause, session_id, status) '
            . "VALUES (gen_random_uuid(), :playthrough, :low, :high, :cause, :session, 'kept') RETURNING branch_id",
            [
                'playthrough' => $playthroughId,
                'low' => (int) $span['low'],
                'high' => (int) $span['high'],
                'cause' => self::CAUSE,
                'session' => is_string($session) && $session !== '' ? $session : null,
            ]
        );
        $connection->fetchOne("SELECT set_config('chim.timeline_branch', :branch, true)", ['branch' => $branch]);
        try {
            foreach (['npc' => 'core_npc_diary', 'player' => 'core_player_diary'] as $kind => $table) {
                $ids = $diaryIds[$kind] ?? [];
                if ($ids === []) {
                    continue;
                }
                $connection->executeStatement(
                    "DELETE FROM {$table} WHERE playthrough_id = :playthrough AND id IN (:ids)",
                    ['playthrough' => $playthroughId, 'ids' => $ids],
                    ['ids' => ArrayParameterType::INTEGER]
                );
            }
            $deleted = $connection->executeStatement(
                'DELETE FROM core_context_event WHERE playthrough_id = :playthrough AND id IN (:ids)',
                ['playthrough' => $playthroughId, 'ids' => $eventIds],
                ['ids' => ArrayParameterType::INTEGER]
            );
        } finally {
            $connection->fetchOne("SELECT set_config('chim.timeline_branch', '', true)");
        }
        if ($deleted !== count($eventIds)) {
            throw new RuntimeException('The events could not be removed.');
        }
        $counts = self::countRows($connection, $branch);
        $row = $connection->fetchAssociative(
            'UPDATE core_timeline_branch SET summary = CAST(:summary AS jsonb) WHERE branch_id = :branch RETURNING *',
            ['summary' => json_encode($counts, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT), 'branch' => $branch]
        );
        $auditId = self::audit($connection, $playthroughId, $channel, $remoteAddress, $action, 'event', $eventIds, ['tables' => $counts], null, $branch);
        self::purgeExpired($connection, $playthroughId);

        return self::view($row) + ['audit_id' => $auditId];
    }

    /**
     * Puts back every row an edit branch archived, and marks it restored.
     *
     * Outcomes: accepted (with the branch view and restored counts), or
     * not_found, restored (already undone), rewound (a later load went back
     * before a deleted event) and conflict (a row with the same key exists or
     * a row it needs is gone). Nothing changes unless it is accepted.
     *
     * @return array{outcome: string, branch?: array<string, mixed>, restored?: array<string, int>}
     */
    public static function restore(
        Connection $connection,
        string $playthroughId,
        string $branchId,
        string $channel,
        ?string $remoteAddress
    ): array {
        self::checkChannel($channel);
        $branch = $connection->fetchAssociative(
            'SELECT * FROM core_timeline_branch WHERE branch_id = :branch AND playthrough_id = :playthrough AND cause = :cause FOR UPDATE',
            ['branch' => $branchId, 'playthrough' => $playthroughId, 'cause' => self::CAUSE]
        );
        if ($branch === false) {
            return ['outcome' => 'not_found'];
        }
        if ($branch['status'] === 'restored') {
            return ['outcome' => 'restored', 'branch' => self::view($branch)];
        }
        $playthrough = $connection->fetchAssociative(
            'SELECT companion_comment_session, last_loaded_gamets FROM core_playthrough WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );
        $loadedSince = $playthrough !== false && (string) ($playthrough['companion_comment_session'] ?? '') !== (string) ($branch['session_id'] ?? '');
        if ($loadedSince && $playthrough['last_loaded_gamets'] !== null
            && (int) $branch['to_gamets'] > (int) $playthrough['last_loaded_gamets']
        ) {
            return ['outcome' => 'rewound', 'branch' => self::view($branch)];
        }

        $connection->executeStatement('SAVEPOINT edit_restore');
        try {
            ['rows' => $rows, 'restored' => $restored] = self::putBack($connection, $branchId);
            $connection->executeStatement('RELEASE SAVEPOINT edit_restore');
        } catch (EditArchiveConflict|ConstraintViolationException) {
            $connection->executeStatement('ROLLBACK TO SAVEPOINT edit_restore');

            return ['outcome' => 'conflict', 'branch' => self::view($branch)];
        }
        $updated = $connection->fetchAssociative(
            "UPDATE core_timeline_branch SET status = 'restored', decided_at = NOW() WHERE branch_id = :branch RETURNING *",
            ['branch' => $branchId]
        );
        $eventIds = [];
        foreach ($rows as $row) {
            if ($row['table_name'] === 'core_context_event') {
                $data = is_string($row['row_data']) ? json_decode($row['row_data'], true) : $row['row_data'];
                $eventIds[] = (int) ($data['id'] ?? 0);
            }
        }
        self::audit($connection, $playthroughId, $channel, $remoteAddress, 'event.restore', 'event', $eventIds, null, ['tables' => $restored], $branchId);

        return ['outcome' => 'accepted', 'branch' => self::view($updated), 'restored' => $restored];
    }

    /**
     * Inserts every archived row of a branch again with its own ids, parents first, and removes them from the archive.
     *
     * Tables go in foreign key order, so a row is inserted after the archived
     * rows it points at; rows of one table keep their archive order. Runs in
     * the caller's transaction, which should hold a savepoint: a row whose key
     * is taken throws EditArchiveConflict, and a row whose parent is gone
     * throws a ConstraintViolationException, leaving partial inserts to undo.
     *
     * @return array{rows: list<array<string, mixed>>, restored: array<string, int>}
     */
    public static function putBack(Connection $connection, string $branchId): array
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT row_id, table_name, row_data FROM core_timeline_branch_row WHERE branch_id = :branch ORDER BY row_id',
            ['branch' => $branchId]
        );
        $order = array_flip(self::parentsFirst(
            $connection,
            array_values(array_unique(array_map(static fn (array $row): string => (string) $row['table_name'], $rows)))
        ));
        usort($rows, static fn (array $a, array $b): int => [$order[$a['table_name']], (int) $a['row_id']]
            <=> [$order[$b['table_name']], (int) $b['row_id']]);
        $columns = [];
        $restored = [];
        foreach ($rows as $row) {
            $table = (string) $row['table_name'];
            if (preg_match('/\Acore_[a-z0-9_]+\z/', $table) !== 1) {
                throw new RuntimeException('Unexpected archived table.');
            }
            $columns[$table] ??= self::insertableColumns($connection, $table);
            if ($columns[$table] === []) {
                throw new EditArchiveConflict('missing_table');
            }
            $list = implode(', ', array_map(static fn (string $c): string => '"' . $c . '"', $columns[$table]));
            $inserted = $connection->executeStatement(
                "INSERT INTO {$table} ({$list}) OVERRIDING SYSTEM VALUE "
                . "SELECT {$list} FROM jsonb_populate_record(NULL::{$table}, CAST(:row AS jsonb)) ON CONFLICT DO NOTHING",
                ['row' => is_string($row['row_data']) ? $row['row_data'] : json_encode($row['row_data'], JSON_THROW_ON_ERROR)]
            );
            if ($inserted !== 1) {
                throw new EditArchiveConflict('duplicate');
            }
            $restored[$table] = ($restored[$table] ?? 0) + 1;
        }
        $connection->executeStatement('DELETE FROM core_timeline_branch_row WHERE branch_id = :branch', ['branch' => $branchId]);

        return ['rows' => $rows, 'restored' => $restored];
    }

    /**
     * Orders tables so each comes after every listed table it points at by a foreign key; a table's own rows are not considered.
     *
     * @param list<string> $tables
     * @return list<string>
     */
    public static function parentsFirst(Connection $connection, array $tables): array
    {
        $depth = array_fill_keys($tables, 0);
        $links = $tables === [] ? [] : $connection->fetchAllAssociative(
            'SELECT child.relname AS child, parent.relname AS parent FROM pg_constraint c '
            . 'JOIN pg_class child ON child.oid = c.conrelid JOIN pg_class parent ON parent.oid = c.confrelid '
            . "WHERE c.contype = 'f' AND child.oid <> parent.oid AND child.relnamespace = current_schema()::regnamespace "
            . 'AND child.relname IN (:tables) AND parent.relname IN (:tables)',
            ['tables' => $tables],
            ['tables' => ArrayParameterType::STRING]
        );
        // A table sits one level below the deepest table it points at; the bound stops a foreign key cycle.
        for ($pass = 0; $pass < count($tables); $pass++) {
            foreach ($links as $link) {
                $depth[$link['child']] = max($depth[$link['child']], $depth[$link['parent']] + 1);
            }
        }
        $ordered = $tables;
        usort($ordered, static fn (string $a, string $b): int => [$depth[$a], array_search($a, $tables, true)]
            <=> [$depth[$b], array_search($b, $tables, true)]);

        return $ordered;
    }

    /**
     * Lists a playthrough's undoable and undone deletes, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(string $playthroughId, int $limit = 50): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT b.*, a.channel, a.action FROM core_timeline_branch b '
            . 'LEFT JOIN LATERAL (SELECT channel, action FROM core_edit_audit x WHERE x.branch_id = b.branch_id ORDER BY x.id LIMIT 1) a ON true '
            . 'WHERE b.playthrough_id = :playthrough AND b.cause = :cause ORDER BY b.created_at DESC, b.branch_id LIMIT :limit',
            ['playthrough' => $playthroughId, 'cause' => self::CAUSE, 'limit' => max(1, min(200, $limit))]
        );

        return array_map(static fn (array $row): array => self::view($row) + [
            'channel' => $row['channel'] === null ? null : (string) $row['channel'],
            'action' => $row['action'] === null ? null : (string) $row['action'],
        ], $rows);
    }

    /**
     * Pages a playthrough's edit audit, newest first.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public static function auditPage(string $playthroughId, int $limit, int $offset, ?string $entity = null): array
    {
        $where = 'playthrough_id = :playthrough';
        $parameters = ['playthrough' => $playthroughId];
        if ($entity !== null) {
            $where .= ' AND entity = :entity';
            $parameters['entity'] = $entity;
        }
        $connection = self::connection();
        $total = (int) $connection->fetchOne("SELECT COUNT(*) FROM core_edit_audit WHERE {$where}", $parameters);
        $rows = $connection->fetchAllAssociative(
            "SELECT * FROM core_edit_audit WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset",
            $parameters + ['limit' => max(1, min(200, $limit)), 'offset' => max(0, $offset)]
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (string) $row['id'],
                'created_at' => (string) $row['created_at'],
                'channel' => (string) $row['channel'],
                'remote_addr' => $row['remote_addr'] === null ? null : (string) $row['remote_addr'],
                'action' => (string) $row['action'],
                'entity' => (string) $row['entity'],
                'entity_ids' => array_map('strval', self::decode($row['entity_ids']) ?? []),
                'before' => self::decode($row['before']),
                'after' => self::decode($row['after']),
                'branch_id' => $row['branch_id'] === null ? null : (string) $row['branch_id'],
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Writes one audit row and returns its id.
     *
     * @param list<int|string> $entityIds
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public static function audit(
        Connection $connection,
        string $playthroughId,
        string $channel,
        ?string $remoteAddress,
        string $action,
        string $entity,
        array $entityIds,
        ?array $before,
        ?array $after,
        ?string $branchId = null
    ): string {
        self::checkChannel($channel);
        $address = $remoteAddress === null ? null : substr(preg_replace('/[^0-9A-Fa-f:.\[\]%a-z]/', '', $remoteAddress) ?? '', 0, self::MAX_ADDRESS);

        return (string) $connection->fetchOne(
            'INSERT INTO core_edit_audit (playthrough_id, channel, remote_addr, action, entity, entity_ids, before, after, branch_id) '
            . 'VALUES (:playthrough, :channel, :address, :action, :entity, CAST(:ids AS jsonb), CAST(:before AS jsonb), CAST(:after AS jsonb), :branch) '
            . 'RETURNING id',
            [
                'playthrough' => $playthroughId,
                'channel' => $channel,
                'address' => $address === '' ? null : $address,
                'action' => $action,
                'entity' => $entity,
                'ids' => json_encode(array_map('strval', array_values($entityIds)), JSON_THROW_ON_ERROR),
                'before' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'after' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'branch' => $branchId,
            ]
        );
    }

    /**
     * Purges a playthrough's edit branches beyond the retention window; their audit rows stay.
     */
    public static function purgeExpired(Connection $connection, string $playthroughId): void
    {
        $connection->executeStatement(
            'DELETE FROM core_timeline_branch WHERE playthrough_id = :playthrough AND cause = :cause AND ('
            . "created_at < NOW() - make_interval(days => :days) OR branch_id IN ("
            . 'SELECT branch_id FROM core_timeline_branch WHERE playthrough_id = :playthrough AND cause = :cause '
            . 'ORDER BY created_at DESC, branch_id OFFSET :keep))',
            ['playthrough' => $playthroughId, 'cause' => self::CAUSE, 'days' => self::RETENTION_DAYS, 'keep' => self::RETENTION_COUNT]
        );
    }

    /**
     * Returns the columns of a table that an insert may name: every one that is not generated.
     *
     * @return list<string>
     */
    public static function insertableColumns(Connection $connection, string $table): array
    {
        return array_map('strval', $connection->fetchFirstColumn(
            'SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :table '
            . "AND is_generated = 'NEVER' ORDER BY ordinal_position",
            ['table' => $table]
        ));
    }

    /**
     * Counts the archived rows of a branch by table.
     *
     * @return array<string, int>
     */
    private static function countRows(Connection $connection, string $branchId): array
    {
        return array_map('intval', $connection->fetchAllKeyValue(
            'SELECT table_name, COUNT(*) FROM core_timeline_branch_row WHERE branch_id = :branch GROUP BY table_name ORDER BY table_name',
            ['branch' => $branchId]
        ));
    }

    /**
     * Describes an edit branch for the web page.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function view(array $row): array
    {
        $summary = self::decode($row['summary']) ?? [];

        return [
            'branch_id' => (string) $row['branch_id'],
            'playthrough_id' => (string) $row['playthrough_id'],
            'status' => (string) $row['status'],
            'undoable' => $row['status'] === 'kept',
            'from_gamets' => (string) $row['from_gamets'],
            'to_gamets' => (string) $row['to_gamets'],
            'events' => (int) ($summary['core_context_event'] ?? 0),
            'tables' => array_map('intval', $summary),
            'created_at' => (string) $row['created_at'],
            'restored_at' => $row['decided_at'] === null ? null : (string) $row['decided_at'],
        ];
    }

    /**
     * Decodes a JSON column value, or returns null.
     *
     * @return array<mixed>|null
     */
    private static function decode(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : null;
    }

    /**
     * Refuses an unknown channel.
     */
    private static function checkChannel(string $channel): void
    {
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new RuntimeException('Unknown edit channel.');
        }
    }

    /**
     * Returns the connection the timeline tables use.
     */
    private static function connection(): Connection
    {
        return Database::getEntityManager()->getConnection();
    }
}

