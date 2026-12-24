<?php

/**
 * Owns tmp_sentiment_decision_cache, the decision reply cache of the sentiments worker.
 *
 * Not a core_ table and not a domain entity (see core/dbmanager/PLAN.MD, "Table naming and entity ownership"):
 * it only spares repeated decision requests when the same history is replayed, for example by a recalculation.
 * The key is the SHA-256 of the model, state and questions, as the proof of concept keyed its cache files, so any
 * change to the prompt or the model is a miss. Entries never expire.
 * A hit is counted here and is never written to core_llm_request_log, so it costs nothing in the CHIM totals.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;

final class SentimentDecisionCacheDAO
{
    private const KEY_PATTERN = '/\A[0-9a-f]{64}\z/';

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Connects the DAO to the shared EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Returns the cached reply of a key and counts the hit, or null on a miss.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $key): ?array
    {
        self::checkKey($key);
        $response = self::connection()->fetchOne(
            'UPDATE tmp_sentiment_decision_cache SET hits = hits + 1, last_hit_at = now() WHERE cache_key = ? RETURNING response',
            [$key]
        );
        if ($response === false) {
            return null;
        }
        $decoded = json_decode((string) $response, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Stores a checked reply under its key; a key stored meanwhile by another run is kept.
     *
     * @param array<string, mixed> $response
     */
    public static function store(string $key, string $model, array $response): void
    {
        self::checkKey($key);
        self::connection()->executeStatement(
            'INSERT INTO tmp_sentiment_decision_cache (cache_key, model, response) VALUES (?, ?, CAST(? AS jsonb)) '
            . 'ON CONFLICT (cache_key) DO NOTHING',
            [$key, $model, json_encode((object) $response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
        );
    }

    /**
     * Returns how many replies are cached and how many hits they served.
     *
     * @return array{entries: int, hits: int}
     */
    public static function stats(): array
    {
        $row = self::connection()->fetchAssociative('SELECT COUNT(*) AS entries, COALESCE(SUM(hits), 0) AS hits FROM tmp_sentiment_decision_cache');

        return ['entries' => (int) ($row['entries'] ?? 0), 'hits' => (int) ($row['hits'] ?? 0)];
    }

    /**
     * Refuses a key that is not a lowercase SHA-256 hex digest.
     */
    private static function checkKey(string $key): void
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException('A sentiment cache key is a lowercase SHA-256 digest.');
        }
    }

    /**
     * Returns the DBAL connection of the shared EntityManager.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called before the sentiment cache is used.'))
            ->getConnection();
    }
}
