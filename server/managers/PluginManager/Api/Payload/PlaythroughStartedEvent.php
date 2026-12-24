<?php

/**
 * Sent with playthrough.started (deferred): chim saw a playthrough for the first time and made it the active one.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\PluginManager\Api\DeferredEvent;
use InvalidArgumentException;

final class PlaythroughStartedEvent implements DeferredEvent
{
    /**
     * @param int $gamets In-game time of the save or load that started it.
     */
    public function __construct(public readonly string $playthroughId, public readonly int $gamets)
    {
    }

    /**
     * Returns the payload as plain values.
     *
     * @return array{playthrough_id: string, gamets: int}
     */
    public function toArray(): array
    {
        return ['playthrough_id' => $this->playthroughId, 'gamets' => $this->gamets];
    }

    /**
     * Rebuilds the payload from toArray().
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When a field is missing or of the wrong type.
     */
    public static function fromArray(array $data): static
    {
        return new static(DeferredData::string($data, 'playthrough_id'), DeferredData::int($data, 'gamets'));
    }
}
