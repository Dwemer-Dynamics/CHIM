<?php

/**
 * Writes, reads and prunes the memory recall audit (core_memory_recall_audit).
 *
 * Rows are inserted with plain SQL, not through the entity manager: a failed insert must never close the manager
 * that the rest of the dialogue request still uses.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

class MemoryRecallAuditDAO
{
    private const TABLE = 'core_memory_recall_audit';

    /** Columns holding JSON, decoded when read. */
    private const JSON_COLUMNS = ['minime', 'search', 'memory_ids', 'candidates'];

    private static ?self $instance = null;

    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Configures the shared DAO instance with the application EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Stores one memory search of a dialogue request.
     *
     * @param array{request_id: string, chain_id: ?string, playthrough_id: string, character_id: int, gamets: int,
     *     phase: string, input_mode: ?string, query_text: string, minime: array<string, mixed>, search: array<string, mixed>,
     *     outcome: string, reason: string, memory_ids: list<int>, candidate_count: int, candidates: list<array<string, mixed>>,
     *     search_ms: ?int, error_message: ?string} $row
     */
    public static function add(array $row): void
    {
        self::connection()->insert(
            self::TABLE,
            $row,
            array_fill_keys(self::JSON_COLUMNS, Types::JSON)
        );
    }

    /**
     * Returns the searches of one dialogue request, oldest first, with their JSON columns decoded.
     *
     * @return list<array<string, mixed>>
     */
    public static function forRequest(string $requestId): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT * FROM ' . self::TABLE . ' WHERE request_id = :request ORDER BY id',
            ['request' => $requestId]
        );

        return array_map(static function (array $row): array {
            foreach (self::JSON_COLUMNS as $column) {
                $row[$column] = json_decode((string) $row[$column], true, 512, JSON_THROW_ON_ERROR);
            }

            return $row;
        }, $rows);
    }

    /**
     * Deletes up to $limit entries created before $cutoff, oldest first, and returns how many went.
     */
    public static function pruneBefore(DateTimeImmutable $cutoff, int $limit = 1000): int
    {
        return (int) self::connection()->executeStatement(
            'DELETE FROM ' . self::TABLE . ' WHERE id IN (SELECT id FROM ' . self::TABLE
            . ' WHERE created_at < :cutoff ORDER BY created_at LIMIT ' . max(1, min(10000, $limit)) . ')',
            ['cutoff' => $cutoff],
            ['cutoff' => Types::DATETIMETZ_IMMUTABLE]
        );
    }

    /**
     * Returns the database connection of the configured manager.
     */
    private static function connection(): Connection
    {
        return (self::$instance ?? throw new \LogicException(
            'Database::boot() must be called before writing the memory recall audit.'
        ))->entityManager->getConnection();
    }
}
