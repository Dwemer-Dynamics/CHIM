<?php

/**
 * Claims one delivered use_soulgaze queue message, once, under the caller's transaction.
 *
 * The row is the right to call the vision provider for that message. A second insert
 * does nothing. The issued-cooldown table is not this ledger, and a receipt is not either.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class UseSoulGazeClaimDAO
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
     * Locks the queue row and returns its status and JSON columns, or null when it is absent.
     *
     * The lock is held until the caller's transaction ends, so two describes of one message
     * cannot both pass the delivered check.
     *
     * @return array<string, mixed>|null
     */
    public static function lockMessage(int $messageId): ?array
    {
        $row = self::entityManager()->getConnection()->fetchAssociative(
            'SELECT status, message_type, payload, request_payload, delivered_at FROM core_message_queue '
            . 'WHERE id = :id FOR UPDATE',
            ['id' => $messageId]
        );

        return $row === false ? null : $row;
    }

    /** A cancelled origin or a newer chain in the same save retires the capture. */
    public static function retired(int $messageId, string $playthrough, string $session, string $chain): bool
    {
        return self::entityManager()->getConnection()->fetchOne(
            'SELECT 1 FROM core_message_queue AS action WHERE action.id = :id AND EXISTS ('
            . 'SELECT 1 FROM core_dialogue_request AS turn WHERE '
            . '(turn.request_id = action.request_id AND turn.cancelled_at IS NOT NULL) OR '
            . "(turn.request_type = 'dialogue.request' AND turn.request_created_at > action.request_created_at "
            . 'AND turn.chain_id <> :chain '
            . "AND turn.request_payload->>'playthrough_id' = :playthrough AND turn.request_payload->>'session_id' = :session))",
            ['id' => $messageId, 'playthrough' => $playthrough, 'session' => $session, 'chain' => $chain]
        ) !== false;
    }

    /**
     * Inserts the claim. False when this message was already claimed.
     */
    public static function insert(int $messageId): bool
    {
        $inserted = self::entityManager()->getConnection()->executeStatement(
            'INSERT INTO core_use_soulgaze_claim (message_id) VALUES (:id) ON CONFLICT (message_id) DO NOTHING',
            ['id' => $messageId]
        );

        return $inserted === 1;
    }

    /** Records the exact transient description without storing text or the image. */
    public static function recordDescription(int $messageId, string $description): bool
    {
        return self::entityManager()->getConnection()->executeStatement(
            'UPDATE core_use_soulgaze_claim SET description_sha256 = :digest '
            . 'WHERE message_id = :id AND description_sha256 IS NULL',
            ['digest' => hash('sha256', $description), 'id' => $messageId]
        ) === 1;
    }

    /** Confirms the scene is the returned description for this claim. */
    public static function matchesDescription(int $messageId, string $description): bool
    {
        $digest = self::entityManager()->getConnection()->fetchOne(
            'SELECT description_sha256 FROM core_use_soulgaze_claim WHERE message_id = :id',
            ['id' => $messageId]
        );

        return is_string($digest) && hash_equals($digest, hash('sha256', $description));
    }

    /**
     * Returns the shared EntityManager.
     */
    private static function entityManager(): EntityManagerInterface
    {
        if (self::$entityManager === null) {
            throw new LogicException('UseSoulGazeClaimDAO::configure() must be called before the DAO is used.');
        }

        return self::$entityManager;
    }
}
