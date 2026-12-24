<?php

/**
 * Stores the checked Director scene plan for the current load.
 *
 * A row starts pending, becomes published only after the whole plan checks
 * out, and is superseded or cancelled when a newer turn, a cancel, or a load
 * takes over. Writes belong inside Playthrough::withActivePlaythrough() with
 * serialized dialogue. PostgreSQL only.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class DirectorScenePlanDAO
{
    public const STORED = 'stored';
    public const CONFLICT = 'conflict';
    public const PENDING = 'pending';
    public const PUBLISHED = 'published';
    public const CANCELLED = 'cancelled';
    public const SUPERSEDED = 'superseded';

    private static ?Connection $connection = null;

    /**
     * Uses the connection of the EntityManager shared by every DAO.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$connection = $entityManager->getConnection();
    }

    /**
     * Admits an independent cast under the dialogue lock, or replaces the load’s plans for a legacy request.
     *
     * The same plan id on this load is a conflict and changes nothing. The
     * caller has already checked that the playthrough and session are current.
     *
     * @param array<string, mixed> $document
     */
    public static function begin(
        string $playthroughId,
        string $sessionId,
        string $planId,
        string $requestId,
        array $document,
    ): string {
        $connection = self::connection();
        $existing = $connection->fetchOne(
            'SELECT 1 FROM core_director_scene_plan WHERE playthrough_id = ? AND session_id = ? AND plan_id = ?',
            [$playthroughId, $sessionId, $planId]
        );
        if ($existing !== false) {
            return self::CONFLICT;
        }
        if (!isset($document['multichat'])) {
            self::retireOpen($playthroughId, $sessionId);
        } else {
            // Pending casts own their actors too. Compare both stable identities and runtime references.
            $rows = $connection->fetchAllAssociative(
                "SELECT plan_id, document, status, EXTRACT(EPOCH FROM clock_timestamp() - created_at) AS age
                 FROM core_director_scene_plan
                 WHERE playthrough_id = ? AND session_id = ? AND status IN ('pending', 'published') FOR UPDATE",
                [$playthroughId, $sessionId]
            );
            $retire = [];
            $generating = 0;
            foreach ($rows as $row) {
                $other = json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR);
                // Socket epochs increase within this load. Retire abandoned casts on the first new
                // reservation, and never let a delayed request evict a more recent connection.
                if (isset($other['multichat'], $document['conversation_id'])) {
                    $previous = $other['connection_epoch'] ?? 0;
                    $incoming = $document['connection_epoch'] ?? 0;
                    if ($previous > $incoming) {
                        return self::CONFLICT;
                    }
                    if ($previous < $incoming) {
                        $retire[$row['plan_id']] = $other['conversation_id'] ?? null;
                        continue;
                    }
                }
                $finished = isset($other['lines']) && count($other['completions'] ?? []) === count($other['lines']);
                if ($finished || (float) $row['age'] >= ($row['status'] === self::PENDING ? 90 : 900)) {
                    $retire[$row['plan_id']] = $other['conversation_id'] ?? null;
                    continue;
                }
                if ($row['status'] === self::PENDING && ++$generating >= 2) {
                    return self::CONFLICT;
                }
                if (!isset($other['multichat']) || $other['multichat'] === $document['multichat']
                    || array_intersect(array_column($other['cast'], 'rid'), array_column($document['cast'], 'rid'))
                    || array_intersect(array_column($other['cast'], 'character_id'), array_column($document['cast'], 'character_id'))) {
                    return self::CONFLICT;
                }
            }
            foreach (array_keys($retire) as $id) {
                self::retireOpen($playthroughId, $sessionId, $id, conversation: $retire[$id]);
            }
        }
        $connection->executeStatement(
            'INSERT INTO core_director_scene_plan '
            . '(plan_id, playthrough_id, session_id, request_id, schema_version, status, document, created_at) '
            . 'VALUES (?, ?, ?, ?, 1, ?, CAST(? AS jsonb), clock_timestamp())',
            [$planId, $playthroughId, $sessionId, $requestId, self::PENDING, self::encode($document)]
        );

        return self::STORED;
    }

    /**
     * True while this plan is still the pending row of this load.
     */
    public static function isPending(string $playthroughId, string $sessionId, string $planId): bool
    {
        $pending = self::connection()->fetchOne(
            'SELECT 1 FROM core_director_scene_plan '
            . 'WHERE playthrough_id = ? AND session_id = ? AND plan_id = ? AND status = ?',
            [$playthroughId, $sessionId, $planId, self::PENDING]
        );

        return $pending !== false;
    }

    /**
     * Replaces the pending document with the published plan. A retired row is left as it is.
     *
     * @param array<string, mixed> $document
     */
    public static function publish(
        string $playthroughId,
        string $sessionId,
        string $planId,
        array $document,
    ): bool {
        $updated = self::connection()->executeStatement(
            'UPDATE core_director_scene_plan SET status = ?, document = CAST(? AS jsonb) '
            . 'WHERE playthrough_id = ? AND session_id = ? AND plan_id = ? AND status = ?',
            [self::PUBLISHED, self::encode($document), $playthroughId, $sessionId, $planId, self::PENDING]
        );

        return $updated === 1;
    }

    /**
     * Marks a plan cancelled when it is still pending. A published plan is left for an explicit retire.
     */
    public static function cancelIfPending(string $planId): void
    {
        self::connection()->executeStatement(
            'UPDATE core_director_scene_plan SET status = ? WHERE plan_id = ? AND status = ?',
            [self::CANCELLED, $planId, self::PENDING]
        );
    }

    /**
     * Marks open plans superseded within the supplied load, chain and request scope.
     */
    public static function retireOpen(string $playthroughId, ?string $sessionId = null, ?string $chainId = null, ?string $requestId = null, ?string $conversation = null): void
    {
        $sql = 'UPDATE core_director_scene_plan SET status = ? WHERE playthrough_id = ? AND status IN (?, ?)';
        $parameters = [self::SUPERSEDED, $playthroughId, self::PENDING, self::PUBLISHED];
        foreach (['session_id' => $sessionId, 'plan_id' => $chainId, 'request_id' => $requestId] as $column => $value) {
            if ($value !== null) {
                $sql .= ' AND ' . $column . ' = ?';
                $parameters[] = $value;
            }
        }
        if ($conversation !== null) {
            $sql .= " AND document->>'conversation_id' = ?";
            $parameters[] = $conversation;
        } else {
            $sql .= " AND document->>'conversation_id' IS NULL";
        }
        self::connection()->executeStatement($sql, $parameters);
    }

    /**
     * Locks the published plan of this load and returns its request and document.
     *
     * Null when this plan is not the published row of this load. The caller is
     * already inside the dialogue transaction. Another completion of the same
     * plan waits on this row.
     *
     * @return array{request_id: string, document: array<string, mixed>}|null
     */
    public static function lockPublished(string $playthroughId, string $sessionId, string $planId): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT request_id, document FROM core_director_scene_plan '
            . 'WHERE playthrough_id = ? AND session_id = ? AND plan_id = ? AND status = ? FOR UPDATE',
            [$playthroughId, $sessionId, $planId, self::PUBLISHED]
        );
        if ($row === false) {
            return null;
        }
        $document = is_string($row['document'])
            ? json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR)
            : $row['document'];
        if (!is_array($document) || array_is_list($document) || !is_string($row['request_id'])) {
            return null;
        }

        return ['request_id' => $row['request_id'], 'document' => $document];
    }

    /**
     * Replaces the published document. A plan that is no longer published is left as it is.
     *
     * @param array<string, mixed> $document
     */
    public static function writePublished(
        string $playthroughId,
        string $sessionId,
        string $planId,
        array $document,
    ): bool {
        $updated = self::connection()->executeStatement(
            'UPDATE core_director_scene_plan SET document = CAST(? AS jsonb) '
            . 'WHERE playthrough_id = ? AND session_id = ? AND plan_id = ? AND status = ?',
            [self::encode($document), $playthroughId, $sessionId, $planId, self::PUBLISHED]
        );

        return $updated === 1;
    }

    /**
     * Deletes every plan. A load calls this in its own transaction.
     */
    public static function clearForLoad(): void
    {
        self::connection()->executeStatement('DELETE FROM core_director_scene_plan');
    }

    /**
     * Encodes a document that stays inside the table's size check.
     *
     * @param array<string, mixed> $document
     */
    private static function encode(array $document): string
    {
        return json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Returns the configured connection.
     */
    private static function connection(): Connection
    {
        return self::$connection ?? throw new LogicException('The Director scene plan database is not configured.');
    }
}
