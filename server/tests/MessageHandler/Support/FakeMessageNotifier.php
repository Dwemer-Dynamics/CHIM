<?php

/**
 * Records the notifications and direct results the application sends, and can pretend notify-server is down or has no clients.
 */
declare(strict_types=1);

namespace Chim\Tests\MessageHandler\Support;

use Chim\Managers\MessageHandler\Message\MessageException;
use Chim\Managers\MessageHandler\Message\MessageNotification;
use Chim\Managers\MessageHandler\Notification\MessageNotifierInterface;

final class FakeMessageNotifier implements MessageNotifierInterface
{
    /** @var array<int, MessageNotification> */
    public array $sent = [];

    /** @var array<int, array<string, mixed>> */
    public array $pushed = [];

    public int $clients = 1;
    public bool $failing = false;

    /**
     * Records the notification, or fails when the fake server is marked as down.
     */
    public function notify(MessageNotification $notification): int
    {
        if ($this->failing) {
            throw new MessageException('notify-server could not be reached: Connection refused');
        }

        $this->sent[] = $notification;

        return $this->clients;
    }

    /**
     * Records a direct result, or fails when the fake server is marked as down.
     */
    public function push(array $data): int
    {
        if ($this->failing) {
            throw new MessageException('notify-server could not be reached: Connection refused');
        }

        $this->pushed[] = $data;

        return $this->clients;
    }
}
