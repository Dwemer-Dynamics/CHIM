<?php

/**
 * Provides persistence for the detail rows of item transfers and equipment changes, always written with their context event.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class PhysicalObservationDAO
{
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
     * Stores the context event with $recordEvent and its detail row in one transaction, and returns the event.
     *
     * $recordEvent stores the event and returns its ID and the event. When
     * either write fails neither is kept. A transaction the caller already
     * holds is joined, so the caller's rollback removes both as well.
     *
     * @template T
     * @param callable(): array{0: int, 1: T} $recordEvent
     * @param array<string, mixed> $payload
     * @return T
     */
    public static function recordWith(
        callable $recordEvent,
        string $kind,
        ?int $characterId,
        ?int $otherCharacterId,
        int $gamets,
        int $gametm,
        array $payload
    ): mixed {
        return self::connection()->transactional(
            static function (Connection $connection) use ($recordEvent, $kind, $characterId, $otherCharacterId, $gamets, $gametm, $payload): mixed {
                [$eventId, $event] = $recordEvent();
                $connection->executeStatement(
                    'INSERT INTO core_physical_observation '
                    . '(character_id, other_character_id, kind, gamets, gametm, payload, context_event_id, created_at) '
                    . 'VALUES (:character, :other, :kind, :gamets, :gametm, CAST(:payload AS JSONB), :event, NOW())',
                    [
                        'character' => $characterId,
                        'other' => $otherCharacterId,
                        'kind' => $kind,
                        'gamets' => $gamets,
                        'gametm' => $gametm,
                        'payload' => json_encode((object) $payload, JSON_THROW_ON_ERROR),
                        'event' => $eventId,
                    ]
                );

                return $event;
            }
        );
    }

    /**
     * Fills the detail row's NPC IDs that are still NULL.
     *
     * An ID already stored is never replaced, so a rid that now names
     * another actor never moves a recorded fact to it. Called inside the
     * transaction that holds the context event's row lock, so the event is
     * always locked before its detail row.
     */
    public static function fillSubjects(int $contextEventId, ?int $characterId, ?int $otherCharacterId): void
    {
        self::connection()->executeStatement(
            'UPDATE core_physical_observation SET character_id = COALESCE(character_id, :character), '
            . 'other_character_id = COALESCE(other_character_id, :other) WHERE context_event_id = :event',
            ['character' => $characterId, 'other' => $otherCharacterId, 'event' => $contextEventId]
        );
    }

    /**
     * Returns the detail row of a context event, or null when it has none.
     *
     * @return array{character_id: int|null, other_character_id: int|null, kind: string, gamets: int, gametm: int, payload: array<string, mixed>}|null
     */
    public static function findByContextEvent(int $contextEventId): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT character_id, other_character_id, kind, gamets, gametm, payload FROM core_physical_observation '
            . 'WHERE context_event_id = :event',
            ['event' => $contextEventId]
        );
        if ($row === false) {
            return null;
        }

        return [
            'character_id' => $row['character_id'] === null ? null : (int) $row['character_id'],
            'other_character_id' => $row['other_character_id'] === null ? null : (int) $row['other_character_id'],
            'kind' => (string) $row['kind'],
            'gamets' => (int) $row['gamets'],
            'gametm' => (int) $row['gametm'],
            'payload' => json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Returns the shared connection.
     */
    private static function connection(): Connection
    {
        return (self::$instance ?? throw new LogicException(
            'Database::boot() must be called before storing physical observations.'
        ))->entityManager->getConnection();
    }
}
