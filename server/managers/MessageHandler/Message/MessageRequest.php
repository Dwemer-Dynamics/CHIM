<?php

/**
 * Identifies one originating request, such as a player's line, shared by every response it produces.
 *
 * The request ID is always generated here, never taken from callers or user input.
 */
declare(strict_types=1);

namespace Chim\Managers\MessageHandler\Message;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class MessageRequest
{
    // A scope names the conversation or client whose older work a new request replaces.
    public const SCOPE_PATTERN = '/^[A-Za-z0-9_.:-]{1,128}$/';
    public const REQUEST_ID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    /**
     * Keeps the generated values; use generate() to create a request.
     *
     * @param array<mixed>|null $payload The originating request as JSON, stored with every response for tracking.
     */
    private function __construct(
        public readonly string $requestId,
        public readonly string $scope,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?array $payload,
    ) {
    }

    /**
     * Creates a request with a new random UUID and its creation time in UTC.
     *
     * @param array<mixed>|null $payload The originating request as JSON, already checked by the caller.
     * @throws InvalidArgumentException When the scope is empty, too long, or has unexpected characters.
     */
    public static function generate(string $scope, DateTimeImmutable $createdAt, ?array $payload = null): self
    {
        if (preg_match(self::SCOPE_PATTERN, $scope) !== 1) {
            throw new InvalidArgumentException(
                'The request scope must be 1 to 128 letters, digits, or the characters _ . : -'
            );
        }

        return new self(self::generateUuid(), $scope, $createdAt->setTimezone(new DateTimeZone('UTC')), $payload);
    }

    /**
     * Continues a request this server already stored.
     *
     * The id comes from that stored row, not from the client body. A value that
     * is not a version-4 id this server issues is refused.
     *
     * @param array<mixed>|null $payload The originating request as JSON, already stored with the scene.
     * @throws InvalidArgumentException When the id or scope is not one this server stored.
     */
    public static function owned(string $requestId, string $scope, DateTimeImmutable $createdAt, ?array $payload = null): self
    {
        if (preg_match(self::REQUEST_ID_PATTERN, $requestId) !== 1 || preg_match(self::SCOPE_PATTERN, $scope) !== 1) {
            throw new InvalidArgumentException('The stored dialogue request cannot carry another message.');
        }

        return new self($requestId, $scope, $createdAt->setTimezone(new DateTimeZone('UTC')), $payload);
    }

    /**
     * Builds a random version 4 UUID from cryptographically secure bytes.
     */
    private static function generateUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
