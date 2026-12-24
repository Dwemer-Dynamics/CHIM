<?php

/**
 * Provides the Doctrine persistence bridge for API badges.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractApiBadge;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

class ApiBadgeDAO
{
    /** The highest revision; a badge there refuses guarded writes instead of wrapping around. */
    public const MAX_REVISION = 2147483647;
    // Whitespace that does not make a local value configured.
    private const BLANKS = " \t\n\r\v";

    private static ?self $instance = null;

    private function __construct(
        private readonly EntityManagerInterface $entityManager
    ) {
    }

    /**
     * Configures the shared DAO instance with the application EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Finds an API badge by its database identifier.
     */
    public static function find(int $id): ?AbstractApiBadge
    {
        return self::getInstance()->getRepository()->find($id);
    }

    /**
     * Finds an API badge by its unique label.
     */
    public static function findByLabel(string $label): ?AbstractApiBadge
    {
        return self::getInstance()->getRepository()->findOneBy(['label' => $label]);
    }

    /**
     * Returns the number of configured API badges.
     */
    public static function count(): int
    {
        return self::getInstance()->getRepository()->count([]);
    }

    /**
     * Reads one badge's current source straight from the database, bypassing cached entities.
     *
     * @return array{id: int, label: string, api_key: string, shared_key_id: ?string, shared_provider: ?string, revision: int}|null
     */
    public static function source(int $id): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT id, label, api_key, shared_key_id, shared_provider, revision FROM core_api_badge WHERE id = ?',
            [$id]
        );

        return $row === false ? null : self::sourceRow($row);
    }

    /**
     * Lists every badge's identity, revision, link and local presence flag, never a key value.
     *
     * @return list<array{id: int, label: string, local_configured: bool, shared_key_id: ?string, shared_provider: ?string, revision: int}>
     */
    public static function summaries(?int $id = null): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT id, label, CASE WHEN LENGTH(TRIM(api_key, ?)) > 0 THEN 1 ELSE 0 END AS local_configured, '
            . 'shared_key_id, shared_provider, revision FROM core_api_badge'
            . ($id === null ? '' : ' WHERE id = ?') . ' ORDER BY label, id',
            $id === null ? [self::BLANKS] : [self::BLANKS, $id]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'label' => (string) $row['label'],
            'local_configured' => (int) $row['local_configured'] === 1,
            'shared_key_id' => $row['shared_key_id'] === null ? null : strtolower((string) $row['shared_key_id']),
            'shared_provider' => $row['shared_provider'] === null ? null : (string) $row['shared_provider'],
            'revision' => (int) $row['revision'],
        ], $rows);
    }

    /**
     * Lists the connectors that use a badge (or every badge), with the columns key policy reads.
     *
     * @return list<array{type: string, id: int, label: ?string, driver: ?string, url: ?string, model: ?string, api_badge_id: int}>
     */
    public static function connectorsUsing(?int $badgeId = null): array
    {
        $connectors = [];
        foreach (['llm', 'tts', 'stt', 'itt'] as $type) {
            $model = $type === 'llm' ? 'model' : 'NULL AS model';
            $rows = self::connection()->fetchAllAssociative(
                "SELECT id, label, driver, url, {$model}, api_badge_id FROM core_{$type}_connector WHERE "
                . ($badgeId === null ? 'api_badge_id IS NOT NULL' : 'api_badge_id = ?') . ' ORDER BY id',
                $badgeId === null ? [] : [$badgeId]
            );
            foreach ($rows as $row) {
                $connectors[] = ['type' => $type, 'id' => (int) $row['id'], 'label' => $row['label'], 'driver' => $row['driver'],
                    'url' => $row['url'], 'model' => $row['model'], 'api_badge_id' => (int) $row['api_badge_id']];
            }
        }

        return $connectors;
    }

    /**
     * Returns where a connector is selected (profiles, global settings), as the connector delete check reports it.
     *
     * @return list<string>
     */
    public static function connectorReferences(string $type, int $id): array
    {
        return ConnectorReferences::find(self::connection(), $type, $id);
    }

    /**
     * Creates a local badge and returns its ID; a duplicate label is a UniqueConstraintViolationException.
     */
    public static function createLocal(string $label, string $apiKey): int
    {
        $connection = self::connection();
        $connection->insert('core_api_badge', ['label' => $label, 'api_key' => $apiKey, 'revision' => 0]);

        return (int) $connection->lastInsertId();
    }

    /**
     * Renames a badge or replaces its local value at the expected revision; returns whether it changed.
     *
     * A null $label or $apiKey keeps that value. The local value of a linked
     * badge may be replaced: it stays unused until an explicit switch to local.
     */
    public static function updateLocal(int $id, int $expected, ?string $label, ?string $apiKey): bool
    {
        return self::connection()->executeStatement(
            'UPDATE core_api_badge SET label = COALESCE(?, label), api_key = COALESCE(?, api_key), revision = revision + 1 '
            . 'WHERE id = ? AND revision = ? AND revision < ?',
            [$label, $apiKey, $id, $expected, self::MAX_REVISION]
        ) === 1;
    }

    /**
     * Switches a linked badge back to its local value at the expected revision; returns whether it changed.
     *
     * A given $apiKey replaces the local value in the same statement; without
     * one the retained local value must not be blank.
     */
    public static function unlink(int $id, int $expected, ?string $apiKey): bool
    {
        return self::connection()->executeStatement(
            'UPDATE core_api_badge SET shared_key_id = NULL, shared_provider = NULL, api_key = COALESCE(?, api_key), '
            . 'revision = revision + 1 WHERE id = ? AND revision = ? AND revision < ? AND shared_key_id IS NOT NULL '
            . 'AND LENGTH(TRIM(COALESCE(?, api_key), ?)) > 0',
            [$apiKey, $id, $expected, self::MAX_REVISION, $apiKey, self::BLANKS]
        ) === 1;
    }

    /**
     * Returns CHIM's own pdo_pgsql connection, the writer Core's guarded bind requires.
     */
    public static function nativeConnection(): \PDO
    {
        $native = self::connection()->getNativeConnection();
        if (!$native instanceof \PDO) {
            throw new \LogicException('Global key links need the pdo_pgsql connection.');
        }

        return $native;
    }

    /**
     * Returns the one autocommitted statement Core runs under its key lock to link a badge.
     *
     * It sets the reference and its provider only at the expected revision and
     * returns the badge ID, or null when the badge or its revision moved on.
     *
     * @return callable(): ?int
     */
    public static function bindWrite(\PDO $db, int $id, int $expected, string $keyId, string $provider): callable
    {
        return static function () use ($db, $id, $expected, $keyId, $provider): ?int {
            $statement = $db->prepare(
                'UPDATE public.core_api_badge SET shared_key_id = CAST(? AS uuid), shared_provider = ?, revision = revision + 1 '
                . 'WHERE id = ? AND revision = ? AND revision < ? RETURNING id'
            );
            $statement->execute([$keyId, $provider, $id, $expected, self::MAX_REVISION]);
            $written = $statement->fetchColumn();
            $statement->closeCursor();

            return $written === false ? null : (int) $written;
        };
    }

    /**
     * Locks badges a connector write affects, in ID order, raises their revisions and returns their sources.
     *
     * Runs inside the caller's transaction, so a guarded link either waits for
     * the connector write and then sees a changed revision, or commits first
     * and the connector write checks the new link.
     *
     * @param list<int> $ids
     * @return array<int, array{id: int, label: string, api_key: string, shared_key_id: ?string, shared_provider: ?string, revision: int}>
     */
    public static function lockForConnectorChange(Connection $connection, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        if ($ids === []) {
            return [];
        }
        $lock = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? ' FOR UPDATE' : '';
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $rows = $connection->fetchAllAssociative(
            "SELECT id, label, shared_key_id, shared_provider, revision FROM core_api_badge WHERE id IN ({$marks}) ORDER BY id" . $lock,
            $ids
        );
        $connection->executeStatement(
            "UPDATE core_api_badge SET revision = revision + 1 WHERE id IN ({$marks}) AND revision < ?",
            [...$ids, self::MAX_REVISION]
        );
        $sources = [];
        foreach ($rows as $row) {
            $sources[(int) $row['id']] = self::sourceRow($row);
        }

        return $sources;
    }

    /**
     * Converts a selected badge row to typed values, with the UUID in lower case.
     *
     * @param array<string, mixed> $row
     * @return array{id: int, label: string, api_key: string, shared_key_id: ?string, shared_provider: ?string, revision: int}
     */
    private static function sourceRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'label' => (string) $row['label'],
            'api_key' => (string) ($row['api_key'] ?? ''),
            'shared_key_id' => $row['shared_key_id'] === null ? null : strtolower((string) $row['shared_key_id']),
            'shared_provider' => $row['shared_provider'] === null ? null : (string) $row['shared_provider'],
            'revision' => (int) $row['revision'],
        ];
    }

    /**
     * Returns the application's database connection.
     */
    private static function connection(): Connection
    {
        return self::getInstance()->entityManager->getConnection();
    }

    /**
     * Returns the configured singleton or reports missing application setup.
     */
    private static function getInstance(): self
    {
        if (self::$instance === null) {
            throw new \LogicException(
                'Database::boot() must be called before querying API badges.'
            );
        }

        return self::$instance;
    }

    /**
     * Returns the Doctrine repository for the mapped API badge entity.
     */
    private function getRepository(): EntityRepository
    {
        return $this->entityManager->getRepository(AbstractApiBadge::class);
    }
}
