<?php

/**
 * The small event that tells the DLL a message is ready, naming it by its exact ID.
 *
 * MessageHandler sends it to notify-server, and notify-server checks it with
 * fromArray() before relaying it, so both sides agree on the same fields.
 */
declare(strict_types=1);

namespace Chim\Managers\MessageHandler\Message;

use InvalidArgumentException;

final class MessageNotification
{
    public const TYPE = 'message_available';

    /**
     * Holds the identifying fields of a completed message.
     */
    public function __construct(
        public readonly int $messageId,
        public readonly string $messageType,
        public readonly string $requestId,
    ) {
    }

    /**
     * Describes a stored message.
     */
    public static function fromEnvelope(MessageEnvelope $envelope): self
    {
        return new self($envelope->id, $envelope->messageType, $envelope->requestId);
    }

    /**
     * Reads and checks a decoded notification, such as the body received by notify-server.
     *
     * Unknown fields are not allowed, so nothing else can be passed on to the DLL.
     *
     * @param array<mixed> $data
     * @throws InvalidArgumentException When a field is missing, unknown, or malformed.
     */
    public static function fromArray(array $data): self
    {
        $expectedKeys = ['type', 'message_id', 'message_type', 'request_id'];
        $unknownKeys = array_diff(array_map('strval', array_keys($data)), $expectedKeys);
        if ($unknownKeys !== []) {
            throw new InvalidArgumentException('Unknown notification fields: ' . implode(', ', $unknownKeys));
        }
        if (($data['type'] ?? null) !== self::TYPE) {
            throw new InvalidArgumentException('The notification type must be "' . self::TYPE . '".');
        }
        if (!is_int($data['message_id'] ?? null) || $data['message_id'] < 1) {
            throw new InvalidArgumentException('message_id must be a positive integer.');
        }
        if (!is_string($data['message_type'] ?? null) || preg_match(MessageEnvelope::MESSAGE_TYPE_PATTERN, $data['message_type']) !== 1) {
            throw new InvalidArgumentException('message_type is missing or malformed.');
        }
        if (!is_string($data['request_id'] ?? null) || preg_match(MessageRequest::REQUEST_ID_PATTERN, $data['request_id']) !== 1) {
            throw new InvalidArgumentException('request_id is missing or malformed.');
        }

        return new self($data['message_id'], $data['message_type'], $data['request_id']);
    }

    /**
     * Returns the notification as it is sent over HTTP and WebSocket.
     *
     * @return array{type: string, message_id: int, message_type: string, request_id: string}
     */
    public function toArray(): array
    {
        return [
            'type' => self::TYPE,
            'message_id' => $this->messageId,
            'message_type' => $this->messageType,
            'request_id' => $this->requestId,
        ];
    }
}
