<?php

/**
 * Writes and reads core_action_offer_capture.
 *
 * The first identity for a request, NPC and surface is kept. A later insert
 * does not replace it. Deleting the dialogue request or the playthrough
 * removes the row. Reads do not insert or update.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use LogicException;

final class ActionOfferCaptureDAO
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
     * Inserts one capture. A row already stored for that turn and NPC is left unchanged.
     *
     * @param array{request_id: string, playthrough_id: string, session_id: string, owner_rid: string, character_id: int, surface: string, offers: array<string, mixed>} $capture
     */
    public static function insert(array $capture): void
    {
        $connection = self::entityManager()->getConnection();
        $connection->executeStatement(
            'INSERT INTO core_action_offer_capture ('
            . 'request_id, playthrough_id, session_id, owner_rid, character_id, surface, offers, created_at'
            . ') VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?) '
            . 'ON CONFLICT (request_id, character_id, surface) DO NOTHING',
            [
                $capture['request_id'],
                $capture['playthrough_id'],
                $capture['session_id'],
                $capture['owner_rid'],
                $capture['character_id'],
                $capture['surface'],
                json_encode($capture['offers'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP'),
            ],
            [
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::INTEGER,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
            ]
        );
    }

    /**
     * Returns the captures stored for one request, in character and surface order.
     *
     * Each offers value is decoded. A document that is not JSON is omitted.
     *
     * @return list<array{request_id: string, playthrough_id: string, session_id: string, owner_rid: string, character_id: int, surface: string, offers: array<string, mixed>}>
     */
    public static function forRequest(string $requestId): array
    {
        $rows = self::entityManager()->getConnection()->fetchAllAssociative(
            'SELECT request_id, playthrough_id, session_id, owner_rid, character_id, surface, offers '
            . 'FROM core_action_offer_capture WHERE request_id = ? ORDER BY character_id, surface',
            [$requestId]
        );
        $captures = [];
        foreach ($rows as $row) {
            $offers = $row['offers'] ?? null;
            if (is_string($offers)) {
                try {
                    $offers = json_decode($offers, true, 8, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    continue;
                }
            }
            if (!is_array($offers)) {
                continue;
            }
            $characterId = $row['character_id'] ?? null;
            if (is_string($characterId) && ctype_digit($characterId)) {
                $characterId = (int) $characterId;
            }
            if (!is_int($characterId) || !is_string($row['request_id'] ?? null) || !is_string($row['playthrough_id'] ?? null)
                || !is_string($row['session_id'] ?? null) || !is_string($row['owner_rid'] ?? null)
                || !is_string($row['surface'] ?? null)) {
                continue;
            }
            $captures[] = [
                'request_id' => $row['request_id'],
                'playthrough_id' => strtolower($row['playthrough_id']),
                'session_id' => strtolower($row['session_id']),
                'owner_rid' => $row['owner_rid'],
                'character_id' => $characterId,
                'surface' => $row['surface'],
                'offers' => $offers,
            ];
        }

        return $captures;
    }

    /**
     * Returns the newest capture stored for one NPC on any request, or null when none is stored.
     *
     * @return array{request_id: string, playthrough_id: string, session_id: string, owner_rid: string, character_id: int, surface: string, offers: array<string, mixed>}|null
     */
    public static function latestForCharacter(int $characterId): ?array
    {
        $row = self::entityManager()->getConnection()->fetchAssociative(
            'SELECT request_id FROM core_action_offer_capture WHERE character_id = ? ORDER BY id DESC LIMIT 1',
            [$characterId],
            [ParameterType::INTEGER]
        );
        if ($row === false || !is_string($row['request_id'] ?? null)) {
            return null;
        }
        foreach (self::forRequest($row['request_id']) as $capture) {
            if ($capture['character_id'] === $characterId) {
                $latest = $capture;
            }
        }

        return $latest ?? null;
    }

    /**
     * Notes on a direct dialogue capture that the model named an action and nothing was sent.
     *
     * Only a dialogue_single or dialogue_two_step row of that request and NPC is changed, and only
     * once. A missing row changes nothing.
     */
    public static function markUnfulfilled(string $requestId, int $characterId, string $intent): void
    {
        self::entityManager()->getConnection()->executeStatement(
            'UPDATE core_action_offer_capture SET unfulfilled_intent = ? '
            . "WHERE request_id = ? AND character_id = ? AND surface IN ('dialogue_single', 'dialogue_two_step') "
            . 'AND unfulfilled_intent IS NULL',
            [$intent, $requestId, $characterId],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER]
        );
    }

    /**
     * Returns one NPC's unfulfilled intents of one load session stored at or after $since, newest first.
     *
     * @return list<array{intent: string, created_at: DateTimeImmutable}>
     */
    public static function recentUnfulfilled(string $playthroughId, string $sessionId, int $characterId, DateTimeImmutable $since, int $limit): array
    {
        $rows = self::entityManager()->getConnection()->fetchAllAssociative(
            'SELECT unfulfilled_intent, created_at FROM core_action_offer_capture '
            . 'WHERE playthrough_id = ? AND session_id = ? AND character_id = ? AND unfulfilled_intent IS NOT NULL '
            . 'AND created_at >= ? ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(16, $limit)),
            [$playthroughId, $sessionId, $characterId, $since->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP')],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING]
        );
        $found = [];
        foreach ($rows as $row) {
            $at = self::timestamp($row['created_at'] ?? null);
            if (is_string($row['unfulfilled_intent'] ?? null) && $at !== null) {
                $found[] = ['intent' => $row['unfulfilled_intent'], 'created_at' => $at];
            }
        }

        return $found;
    }

    /**
     * Reads a stored timestamp in UTC, or null when it cannot be read.
     */
    private static function timestamp(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Returns the configured EntityManager.
     */
    private static function entityManager(): EntityManagerInterface
    {
        if (self::$entityManager === null) {
            throw new LogicException('ActionOfferCaptureDAO is not configured.');
        }

        return self::$entityManager;
    }
}
