<?php

/** Stores and reads the latest correlated Oghma retrieval decisions. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Database;
use Doctrine\DBAL\Connection;
use Throwable;

final class OghmaAudit
{
    public const RETAINED = 1000;
    public const ROUTING = ['not_attempted', 'native', 'no_connector', 'no_match', 'routed'];

    /** Accepts only the dialogue server's UUID correlation format. */
    public static function validRequestId(?string $id): bool
    {
        return $id !== null && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id) === 1;
    }

    /** Writes at most one bounded record without joining a gameplay transaction. */
    public static function record(?string $requestId, string $status, string $routing, array $topics): void
    {
        if (!self::validRequestId($requestId)) {
            return;
        }
        try {
            $connection = Database::getEntityManager()->getConnection();
            if ($connection->isTransactionActive()) {
                return;
            }
            $encoded = json_encode($topics, JSON_THROW_ON_ERROR);
            $connection->transactional(static function (Connection $db) use ($requestId, $status, $routing, $encoded): void {
                $db->executeStatement("SET LOCAL statement_timeout = '100ms'");
                // One row per slot. An older concurrent writer cannot replace a newer decision.
                $db->executeStatement(
                    "WITH next AS (SELECT nextval('core_oghma_audit_id_seq') AS id)
                     INSERT INTO core_oghma_audit (slot, id, request_id, status, routing_outcome, topics)
                     SELECT id % " . self::RETAINED . ", id, ?, ?, ?, CAST(? AS jsonb) FROM next
                     ON CONFLICT (slot) DO UPDATE SET id = EXCLUDED.id, request_id = EXCLUDED.request_id,
                         created_at = EXCLUDED.created_at, status = EXCLUDED.status,
                         routing_outcome = EXCLUDED.routing_outcome, topics = EXCLUDED.topics
                     WHERE core_oghma_audit.id < EXCLUDED.id",
                    [$requestId, $status, $routing, $encoded]
                );
            });
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('OghmaAudit', 'Writing the Oghma audit', $exception);
            // Retrieval continues when this optional audit is unavailable.
        }
    }

    /** Reads one bounded page, newest first, with exact optional filters. */
    public static function page(int $limit, int $offset, ?string $routing, ?string $requestId): array
    {
        $where = [];
        $parameters = [];
        if ($routing !== null) {
            $where[] = 'routing_outcome = ?';
            $parameters[] = $routing;
        }
        if ($requestId !== null) {
            $where[] = 'request_id = ?';
            $parameters[] = $requestId;
        }
        $limit = max(1, min(50, $limit));
        $offset = max(0, min(self::RETAINED, $offset));
        $sql = "SELECT id, to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at,
                       request_id, status, routing_outcome, topics
                FROM core_oghma_audit";
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $rows = Database::getEntityManager()->getConnection()->fetchAllAssociative(
            $sql . ' ORDER BY id DESC LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset,
            $parameters
        );
        $more = count($rows) > $limit;
        if ($more) {
            array_pop($rows);
        }
        foreach ($rows as &$row) {
            $row['topics'] = json_decode($row['topics'], true, flags: JSON_THROW_ON_ERROR);
        }

        return ['items' => $rows, 'has_more' => $more];
    }
}
