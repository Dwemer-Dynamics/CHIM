<?php

/**
 * Sent with playthrough.deleted (deferred): the user deleted a save's playthrough and all its core data.
 *
 * Remove the plugin's own rows of that playthrough. NPC data reads for it find nothing any more.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\PluginManager\Api\DeferredEvent;
use InvalidArgumentException;

final class PlaythroughDeletedEvent implements DeferredEvent
{
    /**
     * @param string $deletedAt When core deleted it, UTC ISO 8601.
     */
    public function __construct(public readonly string $playthroughId, public readonly string $deletedAt)
    {
    }

    /**
     * Returns the payload as plain values.
     *
     * @return array{playthrough_id: string, deleted_at: string}
     */
    public function toArray(): array
    {
        return ['playthrough_id' => $this->playthroughId, 'deleted_at' => $this->deletedAt];
    }

    /**
     * Rebuilds the payload from toArray().
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When a field is missing or of the wrong type.
     */
    public static function fromArray(array $data): static
    {
        return new static(DeferredData::string($data, 'playthrough_id'), DeferredData::string($data, 'deleted_at'));
    }
}
