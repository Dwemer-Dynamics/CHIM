<?php

/**
 * Provides the Doctrine persistence bridge for the log of requests sent to LLMs.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractLlmRequestLog;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

class LlmRequestLogDAO
{
    private static ?self $instance = null;

    private function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * Configures the shared DAO instance with the application EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Stores a new log entry and assigns its ID.
     */
    public static function add(AbstractLlmRequestLog $entry): void
    {
        $entityManager = self::getInstance()->manager();
        $entityManager->persist($entry);
        $entityManager->flush();
    }

    /**
     * Finds an entry by its ID, reading its current values from the database.
     */
    public static function find(int $id): ?AbstractLlmRequestLog
    {
        return self::getInstance()->manager()->createQueryBuilder()
            ->select('l')
            ->from(AbstractLlmRequestLog::class, 'l')
            ->where('l.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /**
     * Returns the newest entries first.
     *
     * @return array<int, AbstractLlmRequestLog>
     */
    public static function findRecent(int $limit, ?string $purpose = null, ?string $correlationId = null): array
    {
        $queryBuilder = self::getInstance()->manager()->createQueryBuilder()
            ->select('l')
            ->from(AbstractLlmRequestLog::class, 'l')
            ->orderBy('l.id', 'DESC')
            ->setMaxResults($limit);
        if ($purpose !== null) {
            $queryBuilder->andWhere('l.purpose = :purpose')->setParameter('purpose', $purpose);
        }
        if ($correlationId !== null) {
            $queryBuilder->andWhere('l.correlationId = :correlationId')->setParameter('correlationId', $correlationId);
        }

        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * Counts the requests of one purpose logged in the last $seconds (database clock).
     */
    public static function countRecent(string $purpose, int $seconds): int
    {
        return (int) self::getInstance()->manager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM core_llm_request_log WHERE purpose = :purpose AND created_at > now() - make_interval(secs => :seconds)',
            ['purpose' => $purpose, 'seconds' => max(0, $seconds)]
        );
    }

    /**
     * Returns the recorded purpose labels and whether requests without a label exist.
     *
     * @return array{purposes: list<string>, has_unlabelled: bool}
     */
    public static function roleplayPurposeOptions(): array
    {
        $connection = self::getInstance()->manager()->getConnection();
        $purposes = array_map(
            'strval',
            $connection->fetchFirstColumn(
                "SELECT DISTINCT purpose FROM core_llm_request_log WHERE purpose IS NOT NULL AND TRIM(purpose) <> '' ORDER BY purpose"
            )
        );
        $hasUnlabelled = (bool) $connection->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM core_llm_request_log WHERE purpose IS NULL OR TRIM(purpose) = '')"
        );

        return ['purposes' => $purposes, 'has_unlabelled' => $hasUnlabelled];
    }

    /**
     * Returns a bounded, payload-free page of global request-log metadata.
     *
     * @return array{items: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    public static function roleplayPage(int $limit, int $offset, ?string $purpose, bool $unlabelled): array
    {
        $connection = self::getInstance()->manager()->getConnection();
        $where = '';
        $parameters = [];
        if ($purpose !== null) {
            $where = ' WHERE purpose = :purpose';
            $parameters['purpose'] = $purpose;
        } elseif ($unlabelled) {
            $where = " WHERE purpose IS NULL OR TRIM(purpose) = ''";
        }
        $total = (int) $connection->fetchOne('SELECT COUNT(*) FROM core_llm_request_log' . $where, $parameters);
        $items = $connection->fetchAllAssociative(
            'SELECT CAST(id AS TEXT) AS log_id, created_at, status AS generation_status, purpose, driver, model, connector_id,'
            . ' duration_ms, http_status, CAST(replay_of_id AS TEXT) AS replay_of_id,'
            . " SUBSTR(COALESCE(response_content, ''), 1, 400) AS response_preview"
            . ' FROM core_llm_request_log' . $where
            . ' ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset',
            $parameters + ['limit' => $limit, 'offset' => $offset],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER]
        );
        foreach ($items as &$item) {
            $item['log_id'] = (string) $item['log_id'];
            $item['created_at'] = (new DateTimeImmutable($item['created_at']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
            $item['duration_ms'] = $item['duration_ms'] === null ? null : (int) $item['duration_ms'];
            $item['http_status'] = $item['http_status'] === null ? null : (int) $item['http_status'];
            $item['connector_id'] = $item['connector_id'] === null ? null : (int) $item['connector_id'];
        }
        unset($item);

        return ['items' => $items, 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    /**
     * Returns the entries that replayed the given one, newest first.
     *
     * @return array<int, AbstractLlmRequestLog>
     */
    public static function findReplays(int $id, int $limit): array
    {
        return self::getInstance()->manager()->createQueryBuilder()
            ->select('l')
            ->from(AbstractLlmRequestLog::class, 'l')
            ->where('l.replayOfId = :id')
            ->setParameter('id', $id)
            ->orderBy('l.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /** Totals the recorded amounts by purpose and across the full UTC window in one query. */
    public static function costBreakdown(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        return self::getInstance()->manager()->getConnection()->fetchAllAssociative(<<<'SQL'
            WITH source AS (
                SELECT purpose,
                    COALESCE(
                        cost::text,
                        usage->>'cost',
                        usage->'cost_details'->>'upstream_inference_cost',
                        CASE WHEN usage->'cost_details'->>'upstream_inference_prompt_cost' IS NOT NULL
                            THEN ((usage->'cost_details'->>'upstream_inference_prompt_cost')::numeric
                                + COALESCE((usage->'cost_details'->>'upstream_inference_completions_cost')::numeric, 0))::text
                        END
                    ) AS raw_cost
                FROM core_llm_request_log
                WHERE created_at >= :start AND created_at < :end
            ), recorded AS (
                SELECT
                    CASE WHEN raw_cost ~ '^-?[0-9]+(\.[0-9]+)?([eE][-+]?[0-9]+)?$' THEN raw_cost::numeric END AS amount,
                    NULLIF(btrim(purpose), '') AS purpose
                FROM source
            )
            SELECT purpose, GROUPING(purpose) AS overall,
                COUNT(*) AS requests,
                COUNT(amount) AS recorded,
                COUNT(*) FILTER (WHERE amount = 0) AS zeros,
                CAST(SUM(amount) AS text) AS total
            FROM recorded
            GROUP BY GROUPING SETS ((purpose), ())
            HAVING GROUPING(purpose) = 1 OR COUNT(amount) > 0
            ORDER BY overall DESC, SUM(amount) DESC NULLS LAST, purpose COLLATE "C" NULLS LAST
            SQL, ['start' => $start->format(DATE_ATOM), 'end' => $end->format(DATE_ATOM)]);
    }

    /**
     * Returns the newest finished requests of each given connector since $since, at most $perConnector each.
     *
     * Running entries are left out. The created_at index bounds the scan to the window, so
     * the cost follows the traffic of the window, not the size of the log. Rows come newest
     * first within each connector.
     *
     * @param list<int> $connectorIds
     * @return list<array{connector_id: int, status: string, created_at: string, http_status: int|null,
     *                    error_class: string|null, first_token_ms: int|null}>
     */
    public static function recentOutcomes(array $connectorIds, DateTimeImmutable $since, int $perConnector): array
    {
        if ($connectorIds === []) {
            return [];
        }
        $rows = self::getInstance()->manager()->getConnection()->fetchAllAssociative(<<<'SQL'
            SELECT connector_id, status, created_at, http_status, error_class, first_token_ms
            FROM (
                SELECT connector_id, status, created_at, http_status, error_class, first_token_ms,
                    ROW_NUMBER() OVER (PARTITION BY connector_id ORDER BY created_at DESC, id DESC) AS position
                FROM core_llm_request_log
                WHERE created_at >= :since AND status <> 'running' AND connector_id IN (:ids)
            ) ranked
            WHERE position <= :limit
            ORDER BY connector_id, position
            SQL,
            ['since' => $since, 'ids' => array_values(array_map('intval', $connectorIds)), 'limit' => max(1, $perConnector)],
            ['since' => Types::DATETIMETZ_IMMUTABLE, 'ids' => ArrayParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => [
            'connector_id' => (int) $row['connector_id'],
            'status' => (string) $row['status'],
            'created_at' => (string) $row['created_at'],
            'http_status' => $row['http_status'] === null ? null : (int) $row['http_status'],
            'error_class' => $row['error_class'] === null ? null : (string) $row['error_class'],
            'first_token_ms' => $row['first_token_ms'] === null ? null : (int) $row['first_token_ms'],
        ], $rows);
    }

    /**
     * Returns the newest Turbo race reports of one connector since $since, newest first.
     *
     * Each report is the "turbo" object a raced request stored in its response envelope.
     *
     * @return list<array<string, mixed>>
     */
    public static function recentTurboReports(int $connectorId, DateTimeImmutable $since, int $limit): array
    {
        $reports = self::getInstance()->manager()->getConnection()->fetchFirstColumn(<<<'SQL'
            SELECT response_envelope -> 'turbo'
            FROM core_llm_request_log
            WHERE created_at >= :since AND connector_id = :id AND response_envelope -> 'turbo' IS NOT NULL
            ORDER BY created_at DESC, id DESC
            LIMIT :limit
            SQL,
            ['since' => $since, 'id' => $connectorId, 'limit' => max(1, $limit)],
            ['since' => Types::DATETIMETZ_IMMUTABLE, 'id' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );

        return array_values(array_filter(
            array_map(static fn (mixed $report): mixed => is_string($report) ? json_decode($report, true) : null, $reports),
            'is_array'
        ));
    }

    /**
     * Stores the outcome of a request on its entry. Returns false when the entry no longer exists.
     *
     * @param array<string, mixed>|null $responseData
     * @param array<string, mixed>|null $responseEnvelope
     * @param array<string, mixed>|null $usage
     */
    public static function finish(
        int $id,
        string $status,
        DateTimeImmutable $finishedAt,
        int $durationMs,
        ?int $httpStatus,
        ?string $responseContent,
        ?array $responseData,
        ?array $responseEnvelope,
        ?string $finishReason,
        ?array $usage,
        ?string $errorClass,
        ?string $errorMessage,
        ?int $firstTokenMs = null
    ): bool {
        $entityManager = self::getInstance()->manager();
        $entry = $entityManager->find(AbstractLlmRequestLog::class, $id);
        if ($entry === null) {
            return false;
        }

        $entry->recordResult(
            $status,
            $finishedAt,
            $durationMs,
            $httpStatus,
            $responseContent,
            $responseData,
            $responseEnvelope,
            $finishReason,
            $usage,
            $errorClass,
            $errorMessage,
            $firstTokenMs
        );
        $entityManager->flush();

        return true;
    }

    /**
     * Deletes up to $limit entries created before $cutoff, oldest first, and returns how many went.
     *
     * Entries the player rated are always kept (deleting one would cascade to its rating).
     * A replay of a deleted entry keeps its row; its replay_of_id becomes null.
     */
    public static function pruneBefore(DateTimeImmutable $cutoff, int $limit = 1000): int
    {
        $connection = self::getInstance()->manager()->getConnection();
        $keepRated = $connection->createSchemaManager()->tablesExist(['core_reply_rating'])
            ? ' AND NOT EXISTS (SELECT 1 FROM core_reply_rating r WHERE r.log_id = l.id)'
            : '';
        $ids = $connection->fetchFirstColumn(
            'SELECT l.id FROM core_llm_request_log l WHERE l.created_at < :cutoff' . $keepRated
            . ' ORDER BY l.created_at LIMIT ' . max(1, min(10000, $limit)),
            ['cutoff' => $cutoff],
            ['cutoff' => Types::DATETIMETZ_IMMUTABLE]
        );
        if ($ids === []) {
            return 0;
        }

        return (int) $connection->executeStatement(
            'DELETE FROM core_llm_request_log WHERE id IN (?)',
            [array_map('intval', $ids)],
            [ArrayParameterType::INTEGER]
        );
    }

    /**
     * Returns an open EntityManager for the request log.
     *
     * Doctrine closes the shared manager after a failed flush elsewhere in the same request.
     * The request log then reopens its own manager on the same connection, so the LLM calls
     * that follow are still recorded.
     */
    private function manager(): EntityManagerInterface
    {
        if (!$this->entityManager->isOpen()) {
            $this->entityManager = new EntityManager($this->entityManager->getConnection(), $this->entityManager->getConfiguration());
        }

        return $this->entityManager;
    }

    private static function getInstance(): self
    {
        return self::$instance ?? throw new \LogicException(
            'Database::boot() must be called before querying the LLM request log.'
        );
    }
}
