<?php

/**
 * Represents one stored outbound message: a piece of work for the DLL and, once finished, its JSON payload.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use Chim\Managers\MessageHandler\Message\MessageStateException;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_message_queue')]
#[ORM\Index(name: 'core_message_queue_status_idx', columns: ['status', 'created_at', 'id'])]
#[ORM\Index(name: 'core_message_queue_request_idx', columns: ['request_id', 'request_created_at'])]
#[ORM\Index(name: 'core_message_queue_scope_idx', columns: ['request_scope', 'request_created_at'])]
class AbstractQueuedMessage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'message_type', type: 'text')]
    protected string $messageType;

    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $payload = null;

    #[ORM\Column(name: 'request_payload', type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $requestPayload = null;

    #[ORM\Column(name: 'request_id', type: 'text')]
    protected string $requestId;

    #[ORM\Column(name: 'request_scope', type: 'text')]
    protected string $requestScope;

    #[ORM\Column(name: 'request_created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $requestCreatedAt;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'text', enumType: MessageStatus::class)]
    protected MessageStatus $status = MessageStatus::Pending;

    #[ORM\Column(name: 'completed_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $completedAt = null;

    #[ORM\Column(name: 'delivered_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $deliveredAt = null;

    #[ORM\Column(name: 'cancelled_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(name: 'expires_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $expiresAt = null;

    #[ORM\Column(name: 'notified_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $notifiedAt = null;

    #[ORM\Column(name: 'notify_clients', type: 'boolean')]
    protected bool $notifyClients = true;

    #[ORM\Column(name: 'notify_attempts', type: 'integer')]
    protected int $notifyAttempts = 0;

    #[ORM\Column(name: 'last_error', type: 'text', nullable: true)]
    protected ?string $lastError = null;

    /**
     * Creates pending work for one request; the payload is added when the work completes.
     *
     * @param array<mixed>|null $requestPayload The originating request as JSON, kept for logging and tracking.
     */
    public function __construct(
        string $messageType,
        string $requestId,
        string $requestScope,
        DateTimeImmutable $requestCreatedAt,
        DateTimeImmutable $createdAt,
        ?DateTimeImmutable $expiresAt,
        ?array $requestPayload = null,
    ) {
        $this->messageType = $messageType;
        $this->requestId = $requestId;
        $this->requestScope = $requestScope;
        $this->requestCreatedAt = $requestCreatedAt;
        $this->createdAt = $createdAt;
        $this->expiresAt = $expiresAt;
        $this->requestPayload = $requestPayload;
    }

    /**
     * Returns the message ID sent to the DLL, or null before the message is stored.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the kind of message, such as "dialogue" or "tts_ready".
     */
    public function getMessageType(): string
    {
        return $this->messageType;
    }

    /**
     * Returns the finished JSON object, or null while the work is pending.
     *
     * @return array<string, mixed>|null
     */
    public function getPayload(): ?array
    {
        return $this->payload;
    }

    /**
     * Returns the originating request as stored for logging and tracking, or null when none was given.
     *
     * @return array<mixed>|null
     */
    public function getRequestPayload(): ?array
    {
        return $this->requestPayload;
    }

    /**
     * Returns the ID of the request that produced this message.
     */
    public function getRequestId(): string
    {
        return $this->requestId;
    }

    /**
     * Returns the conversation or client the request belongs to.
     */
    public function getRequestScope(): string
    {
        return $this->requestScope;
    }

    /**
     * Returns when the originating request was made.
     */
    public function getRequestCreatedAt(): DateTimeImmutable
    {
        return $this->requestCreatedAt;
    }

    /**
     * Returns when this piece of work was created.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Returns the current state.
     */
    public function getStatus(): MessageStatus
    {
        return $this->status;
    }

    /**
     * Returns when the work finished, or null if it never did.
     */
    public function getCompletedAt(): ?DateTimeImmutable
    {
        return $this->completedAt;
    }

    /**
     * Returns when the DLL received the message, or null if it has not.
     */
    public function getDeliveredAt(): ?DateTimeImmutable
    {
        return $this->deliveredAt;
    }

    /**
     * Returns when the message was cancelled, or null if it was not.
     */
    public function getCancelledAt(): ?DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    /**
     * Returns when the message stops being useful, or null when it never expires.
     */
    public function getExpiresAt(): ?DateTimeImmutable
    {
        return $this->expiresAt;
    }

    /**
     * Returns when notify-server last confirmed that a client was told about the message.
     */
    public function getNotifiedAt(): ?DateTimeImmutable
    {
        return $this->notifiedAt;
    }

    /**
     * Tells whether connected clients are told when the message completes.
     *
     * Work without a WebSocket client, such as tasks started from the UI, is
     * completed without a notification and never announced again.
     */
    public function shouldNotifyClients(): bool
    {
        return $this->notifyClients;
    }

    /**
     * Returns how many times the message was announced to notify-server.
     */
    public function getNotifyAttempts(): int
    {
        return $this->notifyAttempts;
    }

    /**
     * Returns the last diagnostic note, such as a failed notification. It never holds secrets.
     */
    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Tells whether the message's expiry time has passed at the given moment.
     */
    public function isExpiredAt(DateTimeImmutable $moment): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= $moment;
    }

    /**
     * Moves the message to a new state and records when it happened.
     *
     * Only the queue's DAO calls this, inside a transaction that holds the row
     * lock. Completing requires the payload and records whether clients are
     * told about it; the other states keep what is there.
     *
     * @param array<string, mixed>|null $payload
     * @throws MessageStateException When the current state does not allow the change.
     */
    public function changeStatus(
        MessageStatus $next,
        DateTimeImmutable $moment,
        ?array $payload = null,
        bool $notifyClients = true
    ): void {
        if (!$this->status->canChangeTo($next)) {
            throw new MessageStateException((int) $this->id, $this->status, $next);
        }

        match ($next) {
            MessageStatus::Completed => [$this->payload, $this->completedAt, $this->notifyClients] = [$payload, $moment, $notifyClients],
            MessageStatus::Delivered => $this->deliveredAt = $moment,
            MessageStatus::Cancelled => $this->cancelledAt = $moment,
            MessageStatus::Expired, MessageStatus::Pending => null,
        };
        $this->status = $next;
    }
}
