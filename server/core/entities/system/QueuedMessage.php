<?php

/**
 * Represents an outbound queued message used by application code.
 *
 * MessageHandler is the only intended user; it adds validation, logging, and
 * notifications around these storage operations.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\QueuedMessageDAO;
use Chim\Core\Entities\Base\AbstractQueuedMessage;
use Chim\Managers\MessageHandler\Message\MessageStateException;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use DateTimeImmutable;

class QueuedMessage extends AbstractQueuedMessage
{
    use CopiesMappedEntity;

    /**
     * Stores new pending work for a request and returns it with its assigned ID.
     *
     * @param array<mixed>|null $requestPayload The originating request as JSON, if any.
     */
    public static function create(
        string $messageType,
        string $requestId,
        string $requestScope,
        DateTimeImmutable $requestCreatedAt,
        DateTimeImmutable $createdAt,
        ?DateTimeImmutable $expiresAt,
        ?array $requestPayload = null
    ): self {
        $message = new AbstractQueuedMessage(
            $messageType,
            $requestId,
            $requestScope,
            $requestCreatedAt,
            $createdAt,
            $expiresAt,
            $requestPayload
        );
        QueuedMessageDAO::add($message);

        return self::copyOf($message);
    }

    /**
     * Returns the message with the given ID, or null when it does not exist.
     */
    public static function findById(int $id): ?self
    {
        $message = QueuedMessageDAO::find($id);

        return $message === null ? null : self::copyOf($message);
    }

    /**
     * Moves one message to a new state; an expired message is marked expired and the change refused.
     *
     * @param array<string, mixed>|null $payload Required when completing.
     * @param bool $notifyClients Only used when completing: whether clients are told about the message.
     * @throws MessageStateException
     */
    public static function changeStatusById(
        int $id,
        MessageStatus $next,
        DateTimeImmutable $moment,
        ?array $payload = null,
        bool $notifyClients = true
    ): self {
        return self::copyOf(QueuedMessageDAO::changeStatus($id, $next, $moment, $payload, $notifyClients));
    }

    /**
     * Cancels active messages in a scope from requests older than the given time, except one request.
     *
     * @return array<int, int> The IDs of the cancelled messages.
     */
    public static function cancelOlderInScope(
        string $scope,
        DateTimeImmutable $olderThan,
        string $exceptRequestId,
        DateTimeImmutable $moment
    ): array {
        return QueuedMessageDAO::cancelOlderInScope($scope, $olderThan, $exceptRequestId, $moment);
    }

    /**
     * Cancels every active message in a scope.
     */
    public static function cancelScope(string $scope, DateTimeImmutable $moment): int
    {
        return QueuedMessageDAO::cancelScope($scope, $moment);
    }

    /**
     * Returns whether a request is still generating or waiting to be fetched; with $narratorNoticesDone a completed
     * narrator notice does not count (see QueuedMessageDAO::hasLiveInScopes()).
     */
    public static function hasLiveInScopes(array $scopes, DateTimeImmutable $now, bool $narratorNoticesDone = false): bool
    {
        return QueuedMessageDAO::hasLiveInScopes($scopes, $now, $narratorNoticesDone);
    }

    /**
     * Tells whether any message in the scope belongs to a request newer than the given time.
     */
    public static function existsNewerInScope(string $scope, DateTimeImmutable $requestCreatedAt): bool
    {
        return QueuedMessageDAO::existsNewerInScope($scope, $requestCreatedAt);
    }

    /**
     * Cancels every active message of one request.
     */
    public static function cancelRequest(string $requestId, DateTimeImmutable $moment): int
    {
        return QueuedMessageDAO::cancelRequest($requestId, $moment);
    }

    /**
     * Cancels the active messages of the given scopes, or only those of some requests, and returns their IDs.
     *
     * @param array<int, string> $scopes
     * @param array<int, string>|null $requestIds Null means every request of the scopes.
     * @return array<int, int>
     */
    public static function cancelInScopes(array $scopes, ?array $requestIds, DateTimeImmutable $moment): array
    {
        return QueuedMessageDAO::cancelInScopes($scopes, $requestIds, $moment);
    }

    /**
     * Marks active messages past their expiry time as expired.
     */
    public static function expireDue(DateTimeImmutable $moment): int
    {
        return QueuedMessageDAO::expireDue($moment);
    }

    /**
     * Returns completed messages that still need to be announced.
     *
     * @return array<int, self>
     */
    public static function findAwaitingNotification(int $maxAttempts, int $limit): array
    {
        return array_map(self::copyOf(...), QueuedMessageDAO::findAwaitingNotification($maxAttempts, $limit));
    }

    /**
     * Records the outcome of one announcement; a null error means a client was told.
     */
    public static function recordNotification(int $id, DateTimeImmutable $moment, ?string $error): void
    {
        QueuedMessageDAO::recordNotification($id, $moment, $error);
    }

    /**
     * Deletes finished messages created before the given time.
     */
    public static function deleteFinishedBefore(DateTimeImmutable $cutoff): int
    {
        return QueuedMessageDAO::deleteFinishedBefore($cutoff);
    }

    /**
     * Returns the number of messages in each state.
     *
     * @return array<string, int>
     */
    public static function countByStatus(): array
    {
        return QueuedMessageDAO::countByStatus();
    }

    /**
     * Returns when the oldest pending message was created, or null when nothing is pending.
     */
    public static function findOldestPendingCreatedAt(): ?DateTimeImmutable
    {
        return QueuedMessageDAO::findOldestPendingCreatedAt();
    }

    /**
     * Returns recently completed messages, newest first, for queue statistics.
     *
     * @return array<int, self>
     */
    public static function findRecentlyCompleted(DateTimeImmutable $since, int $limit): array
    {
        return array_map(self::copyOf(...), QueuedMessageDAO::findRecentlyCompleted($since, $limit));
    }

    /**
     * Returns the number of completed messages whose announcement has failed so far.
     */
    public static function countFailedNotifications(): int
    {
        return QueuedMessageDAO::countFailedNotifications();
    }
}
