<?php

/**
 * Reads and writes the pending sentiment recalculations (core_npc_sentiment_recalculation) with DBAL.
 *
 * One row per directed pair at most. The editor queues it; the sentiments worker advances its state and deletes
 * it when done, replacing the pair's snapshots in the same transaction (finish()). Phase 1 pairs are
 * NPC -> player; the target argument is there for NPC -> NPC.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class NpcSentimentRecalculationDAO
{
    private const COLUMNS = 'id, playthrough_id, source_character_id, target_kind, target_character_id, cursor_event_id, '
        . 'cursor_diary_id, state, evaluations, requests, estimated_evaluations, estimated_requests, requested_at, updated_at';
    private const PAIR = 'playthrough_id = :playthrough AND source_character_id = :source AND target_kind = :kind '
        . 'AND target_character_id IS NOT DISTINCT FROM CAST(:target AS integer)';

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Connects the DAO to the shared EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Queues a recalculation of a pair from a fresh state, replacing a pending one; returns its ID.
     *
     * @param array<string, mixed> $state
     */
    public static function queue(string $playthroughId, int $sourceId, ?int $targetId, array $state, ?int $estimatedEvaluations, ?int $estimatedRequests): int
    {
        $pair = self::pair($playthroughId, $sourceId, $targetId);

        return self::connection()->transactional(static function (Connection $connection) use ($pair, $state, $estimatedEvaluations, $estimatedRequests): int {
            $connection->executeStatement('DELETE FROM core_npc_sentiment_recalculation WHERE ' . self::PAIR, $pair, self::types());

            return (int) $connection->fetchOne(
                'INSERT INTO core_npc_sentiment_recalculation (playthrough_id, source_character_id, target_kind, target_character_id, state, '
                . 'estimated_evaluations, estimated_requests) VALUES (:playthrough, :source, :kind, :target, CAST(:state AS jsonb), :evaluations, :requests) RETURNING id',
                $pair + ['state' => self::json($state), 'evaluations' => $estimatedEvaluations, 'requests' => $estimatedRequests],
                self::types()
            );
        });
    }

    /**
     * Whether a playthrough exists, so a job is not queued for a missing one.
     */
    public static function playthroughExists(string $playthroughId): bool
    {
        return self::connection()->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ?', [$playthroughId]) !== false;
    }

    /**
     * Returns the pending recalculation of a pair, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $playthroughId, int $sourceId, ?int $targetId = null): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT ' . self::COLUMNS . ' FROM core_npc_sentiment_recalculation WHERE ' . self::PAIR,
            self::pair($playthroughId, $sourceId, $targetId),
            self::types()
        );

        return $row === false ? null : self::decode($row);
    }

    /**
     * Returns the source NPCs with a pending recalculation toward the player, oldest request first.
     *
     * @return list<int>
     */
    public static function pendingTowardPlayer(string $playthroughId): array
    {
        return array_map('intval', self::connection()->fetchFirstColumn(
            'SELECT source_character_id FROM core_npc_sentiment_recalculation WHERE playthrough_id = ? AND target_kind = ? ORDER BY requested_at, id',
            [$playthroughId, NpcSentimentDAO::TARGET_PLAYER]
        ));
    }

    /**
     * Stores the progress of a job: its state, the cursor rows it read and its counts. False when the job is gone.
     *
     * @param array<string, mixed> $state
     */
    public static function advance(int $id, array $state, ?int $eventId, ?int $diaryId, int $evaluations, int $requests): bool
    {
        return self::connection()->executeStatement(
            'UPDATE core_npc_sentiment_recalculation SET state = CAST(:state AS jsonb), cursor_event_id = :event, cursor_diary_id = :diary, '
            . 'evaluations = evaluations + :evaluations, requests = requests + :requests, updated_at = now() WHERE id = :id',
            ['state' => self::json($state), 'event' => $eventId, 'diary' => $diaryId, 'evaluations' => $evaluations, 'requests' => $requests, 'id' => $id]
        ) === 1;
    }

    /**
     * Ends a job: deletes it and replaces the pair's snapshots with the final one (when there is one), in one transaction.
     * A job cancelled or queued again meanwhile is gone, so its pass changes nothing; false then.
     *
     * @param array<string, mixed>|null $snapshot As for NpcSentimentDAO::append().
     */
    public static function finish(int $id, ?array $snapshot): bool
    {
        return self::connection()->transactional(static function (Connection $connection) use ($id, $snapshot): bool {
            if ($connection->executeStatement('DELETE FROM core_npc_sentiment_recalculation WHERE id = ?', [$id]) === 0) {
                return false;
            }
            if ($snapshot !== null) {
                NpcSentimentDAO::replace($snapshot);
            }

            return true;
        });
    }

    /**
     * Deletes the pending recalculation of a pair; true when there was one.
     */
    public static function cancel(string $playthroughId, int $sourceId, ?int $targetId = null): bool
    {
        return self::connection()->executeStatement(
            'DELETE FROM core_npc_sentiment_recalculation WHERE ' . self::PAIR,
            self::pair($playthroughId, $sourceId, $targetId),
            self::types()
        ) > 0;
    }

    /**
     * @return array{playthrough: string, source: int, kind: string, target: int|null}
     */
    private static function pair(string $playthroughId, int $sourceId, ?int $targetId): array
    {
        return [
            'playthrough' => $playthroughId,
            'source' => $sourceId,
            'kind' => $targetId === null ? NpcSentimentDAO::TARGET_PLAYER : NpcSentimentDAO::TARGET_NPC,
            'target' => $targetId,
        ];
    }

    /**
     * @return array<string, ParameterType>
     */
    private static function types(): array
    {
        return ['target' => ParameterType::INTEGER];
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function json(array $value): string
    {
        return json_encode((object) $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $int = static fn (mixed $value): ?int => $value === null ? null : (int) $value;

        return [
            'id' => (int) $row['id'],
            'playthrough_id' => (string) $row['playthrough_id'],
            'source_character_id' => (int) $row['source_character_id'],
            'target_character_id' => $int($row['target_character_id']),
            'cursor_event_id' => $int($row['cursor_event_id']),
            'cursor_diary_id' => $int($row['cursor_diary_id']),
            'state' => is_array($state = json_decode((string) $row['state'], true)) ? $state : [],
            'evaluations' => (int) $row['evaluations'],
            'requests' => (int) $row['requests'],
            'estimated_evaluations' => $int($row['estimated_evaluations']),
            'estimated_requests' => $int($row['estimated_requests']),
            'requested_at' => (string) $row['requested_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    private static function connection(): Connection
    {
        if (self::$entityManager === null) {
            throw new LogicException('NpcSentimentRecalculationDAO is not configured.');
        }

        return self::$entityManager->getConnection();
    }
}
