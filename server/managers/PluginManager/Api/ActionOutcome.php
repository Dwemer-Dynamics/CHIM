<?php

/**
 * The data a server action handler returns. Only an optional spoken line is applied to the reply.
 *
 * The data is checked and then dropped. It is not written into the reply, the prompt, or a message to the game.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use Chim\Managers\PluginManager\Api\Payload\DialogueReplyPayload;
use InvalidArgumentException;
use JsonException;

final class ActionOutcome
{
    /** How many data entries a handler may return. */
    public const MAX_ENTRIES = 8;

    /** The longest string entry, in bytes. */
    public const MAX_VALUE_BYTES = 200;

    /** The longest JSON of the data, in bytes. */
    public const MAX_DATA_BYTES = 1024;

    /** The longest replacement for the spoken line, in bytes. */
    public const MAX_MESSAGE_BYTES = 1000;

    /**
     * @param array<string, string|int|bool> $data
     */
    private function __construct(
        public readonly ?string $message,
        public readonly array $data,
    ) {
    }

    /**
     * Checks and keeps one outcome. $message null leaves the spoken line as the model wrote it.
     *
     * @param array<string, string|int|bool> $data
     * @throws InvalidArgumentException When the message or the data is outside the bounds.
     */
    public static function accepted(?string $message = null, array $data = []): self
    {
        self::check($message, $data);

        return new self($message, $data);
    }

    /**
     * Returns the reply, with the spoken line replaced only when this outcome carries one.
     */
    public function applyTo(DialogueReplyPayload $reply): DialogueReplyPayload
    {
        if ($this->message === null) {
            return $reply;
        }

        return $reply->withMessage($this->message);
    }

    /**
     * Refuses a message or data map the server will not keep.
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When a bound is exceeded or a value is not a short scalar.
     */
    private static function check(?string $message, array $data): void
    {
        if ($message !== null && (trim($message) === '' || strlen($message) > self::MAX_MESSAGE_BYTES)) {
            throw new InvalidArgumentException('An action outcome message must be non-empty and at most ' . self::MAX_MESSAGE_BYTES . ' bytes.');
        }
        if (count($data) > self::MAX_ENTRIES) {
            throw new InvalidArgumentException('An action outcome may have at most ' . self::MAX_ENTRIES . ' data entries.');
        }
        foreach ($data as $key => $value) {
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key) !== 1) {
                throw new InvalidArgumentException('An action outcome data name must be lowercase snake_case.');
            }
            $accepted = is_bool($value)
                || (is_int($value) && $value >= -1000000 && $value <= 1000000)
                || (is_string($value) && strlen($value) <= self::MAX_VALUE_BYTES);
            if (!$accepted) {
                throw new InvalidArgumentException("Action outcome '{$key}' must be a bool, a whole number from -1000000 to 1000000, or a string of at most " . self::MAX_VALUE_BYTES . ' bytes.');
            }
        }
        try {
            $encoded = json_encode($data, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('An action outcome could not be encoded.', 0, $exception);
        }
        if (strlen($encoded) > self::MAX_DATA_BYTES) {
            throw new InvalidArgumentException('An action outcome must be at most ' . self::MAX_DATA_BYTES . ' bytes.');
        }
    }
}
