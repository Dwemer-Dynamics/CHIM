<?php

/**
 * Reads and writes core_action_receipt under the caller's transaction.
 *
 * The queue message is locked here so two reports of one message cannot both
 * insert. The foreign key removes a receipt when message retention deletes
 * that queue row. PostgreSQL and the SQLite test schema both honor
 * ON CONFLICT and ON DELETE CASCADE.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use Chim\Core\Entities\Base\AbstractQueuedMessage;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use LogicException;
use RuntimeException;

final class ActionReceiptDAO
{
    public const STORE = 'store';
    public const RECORDED = 'recorded';
    public const DUPLICATE = 'duplicate';
    public const MISMATCH = 'mismatch';
    public const LATE = 'late';

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Locks one queue row and returns it, refreshing any copy already in memory.
     */
    public static function lockMessage(int $messageId): ?AbstractQueuedMessage
    {
        $message = self::entityManager()->createQuery(
            'SELECT m FROM ' . AbstractQueuedMessage::class . ' m WHERE m.id = :id'
        )
            ->setParameter('id', $messageId)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $message instanceof AbstractQueuedMessage ? $message : null;
    }

    /**
     * Inserts one receipt. A repeated identical report does not change the first row.
     *
     * @param array{action_message_id: int, origin_request_id: string, chain_id: string, session_id: string, playthrough_id: string, owner_rid: string, character_id: ?int, action: string, outcome: string, reason: ?string} $receipt
     */
    public static function store(array $receipt, DateTimeImmutable $now): string
    {
        $connection = self::entityManager()->getConnection();
        $affected = $connection->executeStatement(
            'INSERT INTO core_action_receipt ('
            . 'action_message_id, origin_request_id, chain_id, session_id, playthrough_id, '
            . 'owner_rid, character_id, action, outcome, reason, created_at'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT (action_message_id) DO NOTHING',
            [
                $receipt['action_message_id'],
                $receipt['origin_request_id'],
                $receipt['chain_id'],
                $receipt['session_id'],
                $receipt['playthrough_id'],
                $receipt['owner_rid'],
                $receipt['character_id'],
                $receipt['action'],
                $receipt['outcome'],
                $receipt['reason'],
                $now,
            ],
            [
                ParameterType::INTEGER,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                $receipt['character_id'] === null ? ParameterType::NULL : ParameterType::INTEGER,
                ParameterType::STRING,
                ParameterType::STRING,
                $receipt['reason'] === null ? ParameterType::NULL : ParameterType::STRING,
                PreciseDateTimeType::NAME,
            ]
        );
        if ($affected === 1) {
            return self::RECORDED;
        }
        $row = $connection->fetchAssociative(
            'SELECT origin_request_id, chain_id, session_id, playthrough_id, owner_rid, '
            . 'character_id, action, outcome, reason FROM core_action_receipt WHERE action_message_id = ?',
            [$receipt['action_message_id']]
        );
        if ($row === false) {
            throw new RuntimeException('The action receipt was not stored.');
        }

        return self::same($row, $receipt) ? self::DUPLICATE : self::MISMATCH;
    }

    /**
     * Reads one receipt by the queue message it reports, including the time it was stored.
     *
     * @return array{action_message_id: int, origin_request_id: string, chain_id: string, session_id: string, playthrough_id: string, owner_rid: string, character_id: ?int, action: string, outcome: string, reason: ?string, created_at: DateTimeImmutable}|null
     */
    public static function find(int $messageId): ?array
    {
        $row = self::entityManager()->getConnection()->fetchAssociative(
            'SELECT action_message_id, origin_request_id, chain_id, session_id, playthrough_id, '
            . 'owner_rid, character_id, action, outcome, reason, created_at '
            . 'FROM core_action_receipt WHERE action_message_id = ?',
            [$messageId]
        );
        if ($row === false) {
            return null;
        }
        $created = $row['created_at'];
        if (!$created instanceof DateTimeImmutable) {
            try {
                $created = new DateTimeImmutable((string) $created);
            } catch (\Exception) {
                return null;
            }
        }

        $reason = $row['reason'];

        return [
            'action_message_id' => (int) $row['action_message_id'],
            'origin_request_id' => strtolower((string) $row['origin_request_id']),
            'chain_id' => strtolower((string) $row['chain_id']),
            'session_id' => strtolower((string) $row['session_id']),
            'playthrough_id' => strtolower((string) $row['playthrough_id']),
            'owner_rid' => (string) $row['owner_rid'],
            // A narrator action has no NPC, so its row holds no character.
            'character_id' => $row['character_id'] === null ? null : (int) $row['character_id'],
            'action' => (string) $row['action'],
            'outcome' => (string) $row['outcome'],
            'reason' => $reason === null ? null : (string) $reason,
            'created_at' => $created->setTimezone(new DateTimeZone('UTC')),
        ];
    }

    /**
     * Returns when the game last applied one action for one NPC, in any load of $playthroughId (of any playthrough
     * when null), or null. Generic cooldowns read it.
     */
    public static function lastAppliedAt(int $characterId, string $action, ?string $playthroughId = null): ?DateTimeImmutable
    {
        $value = self::entityManager()->getConnection()->fetchOne(
            "SELECT MAX(created_at) FROM core_action_receipt WHERE character_id = ? AND action = ? AND outcome = 'applied'"
            . ($playthroughId === null ? '' : ' AND playthrough_id = ?'),
            $playthroughId === null ? [$characterId, $action] : [$characterId, $action, $playthroughId],
            $playthroughId === null ? [ParameterType::INTEGER, ParameterType::STRING]
                : [ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING]
        );

        return is_string($value) ? (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC')) : null;
    }

    /**
     * Returns one NPC's receipts of one load session stored at or after $since, newest first.
     *
     * @return list<array{action: string, outcome: string, reason: ?string, created_at: DateTimeImmutable}>
     */
    public static function recentFor(string $playthroughId, string $sessionId, int $characterId, DateTimeImmutable $since, int $limit): array
    {
        $rows = self::entityManager()->getConnection()->fetchAllAssociative(
            'SELECT action, outcome, reason, created_at FROM core_action_receipt '
            . 'WHERE playthrough_id = ? AND session_id = ? AND character_id = ? AND created_at >= ? '
            . 'ORDER BY created_at DESC, action_message_id DESC LIMIT ' . max(1, min(16, $limit)),
            [$playthroughId, $sessionId, $characterId, $since],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, PreciseDateTimeType::NAME]
        );
        $found = [];
        foreach ($rows as $row) {
            $created = $row['created_at'] ?? null;
            if (!$created instanceof DateTimeImmutable) {
                try {
                    $created = new DateTimeImmutable((string) $created);
                } catch (\Exception) {
                    continue;
                }
            }
            $reason = $row['reason'] ?? null;
            $found[] = [
                'action' => (string) $row['action'],
                'outcome' => (string) $row['outcome'],
                'reason' => $reason === null ? null : (string) $reason,
                'created_at' => $created->setTimezone(new DateTimeZone('UTC')),
            ];
        }

        return $found;
    }

    /**
     * Returns the shared EntityManager.
     */
    private static function entityManager(): EntityManagerInterface
    {
        if (self::$entityManager === null) {
            throw new LogicException('ActionReceiptDAO::configure() must be called before the DAO is used.');
        }

        return self::$entityManager;
    }

    /**
     * Tells whether the stored row is the same report the game sent again.
     *
     * @param array<string, mixed> $row
     * @param array{origin_request_id: string, chain_id: string, session_id: string, playthrough_id: string, owner_rid: string, character_id: ?int, action: string, outcome: string, reason: ?string} $receipt
     */
    private static function same(array $row, array $receipt): bool
    {
        $reason = $row['reason'];
        $reason = $reason === null ? null : (string) $reason;

        return (string) $row['origin_request_id'] === $receipt['origin_request_id']
            && strtolower((string) $row['chain_id']) === $receipt['chain_id']
            && strtolower((string) $row['session_id']) === $receipt['session_id']
            && strtolower((string) $row['playthrough_id']) === $receipt['playthrough_id']
            && (string) $row['owner_rid'] === $receipt['owner_rid']
            && ($row['character_id'] === null ? null : (int) $row['character_id']) === $receipt['character_id']
            && (string) $row['action'] === $receipt['action']
            && (string) $row['outcome'] === $receipt['outcome']
            && $reason === $receipt['reason'];
    }
}
