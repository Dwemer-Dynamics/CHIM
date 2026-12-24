<?php

/**
 * Reads and writes core_interact_run and core_interact_receipt under the caller's transaction.
 *
 * A repeated insert does not change the first row. PostgreSQL and the SQLite
 * test schema both honor ON CONFLICT. This class does not write core_action_receipt.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use RuntimeException;

final class InteractRunDAO
{
    public const RECORDED = 'recorded';
    public const DUPLICATE = 'duplicate';
    public const MISMATCH = 'mismatch';

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Inserts one run. The same session and request id keeps the first row.
     *
     * @param array{run_id: string, request_id: string, playthrough_id: string, session_id: string, composition_id: string, composition_rev: int, target_rid: string, target_kind: string, effects_supported: list<array{name: string, v: int}>, plan: string, created_at: DateTimeImmutable, expires_at: DateTimeImmutable} $run
     * @return array{status: string, row: array<string, mixed>}
     */
    public static function insert(array $run): array
    {
        $connection = self::entityManager()->getConnection();
        $affected = $connection->executeStatement(
            'INSERT INTO core_interact_run ('
            . 'run_id, request_id, playthrough_id, session_id, composition_id, composition_rev, '
            . 'target_rid, plan, created_at, expires_at'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ' . self::jsonSlot() . ', ?, ?) '
            . 'ON CONFLICT (session_id, request_id) DO NOTHING',
            [
                $run['run_id'],
                $run['request_id'],
                $run['playthrough_id'],
                $run['session_id'],
                $run['composition_id'],
                $run['composition_rev'],
                $run['target_rid'],
                $run['plan'],
                $run['created_at'],
                $run['expires_at'],
            ],
            [
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::INTEGER,
                ParameterType::STRING,
                ParameterType::STRING,
                PreciseDateTimeType::NAME,
                PreciseDateTimeType::NAME,
            ]
        );
        $row = self::findByRequest($run['session_id'], $run['request_id']);
        if ($row === null) {
            throw new RuntimeException('The interact run was not stored.');
        }
        if ($affected === 1) {
            return ['status' => self::RECORDED, 'row' => $row];
        }

        return ['status' => self::sameRun($row, $run) ? self::DUPLICATE : self::MISMATCH, 'row' => $row];
    }

    /**
     * Returns the run already stored for this session and request, or null when none exists.
     *
     * A stored row is duplicate when every immutable field matches and mismatch
     * otherwise. The comparison is the same one a conflicting insert uses.
     * This does not insert, change the expiry, or write a receipt.
     *
     * @param array{request_id: string, playthrough_id: string, session_id: string, composition_id: string, composition_rev: int, target_rid: string, target_kind: string, effects_supported: list<array{name: string, v: int}>, request_digest?: string} $run
     * @return array{status: string, row: array<string, mixed>}|null
     */
    public static function findStored(array $run): ?array
    {
        $row = self::findByRequest($run['session_id'], $run['request_id']);
        if ($row === null) {
            return null;
        }

        return ['status' => self::sameRun($row, $run) ? self::DUPLICATE : self::MISMATCH, 'row' => $row];
    }

    /**
     * Locks one run row, or returns null when that run does not exist.
     *
     * @return array<string, mixed>|null
     */
    public static function lockRun(string $runId): ?array
    {
        $row = self::entityManager()->getConnection()->fetchAssociative(
            'SELECT run_id, request_id, playthrough_id, session_id, composition_id, composition_rev, '
            . 'target_rid, plan, created_at, expires_at '
            . 'FROM core_interact_run WHERE run_id = ? FOR UPDATE',
            [$runId]
        );

        return $row === false ? null : $row;
    }

    /**
     * Counts the runs of one composition a playthrough opened at or after $since.
     *
     * The free-text planner reads it, inside the active-playthrough lock, for its per-minute limit.
     */
    public static function countSince(string $playthroughId, string $compositionId, DateTimeImmutable $since): int
    {
        return (int) self::entityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM core_interact_run WHERE playthrough_id = ? AND composition_id = ? AND created_at >= ?',
            [$playthroughId, $compositionId, $since],
            [ParameterType::STRING, ParameterType::STRING, PreciseDateTimeType::NAME]
        );
    }

    /**
     * Returns the stored receipt for one run, or null when none has been written.
     *
     * @return array{steps: array<mixed>, narration: array{text: string, parts: list<string>}}|null
     */
    public static function findReceipt(string $runId): ?array
    {
        $row = self::entityManager()->getConnection()->fetchAssociative(
            'SELECT steps, narration FROM core_interact_receipt WHERE run_id = ?',
            [$runId]
        );
        if ($row === false) {
            return null;
        }

        return self::receiptPayload($row);
    }

    /**
     * Inserts one receipt. An identical step list keeps the first narration.
     *
     * @param list<array<string, mixed>> $expectedSteps
     * @return array{status: string, narration: array{text: string, parts: list<string>}}
     */
    public static function insertReceipt(string $runId, string $steps, string $narration, DateTimeImmutable $now): array
    {
        $connection = self::entityManager()->getConnection();
        $affected = $connection->executeStatement(
            'INSERT INTO core_interact_receipt (run_id, steps, narration, recorded_at) VALUES (?, '
            . self::jsonSlot() . ', ?, ?) ON CONFLICT (run_id) DO NOTHING',
            [$runId, $steps, $narration, $now],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, PreciseDateTimeType::NAME]
        );
        $stored = self::findReceipt($runId);
        if ($stored === null) {
            throw new RuntimeException('The interact receipt was not stored.');
        }
        if ($affected === 1) {
            return ['status' => self::RECORDED, 'narration' => $stored['narration']];
        }
        $expected = json_decode($steps, true);

        return [
            'status' => is_array($expected) && self::canonicalJson($stored['steps']) === self::canonicalJson($expected) ? self::DUPLICATE : self::MISMATCH,
            'narration' => $stored['narration'],
        ];
    }

    /**
     * Returns the shared EntityManager.
     */
    private static function entityManager(): EntityManagerInterface
    {
        if (self::$entityManager === null) {
            throw new LogicException('InteractRunDAO::configure() must be called before the DAO is used.');
        }

        return self::$entityManager;
    }

    private static function jsonSlot(): string
    {
        return self::entityManager()->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform
            ? 'CAST(? AS JSONB)'
            : '?';
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function findByRequest(string $sessionId, string $requestId): ?array
    {
        $row = self::entityManager()->getConnection()->fetchAssociative(
            'SELECT run_id, request_id, playthrough_id, session_id, composition_id, composition_rev, '
            . 'target_rid, plan, created_at, expires_at '
            . 'FROM core_interact_run WHERE session_id = ? AND request_id = ?',
            [$sessionId, $requestId]
        );

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{request_id: string, playthrough_id: string, session_id: string, composition_id: string, composition_rev: int, target_rid: string, target_kind: string, effects_supported: list<array{name: string, v: int}>, request_digest?: string} $run
     */
    private static function sameRun(array $row, array $run): bool
    {
        $plan = json_decode((string) $row['plan'], true);
        if (!is_array($plan)) {
            return false;
        }

        return strtolower((string) $row['request_id']) === $run['request_id']
            && strtolower((string) $row['session_id']) === $run['session_id']
            && strtolower((string) $row['playthrough_id']) === $run['playthrough_id']
            && (string) $row['composition_id'] === $run['composition_id']
            && (int) $row['composition_rev'] === $run['composition_rev']
            && (string) $row['target_rid'] === $run['target_rid']
            && ($plan['target_kind'] ?? null) === $run['target_kind']
            && self::canonicalJson($plan['effects_supported'] ?? null) === self::canonicalJson($run['effects_supported'])
            && (!array_key_exists('request_digest', $run) || ($plan['request_digest'] ?? null) === $run['request_digest']);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{steps: array<mixed>, narration: array{text: string, parts: list<string>}}
     */
    private static function receiptPayload(array $row): array
    {
        $steps = json_decode((string) $row['steps'], true);
        $narration = json_decode((string) $row['narration'], true);
        if (!is_array($steps) || !is_array($narration) || !is_string($narration['text'] ?? null) || !is_array($narration['parts'] ?? null)) {
            throw new RuntimeException('The interact receipt row is not readable.');
        }
        $parts = [];
        foreach ($narration['parts'] as $part) {
            if (!is_string($part)) {
                throw new RuntimeException('The interact receipt narration is not readable.');
            }
            $parts[] = $part;
        }

        return ['steps' => $steps, 'narration' => ['text' => $narration['text'], 'parts' => $parts]];
    }

    /** PostgreSQL JSONB may reorder object keys. Keep list order and scalar types exact. */
    private static function canonicalJson(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonicalJson(...), $value);
    }
}
