<?php

/**
 * Filtered by game.event.received: a game event from the DLL, before chim checks and stores it.
 *
 * A handler may change the event (which is checked again afterwards) or drop
 * it; a dropped event is answered as ignored and never stored.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

final class GameEventPayload
{
    /**
     * @param array<string, mixed> $event The decoded JSON the DLL sent.
     */
    public function __construct(public readonly array $event, public readonly bool $dropped = false)
    {
    }

    /**
     * Returns the event type the DLL sent, such as "location", or '' when it has none.
     */
    public function type(): string
    {
        return is_string($this->event['type'] ?? null) ? $this->event['type'] : '';
    }

    /**
     * Returns a copy with a changed event.
     *
     * @param array<string, mixed> $event
     */
    public function withEvent(array $event): self
    {
        return new self($event, $this->dropped);
    }

    /**
     * Returns a copy that tells chim not to store the event.
     */
    public function drop(): self
    {
        return new self($this->event, true);
    }
}
