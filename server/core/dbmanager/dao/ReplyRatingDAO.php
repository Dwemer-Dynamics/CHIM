<?php

/**
 * Provides the persistence bridge for the player's ratings of stored replies.
 *
 * Single ratings go through Doctrine. The lists for the summary are read with
 * SQL joined to the request log and the dialogue request, so they follow the
 * same playthrough rule as the AI Responses page.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use Chim\Core\Entities\Base\AbstractReplyRating;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use LogicException;

final class ReplyRatingDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Uses the EntityManager shared by every DAO.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Finds the rating of one log entry, or null when it has none.
     */
    public static function find(int $logId): ?AbstractReplyRating
    {
        return self::entityManager()->find(AbstractReplyRating::class, $logId);
    }

    /**
     * Finds the ratings of several log entries, indexed by log ID.
     *
     * @param list<int> $logIds
     * @return array<int, AbstractReplyRating>
     */
    public static function findForLogs(array $logIds): array
    {
        if ($logIds === []) {
            return [];
        }
        $ratings = self::entityManager()->createQueryBuilder()
            ->select('r')
            ->from(AbstractReplyRating::class, 'r')
            ->where('r.logId IN (:ids)')
            ->setParameter('ids', $logIds, ArrayParameterType::INTEGER)
            ->getQuery()
            ->getResult();

        $byLog = [];
        foreach ($ratings as $rating) {
            $byLog[$rating->getLogId()] = $rating;
        }

        return $byLog;
    }

    /**
     * Stores the rating of a log entry, replacing the one it already has, and returns it as stored.
     *
     * One statement inserts or updates, so two pages saving the first rating
     * of a reply at the same moment both succeed and the later one wins. The
     * first rating's creation time is kept.
     *
     * @param list<string> $tags
     */
    public static function save(int $logId, int $rating, array $tags, string $note, string $expectedReply, DateTimeImmutable $now): AbstractReplyRating
    {
        $entityManager = self::entityManager();
        $connection = $entityManager->getConnection();
        $tagsValue = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'CAST(:tags AS JSONB)' : ':tags';
        $connection->executeStatement(
            'INSERT INTO core_reply_rating (log_id, rating, tags, note, expected_reply, created_at, updated_at)'
            . ' VALUES (:log_id, :rating, ' . $tagsValue . ', :note, :expected_reply, :now, :now)'
            . ' ON CONFLICT (log_id) DO UPDATE SET rating = excluded.rating, tags = excluded.tags, note = excluded.note,'
            . ' expected_reply = excluded.expected_reply, updated_at = excluded.updated_at',
            [
                'log_id' => $logId,
                'rating' => $rating,
                'tags' => json_encode($tags, JSON_THROW_ON_ERROR),
                'note' => $note,
                'expected_reply' => $expectedReply,
                'now' => $now,
            ],
            ['now' => PreciseDateTimeType::NAME]
        );

        return $entityManager->createQueryBuilder()
            ->select('r')
            ->from(AbstractReplyRating::class, 'r')
            ->where('r.logId = :id')
            ->setParameter('id', $logId)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getSingleResult();
    }

    /**
     * Tells whether a playthrough with this ID exists.
     */
    public static function playthroughExists(string $playthroughId): bool
    {
        return self::entityManager()->getConnection()
            ->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ?', [$playthroughId]) !== false;
    }

    /**
     * Removes the rating of a log entry. Returns false when it had none.
     */
    public static function delete(int $logId): bool
    {
        $entityManager = self::entityManager();
        $stored = $entityManager->find(AbstractReplyRating::class, $logId);
        if ($stored === null) {
            return false;
        }
        $entityManager->remove($stored);
        $entityManager->flush();

        return true;
    }

    /**
     * Lists the rated replies of a playthrough, newest reply first, with the connector and model that wrote each.
     *
     * The reply text is only read when asked for, and then cut to a short
     * excerpt, because the summary counts need no text at all.
     *
     * @param DateTimeImmutable|null $from Only replies recorded at or after this moment.
     * @param int|null $minRating Only ratings of at least this score.
     * @param int|null $maxRating Only ratings of at most this score.
     * @param int $replyLength Characters of reply text to return; 0 returns none.
     * @return list<array<string, mixed>>
     */
    public static function ratedReplies(
        string $playthroughId,
        ?DateTimeImmutable $from,
        int $limit,
        ?int $minRating = null,
        ?int $maxRating = null,
        int $replyLength = 0
    ): array {
        $connection = self::entityManager()->getConnection();
        $sql = DialogueResponseDAO::scopeSql($connection);
        $reply = $replyLength > 0
            ? ", SUBSTR(COALESCE({$sql['message']}, l.response_content, ''), 1, " . $replyLength . ') AS reply'
            : '';
        $where = "{$sql['timeline']} = :scope";
        $parameters = ['scope' => $playthroughId];
        $types = [];
        if ($from !== null) {
            $where .= ' AND l.created_at >= :from';
            $parameters['from'] = $from;
            $types['from'] = PreciseDateTimeType::NAME;
        }
        if ($minRating !== null) {
            $where .= ' AND r.rating >= :min_rating';
            $parameters['min_rating'] = $minRating;
        }
        if ($maxRating !== null) {
            $where .= ' AND r.rating <= :max_rating';
            $parameters['max_rating'] = $maxRating;
        }

        $rows = $connection->fetchAllAssociative(
            'SELECT r.log_id, r.rating, r.tags, r.note, r.expected_reply, l.connector_id, l.driver, l.model, l.purpose' . $reply
            . ' FROM core_reply_rating r JOIN core_llm_request_log l ON l.id = r.log_id'
            . ' JOIN core_dialogue_request d ON l.correlation_id = d.request_id'
            . ' WHERE ' . $where . ' ORDER BY l.created_at DESC, l.id DESC LIMIT ' . max(1, $limit),
            $parameters,
            $types
        );
        foreach ($rows as &$row) {
            $tags = json_decode((string) $row['tags'], true);
            $row['tags'] = is_array($tags) ? array_values(array_filter($tags, 'is_string')) : [];
            $row['log_id'] = (int) $row['log_id'];
            $row['rating'] = (int) $row['rating'];
            $row['connector_id'] = $row['connector_id'] === null ? null : (int) $row['connector_id'];
        }
        unset($row);

        return $rows;
    }

    /**
     * Returns the shared EntityManager, or fails when the database was not started.
     */
    private static function entityManager(): EntityManagerInterface
    {
        return self::$entityManager ?? throw new LogicException('Database::boot() must be called before reading reply ratings.');
    }
}
