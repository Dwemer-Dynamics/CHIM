<?php

/**
 * Reads and writes the Oghma catalog import record (core_oghma_catalog_state), and holds the Oghma write lock.
 *
 * Every catalog import, every change to authored additions and every export
 * of them runs inside withLock(), which locks the single state row. So a new
 * addition never decides "custom_only" while an import is adding the same
 * topic, an import never misses an addition created at the same moment, and
 * an export never mixes rows from before and after either.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractOghmaCatalogState;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use LogicException;
use RuntimeException;

final class OghmaCatalogStateDAO
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';
    private const STATE_ID = 1;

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
     * Runs the work in one database transaction that holds the Oghma write lock, and returns its result.
     *
     * The lock is the state row (FOR UPDATE on PostgreSQL). Anything the work
     * throws rolls the whole transaction back.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws RuntimeException When the state row is missing, because the migrations have not run.
     */
    public static function withLock(callable $work): mixed
    {
        $connection = self::getInstance()->connection();
        $lock = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? ' FOR UPDATE' : '';

        return $connection->transactional(static function (Connection $connection) use ($work, $lock): mixed {
            $found = $connection->fetchOne('SELECT id FROM core_oghma_catalog_state WHERE id = :id' . $lock, ['id' => self::STATE_ID]);
            if ($found === false) {
                throw new RuntimeException('The Oghma catalog state row is missing; run the database migrations.');
            }

            return $work();
        });
    }

    /**
     * Returns the import record, always read from the database, or null when the migrations have not run.
     */
    public static function find(): ?AbstractOghmaCatalogState
    {
        return self::getInstance()->entityManager
            ->createQuery('SELECT s FROM ' . AbstractOghmaCatalogState::class . ' s WHERE s.id = :id')
            ->setParameter('id', self::STATE_ID)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /**
     * Records the imported package. Called inside withLock(), in the same transaction as the articles.
     */
    public static function writeMarker(
        string $catalogVersion,
        string $articlesSha256,
        string $manifestSha256,
        int $rowCount,
        DateTimeImmutable $now
    ): void {
        self::getInstance()->connection()->executeStatement(
            'UPDATE core_oghma_catalog_state SET catalog_version = :version, articles_sha256 = :articles, '
            . 'manifest_sha256 = :manifest, row_count = :rowCount, imported_at = :now WHERE id = :id',
            [
                'version' => $catalogVersion,
                'articles' => $articlesSha256,
                'manifest' => $manifestSha256,
                'rowCount' => $rowCount,
                'now' => $now->format(self::TIME_FORMAT),
                'id' => self::STATE_ID,
            ]
        );
    }

    /**
     * Records an imported supplement package under its name. Called inside withLock(), with its articles.
     */
    public static function writeSupplementMarker(
        string $name,
        string $catalogVersion,
        string $articlesSha256,
        string $manifestSha256,
        int $rowCount,
        DateTimeImmutable $now
    ): void {
        self::getInstance()->connection()->executeStatement(
            'UPDATE core_oghma_catalog_state SET supplements = jsonb_set(supplements, ARRAY[CAST(:name AS TEXT)], CAST(:entry AS JSONB), true) '
            . 'WHERE id = :id',
            [
                'name' => $name,
                'entry' => json_encode([
                    'catalog_version' => $catalogVersion,
                    'articles_sha256' => $articlesSha256,
                    'manifest_sha256' => $manifestSha256,
                    'row_count' => $rowCount,
                    'imported_at' => $now->format(DATE_ATOM),
                ], JSON_THROW_ON_ERROR),
                'id' => self::STATE_ID,
            ]
        );
    }

    /**
     * Returns the database connection behind the shared EntityManager.
     */
    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    /**
     * Returns the configured DAO.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException(
            'Database::boot() must be called before reading or writing the Oghma catalog state.'
        );
    }
}
