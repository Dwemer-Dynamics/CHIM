<?php

/**
 * Writes and prunes the log of speech, transcription and vision calls.
 *
 * Rows are inserted with plain SQL, not through the entity manager: a failed
 * insert must never close the manager that the rest of the request still uses.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

class MediaRequestLogDAO
{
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
     * Stores one call that has ended.
     *
     * @param array<string, mixed> $details
     */
    public static function add(
        DateTimeImmutable $createdAt,
        int $durationMs,
        string $kind,
        string $status,
        ?string $correlationId,
        ?int $connectorId,
        string $driver,
        string $model,
        ?string $inputText,
        ?string $outputText,
        array $details,
        ?string $errorMessage
    ): void {
        self::connection()->insert('core_media_request_log', [
            'created_at' => $createdAt,
            'duration_ms' => $durationMs,
            'kind' => $kind,
            'status' => $status,
            'correlation_id' => $correlationId,
            'connector_id' => $connectorId,
            'driver' => $driver,
            'model' => $model,
            'input_text' => $inputText,
            'output_text' => $outputText,
            'details' => $details,
            'error_message' => $errorMessage,
        ], ['created_at' => PreciseDateTimeType::NAME, 'details' => Types::JSON]);
    }

    /**
     * Deletes up to $limit entries created before $cutoff, oldest first, and returns how many went.
     */
    public static function pruneBefore(DateTimeImmutable $cutoff, int $limit = 1000): int
    {
        return (int) self::connection()->executeStatement(
            'DELETE FROM core_media_request_log WHERE id IN (SELECT id FROM core_media_request_log'
            . ' WHERE created_at < :cutoff ORDER BY created_at LIMIT ' . max(1, min(10000, $limit)) . ')',
            ['cutoff' => $cutoff],
            ['cutoff' => PreciseDateTimeType::NAME]
        );
    }

    private static function connection(): Connection
    {
        return (self::$instance ?? throw new \LogicException(
            'Database::boot() must be called before writing the media request log.'
        ))->entityManager->getConnection();
    }
}
