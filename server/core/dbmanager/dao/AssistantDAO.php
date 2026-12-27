<?php

/**
 * Reads and writes the distro assistant tables (core_assistant_*) on the shared connection.
 *
 * Only AssistantStore calls this. Every list is bounded; nothing here deletes history except
 * the explicit archive flag. JSON columns are written as JSON text and decoded on read. It also runs the
 * assistant's own SELECT and INSERT/UPDATE/DELETE statements as written, on the same explicit connection.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class AssistantDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Creates a conversation and returns its row.
     *
     * @return array<string, mixed>
     */
    public static function createConversation(string $id, string $surface, ?string $playthroughId, string $title): array
    {
        self::connection()->insert('core_assistant_conversation', [
            'id' => $id, 'surface' => $surface, 'playthrough_id' => $playthroughId, 'title' => $title,
        ]);

        return self::conversation($id) ?? throw new LogicException('The conversation was not stored.');
    }

    /**
     * Returns one conversation row, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function conversation(string $id): ?array
    {
        $row = self::connection()->fetchAssociative('SELECT * FROM core_assistant_conversation WHERE id = :id', ['id' => $id]);

        return $row === false ? null : $row;
    }

    /**
     * Returns the newest unarchived game conversation of a playthrough, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function latestGameConversation(string $playthroughId): ?array
    {
        $row = self::connection()->fetchAssociative(
            "SELECT * FROM core_assistant_conversation WHERE surface = 'game' AND playthrough_id = :p AND archived = FALSE "
            . 'ORDER BY updated_at DESC LIMIT 1',
            ['p' => $playthroughId]
        );

        return $row === false ? null : $row;
    }

    /**
     * Lists the newest conversations of a surface.
     *
     * @return list<array<string, mixed>>
     */
    public static function conversations(string $surface, int $limit): array
    {
        return self::connection()->fetchAllAssociative(
            'SELECT id, surface, playthrough_id, title, created_at, updated_at FROM core_assistant_conversation '
            . 'WHERE surface = :s AND archived = FALSE ORDER BY updated_at DESC LIMIT ' . max(1, min(100, $limit)),
            ['s' => $surface]
        );
    }

    /**
     * Counts unarchived conversations of a surface.
     */
    public static function countConversations(string $surface): int
    {
        return (int) self::connection()->fetchOne(
            'SELECT count(*) FROM core_assistant_conversation WHERE surface = :s AND archived = FALSE',
            ['s' => $surface]
        );
    }

    /**
     * Archives the oldest conversations of a surface beyond $keep. Nothing is deleted.
     */
    public static function archiveBeyond(string $surface, int $keep): void
    {
        self::connection()->executeStatement(
            'UPDATE core_assistant_conversation SET archived = TRUE WHERE id IN ('
            . 'SELECT id FROM core_assistant_conversation WHERE surface = :s AND archived = FALSE '
            . 'ORDER BY updated_at DESC OFFSET ' . max(1, $keep) . ')',
            ['s' => $surface]
        );
    }

    /**
     * Sets a conversation's title once, when it has none, and touches it.
     */
    public static function touchConversation(string $id, ?string $title): void
    {
        self::connection()->executeStatement(
            "UPDATE core_assistant_conversation SET updated_at = now(), title = CASE WHEN title = '' AND CAST(:t AS TEXT) IS NOT NULL THEN CAST(:t AS TEXT) ELSE title END "
            . 'WHERE id = :id',
            ['id' => $id, 't' => $title]
        );
    }

    /**
     * Archives one conversation.
     */
    public static function archiveConversation(string $id): bool
    {
        return self::connection()->executeStatement(
            'UPDATE core_assistant_conversation SET archived = TRUE WHERE id = :id AND archived = FALSE',
            ['id' => $id]
        ) === 1;
    }

    /**
     * Creates a turn in state queued.
     */
    public static function createTurn(string $id, string $conversationId, string $source, ?string $operationId, ?string $sessionId): void
    {
        self::connection()->insert('core_assistant_turn', [
            'id' => $id, 'conversation_id' => $conversationId, 'source' => $source,
            'operation_id' => $operationId, 'session_id' => $sessionId, 'state' => 'queued',
        ]);
    }

    /**
     * Returns one turn row, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function turn(string $id): ?array
    {
        $row = self::connection()->fetchAssociative('SELECT * FROM core_assistant_turn WHERE id = :id', ['id' => $id]);

        return $row === false ? null : $row;
    }

    /**
     * Returns the turn of a game operation, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function turnByOperation(string $operationId): ?array
    {
        $row = self::connection()->fetchAssociative('SELECT * FROM core_assistant_turn WHERE operation_id = :o', ['o' => $operationId]);

        return $row === false ? null : $row;
    }

    /**
     * Returns the turn that runs as a DwemerDistro Core request, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function turnByCoreRequest(string $coreRequestId): ?array
    {
        $row = self::connection()->fetchAssociative('SELECT * FROM core_assistant_turn WHERE core_request_id = :r', ['r' => $coreRequestId]);

        return $row === false ? null : $row;
    }

    /**
     * Lists the open turns answered by the DwemerDistro assistant, oldest first, with their conversation's surface
     * and Core conversation.
     *
     * @return list<array<string, mixed>>
     */
    public static function distroTurns(int $limit): array
    {
        return self::connection()->fetchAllAssociative(
            'SELECT t.*, c.surface, c.core_conversation_id, c.playthrough_id FROM core_assistant_turn t '
            . 'JOIN core_assistant_conversation c ON c.id = t.conversation_id '
            . "WHERE t.state IN ('queued', 'running') AND t.data IS NOT NULL ORDER BY t.created_at LIMIT " . max(1, min(50, $limit))
        );
    }

    /**
     * Stores a turn's Core link data and, once known, its Core request id.
     *
     * @param array<string, mixed> $data
     */
    public static function saveTurnData(string $id, array $data, ?string $coreRequestId = null): void
    {
        self::connection()->executeStatement(
            'UPDATE core_assistant_turn SET data = CAST(:d AS JSONB), core_request_id = COALESCE(CAST(:r AS UUID), core_request_id) WHERE id = :id',
            ['id' => $id, 'r' => $coreRequestId, 'd' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]
        );
    }

    /**
     * Changes a turn's data under a row lock, so parallel tool callbacks of one turn never lose each other's game
     * action or console commands. $change gets the decoded data and returns the new data; nothing else runs inside.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     */
    public static function changeTurnData(string $id, \Closure $change): void
    {
        self::connection()->transactional(static function (Connection $connection) use ($id, $change): void {
            $raw = $connection->fetchOne('SELECT data FROM core_assistant_turn WHERE id = :id FOR UPDATE', ['id' => $id]);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            $connection->executeStatement(
                'UPDATE core_assistant_turn SET data = CAST(:d AS JSONB) WHERE id = :id',
                ['id' => $id, 'd' => json_encode($change(is_array($data) ? $data : []), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]
            );
        });
    }

    /**
     * Records the DwemerDistro Core conversation a conversation continues in.
     */
    public static function setCoreConversation(string $id, string $coreConversationId): void
    {
        self::connection()->executeStatement(
            'UPDATE core_assistant_conversation SET core_conversation_id = CAST(:c AS UUID) WHERE id = :id',
            ['id' => $id, 'c' => $coreConversationId]
        );
    }

    /**
     * Moves a turn from one of $from to $to. Returns whether it moved.
     *
     * @param list<string> $from
     */
    public static function moveTurn(string $id, array $from, string $to, ?string $error = null): bool
    {
        $finished = in_array($to, ['completed', 'failed', 'cancelled'], true);
        $placeholders = implode(', ', array_map(static fn (int $i): string => ':f' . $i, array_keys($from)));
        $params = ['id' => $id, 'to' => $to, 'error' => $error];
        foreach ($from as $i => $state) {
            $params['f' . $i] = $state;
        }

        return self::connection()->executeStatement(
            'UPDATE core_assistant_turn SET state = :to, error = :error'
            . ($finished ? ', finished_at = now()' : '')
            . " WHERE id = :id AND state IN ({$placeholders})",
            $params
        ) === 1;
    }

    /**
     * Returns the newest queued or running turn of a conversation, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function openTurn(string $conversationId): ?array
    {
        $row = self::connection()->fetchAssociative(
            "SELECT id, state FROM core_assistant_turn WHERE conversation_id = :c AND state IN ('queued', 'running') "
            . "AND created_at > now() - interval '10 minutes' ORDER BY created_at DESC LIMIT 1",
            ['c' => $conversationId]
        );

        return $row === false ? null : $row;
    }

    /**
     * Returns whether a conversation has a queued or running turn.
     */
    public static function hasOpenTurn(string $conversationId): bool
    {
        return self::connection()->fetchOne(
            "SELECT 1 FROM core_assistant_turn WHERE conversation_id = :c AND state IN ('queued', 'running') "
            . "AND created_at > now() - interval '10 minutes' LIMIT 1",
            ['c' => $conversationId]
        ) !== false;
    }

    /**
     * Counts turns of a surface started in the last $seconds.
     */
    public static function recentTurns(string $surface, int $seconds): int
    {
        return (int) self::connection()->fetchOne(
            'SELECT count(*) FROM core_assistant_turn t JOIN core_assistant_conversation c ON c.id = t.conversation_id '
            . "WHERE c.surface = :s AND t.created_at > now() - make_interval(secs => :n)",
            ['s' => $surface, 'n' => $seconds]
        );
    }

    /**
     * Appends one message and returns its id.
     *
     * @param array<string, mixed>|null $data
     */
    public static function addMessage(string $conversationId, ?string $turnId, string $role, string $text, ?array $data): int
    {
        return (int) self::connection()->fetchOne(
            'INSERT INTO core_assistant_message (conversation_id, turn_id, role, text, data) '
            . 'VALUES (:c, :t, :r, :x, CAST(:d AS JSONB)) RETURNING id',
            [
                'c' => $conversationId, 't' => $turnId, 'r' => $role, 'x' => $text,
                'd' => $data === null ? null : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ]
        );
    }

    /**
     * Lists the messages of a conversation after message id $after, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function messages(string $conversationId, int $after, int $limit): array
    {
        $limit = max(1, min(500, $limit));
        // A first read shows the newest lines; later reads continue after the last line seen.
        $rows = $after === 0
            ? array_reverse(self::connection()->fetchAllAssociative(
                'SELECT id, turn_id, role, text, data, created_at FROM core_assistant_message '
                . 'WHERE conversation_id = :c ORDER BY id DESC LIMIT ' . $limit,
                ['c' => $conversationId]
            ))
            : self::connection()->fetchAllAssociative(
                'SELECT id, turn_id, role, text, data, created_at FROM core_assistant_message '
                . 'WHERE conversation_id = :c AND id > :a ORDER BY id ASC LIMIT ' . $limit,
                ['c' => $conversationId, 'a' => $after]
            );

        return array_map(self::decodeJsonColumns(...), $rows);
    }

    /**
     * Returns the last $limit user and assistant messages of a conversation, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function recentDialogue(string $conversationId, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            "SELECT role, text FROM core_assistant_message WHERE conversation_id = :c AND role IN ('user', 'assistant') "
            . 'ORDER BY id DESC LIMIT ' . max(1, min(50, $limit)),
            ['c' => $conversationId]
        );

        return array_reverse($rows);
    }

    /**
     * Runs one model-written query inside a read-only transaction and returns at most $maxRows rows.
     *
     * The statement is prepared, so only one statement runs; the read-only transaction refuses any write
     * and the statement timeout keeps a slow query from holding the turn.
     *
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, more: bool}
     */
    public static function readQuery(string $sql, int $maxRows, int $timeoutSeconds): array
    {
        $connection = self::connection();
        $connection->beginTransaction();
        try {
            $connection->executeStatement('SET TRANSACTION READ ONLY');
            $connection->executeStatement("SET LOCAL statement_timeout = '" . max(1, $timeoutSeconds) . "s'");
            $result = $connection->prepare($sql)->executeQuery();
            $rows = [];
            $more = false;
            while (($row = $result->fetchAssociative()) !== false) {
                if (count($rows) >= $maxRows) {
                    $more = true;
                    break;
                }
                $rows[] = $row;
            }
            $result->free();
            $columns = $rows === [] ? [] : array_keys($rows[0]);
        } finally {
            $connection->rollBack();
        }

        return ['columns' => $columns, 'rows' => $rows, 'more' => $more];
    }

    /**
     * Yield headings and positional rows, including duplicate column names, without buffering the whole export.
     * The prepared cursor accepts a single query. Rolling back closes it even if the writer stops early.
     *
     * @return \Generator<int, list<mixed>>
     */
    public static function exportRows(string $sql, int $timeoutSeconds): \Generator
    {
        $connection = self::connection();
        $connection->beginTransaction();
        try {
            $connection->executeStatement('SET TRANSACTION READ ONLY');
            $deadline = microtime(true) + $timeoutSeconds;
            $connection->executeStatement("SET LOCAL statement_timeout = '{$timeoutSeconds}s'");
            $connection->prepare('DECLARE assistant_csv NO SCROLL CURSOR FOR ' . $sql)->executeStatement();
            $first = true;
            do {
                $remaining = (int) (($deadline - microtime(true)) * 1000);
                if ($remaining <= 0) {
                    throw new \InvalidArgumentException('CSV export timed out. Narrow the query.');
                }
                $connection->executeStatement("SET LOCAL statement_timeout = '{$remaining}ms'");
                $batch = $connection->executeQuery('FETCH FORWARD 100 FROM assistant_csv');
                if ($first) {
                    $columns = [];
                    for ($i = 0; $i < $batch->columnCount(); ++$i) {
                        $columns[] = $batch->getColumnName($i);
                    }
                    yield $columns;
                    $first = false;
                }
                $count = 0;
                while (($row = $batch->fetchNumeric()) !== false) {
                    ++$count;
                    yield $row;
                }
                $batch->free();
            } while ($count === 100);
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * Runs one model-written INSERT, UPDATE or DELETE as written, commits it and returns the affected row count.
     */
    public static function writeQuery(string $sql, int $timeoutSeconds): int
    {
        $connection = self::connection();
        $connection->beginTransaction();
        try {
            $connection->executeStatement("SET LOCAL statement_timeout = '" . max(1, $timeoutSeconds) . "s'");
            $affected = (int) $connection->prepare($sql)->executeStatement();
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return $affected;
    }

    /**
     * Lists the tables of the current schema with their column counts, from information_schema.
     *
     * @return list<array<string, mixed>>
     */
    public static function schemaTables(): array
    {
        return self::connection()->fetchAllAssociative(
            "SELECT t.table_name AS table, count(c.column_name) AS columns FROM information_schema.tables t "
            . 'LEFT JOIN information_schema.columns c ON c.table_schema = t.table_schema AND c.table_name = t.table_name '
            . "WHERE t.table_schema = current_schema() AND t.table_type = 'BASE TABLE' GROUP BY t.table_name ORDER BY t.table_name"
        );
    }

    /**
     * Lists the columns of one table of the current schema (name, type, nullable, default), from information_schema.
     *
     * @return list<array<string, mixed>>
     */
    public static function schemaColumns(string $table): array
    {
        return self::connection()->fetchAllAssociative(
            'SELECT column_name AS name, data_type AS type, is_nullable AS nullable, column_default AS default '
            . 'FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :t ORDER BY ordinal_position',
            ['t' => $table]
        );
    }

    /**
     * Appends one audit row.
     *
     * @param array{surface: string, actor: string, event: string, kind?: ?string, target?: ?string, outcome?: ?string} $row
     */
    public static function audit(array $row): void
    {
        self::connection()->insert('core_assistant_audit', $row);
    }

    /**
     * Lists the newest audit rows.
     *
     * @return list<array<string, mixed>>
     */
    public static function auditRows(int $limit): array
    {
        return self::connection()->fetchAllAssociative(
            'SELECT at, surface, actor, event, kind, target, outcome FROM core_assistant_audit ORDER BY id DESC LIMIT ' . max(1, min(200, $limit))
        );
    }

    /**
     * Decodes the JSON columns of a row.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decodeJsonColumns(array $row): array
    {
        foreach (['data', 'card', 'plan', 'result', 'undo'] as $column) {
            if (isset($row[$column]) && is_string($row[$column])) {
                $row[$column] = json_decode($row[$column], true);
            }
        }
        if (isset($row['expired'])) {
            $row['expired'] = $row['expired'] === true || $row['expired'] === 't' || $row['expired'] === 1 || $row['expired'] === '1';
        }

        return $row;
    }

    /**
     * Returns the shared connection.
     */
    private static function connection(): Connection
    {
        if (self::$entityManager === null) {
            throw new LogicException('AssistantDAO is not configured.');
        }

        return self::$entityManager->getConnection();
    }
}
