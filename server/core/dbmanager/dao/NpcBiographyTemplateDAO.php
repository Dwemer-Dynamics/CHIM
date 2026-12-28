<?php

/** Persists authored biographies with revision guards and recoverable deletion. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\Entities\System\NpcBiographyTemplate;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class NpcBiographyTemplateDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    /** Uses the single configured connection, including inside registration transactions. */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Reads saved authored templates only; bundled catalog files are never changed. */
    public static function page(int $limit, int $offset, string $q, bool $deleted, string $prefix = '', string $order = 'asc'): array
    {
        $connection = self::connection();
        // Search treats wildcard characters literally.
        $where = "deleted = :deleted AND name_key LIKE :q ESCAPE '!' AND name_key LIKE :prefix";
        $parameters = ['deleted' => (int) $deleted, 'q' => '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%',
            'prefix' => $prefix . '%'];
        $total = (int) $connection->fetchOne('SELECT count(*) FROM core_npc_biography_template WHERE ' . $where, $parameters);
        // DESC reverses name_key only. id stays ascending so an equal name_key keeps one tie order.
        $orderBy = $order === 'desc' ? ' ORDER BY name_key DESC, id' : ' ORDER BY name_key, id';
        $rows = $connection->fetchAllAssociative('SELECT * FROM core_npc_biography_template WHERE ' . $where
            . $orderBy . ' LIMIT ' . $limit . ' OFFSET ' . $offset, $parameters);
        return ['items' => array_map(self::item(...), $rows), 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    /** Returns even soft-deleted records so the editor can recover them. */
    public static function read(string $id): array
    {
        $row = self::connection()->fetchAssociative('SELECT * FROM core_npc_biography_template WHERE id = ?', [$id]);
        if ($row === false) {
            throw EditError::notFound('Biography template not found.');
        }
        return self::item($row);
    }

    /** Bounds the complete export before fetching it, on one database snapshot. */
    public static function exportDocuments(): array
    {
        $connection = self::connection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Biography export needs its own read transaction.');
        }
        return $connection->transactional(static function (Connection $connection): array {
            $postgres = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
            if ($postgres) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }
            $count = (int) $connection->fetchOne('SELECT count(*) FROM (SELECT 1 FROM core_npc_biography_template '
                . 'WHERE deleted = 0 LIMIT ' . (NpcBiographyTemplate::MAX_BATCH + 1) . ') AS bounded');
            if ($count > NpcBiographyTemplate::MAX_BATCH) {
                throw EditError::invalid('Complete biography export exceeds 2000 templates. No partial export was returned.');
            }
            $length = $postgres ? 'octet_length(document::text)' : 'length(CAST(document AS BLOB))';
            $bytes = (int) $connection->fetchOne('SELECT coalesce(sum(' . $length . '),0) '
                . 'FROM core_npc_biography_template WHERE deleted = 0');
            // Leave room for the envelope and array separators in the native transfer file.
            if ($bytes > NpcBiographyTemplate::MAX_TRANSFER_BYTES - NpcBiographyTemplate::MAX_BATCH - 1024) {
                throw EditError::invalid('Complete biography export exceeds 4 MiB. No partial export was returned.');
            }
            $rows = $connection->fetchFirstColumn('SELECT document FROM core_npc_biography_template WHERE deleted = 0 ORDER BY name_key, id');
            return array_map(static fn (mixed $document): array => is_string($document)
                ? json_decode($document, true, 64, JSON_THROW_ON_ERROR) : $document, $rows);
        });
    }

    /** Inserts a whole import in one database-only transaction; conflicts write nothing. */
    public static function createBatch(array $documents, string $origin = 'manual'): array
    {
        // origin: 'manual' (typed in the editor) or 'import' (stored from an uploaded file), shown as Manual and Custom.
        $origin = $origin === 'import' ? 'import' : 'manual';
        try {
            return self::connection()->transactional(static function (Connection $connection) use ($documents, $origin): array {
                $items = [];
                foreach ($documents as $document) {
                    $hex = bin2hex(random_bytes(16));
                    $id = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
                    $connection->insert('core_npc_biography_template', [
                        'id' => $id, 'name' => $document['name'], 'name_key' => mb_strtolower($document['name']),
                        'target_key' => NpcBiographyTemplate::targetKey($document['target']), 'revision' => 1,
                        'enabled' => (int) $document['enabled'], 'deleted' => 0,
                        'document' => json_encode($document, JSON_THROW_ON_ERROR), 'origin' => $origin,
                    ]);
                    $items[] = self::read($id);
                }
                return $items;
            });
        } catch (UniqueConstraintViolationException) {
            throw EditError::conflict('A template name already exists, or another enabled template uses this target. Restore or edit the existing template.');
        }
    }

    /** Inserts only templates whose name and active target do not already exist, so auto-imports stay idempotent. */
    public static function createMissingBatch(array $documents): array
    {
        return self::connection()->transactional(static function (Connection $connection) use ($documents): array {
            // Read existing names and active targets once inside the transaction so duplicates are skipped cleanly.
            $existingNames = array_fill_keys(
                $connection->fetchFirstColumn('SELECT name_key FROM core_npc_biography_template'),
                true
            );
            $existingTargets = array_fill_keys(
                $connection->fetchFirstColumn('SELECT target_key FROM core_npc_biography_template WHERE deleted = 0 AND enabled = 1 AND target_key IS NOT NULL'),
                true
            );
            $inserted = 0;
            $skipped = 0;
            foreach ($documents as $document) {
                $nameKey = mb_strtolower($document['name']);
                $targetKey = NpcBiographyTemplate::targetKey($document['target']);
                if (isset($existingNames[$nameKey]) || ($document['enabled'] && $targetKey !== null && isset($existingTargets[$targetKey]))) {
                    $skipped++;
                    continue;
                }
                $hex = bin2hex(random_bytes(16));
                $id = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
                $connection->insert('core_npc_biography_template', [
                    'id' => $id,
                    'name' => $document['name'],
                    'name_key' => $nameKey,
                    'target_key' => $targetKey,
                    'revision' => 1,
                    'enabled' => (int) $document['enabled'],
                    'deleted' => 0,
                    'document' => json_encode($document, JSON_THROW_ON_ERROR),
                    'origin' => 'import',
                ]);
                $existingNames[$nameKey] = true;
                if ($document['enabled'] && $targetKey !== null) {
                    $existingTargets[$targetKey] = true;
                }
                $inserted++;
            }

            return ['inserted' => $inserted, 'skipped' => $skipped];
        });
    }

    /** Replaces content or toggles deletion by compare-and-swap; labels remain immutable. */
    public static function replace(string $id, int $revision, array $document, bool $deleted): array
    {
        $stored = self::read($id);
        if ($document['name'] !== $stored['name']) {
            throw EditError::invalid('Template names cannot be renamed. Create a separate template.');
        }
        try {
            $saved = self::connection()->fetchAssociative('UPDATE core_npc_biography_template SET document = :document, '
                . 'target_key = :target, enabled = :enabled, deleted = :deleted, revision = revision + 1 '
                . 'WHERE id = :id AND revision = :revision RETURNING *', [
                    'document' => json_encode($document, JSON_THROW_ON_ERROR), 'target' => NpcBiographyTemplate::targetKey($document['target']),
                    'enabled' => (int) $document['enabled'], 'deleted' => (int) $deleted, 'id' => $id, 'revision' => $revision,
                ]);
        } catch (UniqueConstraintViolationException) {
            throw EditError::conflict('Another enabled template uses this target. Disable it before restoring or enabling this template.');
        }
        if ($saved === false) {
            throw EditError::conflict('Biography template changed. Reload it before saving.');
        }
        return self::item($saved);
    }

    /** Locks authoring during apply so additions, edits and recoveries cannot escape the reviewed set. */
    public static function bulk(string $operation, ?string $expectedDigest): array
    {
        $connection = self::connection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Bulk biographies need their own transaction.');
        }
        try {
            return $connection->transactional(static function (Connection $connection) use ($operation, $expectedDigest): array {
                $apply = $expectedDigest !== null;
                $postgres = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
                if ($postgres && $apply) {
                    $connection->executeStatement("SET LOCAL lock_timeout = '3s'");
                    $connection->executeStatement('LOCK TABLE core_npc_biography_template IN SHARE ROW EXCLUSIVE MODE');
                } elseif ($postgres) {
                    $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                } elseif ($apply) {
                    // Reserve SQLite's writer before reading; this changes no stored rows.
                    $connection->executeStatement('UPDATE core_npc_biography_template SET revision = revision WHERE 0 = 1');
                }
                $deleted = $operation === 'restore' ? 1 : 0;
                $count = (int) $connection->fetchOne('SELECT count(*) FROM (SELECT 1 FROM core_npc_biography_template '
                    . 'WHERE deleted = ? LIMIT ' . (NpcBiographyTemplate::MAX_BATCH + 1) . ') AS bounded', [$deleted]);
                if ($count > NpcBiographyTemplate::MAX_BATCH) {
                    throw EditError::invalid('Bulk biographies exceed 2000 templates. No partial batch was returned or changed.');
                }
                // Review metadata only: never materialize every biography text for a bulk toggle.
                $rows = $connection->fetchAllAssociative('SELECT id, name, revision, enabled FROM core_npc_biography_template '
                    . 'WHERE deleted = ? ORDER BY id', [$deleted]);
                $items = array_map(static fn (array $row): array => ['id' => $row['id'], 'name' => $row['name'],
                    'revision' => (int) $row['revision'], 'enabled' => (bool) $row['enabled']], $rows);
                foreach ($items as $item) {
                    if ($item['revision'] >= 2147483647) {
                        throw EditError::conflict('A template revision cannot be advanced. No batch rows were changed.');
                    }
                }
                $digest = hash('sha256', json_encode(['operation' => $operation, 'items' => $items], JSON_THROW_ON_ERROR));
                if (!$apply) {
                    return ['operation' => $operation, 'items' => $items, 'preview_digest' => $digest];
                }
                if ($expectedDigest !== $digest || $items === []) {
                    throw EditError::conflict('The complete biography set changed or is empty. Preview it again. No batch rows were changed.');
                }
                $changed = $connection->fetchAllAssociative('UPDATE core_npc_biography_template SET deleted = ?, '
                    . 'revision = revision + 1 WHERE deleted = ? RETURNING id, revision', [1 - $deleted, $deleted]);
                if (count($changed) !== count($items)) {
                    throw new LogicException('Bulk biography result count mismatch.');
                }
                return ['operation' => $operation, 'changed' => count($changed)];
            });
        } catch (UniqueConstraintViolationException) {
            throw EditError::conflict('An enabled template target conflicts with recovery. No batch rows were restored.');
        }
    }

    /** Converts driver-specific JSON and flag values into one stable public document. */
    private static function item(array $row): array
    {
        $document = is_string($row['document']) ? json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR) : $row['document'];
        $source = ($row['origin'] ?? 'manual') === 'import' ? 'custom' : 'manual';

        return ['id' => $row['id'], 'revision' => (int) $row['revision'], 'deleted' => (bool) $row['deleted'], 'source' => $source] + $document;
    }

    /** Keeps all persistence on Database's shared EntityManager. */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
    }
}
