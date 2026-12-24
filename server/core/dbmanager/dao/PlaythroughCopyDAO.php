<?php

/**
 * Reads playthroughs and stores immutable playthrough copies for the edit route.
 *
 * The list never selects the payload. A create asks Playthrough for the copy
 * document and inserts that document; a restore reads it back and passes it to
 * Playthrough::restoreNpcRuntime. Nothing here accepts a client document.
 *
 * Restore, cleanup and recovery lock core_timeline_control on this connection
 * before they read an archive row, and they keep that lock until the same
 * transaction ends. This gives all archive mutations the same lock order.
 * The old restore read the archive first, so it could apply a copy after
 * cleanup had already moved it to Recovery. Playthrough::restoreNpcRuntime
 * takes the control row too, on the shared EntityManager connection, so the
 * outer lock is exclusive and is not a shared lock later upgraded inside the
 * savepoint. Cleanup of a copy whose playthrough is active is allowed. It
 * moves only that archive into recovery. It does not change the playthrough,
 * its live runtime, or its save points, and it never deletes a playthrough.
 * Expired previews and recovery rows are left in place; nothing here purges them.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\System\Playthrough;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use JsonException;
use LogicException;
use RuntimeException;

final class PlaythroughCopyDAO
{
    public const COPY_LIMIT = 50;

    public const PREVIEW_MINUTES = 15;

    private const CREATED_AT = <<<'SQL'
        to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"')
        SQL;

    private const DELETED_AT = <<<'SQL'
        to_char(deleted_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"')
        SQL;

    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application's EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Returns every playthrough, live copy header and cleaned copy header.
     *
     * The two archive lists are one statement, so a cleanup cannot publish a
     * copy in both of them. The payload is not selected.
     *
     * @return array{
     *     playthroughs: list<array<string, mixed>>,
     *     copies: list<array{copy_id: string, playthrough_id: string, label: string, created_at: string}>,
     *     deleted_copies: list<array{copy_id: string, playthrough_id: string, label: string, created_at: string, deleted_at: string}>
     * }
     */
    public static function listCopies(): array
    {
        $connection = self::connection();
        $playthroughs = $connection->fetchAllAssociative(
            'SELECT playthrough_id::text AS playthrough_id, active, last_saved_gamets '
            . 'FROM core_playthrough ORDER BY playthrough_id'
        );
        $created = self::CREATED_AT;
        $deleted = self::DELETED_AT;
        $archives = $connection->fetchAllAssociative(<<<SQL
            SELECT archive, copy_id, playthrough_id, label, created_at, deleted_at, sort_at, sort_id
            FROM (
                SELECT 0 AS archive, copy_id::text AS copy_id, playthrough_id::text AS playthrough_id,
                    label, {$created} AS created_at, NULL::text AS deleted_at, created_at AS sort_at, copy_id AS sort_id
                FROM core_playthrough_copy
                UNION ALL
                SELECT 1, copy_id::text, playthrough_id::text, label, {$created}, {$deleted}, deleted_at, copy_id
                FROM core_playthrough_copy_recovery
            ) listed
            ORDER BY archive, sort_at, sort_id
            SQL);
        $copies = [];
        $deletedCopies = [];
        foreach ($archives as $row) {
            $header = [
                'copy_id' => (string) $row['copy_id'],
                'playthrough_id' => (string) $row['playthrough_id'],
                'label' => (string) $row['label'],
                'created_at' => (string) $row['created_at'],
            ];
            if ((string) $row['archive'] === '1') {
                $header['deleted_at'] = (string) $row['deleted_at'];
                $deletedCopies[] = $header;
            } else {
                $copies[] = $header;
            }
        }

        return [
            'playthroughs' => $playthroughs,
            'copies' => $copies,
            'deleted_copies' => $deletedCopies,
        ];
    }

    /**
     * Stores a new copy of one playthrough, or null when that playthrough is absent.
     *
     * @return array{copy_id: string, playthrough_id: string, label: string, created_at: string}|null
     */
    public static function create(string $playthroughId, string $label): ?array
    {
        $payload = Playthrough::copyNpcRuntime($playthroughId);
        if ($payload === null) {
            return null;
        }
        try {
            $row = self::connection()->fetchAssociative(
                'INSERT INTO core_playthrough_copy (copy_id, playthrough_id, label, payload) '
                . 'VALUES (gen_random_uuid(), :playthrough, :label, CAST(:payload AS jsonb)) '
                . 'RETURNING copy_id::text AS copy_id, playthrough_id::text AS playthrough_id, label, '
                . self::CREATED_AT . ' AS created_at',
                ['playthrough' => $playthroughId, 'label' => $label, 'payload' => $payload]
            );
        } catch (ForeignKeyConstraintViolationException) {
            return null;
        }
        if ($row === false) {
            return null;
        }

        return $row;
    }

    /**
     * Records a single-use preview of the exact live copies named, or null when any one is absent.
     *
     * An active playthrough does not exclude its copy. The preview only names
     * archive rows. The token is kept after it expires.
     *
     * @param list<string> $copyIds
     * @return array{
     *     preview_token: string,
     *     expires_at: string,
     *     copies: list<array{copy_id: string, playthrough_id: string, label: string, created_at: string}>
     * }|null
     */
    public static function previewCleanup(array $copyIds): ?array
    {
        $ids = self::copyIds($copyIds);

        return self::connection()->transactional(static function (Connection $connection) use ($ids): ?array {
            self::lockTimeline($connection, false);
            $locked = self::lockedCopies($connection, $ids, false);
            $byId = [];
            foreach ($locked as $row) {
                $byId[(string) $row['copy_id']] = [
                    'copy_id' => (string) $row['copy_id'],
                    'playthrough_id' => (string) $row['playthrough_id'],
                    'label' => (string) $row['label'],
                    'created_at' => (string) $row['created_at'],
                ];
            }
            if (count($byId) !== count($ids)) {
                return null;
            }
            $copies = [];
            foreach ($ids as $id) {
                if (!isset($byId[$id])) {
                    return null;
                }
                $copies[] = $byId[$id];
            }
            $row = $connection->fetchAssociative(
                'INSERT INTO core_playthrough_copy_cleanup_preview (preview_token, copy_ids, expires_at) '
                . "VALUES (gen_random_uuid(), CAST(:ids AS jsonb), clock_timestamp() + (:minutes * INTERVAL '1 minute')) "
                . 'RETURNING preview_token::text AS preview_token, '
                . "to_char(expires_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS expires_at",
                ['ids' => self::idsJson($ids), 'minutes' => self::PREVIEW_MINUTES],
                ['minutes' => ParameterType::INTEGER]
            );
            if ($row === false) {
                throw new LogicException('The cleanup preview was not stored.');
            }

            return [
                'preview_token' => (string) $row['preview_token'],
                'expires_at' => (string) $row['expires_at'],
                'copies' => $copies,
            ];
        });
    }

    /**
     * Moves the preview's exact copies into recovery, or returns the outcome already stored for that token.
     *
     * One copy uses this same write. The preview row is consumed in the same
     * transaction as the move. A second call returns that stored outcome and
     * does not move anything again. An expired unused preview and a preview
     * whose copies are no longer exactly those rows are refused and left unused.
     *
     * @return array{result: 'cleaned', body: array{cleaned: true, copy_ids: list<string>}}|array{result: 'not_found'|'expired'|'stale'}
     */
    public static function cleanup(string $previewToken): array
    {
        self::requireUuid($previewToken, 'preview_token');

        return self::connection()->transactional(static function (Connection $connection) use ($previewToken): array {
            self::lockTimeline($connection, true);
            $preview = $connection->fetchAssociative(
                'SELECT copy_ids::text AS copy_ids, consumed_at, outcome::text AS outcome, '
                . "COALESCE(outcome->>'stale' = 'true', FALSE) AS invalidated, "
                . '(expires_at <= clock_timestamp()) AS expired '
                . 'FROM core_playthrough_copy_cleanup_preview WHERE preview_token = :token FOR UPDATE',
                ['token' => $previewToken]
            );
            if ($preview === false) {
                return ['result' => 'not_found'];
            }
            if ($preview['consumed_at'] !== null) {
                return self::isTrue($preview['invalidated'])
                    ? ['result' => 'stale']
                    : ['result' => 'cleaned', 'body' => self::storedOutcome($preview['outcome'])];
            }
            if (self::isTrue($preview['expired'])) {
                return ['result' => 'expired'];
            }
            $expected = self::storedCopyIds($preview['copy_ids']);
            $locked = self::lockedCopies($connection, $expected, true);
            $found = [];
            foreach ($locked as $row) {
                $found[] = (string) $row['copy_id'];
            }
            $expectedSorted = $expected;
            $foundSorted = $found;
            sort($expectedSorted);
            sort($foundSorted);
            if ($expectedSorted !== $foundSorted || count($expected) !== count($found)) {
                return ['result' => 'stale'];
            }
            $body = ['cleaned' => true, 'copy_ids' => $expected];
            $moved = $connection->fetchAllAssociative(
                'WITH removed AS ('
                . 'DELETE FROM core_playthrough_copy WHERE copy_id IN ('
                . 'SELECT CAST(value AS uuid) FROM jsonb_array_elements_text(CAST(:ids AS jsonb))'
                . ') RETURNING copy_id, playthrough_id, label, payload, created_at'
                . ') INSERT INTO core_playthrough_copy_recovery '
                . '(copy_id, playthrough_id, label, payload, created_at, deleted_at) '
                . 'SELECT removed.copy_id, removed.playthrough_id, removed.label, removed.payload, '
                . 'removed.created_at, stamp FROM removed '
                . 'CROSS JOIN (SELECT statement_timestamp() AS stamp) AS frozen '
                . 'RETURNING copy_id::text AS copy_id',
                ['ids' => self::idsJson($expected)]
            );
            if (count($moved) !== count($expected)) {
                throw new LogicException('Cleanup moved a different set of copies than it locked.');
            }
            $updated = $connection->executeStatement(
                'UPDATE core_playthrough_copy_cleanup_preview '
                . 'SET consumed_at = statement_timestamp(), outcome = CAST(:outcome AS jsonb) '
                . 'WHERE preview_token = :token AND consumed_at IS NULL',
                [
                    'token' => $previewToken,
                    'outcome' => json_encode($body, JSON_THROW_ON_ERROR),
                ]
            );
            if ($updated !== 1) {
                throw new LogicException('The cleanup preview was not consumed.');
            }

            return ['result' => 'cleaned', 'body' => $body];
        });
    }

    /**
     * Restores the stored document of one live copy into its original playthrough.
     *
     * The control row is locked before the archive row is read. The restore
     * continues on this same connection. An active playthrough is still refused
     * by Playthrough::restoreNpcRuntime, after the archive read.
     *
     * @return 'restored'|'not_found'|'refused'
     */
    public static function restore(string $copyId): string
    {
        self::requireUuid($copyId, 'copy_id');

        return self::connection()->transactional(static function (Connection $connection) use ($copyId): string {
            self::lockTimeline($connection, true);
            $row = $connection->fetchAssociative(
                'SELECT playthrough_id::text AS playthrough_id, payload::text AS payload '
                . 'FROM core_playthrough_copy WHERE copy_id = :copy FOR UPDATE',
                ['copy' => $copyId]
            );
            if ($row === false) {
                return 'not_found';
            }
            try {
                $restored = Playthrough::restoreNpcRuntime((string) $row['playthrough_id'], (string) $row['payload']);
            } catch (InvalidArgumentException | JsonException | ForeignKeyConstraintViolationException) {
                // A row of the copy whose parent is gone (a deleted NPC, for example) refuses the whole restore.
                return 'refused';
            }

            return $restored ? 'restored' : 'refused';
        });
    }

    /**
     * Puts one cleaned copy back as the original live row, including its id and created time.
     *
     * The original playthrough must still be there to satisfy the live copy's
     * foreign key. This does not recreate a playthrough. A failure leaves the
     * recovery row where it is. A copy that is no longer in recovery is not_found;
     * the collection read shows whether it is live again.
     *
     * @return 'recovered'|'not_found'|'unrecoverable'
     */
    public static function recover(string $copyId): string
    {
        self::requireUuid($copyId, 'copy_id');
        try {
            return self::connection()->transactional(static function (Connection $connection) use ($copyId): string {
                self::lockTimeline($connection, true);
                $row = $connection->fetchAssociative(
                    'SELECT playthrough_id::text AS playthrough_id '
                    . 'FROM core_playthrough_copy_recovery WHERE copy_id = :copy FOR UPDATE',
                    ['copy' => $copyId]
                );
                if ($row === false) {
                    return 'not_found';
                }
                $playthrough = $connection->fetchOne(
                    'SELECT 1 FROM core_playthrough WHERE playthrough_id = :playthrough',
                    ['playthrough' => (string) $row['playthrough_id']]
                );
                if ($playthrough === false) {
                    return 'unrecoverable';
                }
                $live = $connection->fetchOne(
                    'SELECT 1 FROM core_playthrough_copy WHERE copy_id = :copy FOR UPDATE',
                    ['copy' => $copyId]
                );
                if ($live !== false) {
                    return 'unrecoverable';
                }
                $inserted = $connection->executeStatement(
                    'INSERT INTO core_playthrough_copy (copy_id, playthrough_id, label, payload, created_at) '
                    . 'SELECT copy_id, playthrough_id, label, payload, created_at '
                    . 'FROM core_playthrough_copy_recovery WHERE copy_id = :copy',
                    ['copy' => $copyId]
                );
                if ($inserted !== 1) {
                    return 'unrecoverable';
                }
                $removed = $connection->executeStatement(
                    'DELETE FROM core_playthrough_copy_recovery WHERE copy_id = :copy',
                    ['copy' => $copyId]
                );
                if ($removed !== 1) {
                    throw new LogicException('The recovered copy was not removed from recovery.');
                }

                // Pending previews refer to the copy before it entered Recovery.
                $connection->executeStatement(
                    "UPDATE core_playthrough_copy_cleanup_preview SET consumed_at = clock_timestamp(), "
                    . "outcome = '{\"stale\":true}'::jsonb WHERE consumed_at IS NULL "
                    . 'AND expires_at > clock_timestamp() AND jsonb_exists(copy_ids, :copy)',
                    ['copy' => $copyId]
                );

                return 'recovered';
            });
        } catch (ForeignKeyConstraintViolationException | UniqueConstraintViolationException) {
            return 'unrecoverable';
        }
    }

    /**
     * Returns the shared connection.
     */
    private static function connection(): Connection
    {
        if (self::$entityManager === null) {
            throw new LogicException('PlaythroughCopyDAO::configure() must be called before the database is used.');
        }

        return self::$entityManager->getConnection();
    }

    /**
     * Locks the single timeline control row on the caller's connection and transaction.
     *
     * @throws RuntimeException When the control row is missing.
     */
    private static function lockTimeline(Connection $connection, bool $exclusive): void
    {
        $revision = $connection->fetchOne(
            'SELECT control_revision FROM core_timeline_control WHERE control_id = 1 '
            . ($exclusive ? 'FOR UPDATE' : 'FOR SHARE')
        );
        if ($revision === false) {
            throw new RuntimeException(
                'The core_timeline_control row is missing; run the database migrations before saving or loading.'
            );
        }
    }

    /**
     * Locks the named live copies in id order and returns their headers. The payload is not selected.
     *
     * Callers lock the timeline control row before this, on the same connection.
     *
     * @param list<string> $ids
     * @return list<array<string, mixed>>
     */
    private static function lockedCopies(Connection $connection, array $ids, bool $exclusive): array
    {
        return $connection->fetchAllAssociative(
            'SELECT copy_id::text AS copy_id, playthrough_id::text AS playthrough_id, label, '
            . self::CREATED_AT . ' AS created_at FROM core_playthrough_copy WHERE copy_id IN ('
            . 'SELECT CAST(value AS uuid) FROM jsonb_array_elements_text(CAST(:ids AS jsonb))'
            . ') ORDER BY copy_id' . ($exclusive ? ' FOR UPDATE' : ' FOR SHARE'),
            ['ids' => self::idsJson($ids)]
        );
    }

    /**
     * Checks a caller-supplied copy id list. The order is kept.
     *
     * @param list<string> $copyIds
     * @return list<string>
     */
    private static function copyIds(array $copyIds): array
    {
        if ($copyIds === [] || count($copyIds) > self::COPY_LIMIT || count($copyIds) !== count(array_unique($copyIds))) {
            throw new InvalidArgumentException(
                'copy_ids must be 1 to ' . self::COPY_LIMIT . ' distinct lowercase UUIDs.'
            );
        }
        foreach ($copyIds as $id) {
            self::requireUuid($id, 'copy_ids');
        }

        return array_values($copyIds);
    }

    /**
     * Reads the immutable id list stored on a preview.
     *
     * @return list<string>
     */
    private static function storedCopyIds(mixed $stored): array
    {
        if (is_string($stored)) {
            $stored = self::jsonArray($stored, 'The cleanup preview copy_ids are not a copy list.');
        }
        if (!is_array($stored) || !array_is_list($stored)) {
            throw new LogicException('The cleanup preview copy_ids are not a copy list.');
        }
        $ids = [];
        foreach ($stored as $id) {
            if (!is_string($id) || preg_match(self::UUID, $id) !== 1) {
                throw new LogicException('The cleanup preview copy_ids are not a copy list.');
            }
            $ids[] = $id;
        }
        if ($ids === [] || count($ids) > self::COPY_LIMIT || count($ids) !== count(array_unique($ids))) {
            throw new LogicException('The cleanup preview copy_ids are not a copy list.');
        }

        return $ids;
    }

    /**
     * Reads the outcome written when a preview was consumed.
     *
     * @return array{cleaned: true, copy_ids: list<string>}
     */
    private static function storedOutcome(mixed $outcome): array
    {
        if (!is_string($outcome)) {
            throw new LogicException('The consumed cleanup outcome is not a cleaned copy list.');
        }
        $decoded = self::jsonArray($outcome, 'The consumed cleanup outcome is not a cleaned copy list.');
        if (array_is_list($decoded) || ($decoded['cleaned'] ?? null) !== true || !isset($decoded['copy_ids'])) {
            throw new LogicException('The consumed cleanup outcome is not a cleaned copy list.');
        }
        $ids = self::storedCopyIds($decoded['copy_ids']);

        return ['cleaned' => true, 'copy_ids' => $ids];
    }

    /**
     * Decodes a JSON array or object stored as text.
     *
     * @return array<mixed>
     */
    private static function jsonArray(mixed $value, string $failure): array
    {
        if (!is_string($value)) {
            throw new LogicException($failure);
        }
        try {
            $decoded = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new LogicException($failure, 0, $exception);
        }
        if (!is_array($decoded)) {
            throw new LogicException($failure);
        }

        return $decoded;
    }

    /**
     * Encodes copy ids for a jsonb parameter, in the given order.
     *
     * @param list<string> $ids
     */
    private static function idsJson(array $ids): string
    {
        return json_encode(array_values($ids), JSON_THROW_ON_ERROR);
    }

    /**
     * Refuses anything but a canonical lowercase UUID.
     */
    private static function requireUuid(string $value, string $name): string
    {
        if (preg_match(self::UUID, $value) !== 1) {
            throw new InvalidArgumentException($name . ' must be a lowercase UUID.');
        }

        return $value;
    }

    /**
     * Reads a PostgreSQL boolean without treating the text "f" as true.
     */
    private static function isTrue(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
