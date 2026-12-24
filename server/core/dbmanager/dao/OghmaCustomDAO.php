<?php

/**
 * Reads and writes authored Oghma additions (core_oghma_custom).
 *
 * Plain SQL through DBAL is used for the writes, so storing an addition never
 * flushes other pending entity changes. Every write is called inside the
 * Oghma lock held by OghmaCatalogStateDAO::withLock().
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractOghmaCustom;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use LogicException;
use InvalidArgumentException;

final class OghmaCustomDAO
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

    // The columns an author writes.
    private const AUTHORED_COLUMNS = [
        'basic_text', 'basic_tags', 'advanced_text', 'advanced_tags',
    ];

    // Topics checked per query, so a large catalog never builds one huge IN list.
    private const TOPICS_PER_QUERY = 500;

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
     * Returns the additions of one topic, always read from the database, or null when there are none.
     */
    public static function find(string $topic): ?AbstractOghmaCustom
    {
        return self::getInstance()->entityManager
            ->createQuery('SELECT c FROM ' . AbstractOghmaCustom::class . ' c WHERE c.topic = :topic')
            ->setParameter('topic', $topic)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /**
     * Returns the authored fields and transfer metadata, by topic.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT topic, kind, source, basic_text, basic_tags, advanced_text, advanced_tags, '
            . 'provenance, plugin_id, created_at, updated_at '
            . 'FROM core_oghma_custom ORDER BY topic'
        );

        return array_map(static function (array $row): array {
            $row['provenance'] = json_decode((string) $row['provenance'], true, 64, JSON_THROW_ON_ERROR);

            return $row;
        }, $rows);
    }

    /** Preflights complete web transfers before fetching text, refusing unsupported provenance without conversion. */
    public static function checkTransfer(int $maxRows, int $maxBytes): void
    {
        $connection = self::getInstance()->connection();
        $postgres = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        $fields = ['topic', 'kind', 'source', 'basic_text', 'basic_tags', 'advanced_text', 'advanced_tags', 'provenance'];
        $sizes = array_map(static fn (string $field): string => 'COALESCE('
            . ($postgres ? "octet_length(CAST({$field} AS text))" : "length(CAST({$field} AS blob))") . ', 0)', $fields);
        $size = $connection->fetchAssociative('SELECT COUNT(*) AS rows, COALESCE(SUM(' . implode(' + ', $sizes) . '), 0) AS bytes FROM core_oghma_custom');
        if ((int) $size['rows'] > $maxRows || (int) $size['bytes'] > $maxBytes) {
            throw new InvalidArgumentException('Complete authored Oghma transfer exceeds 5000 rows or 16 MiB; no partial result is available.');
        }
        foreach ($connection->iterateAssociative('SELECT provenance FROM core_oghma_custom') as $row) {
            $raw = (string) $row['provenance'];
            $value = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($value) || ($value !== [] && array_is_list($value))
                || $value !== json_decode($raw, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)) {
                throw new InvalidArgumentException('Saved Oghma provenance is not representable by the native format; no transfer or removal was performed.');
            }
        }
    }

    /**
     * Returns the number of stored rows.
     */
    public static function count(): int
    {
        return (int) self::getInstance()->connection()->fetchOne('SELECT COUNT(*) FROM core_oghma_custom');
    }

    /**
     * Returns the number of stored rows of each kind.
     *
     * @return array<string, int>
     */
    public static function countByKind(): array
    {
        $counts = [];
        foreach (self::getInstance()->connection()->fetchAllAssociative('SELECT kind, COUNT(*) AS n FROM core_oghma_custom GROUP BY kind') as $row) {
            $counts[(string) $row['kind']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * Returns those of the given topics that are stored as custom-only topics.
     *
     * @param list<string> $topics
     * @return list<string>
     */
    public static function customOnlyTopicsIn(array $topics): array
    {
        $found = [];
        foreach (array_chunk($topics, self::TOPICS_PER_QUERY) as $chunk) {
            $found = [...$found, ...self::getInstance()->connection()->fetchFirstColumn(
                "SELECT topic FROM core_oghma_custom WHERE kind = 'custom_only' AND topic IN (:topics) ORDER BY topic",
                ['topics' => $chunk],
                ['topics' => ArrayParameterType::STRING]
            )];
        }

        return array_map('strval', $found);
    }

    /**
     * Stores a new row with every column given.
     *
     * @param array{topic: string, kind: string, source: string, basic_text: ?string, basic_tags: ?string,
     *     advanced_text: ?string, advanced_tags: ?string, provenance: array<string, mixed>, plugin_id?: ?string} $row
     */
    public static function insert(array $row, DateTimeImmutable $createdAt, DateTimeImmutable $updatedAt): void
    {
        // The target column parses JSON; a jsonb cast on SQLite coerces an object to a number.
        self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_oghma_custom (topic, kind, source, basic_text, basic_tags, advanced_text, advanced_tags, '
            . 'provenance, plugin_id, created_at, updated_at) '
            . 'VALUES (:topic, :kind, :source, :basic_text, :basic_tags, :advanced_text, :advanced_tags, '
            . ':provenance, :plugin, :created, :updated)',
            [
                'topic' => $row['topic'],
                'kind' => $row['kind'],
                'source' => $row['source'],
                'basic_text' => $row['basic_text'],
                'basic_tags' => $row['basic_tags'],
                'advanced_text' => $row['advanced_text'],
                'advanced_tags' => $row['advanced_tags'],
                'provenance' => json_encode((object) $row['provenance'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'plugin' => $row['plugin_id'] ?? null,
                'created' => $createdAt->format(self::TIME_FORMAT),
                'updated' => $updatedAt->format(self::TIME_FORMAT),
            ]
        );
    }

    /**
     * Changes only the given authored columns of a row; null clears a text column.
     *
     * kind, source and provenance are never changed here.
     *
     * @param array<string, string|bool|int|null> $values Column => new value, only AUTHORED_COLUMNS.
     */
    public static function updateAuthored(string $topic, array $values, DateTimeImmutable $now): void
    {
        $values = array_intersect_key($values, array_flip(self::AUTHORED_COLUMNS));
        $assignments = array_map(static fn (string $column): string => "{$column} = :{$column}", array_keys($values));
        $assignments[] = 'updated_at = :now';

        self::getInstance()->connection()->executeStatement(
            'UPDATE core_oghma_custom SET ' . implode(', ', $assignments) . ' WHERE topic = :topic',
            $values + ['topic' => $topic, 'now' => $now->format(self::TIME_FORMAT)]
        );
    }

    /**
     * Deletes the row of a topic and tells whether there was one.
     */
    public static function delete(string $topic): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'DELETE FROM core_oghma_custom WHERE topic = :topic',
            ['topic' => $topic]
        ) > 0;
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
            'Database::boot() must be called before reading or writing Oghma additions.'
        );
    }
}
