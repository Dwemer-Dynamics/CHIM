<?php

/**
 * Manages the outbound work that the DLL collects: creates pending items, stores
 * their finished JSON payloads, announces them, and hands each one out once.
 *
 * Typical use for one player line:
 *
 *     $request = $handler->createRequest('player', ['speaker' => 'Varek', 'text' => 'What of Whiterun?']);
 *     $handler->cancelOlderRequests($request);
 *     $dialogue = $handler->enqueue($request, 'dialogue');
 *     ...
 *     $handler->complete($dialogue->id, ['text' => 'Hello.']);
 *
 * The payload is opaque here: it must be a JSON object within the size limits,
 * but what it contains is up to the subsystem that produced it.
 */
declare(strict_types=1);

namespace Chim\Managers\MessageHandler;

use Chim\Core\Entities\System\QueuedMessage;
use Chim\Lib\DiagnosticEvents;
use Chim\Lib\Logger;
use Chim\Managers\MessageHandler\Message\MessageDelivery;
use Chim\Managers\MessageHandler\Message\MessageEnvelope;
use Chim\Managers\MessageHandler\Message\MessageException;
use Chim\Managers\MessageHandler\Message\MessageNotification;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Chim\Managers\MessageHandler\Message\MessageStateException;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\Notification\HttpMessageNotifier;
use Chim\Managers\MessageHandler\Notification\MessageNotifierInterface;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

final class MessageHandler
{
    public const DEFAULT_SCOPE = 'default';
    public const DEFAULT_LIFETIME_SECONDS = 600;
    public const DEFAULT_MAX_PAYLOAD_BYTES = 1048576;

    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';
    private const LOG_CLASSIFIER = 'MessageHandler';

    // A completed message is announced at most this many times before it waits for expiry.
    private const MAX_NOTIFY_ATTEMPTS = 5;
    private const MAX_PAYLOAD_DEPTH = 32;
    private const MAX_STORED_ERROR_LENGTH = 500;

    // Top-level payload fields that would be confused with the fields of the API response.
    private const RESERVED_PAYLOAD_KEYS = [
        'id', 'status', 'message_type', 'request_id', 'request_created_at', 'completed_at', 'delivered_at',
    ];

    // Timing figures cover the last hour, up to this many messages.
    private const STATISTICS_WINDOW_SECONDS = 3600;
    private const STATISTICS_SAMPLE_SIZE = 500;

    private readonly Closure $clock;

    /**
     * Creates a handler; Database::boot() must have been called in this process.
     *
     * @param int $lifetimeSeconds How long new work stays useful when enqueue() is given no expiry time.
     * @param Closure(): DateTimeImmutable|null $clock Supplies the current time; only replaced in tests.
     */
    public function __construct(
        private readonly MessageNotifierInterface $notifier,
        private readonly int $lifetimeSeconds = self::DEFAULT_LIFETIME_SECONDS,
        private readonly int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
        ?Closure $clock = null,
    ) {
        if ($lifetimeSeconds < 1 || $maxPayloadBytes < 1) {
            throw new InvalidArgumentException('The message lifetime and payload limit must be positive.');
        }

        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable();
    }

    /**
     * Creates a handler that notifies the notify-server named in config/config.inc.php.
     *
     * The optional setting "message_lifetime_seconds" replaces the default lifetime.
     *
     * @throws MessageException When the notify-server settings are missing.
     */
    public static function createDefault(): self
    {
        $config = require self::CONFIG_FILE;

        return new self(
            HttpMessageNotifier::fromConfig($config),
            (int) ($config['message_lifetime_seconds'] ?? self::DEFAULT_LIFETIME_SECONDS)
        );
    }

    /**
     * Starts a new originating request with a generated ID, shared by all of its responses.
     *
     * The optional request payload, such as the player's line received from the
     * DLL, is stored with every response of the request so the work can be traced
     * back to what caused it. It is never sent to the DLL and never logged in full.
     *
     * @param string $scope The conversation or client the request belongs to; used when cancelling older work.
     * @param array<mixed>|null $requestPayload Any JSON value that fits the payload size and nesting limits.
     * @throws InvalidArgumentException When the scope is malformed or the request payload cannot be stored.
     */
    public function createRequest(
        string $scope = self::DEFAULT_SCOPE,
        ?array $requestPayload = null,
        ?DateTimeImmutable $createdAt = null
    ): MessageRequest {
        if ($requestPayload !== null) {
            $this->encodeWithinLimits($requestPayload, 'request payload');
        }

        return MessageRequest::generate($scope, $createdAt ?? $this->now(), $requestPayload);
    }

    /**
     * Creates pending work for a request. The DLL cannot see it until it is completed.
     *
     * Without an expiry time the work expires after the handler's lifetime.
     *
     * @throws InvalidArgumentException When the message type is malformed or the expiry time has passed.
     */
    public function enqueue(MessageRequest $request, string $messageType, ?DateTimeImmutable $expiresAt = null): MessageEnvelope
    {
        if (preg_match(MessageEnvelope::MESSAGE_TYPE_PATTERN, $messageType) !== 1) {
            throw new InvalidArgumentException(
                'The message type must start with a lowercase letter and use at most 64 lowercase letters, digits, or _ . -'
            );
        }

        $now = $this->now();
        $expiresAt ??= $now->modify("+{$this->lifetimeSeconds} seconds");
        if ($expiresAt <= $now) {
            throw new InvalidArgumentException('The expiry time must be in the future.');
        }

        $envelope = MessageEnvelope::fromEntity(QueuedMessage::create(
            $messageType,
            $request->requestId,
            $request->scope,
            $request->createdAt,
            $now,
            $expiresAt,
            $request->payload
        ));
        $this->log(Logger::DEBUG, "Message #{$envelope->id} ({$messageType}) enqueued for request {$request->requestId}");
        // Queueing and announcing are routine; the journal keeps the fetch and every failure, so errors stay in its retention.

        return $envelope;
    }

    /**
     * Stores the finished payload of pending work and, unless told not to, announces it to the DLL.
     *
     * The announcement happens only after the payload is saved. If it fails, the
     * message stays available and retryNotifications() announces it again.
     * Work that no WebSocket client is waiting for, such as a task started from
     * the UI, passes $notifyClients = false and is never announced.
     * A caller completing inside a larger transaction passes $announceNow = false
     * and calls announce() after commit. Retries remain enabled for that message.
     *
     * @param array<string, mixed> $payload A JSON object; it is not interpreted here.
     * @throws InvalidArgumentException When the payload is not an acceptable JSON object.
     * @throws MessageStateException When the message does not exist, is not pending, or has expired.
     */
    public function complete(int $messageId, array $payload, bool $notifyClients = true, bool $announceNow = true): MessageEnvelope
    {
        $payloadBytes = $this->checkPayload($payload);

        try {
            $message = QueuedMessage::changeStatusById($messageId, MessageStatus::Completed, $this->now(), $payload, $notifyClients);
        } catch (MessageStateException $exception) {
            $this->log(Logger::ERROR, $exception->getMessage());

            throw $exception;
        }

        $envelope = MessageEnvelope::fromEntity($message);
        $this->log(Logger::DEBUG, "Message #{$messageId} ({$envelope->messageType}) completed with {$payloadBytes} bytes");
        if ($notifyClients && $announceNow) {
            $this->announce($envelope);
        }

        return $envelope;
    }

    /**
     * Returns a completed message and marks it delivered, so it is handed out only once.
     *
     * The state change and the read happen under one row lock: when two requests
     * for the same ID arrive together, the second one sees "delivered".
     *
     * @throws MessageStateException When the message does not exist or is not completed;
     *                               getCurrentStatus() tells which state it is in.
     */
    public function getCompleted(int $messageId): MessageDelivery
    {
        try {
            $message = QueuedMessage::changeStatusById($messageId, MessageStatus::Delivered, $this->now());
        } catch (MessageStateException $exception) {
            $this->log(Logger::DEBUG, "Message #{$messageId} not handed out: " . $exception->getMessage());

            throw $exception;
        }

        $this->log(Logger::DEBUG, "Message #{$messageId} ({$message->getMessageType()}) delivered");
        DiagnosticEvents::record(DiagnosticEvents::MESSAGE_FETCHED, ['message_id' => $messageId, 'request_id' => $message->getRequestId()]);

        return MessageDelivery::fromEntity($message);
    }

    /**
     * Cancels pending and completed messages of older requests in the same scope as a new request.
     *
     * Only messages from the new request's scope are affected, and the new
     * request's own messages are never cancelled. Delivered messages stay as they are.
     * The IDs let the caller close what depended on those messages, such as
     * the pending context event of an NPC reply the DLL never received.
     *
     * @return array<int, int> The IDs of the cancelled messages.
     */
    public function cancelOlderRequests(MessageRequest $newRequest): array
    {
        $cancelled = QueuedMessage::cancelOlderInScope(
            $newRequest->scope,
            $newRequest->createdAt,
            $newRequest->requestId,
            $this->now()
        );
        if ($cancelled !== []) {
            $count = count($cancelled);
            $this->log(Logger::DEBUG, "Cancelled {$count} older message(s) in scope {$newRequest->scope} for request {$newRequest->requestId}");
        }

        return $cancelled;
    }

    /**
     * Cancels every active message in a scope, such as all pending dialogue after the player loads a save.
     */
    public function cancelScope(string $scope): int
    {
        $cancelled = QueuedMessage::cancelScope($scope, $this->now());
        if ($cancelled > 0) {
            $this->log(Logger::DEBUG, "Cancelled {$cancelled} message(s) in scope {$scope}");
        }

        return $cancelled;
    }

    /**
     * Tells whether a newer request in the same scope has started, so this one's work is no longer wanted.
     *
     * cancelOlderRequests() only cancels messages that already exist. Work that
     * is still running checks this before it enqueues more, so an overtaken
     * request stops instead of adding messages after the newer one began.
     * Only requests that have enqueued at least one message are seen.
     */
    public function isSuperseded(MessageRequest $request): bool
    {
        return QueuedMessage::existsNewerInScope($request->scope, $request->createdAt);
    }

    /**
     * Cancels one pending or completed message, for example when its work failed.
     *
     * Other messages of the same request are not affected.
     *
     * @throws MessageStateException When the message does not exist or was already delivered, cancelled, or expired.
     */
    public function cancel(int $messageId): MessageEnvelope
    {
        $envelope = MessageEnvelope::fromEntity(
            QueuedMessage::changeStatusById($messageId, MessageStatus::Cancelled, $this->now())
        );
        $this->log(Logger::DEBUG, "Cancelled message #{$messageId} ({$envelope->messageType})");

        return $envelope;
    }

    /**
     * Cancels the pending and completed messages of one request.
     *
     * @return int The number of cancelled messages.
     * @throws InvalidArgumentException When the request ID is not one generated by createRequest().
     */
    public function cancelRequest(string $requestId): int
    {
        if (preg_match(MessageRequest::REQUEST_ID_PATTERN, $requestId) !== 1) {
            throw new InvalidArgumentException('The request ID is malformed.');
        }

        $cancelled = QueuedMessage::cancelRequest($requestId, $this->now());
        $this->log(Logger::DEBUG, "Cancelled {$cancelled} message(s) of request {$requestId}");

        return $cancelled;
    }

    /**
     * Cancels the pending and completed messages of some scopes, or only of the given requests in them.
     *
     * Used when the player cancels dialogue the DLL has not received yet.
     * Delivered messages stay as they are. As with cancelOlderRequests(), the
     * IDs let the caller close what depended on the cancelled messages.
     *
     * @param array<int, string> $scopes
     * @param array<int, string>|null $requestIds Null cancels every request of the scopes; an empty list cancels nothing.
     * @return array<int, int> The IDs of the cancelled messages.
     */
    public function cancelInScopes(array $scopes, ?array $requestIds = null): array
    {
        $cancelled = QueuedMessage::cancelInScopes($scopes, $requestIds, $this->now());
        if ($cancelled !== []) {
            $count = count($cancelled);
            $this->log(Logger::DEBUG, "Cancelled {$count} message(s) in scope(s) " . implode(', ', $scopes));
        }

        return $cancelled;
    }

    /**
     * Marks pending and completed messages whose expiry time has passed as expired.
     *
     * @return int The number of expired messages.
     */
    public function expire(): int
    {
        $expired = QueuedMessage::expireDue($this->now());
        if ($expired > 0) {
            $this->log(Logger::WARN, "Expired {$expired} message(s)");
            DiagnosticEvents::record(DiagnosticEvents::MESSAGE_EXPIRED, ['count' => $expired]);
        }

        return $expired;
    }

    /**
     * Announces again the completed messages that no client has been told about.
     *
     * Each message is tried a limited number of times in total; after that it
     * waits until it is retrieved or expires.
     *
     * @return int The number of messages a client was told about in this run.
     */
    public function retryNotifications(int $limit = 100): int
    {
        $announced = 0;
        foreach (QueuedMessage::findAwaitingNotification(self::MAX_NOTIFY_ATTEMPTS, $limit) as $message) {
            if ($this->announce(MessageEnvelope::fromEntity($message))) {
                $announced++;
            }
        }

        return $announced;
    }

    /**
     * Deletes delivered, cancelled, and expired messages created before the given time. Active work is never deleted.
     *
     * @return int The number of deleted messages.
     */
    public function purge(DateTimeImmutable $olderThan): int
    {
        $deleted = QueuedMessage::deleteFinishedBefore($olderThan);
        if ($deleted > 0) {
            $this->log(Logger::INFO, "Deleted {$deleted} finished message(s)");
        }

        return $deleted;
    }

    /**
     * Returns figures for monitoring the queue.
     *
     * Counts cover all stored messages; the average times cover messages
     * created in the last hour.
     *
     * @return array{
     *     counts: array<string, int>,
     *     oldest_pending_age_seconds: float|null,
     *     average_completion_seconds: float|null,
     *     average_delivery_seconds: float|null,
     *     notification_failures: int
     * }
     */
    public function getStatistics(): array
    {
        $now = $this->now();
        $completionTimes = [];
        $deliveryTimes = [];
        $since = $now->modify('-' . self::STATISTICS_WINDOW_SECONDS . ' seconds');
        foreach (QueuedMessage::findRecentlyCompleted($since, self::STATISTICS_SAMPLE_SIZE) as $message) {
            $completionTimes[] = self::secondsBetween($message->getCreatedAt(), $message->getCompletedAt());
            if ($message->getDeliveredAt() !== null) {
                $deliveryTimes[] = self::secondsBetween($message->getCompletedAt(), $message->getDeliveredAt());
            }
        }

        $oldestPending = QueuedMessage::findOldestPendingCreatedAt();

        return [
            'counts' => QueuedMessage::countByStatus(),
            'oldest_pending_age_seconds' => $oldestPending === null ? null : self::secondsBetween($oldestPending, $now),
            'average_completion_seconds' => $completionTimes === [] ? null : array_sum($completionTimes) / count($completionTimes),
            'average_delivery_seconds' => $deliveryTimes === [] ? null : array_sum($deliveryTimes) / count($deliveryTimes),
            'notification_failures' => QueuedMessage::countFailedNotifications(),
        ];
    }

    /**
     * Tells notify-server about a completed message and records the outcome.
     *
     * Failures are logged and stored, never thrown: the message is already saved
     * and will be announced again by retryNotifications().
     */
    public function announce(MessageEnvelope $envelope): bool
    {
        $diagnosticIds = ['message_id' => $envelope->id, 'request_id' => $envelope->requestId];
        try {
            $clients = $this->notifier->notify(MessageNotification::fromEnvelope($envelope));
        } catch (MessageException $exception) {
            $error = mb_substr('Notification failed: ' . $exception->getMessage(), 0, self::MAX_STORED_ERROR_LENGTH);
            QueuedMessage::recordNotification($envelope->id, $this->now(), $error);
            $this->log(Logger::ERROR, "Message #{$envelope->id}: {$error}");
            DiagnosticEvents::failure(DiagnosticEvents::DELIVERY_UNAVAILABLE, $diagnosticIds);

            return false;
        }

        if ($clients === 0) {
            QueuedMessage::recordNotification($envelope->id, $this->now(), 'Notification reached no connected client.');
            $this->log(Logger::WARN, "Message #{$envelope->id} announced, but no client is connected");
            DiagnosticEvents::record(DiagnosticEvents::MESSAGE_NO_CLIENT, $diagnosticIds);

            return false;
        }

        QueuedMessage::recordNotification($envelope->id, $this->now(), null);
        DiagnosticEvents::recover(DiagnosticEvents::DELIVERY_RECOVERED, $diagnosticIds);
        $this->log(Logger::DEBUG, "Message #{$envelope->id} announced to {$clients} client(s)");

        return true;
    }

    /**
     * Checks that the payload is a non-empty JSON object within the size and nesting limits.
     *
     * @param array<mixed> $payload
     * @return int The encoded size in bytes.
     * @throws InvalidArgumentException
     */
    private function checkPayload(array $payload): int
    {
        if ($payload === [] || array_is_list($payload)) {
            throw new InvalidArgumentException('The payload must be a JSON object with at least one field.');
        }

        $reserved = array_intersect(self::RESERVED_PAYLOAD_KEYS, array_map('strval', array_keys($payload)));
        if ($reserved !== []) {
            throw new InvalidArgumentException('The payload uses reserved fields: ' . implode(', ', $reserved));
        }

        return $this->encodeWithinLimits($payload, 'payload');
    }

    /**
     * Checks that a value can be stored as JSON within the size and nesting limits.
     *
     * @param array<mixed> $value
     * @return int The encoded size in bytes.
     * @throws InvalidArgumentException
     */
    private function encodeWithinLimits(array $value, string $name): int
    {
        try {
            $encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE, self::MAX_PAYLOAD_DEPTH);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException("The {$name} cannot be stored as JSON: " . $exception->getMessage(), 0, $exception);
        }

        $bytes = strlen($encoded);
        if ($bytes > $this->maxPayloadBytes) {
            throw new InvalidArgumentException("The {$name} is {$bytes} bytes; the limit is {$this->maxPayloadBytes}.");
        }

        return $bytes;
    }

    /**
     * Returns the current time in UTC.
     */
    private function now(): DateTimeImmutable
    {
        return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Returns the seconds, with fractions, from one time to a later one.
     */
    private static function secondsBetween(DateTimeImmutable $from, DateTimeImmutable $to): float
    {
        return (float) $to->format('U.u') - (float) $from->format('U.u');
    }

    /**
     * Writes a log entry; payloads are never logged because they may hold player text.
     */
    private function log(int $level, string $message): void
    {
        Logger::log($level, self::LOG_CLASSIFIER, $message);
    }
}
