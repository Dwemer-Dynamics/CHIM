<?php

/**
 * Reads and writes books, notes and letters (core_book).
 *
 * Plain SQL through DBAL is used for the writes, so storing a book never
 * flushes other pending entity changes, and the same book sent twice is
 * stored once thanks to the unique (source, source_key) index.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractBook;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use LogicException;

final class BookDAO
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

    // A row that already exists is only rewritten when the game sent something new, so updated_at stays meaningful.
    private const UPSERT_SQL = 'INSERT INTO core_book (source, source_key, plugin, base_id, kind, title, content, metadata, created_at, updated_at) '
        . 'VALUES (:source, :sourceKey, :plugin, :baseId, :kind, :title, :content, CAST(:metadata AS jsonb), :now, :now) '
        . 'ON CONFLICT (source, source_key) DO UPDATE SET plugin = EXCLUDED.plugin, base_id = EXCLUDED.base_id, '
        . 'kind = EXCLUDED.kind, title = EXCLUDED.title, content = EXCLUDED.content, metadata = EXCLUDED.metadata, '
        . 'updated_at = EXCLUDED.updated_at '
        . 'WHERE (core_book.kind, core_book.title, core_book.content, core_book.metadata) '
        . 'IS DISTINCT FROM (EXCLUDED.kind, EXCLUDED.title, EXCLUDED.content, EXCLUDED.metadata) '
        . 'RETURNING id';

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
     * Stores a book, or brings the stored copy up to date, and returns its ID.
     *
     * An unchanged book is not rewritten; its ID is then read back, because
     * the insert returns nothing when it did not write.
     *
     * @param array<string, mixed> $metadata
     */
    public static function save(
        string $source,
        string $sourceKey,
        ?string $plugin,
        ?string $baseId,
        string $kind,
        string $title,
        string $content,
        array $metadata,
        DateTimeImmutable $now
    ): int {
        $connection = self::getInstance()->connection();
        $id = $connection->fetchOne(self::UPSERT_SQL, [
            'source' => $source,
            'sourceKey' => $sourceKey,
            'plugin' => $plugin,
            'baseId' => $baseId,
            'kind' => $kind,
            'title' => $title,
            'content' => $content,
            'metadata' => json_encode((object) $metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'now' => $now->format(self::TIME_FORMAT),
        ]);
        if ($id === false) {
            $id = $connection->fetchOne(
                'SELECT id FROM core_book WHERE source = :source AND source_key = :sourceKey',
                ['source' => $source, 'sourceKey' => $sourceKey]
            );
        }

        return (int) $id;
    }

    /**
     * Returns one book, always read from the database, or null when it does not exist.
     */
    public static function find(int $id): ?AbstractBook
    {
        return self::getInstance()->entityManager
            ->createQuery('SELECT b FROM ' . AbstractBook::class . ' b WHERE b.id = :id')
            ->setParameter('id', $id)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /**
     * Returns the book stored under a source and its key, always read from the database, or null when there is none.
     */
    public static function findBySourceKey(string $source, string $sourceKey): ?AbstractBook
    {
        return self::getInstance()->entityManager
            ->createQuery('SELECT b FROM ' . AbstractBook::class . ' b WHERE b.source = :source AND b.sourceKey = :sourceKey')
            ->setParameter('source', $source)
            ->setParameter('sourceKey', $sourceKey)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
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
            'Database::boot() must be called before reading or writing books.'
        );
    }
}
