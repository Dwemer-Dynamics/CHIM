<?php

/**
 * A completed message as it is handed to the DLL: the envelope fields and the full payload.
 */
declare(strict_types=1);

namespace Chim\Managers\MessageHandler\Message;

use Chim\Core\Entities\System\QueuedMessage;
use DateTimeImmutable;
use DateTimeZone;

final class MessageDelivery
{
    /**
     * Holds the delivered values.
     *
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly int $id,
        public readonly string $messageType,
        public readonly array $payload,
        public readonly string $requestId,
        public readonly DateTimeImmutable $requestCreatedAt,
        public readonly DateTimeImmutable $completedAt,
        public readonly DateTimeImmutable $deliveredAt,
    ) {
    }

    /**
     * Copies a message that has just been marked delivered.
     */
    public static function fromEntity(QueuedMessage $message): self
    {
        return new self(
            id: (int) $message->getId(),
            messageType: $message->getMessageType(),
            payload: $message->getPayload() ?? [],
            requestId: $message->getRequestId(),
            requestCreatedAt: $message->getRequestCreatedAt(),
            completedAt: $message->getCompletedAt() ?? $message->getCreatedAt(),
            deliveredAt: $message->getDeliveredAt() ?? $message->getCreatedAt(),
        );
    }

    /**
     * Returns the response body for the API, with times in UTC ISO-8601 form.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'message_type' => $this->messageType,
            'payload' => $this->payload,
            'request_id' => $this->requestId,
            'request_created_at' => self::formatTime($this->requestCreatedAt),
            'completed_at' => self::formatTime($this->completedAt),
            'delivered_at' => self::formatTime($this->deliveredAt),
        ];
    }

    /**
     * Formats a time as UTC ISO-8601 with milliseconds, such as 2026-10-27T10:15:30.125Z.
     */
    private static function formatTime(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
