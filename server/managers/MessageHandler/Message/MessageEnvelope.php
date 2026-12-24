<?php

/**
 * Describes one queued message without its payload: what it is, which request it belongs to, and its state.
 */
declare(strict_types=1);

namespace Chim\Managers\MessageHandler\Message;

use Chim\Core\Entities\System\QueuedMessage;
use DateTimeImmutable;

final class MessageEnvelope
{
    // Message types are short lowercase names, such as "dialogue" or "tts_ready".
    public const MESSAGE_TYPE_PATTERN = '/^[a-z][a-z0-9_.-]{0,63}$/';

    /**
     * Holds the stored values of one message.
     *
     * @param array<mixed>|null $requestPayload The originating request, kept for logging and tracking.
     */
    public function __construct(
        public readonly int $id,
        public readonly string $messageType,
        public readonly MessageStatus $status,
        public readonly string $requestId,
        public readonly string $requestScope,
        public readonly DateTimeImmutable $requestCreatedAt,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $completedAt,
        public readonly ?DateTimeImmutable $deliveredAt,
        public readonly ?DateTimeImmutable $cancelledAt,
        public readonly ?DateTimeImmutable $expiresAt,
        public readonly ?array $requestPayload = null,
    ) {
    }

    /**
     * Copies the values of a stored message.
     */
    public static function fromEntity(QueuedMessage $message): self
    {
        return new self(
            id: (int) $message->getId(),
            messageType: $message->getMessageType(),
            status: $message->getStatus(),
            requestId: $message->getRequestId(),
            requestScope: $message->getRequestScope(),
            requestCreatedAt: $message->getRequestCreatedAt(),
            createdAt: $message->getCreatedAt(),
            completedAt: $message->getCompletedAt(),
            deliveredAt: $message->getDeliveredAt(),
            cancelledAt: $message->getCancelledAt(),
            expiresAt: $message->getExpiresAt(),
            requestPayload: $message->getRequestPayload(),
        );
    }
}
