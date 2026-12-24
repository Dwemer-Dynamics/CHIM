<?php

/**
 * The states a queued message can be in, and which changes between them are allowed.
 */
declare(strict_types=1);

namespace Chim\Managers\MessageHandler\Message;

enum MessageStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    /**
     * Tells whether a message in this state may move to the given state.
     *
     * Work moves forward only: pending work is completed, cancelled, or expires;
     * a completed message is delivered, cancelled, or expires before delivery.
     * Delivered, cancelled, and expired messages never change again.
     */
    public function canChangeTo(self $next): bool
    {
        $allowed = match ($this) {
            self::Pending => [self::Completed, self::Cancelled, self::Expired],
            self::Completed => [self::Delivered, self::Cancelled, self::Expired],
            self::Delivered, self::Cancelled, self::Expired => [],
        };

        return in_array($next, $allowed, true);
    }

    /**
     * Tells whether the message has reached a final state.
     */
    public function isFinal(): bool
    {
        return in_array($this, [self::Delivered, self::Cancelled, self::Expired], true);
    }

    /**
     * Returns the states that still represent work in progress or waiting for delivery.
     *
     * @return array<int, self>
     */
    public static function activeStates(): array
    {
        return [self::Pending, self::Completed];
    }

    /**
     * Returns the final states.
     *
     * @return array<int, self>
     */
    public static function finalStates(): array
    {
        return [self::Delivered, self::Cancelled, self::Expired];
    }
}
