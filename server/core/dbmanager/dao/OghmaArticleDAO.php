<?php

/**
 * Reads and writes supplied Oghma articles (core_oghma_article), and reads them together with their authored additions.
 *
 * Plain SQL through DBAL is used, so an import never flushes other pending
 * entity changes. Retrieval reads each article and its additions in one
 * statement, so a prompt never mixes two states of the same topic.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractOghmaArticle;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use LogicException;

final class OghmaArticleDAO
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

    // The package columns, in the order the import writes them.
    private const ROW_COLUMNS = [
        'aliases', 'retrieval_phrases', 'basic_text', 'basic_tags', 'advanced_text', 'advanced_tags',
        'keywords', 'category', 'row_sha256',
    ];

    // The authored rows prompts read (alias c): every row no plugin owns, and a plugin's rows while it is enabled.
    private const READ_CUSTOM = "(c.plugin_id IS NULL OR EXISTS (SELECT 1 FROM core_plugins p WHERE p.id = c.plugin_id AND p.state = 'enabled'))";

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
     * Returns the checksum of every stored article by topic.
     *
     * @return array<string, string>
     */
    public static function checksums(): array
    {
        $checksums = [];
        foreach (self::getInstance()->connection()->fetchAllAssociative('SELECT topic, row_sha256 FROM core_oghma_article') as $row) {
            $checksums[(string) $row['topic']] = (string) $row['row_sha256'];
        }

        return $checksums;
    }

    /**
     * Writes package rows: new topics are inserted, changed ones rewritten, unchanged ones left alone.
     *
     * Topics missing from the package are kept. Called inside the Oghma lock,
     * with the checksums read in the same transaction.
     *
     * @param list<array<string, string>> $rows Rows with topic and the ROW_COLUMNS.
     * @param array<string, string> $storedChecksums Topic => row_sha256 already stored.
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    public static function saveRows(array $rows, array $storedChecksums, string $catalogVersion, DateTimeImmutable $now): array
    {
        $connection = self::getInstance()->connection();
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        $assignments = implode(', ', array_map(static fn (string $column): string => "{$column} = :{$column}", self::ROW_COLUMNS));
        $updateSql = "UPDATE core_oghma_article SET {$assignments}, catalog_version = :version, updated_at = :now WHERE topic = :topic";
        $insertSql = 'INSERT INTO core_oghma_article (topic, ' . implode(', ', self::ROW_COLUMNS) . ', catalog_version, created_at, updated_at) '
            . 'VALUES (:topic, :' . implode(', :', self::ROW_COLUMNS) . ', :version, :now, :now)';

        foreach ($rows as $row) {
            $stored = $storedChecksums[$row['topic']] ?? null;
            if ($stored === $row['row_sha256']) {
                $counts['unchanged']++;
                continue;
            }
            $parameters = ['topic' => $row['topic'], 'version' => $catalogVersion, 'now' => $now->format(self::TIME_FORMAT)];
            foreach (self::ROW_COLUMNS as $column) {
                $parameters[$column] = $row[$column];
            }
            $connection->executeStatement($stored === null ? $insertSql : $updateSql, $parameters);
            $counts[$stored === null ? 'inserted' : 'updated']++;
        }

        return $counts;
    }

    /**
     * Returns the catalog version that wrote each of the given topics that is stored, by topic.
     *
     * @param list<string> $topics
     * @return array<string, string>
     */
    public static function catalogVersionsOf(array $topics): array
    {
        if ($topics === []) {
            return [];
        }
        $versions = [];
        foreach (array_chunk($topics, 5000) as $chunk) {
            foreach (self::getInstance()->connection()->fetchAllAssociative(
                'SELECT topic, catalog_version FROM core_oghma_article WHERE topic IN (:topics)',
                ['topics' => $chunk],
                ['topics' => ArrayParameterType::STRING]
            ) as $row) {
                $versions[(string) $row['topic']] = (string) $row['catalog_version'];
            }
        }

        return $versions;
    }

    /**
     * Tells whether a supplied article has this topic.
     */
    public static function exists(string $topic): bool
    {
        return self::getInstance()->connection()->fetchOne(
            'SELECT 1 FROM core_oghma_article WHERE topic = :topic',
            ['topic' => $topic]
        ) !== false;
    }

    /**
     * Returns the number of stored articles.
     */
    public static function count(): int
    {
        return (int) self::getInstance()->connection()->fetchOne('SELECT COUNT(*) FROM core_oghma_article');
    }

    /**
     * Returns every stored supplied category, distinct and nonblank, without reading article text.
     *
     * The strings stay exactly as stored, including case and surrounding spaces, so an existing
     * exact category filter still matches them. Only the empty string is omitted. Order is byte order.
     *
     * @return list<string>
     */
    public static function categories(): array
    {
        $categories = array_map('strval', self::getInstance()->connection()->fetchFirstColumn(
            "SELECT DISTINCT category FROM core_oghma_article WHERE category <> ''"
        ));
        sort($categories, SORT_STRING);

        return $categories;
    }

    /**
     * Returns the names under which each topic can be found: supplied articles and custom-only topics.
     *
     * Only the short name columns are read, never the text. A custom-only
     * topic is found under its own topic, not under a stored version key,
     * and one a plugin owns only while that plugin is enabled.
     *
     * @return list<array{topic: string, aliases: string, retrieval_phrases: string}>
     */
    public static function searchIndex(): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT topic, aliases, retrieval_phrases FROM core_oghma_article '
            . "UNION ALL SELECT c.topic, '' AS aliases, '' AS retrieval_phrases "
            . "FROM core_oghma_custom c WHERE c.kind = 'custom_only' AND " . self::READ_CUSTOM . ' '
            . 'ORDER BY topic'
        );

        return array_map(static fn (array $row): array => [
            'topic' => (string) $row['topic'],
            'aliases' => (string) $row['aliases'],
            'retrieval_phrases' => (string) $row['retrieval_phrases'],
        ], $rows);
    }

    /**
     * Pages the Oghma library list: every stock (supplied) article and every authored entry, one row each.
     *
     * Each row has its source: stock for a supplied article, custom for an authored entry stored from an uploaded
     * file (source import or legacy), manual for one typed in the editor. An authored entry's kind says whether it
     * adds to a stock article (addition, with that article's category) or is its own topic (custom_only). q matches
     * topic, aliases, keywords and tags case-insensitively; category is exact; equal topics list stock first.
     *
     * @param array{q: string, category: string, source: string, order: string, limit: int, offset: int} $options
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public static function library(array $options): array
    {
        $connection = self::getInstance()->connection();
        $library = "SELECT topic, 'stock' AS source, 'stock' AS kind, aliases, keywords, category, basic_text, basic_tags, advanced_text, advanced_tags "
            . 'FROM core_oghma_article '
            . "UNION ALL SELECT c.topic, CASE WHEN c.source = 'manual' THEN 'manual' ELSE 'custom' END, c.kind, NULL, NULL, a.category, "
            . 'c.basic_text, c.basic_tags, c.advanced_text, c.advanced_tags FROM core_oghma_custom c LEFT JOIN core_oghma_article a ON a.topic = c.topic';
        $where = '1 = 1';
        $parameters = [];
        if ($options['q'] !== '') {
            $where .= " AND (lower(l.topic) LIKE :q ESCAPE '!' OR lower(coalesce(l.aliases, '')) LIKE :q ESCAPE '!' "
                . "OR lower(coalesce(l.keywords, '')) LIKE :q ESCAPE '!' OR lower(coalesce(l.basic_tags, '')) LIKE :q ESCAPE '!' "
                . "OR lower(coalesce(l.advanced_tags, '')) LIKE :q ESCAPE '!')";
            $parameters['q'] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($options['q'])) . '%';
        }
        if ($options['category'] !== '') {
            $where .= ' AND l.category = :category';
            $parameters['category'] = $options['category'];
        }
        if ($options['source'] !== '') {
            $where .= ' AND l.source = :source';
            $parameters['source'] = $options['source'];
        }
        $total = (int) $connection->fetchOne('SELECT count(*) FROM (' . $library . ') l WHERE ' . $where, $parameters);
        $direction = $options['order'] === 'desc' ? ' DESC' : '';
        $items = $connection->fetchAllAssociative(
            'SELECT l.* FROM (' . $library . ') l WHERE ' . $where
            . ' ORDER BY l.topic' . $direction . ", CASE WHEN l.source = 'stock' THEN 0 ELSE 1 END"
            . ' LIMIT ' . $options['limit'] . ' OFFSET ' . $options['offset'],
            $parameters
        );

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Returns the supplied text and the authored additions of the given topics, read in one statement.
     *
     * A topic without a supplied article has factory null; one without
     * additions has custom null. Provenance and the inactive retrieval
     * columns are not read. Rows of a plugin that is not enabled count as none.
     *
     * @param list<string> $topics
     * @return array<string, array{factory: ?array<string, string>, custom: ?array<string, mixed>}>
     */
    public static function findCombined(array $topics): array
    {
        if ($topics === []) {
            return [];
        }
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT COALESCE(a.topic, c.topic) AS topic, a.topic AS factory_topic, '
            . 'a.basic_text AS f_basic_text, a.basic_tags AS f_basic_tags, '
            . 'a.advanced_text AS f_advanced_text, a.advanced_tags AS f_advanced_tags, '
            . 'c.topic AS custom_topic, c.kind AS c_kind, '
            . 'c.basic_text AS c_basic_text, c.basic_tags AS c_basic_tags, '
            . 'c.advanced_text AS c_advanced_text, c.advanced_tags AS c_advanced_tags '
            . 'FROM core_oghma_article a FULL OUTER JOIN (SELECT * FROM core_oghma_custom c WHERE ' . self::READ_CUSTOM . ') c '
            . 'ON c.topic = a.topic WHERE a.topic IN (:articleTopics) OR c.topic IN (:customTopics)',
            ['articleTopics' => $topics, 'customTopics' => $topics],
            ['articleTopics' => ArrayParameterType::STRING, 'customTopics' => ArrayParameterType::STRING]
        );

        $combined = [];
        foreach ($rows as $row) {
            $combined[(string) $row['topic']] = [
                'factory' => $row['factory_topic'] === null ? null : [
                    'basic_text' => (string) $row['f_basic_text'],
                    'basic_tags' => (string) $row['f_basic_tags'],
                    'advanced_text' => (string) $row['f_advanced_text'],
                    'advanced_tags' => (string) $row['f_advanced_tags'],
                ],
                'custom' => $row['custom_topic'] === null ? null : [
                    'kind' => (string) $row['c_kind'],
                    'basic_text' => $row['c_basic_text'],
                    'basic_tags' => $row['c_basic_tags'],
                    'advanced_text' => $row['c_advanced_text'],
                    'advanced_tags' => $row['c_advanced_tags'],
                ],
            ];
        }

        return $combined;
    }

    /** Visits combined topics in bounded chunks on one snapshot for an explicit administrative preview. */
    public static function scanCombined(callable $visit): void
    {
        $connection = self::getInstance()->connection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Oghma access preview needs its own read transaction.');
        }
        $connection->transactional(static function (Connection $connection) use ($visit): void {
            if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }
            $after = '';
            do {
                $rows = $connection->fetchAllAssociative('SELECT COALESCE(a.topic, c.topic) AS topic, '
                    . 'a.category, a.catalog_version FROM core_oghma_article a '
                    . 'FULL OUTER JOIN core_oghma_custom c ON c.topic = a.topic '
                    . 'WHERE COALESCE(a.topic, c.topic) > ? ORDER BY COALESCE(a.topic, c.topic) LIMIT 100', [$after]);
                $combined = self::findCombined(array_column($rows, 'topic'));
                foreach ($rows as $row) {
                    $visit($row, $combined[$row['topic']]);
                    $after = $row['topic'];
                }
            } while (count($rows) === 100);
        });
    }

    /**
     * Returns one supplied article, always read from the database, or null when it does not exist.
     */
    public static function find(string $topic): ?AbstractOghmaArticle
    {
        return self::getInstance()->entityManager
            ->createQuery('SELECT a FROM ' . AbstractOghmaArticle::class . ' a WHERE a.topic = :topic')
            ->setParameter('topic', $topic)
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
            'Database::boot() must be called before reading or writing Oghma articles.'
        );
    }
}
