<?php

/**
 * Provides the Doctrine persistence bridge for the outbound message queue.
 *
 * This is the only place where message states change. Single-message changes
 * lock the row inside a transaction, so two requests for the same message
 * cannot both succeed; bulk changes use one UPDATE limited to active states.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use Chim\Core\Entities\Base\AbstractQueuedMessage;
use Chim\Managers\MessageHandler\Message\MessageStateException;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;

class QueuedMessageDAO
{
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
     * Stores a new message and assigns its ID.
     */
    public static function add(AbstractQueuedMessage $message): void
    {
        $entityManager = self::getInstance()->entityManager;
        $entityManager->persist($message);
        $entityManager->flush();
    }

    /**
     * Finds a message by its ID, reading its current state from the database.
     */
    public static function find(int $id): ?AbstractQueuedMessage
    {
        return self::getInstance()->createQueryBuilder()
            ->where('m.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /**
     * Moves one message to a new state while holding its row lock.
     *
     * A message whose expiry time has passed is marked expired instead of being
     * completed or delivered, and the change is refused. Errors are raised only
     * after the transaction ends, because Doctrine closes the EntityManager when
     * an exception leaves a transaction.
     *
     * @param array<string, mixed>|null $payload Required when completing.
     * @param bool $notifyClients Only used when completing: whether clients are told about the message.
     * @throws MessageStateException When the message does not exist or the change is not allowed.
     */
    public static function changeStatus(
        int $id,
        MessageStatus $next,
        DateTimeImmutable $moment,
        ?array $payload = null,
        bool $notifyClients = true
    ): AbstractQueuedMessage {
        $dao = self::getInstance();
        $refusedFrom = null;

        $message = $dao->entityManager->wrapInTransaction(
            static function () use ($dao, $id, $next, $moment, $payload, $notifyClients, &$refusedFrom): ?AbstractQueuedMessage {
                $message = $dao->createQueryBuilder()
                    ->where('m.id = :id')
                    ->setParameter('id', $id)
                    ->getQuery()
                    ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                    ->setHint(Query::HINT_REFRESH, true)
                    ->getOneOrNullResult();
                if ($message === null) {
                    return null;
                }

                $expiresNow = $message->isExpiredAt($moment)
                    && !in_array($next, [MessageStatus::Cancelled, MessageStatus::Expired], true)
                    && $message->getStatus()->canChangeTo(MessageStatus::Expired);
                if ($expiresNow) {
                    $message->changeStatus(MessageStatus::Expired, $moment);
                    $dao->entityManager->flush();
                    $refusedFrom = MessageStatus::Expired;

                    return $message;
                }
                if (!$message->getStatus()->canChangeTo($next)) {
                    $refusedFrom = $message->getStatus();

                    return $message;
                }

                $message->changeStatus($next, $moment, $payload, $notifyClients);
                $dao->entityManager->flush();

                return $message;
            }
        );

        if ($message === null) {
            throw new MessageStateException($id, null, $next);
        }
        if ($refusedFrom !== null) {
            throw new MessageStateException($id, $refusedFrom, $next);
        }

        return $message;
    }

    /**
     * Cancels active messages in a scope whose request is older than the given time, except one request.
     *
     * @return array<int, int> The IDs of the cancelled messages.
     */
    public static function cancelOlderInScope(
        string $scope,
        DateTimeImmutable $olderThan,
        string $exceptRequestId,
        DateTimeImmutable $moment
    ): array {
        return self::getInstance()->cancelWhere(
            'm.requestScope = :scope AND m.requestCreatedAt < :olderThan AND m.requestId <> :requestId',
            ['scope' => $scope, 'olderThan' => $olderThan, 'requestId' => $exceptRequestId],
            $moment
        );
    }

    /**
     * Cancels every active message in a scope, whatever request it belongs to.
     */
    public static function cancelScope(string $scope, DateTimeImmutable $moment): int
    {
        // A load clears both kinds of conversation. Only player turns count towards the busy check below.
        $where = $scope === 'player'
            ? "(m.requestScope = :scope OR m.requestScope LIKE 'player:%' OR m.requestScope LIKE 'cast:%')"
            : 'm.requestScope = :scope';

        return count(self::getInstance()->cancelWhere($where, ['scope' => $scope], $moment));
    }

    /**
     * Detects queued or generating work without loading message payloads.
     *
     * With $narratorNoticesDone, a completed message of a narrator scope does not count: it is only the notice that a
     * narrator line was committed or failed, which the game skips fetching once it has dropped that reply. Only the
     * narrator's own trigger lines ask for this; every other caller keeps undelivered notices live until they expire.
     */
    public static function hasLiveInScopes(array $scopes, DateTimeImmutable $now, bool $narratorNoticesDone = false): bool
    {
        $children = in_array('player', $scopes, true) ? " OR request_scope LIKE 'player:%'" : '';
        $completed = $narratorNoticesDone ? "(status = 'completed' AND request_scope NOT LIKE 'narrator:%')" : "status = 'completed'";

        return self::getInstance()->entityManager->getConnection()->fetchOne(
            "SELECT 1 FROM core_message_queue WHERE (request_scope IN (:scopes){$children})
                AND (status = 'pending' OR {$completed}) AND (expires_at IS NULL OR expires_at > :now) LIMIT 1",
            ['scopes' => $scopes, 'now' => $now],
            ['scopes' => ArrayParameterType::STRING, 'now' => PreciseDateTimeType::NAME]
        ) !== false;
    }

    /**
     * Tells whether any message in the scope belongs to a request newer than the given time.
     */
    public static function existsNewerInScope(string $scope, DateTimeImmutable $requestCreatedAt): bool
    {
        $count = (int) self::getInstance()->entityManager->createQuery(
            'SELECT COUNT(m.id) FROM ' . AbstractQueuedMessage::class . ' m '
            . 'WHERE m.requestScope = :scope AND m.requestCreatedAt > :createdAt'
        )
            ->setParameter('scope', $scope)
            ->setParameter('createdAt', $requestCreatedAt, PreciseDateTimeType::NAME)
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * Cancels every active message of one request.
     *
     * @return int The number of cancelled messages.
     */
    public static function cancelRequest(string $requestId, DateTimeImmutable $moment): int
    {
        return count(self::getInstance()->cancelWhere('m.requestId = :requestId', ['requestId' => $requestId], $moment));
    }

    /**
     * Cancels the active messages of the given scopes, optionally only those of some requests, and returns their IDs.
     *
     * @param array<int, string> $scopes
     * @param array<int, string>|null $requestIds Null means every request of the scopes; an empty list cancels nothing.
     * @return array<int, int>
     */
    public static function cancelInScopes(array $scopes, ?array $requestIds, DateTimeImmutable $moment): array
    {
        if ($scopes === [] || $requestIds === []) {
            return [];
        }

        $condition = 'm.requestScope IN (:scopes)';
        $parameters = ['scopes' => array_values($scopes)];
        if ($requestIds !== null) {
            $condition .= ' AND m.requestId IN (:requestIds)';
            $parameters['requestIds'] = array_values($requestIds);
        }

        return self::getInstance()->cancelWhere($condition, $parameters, $moment);
    }

    /**
     * Marks active messages whose expiry time has passed as expired.
     *
     * @return int The number of expired messages.
     */
    public static function expireDue(DateTimeImmutable $moment): int
    {
        return (int) self::getInstance()->entityManager->createQuery(
            'UPDATE ' . AbstractQueuedMessage::class . ' m SET m.status = :expired '
            . 'WHERE m.status IN (:active) AND m.expiresAt IS NOT NULL AND m.expiresAt <= :moment'
        )
            ->setParameter('expired', MessageStatus::Expired->value)
            ->setParameter('active', self::values(MessageStatus::activeStates()), ArrayParameterType::STRING)
            ->setParameter('moment', $moment, PreciseDateTimeType::NAME)
            ->execute();
    }

    /**
     * Returns completed messages that should reach clients, have not yet, and may be announced again.
     *
     * @return array<int, AbstractQueuedMessage>
     */
    public static function findAwaitingNotification(int $maxAttempts, int $limit): array
    {
        return self::getInstance()->createQueryBuilder()
            ->where('m.status = :completed AND m.notifyClients = true AND m.notifiedAt IS NULL AND m.notifyAttempts < :maxAttempts')
            ->setParameter('completed', MessageStatus::Completed->value)
            ->setParameter('maxAttempts', $maxAttempts)
            ->orderBy('m.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /**
     * Records one announcement: a success sets the notification time, a failure keeps the reason.
     */
    public static function recordNotification(int $id, DateTimeImmutable $moment, ?string $error): void
    {
        $assignment = $error === null ? 'm.notifiedAt = :moment, m.lastError = NULL' : 'm.lastError = :error';
        $query = self::getInstance()->entityManager->createQuery(
            'UPDATE ' . AbstractQueuedMessage::class . ' m '
            . "SET m.notifyAttempts = m.notifyAttempts + 1, {$assignment} WHERE m.id = :id"
        )->setParameter('id', $id);
        if ($error === null) {
            $query->setParameter('moment', $moment, PreciseDateTimeType::NAME);
        } else {
            $query->setParameter('error', $error);
        }

        $query->execute();
    }

    /**
     * Deletes delivered, cancelled, and expired messages created before the given time.
     *
     * @return int The number of deleted messages.
     */
    public static function deleteFinishedBefore(DateTimeImmutable $cutoff): int
    {
        return (int) self::getInstance()->entityManager->createQuery(
            'DELETE FROM ' . AbstractQueuedMessage::class . ' m WHERE m.status IN (:final) AND m.createdAt < :cutoff'
        )
            ->setParameter('final', self::values(MessageStatus::finalStates()), ArrayParameterType::STRING)
            ->setParameter('cutoff', $cutoff, PreciseDateTimeType::NAME)
            ->execute();
    }

    /**
     * Returns the number of messages in each state.
     *
     * @return array<string, int>
     */
    public static function countByStatus(): array
    {
        $rows = self::getInstance()->entityManager->createQuery(
            'SELECT m.status AS status, COUNT(m.id) AS total FROM ' . AbstractQueuedMessage::class . ' m GROUP BY m.status'
        )->getArrayResult();

        $counts = array_fill_keys(self::values(MessageStatus::cases()), 0);
        foreach ($rows as $row) {
            $status = $row['status'] instanceof MessageStatus ? $row['status']->value : (string) $row['status'];
            $counts[$status] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Returns when the oldest pending message was created, or null when nothing is pending.
     */
    public static function findOldestPendingCreatedAt(): ?DateTimeImmutable
    {
        $message = self::getInstance()->createQueryBuilder()
            ->where('m.status = :pending')
            ->setParameter('pending', MessageStatus::Pending->value)
            ->orderBy('m.createdAt', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $message?->getCreatedAt();
    }

    /**
     * Returns the newest completed or delivered messages created after the given time, for queue statistics.
     *
     * @return array<int, AbstractQueuedMessage>
     */
    public static function findRecentlyCompleted(DateTimeImmutable $since, int $limit): array
    {
        return self::getInstance()->createQueryBuilder()
            ->where('m.completedAt IS NOT NULL AND m.createdAt >= :since')
            ->setParameter('since', $since, PreciseDateTimeType::NAME)
            ->orderBy('m.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Returns the number of completed messages whose announcement failed and has not succeeded since.
     */
    public static function countFailedNotifications(): int
    {
        return (int) self::getInstance()->entityManager->createQuery(
            'SELECT COUNT(m.id) FROM ' . AbstractQueuedMessage::class . ' m '
            . 'WHERE m.status = :completed AND m.notifyClients = true AND m.notifiedAt IS NULL AND m.notifyAttempts > 0'
        )
            ->setParameter('completed', MessageStatus::Completed->value)
            ->getSingleScalarResult();
    }

    /**
     * Cancels the active messages matching a condition and returns their IDs.
     *
     * The matching rows are locked first, so a message completed or delivered
     * at the same time is either cancelled and listed, or left alone.
     *
     * @param array<string, mixed> $parameters
     * @return array<int, int>
     */
    private function cancelWhere(string $condition, array $parameters, DateTimeImmutable $moment): array
    {
        return $this->entityManager->wrapInTransaction(function () use ($condition, $parameters, $moment): array {
            $select = $this->entityManager->createQuery(
                'SELECT m.id FROM ' . AbstractQueuedMessage::class . " m WHERE m.status IN (:active) AND {$condition}"
            )
                ->setParameter('active', self::values(MessageStatus::activeStates()), ArrayParameterType::STRING)
                ->setLockMode(LockMode::PESSIMISTIC_WRITE);
            self::bindParameters($select, $parameters);
            $ids = array_map('intval', $select->getSingleColumnResult());
            if ($ids === []) {
                return [];
            }

            $this->entityManager->createQuery(
                'UPDATE ' . AbstractQueuedMessage::class . ' m SET m.status = :cancelled, m.cancelledAt = :moment '
                . 'WHERE m.id IN (:ids)'
            )
                ->setParameter('cancelled', MessageStatus::Cancelled->value)
                ->setParameter('moment', $moment, PreciseDateTimeType::NAME)
                ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
                ->execute();

            return $ids;
        });
    }

    /**
     * Binds named query parameters; dates keep their microseconds.
     *
     * @param array<string, mixed> $parameters
     */
    private static function bindParameters(Query $query, array $parameters): void
    {
        foreach ($parameters as $name => $value) {
            $query->setParameter(
                $name,
                $value,
                $value instanceof DateTimeImmutable ? PreciseDateTimeType::NAME : null
            );
        }
    }

    /**
     * Returns the stored text of each state.
     *
     * @param array<int, MessageStatus> $statuses
     * @return array<int, string>
     */
    private static function values(array $statuses): array
    {
        return array_map(static fn (MessageStatus $status): string => $status->value, $statuses);
    }

    /**
     * Starts a query for queued messages.
     */
    private function createQueryBuilder(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(AbstractQueuedMessage::class, 'm');
    }

    /**
     * Returns the configured singleton or reports missing application setup.
     */
    private static function getInstance(): self
    {
        if (self::$instance === null) {
            throw new \LogicException(
                'Database::boot() must be called before querying queued messages.'
            );
        }

        return self::$instance;
    }
}
