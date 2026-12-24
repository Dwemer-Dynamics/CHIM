<?php

/**
 * Reports that a message does not exist or is not in a state that allows the requested change.
 *
 * The current state lets callers tell the reasons apart, for example a message
 * that is still being prepared from one that was already delivered.
 */
declare(strict_types=1);

namespace Chim\Managers\MessageHandler\Message;

final class MessageStateException extends MessageException
{
    /**
     * Creates the error for one message, its current state (null when it does not exist), and the wanted state.
     */
    public function __construct(
        private readonly int $messageId,
        private readonly ?MessageStatus $currentStatus,
        private readonly MessageStatus $wantedStatus,
    ) {
        parent::__construct($currentStatus === null
            ? "Message #{$messageId} does not exist."
            : "Message #{$messageId} is {$currentStatus->value} and cannot become {$wantedStatus->value}.");
    }

    /**
     * Returns the ID of the message.
     */
    public function getMessageId(): int
    {
        return $this->messageId;
    }

    /**
     * Returns the state the message is in, or null when it does not exist.
     */
    public function getCurrentStatus(): ?MessageStatus
    {
        return $this->currentStatus;
    }

    /**
     * Returns the state the message was asked to move to.
     */
    public function getWantedStatus(): MessageStatus
    {
        return $this->wantedStatus;
    }
}
