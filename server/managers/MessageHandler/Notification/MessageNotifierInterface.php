<?php

/**
 * Tells connected clients that a completed message can be retrieved, or sends them a result directly.
 */
declare(strict_types=1);

namespace Chim\Managers\MessageHandler\Notification;

use Chim\Managers\MessageHandler\Message\MessageException;
use Chim\Managers\MessageHandler\Message\MessageNotification;

interface MessageNotifierInterface
{
    /**
     * Sends the notification and returns how many clients received it.
     *
     * @throws MessageException When the notification could not be sent.
     */
    public function notify(MessageNotification $notification): int;

    /**
     * Sends a small result straight to the clients, without storing it, and returns how many received it.
     *
     * Used where speed matters more than guaranteed delivery; the client must
     * be able to repeat its request if the result is lost.
     *
     * @param array<string, mixed> $data
     * @throws MessageException When the result could not be sent.
     */
    public function push(array $data): int;
}
