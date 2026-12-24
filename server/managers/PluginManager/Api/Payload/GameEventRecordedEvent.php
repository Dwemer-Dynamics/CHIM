<?php

/**
 * Sent with game.event.recorded (deferred): a context event was stored, such as a dialogue line, a death or a location change.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\PluginManager\Api\DeferredEvent;
use InvalidArgumentException;

final class GameEventRecordedEvent implements DeferredEvent
{
    /**
     * @param int $eventId The id of the stored event in core_context_event.
     * @param string $eventType The event type, such as "dialogue" or "death".
     * @param list<array<string, mixed>> $charactersPresent Who took part, as stored: character_id or player, role, rid.
     * @param array<string, mixed> $payload The event's own fields, as stored.
     * @param array<string, mixed>|null $place Location events only: where the location sits in chim's
     *     catalog, {parent, town, hold}, each {locationId, name} or null (Location::placeOf()); null for other events
     *     and for a location the catalog does not know.
     */
    public function __construct(
        public readonly int $eventId,
        public readonly string $playthroughId,
        public readonly string $eventType,
        public readonly int $gamets,
        public readonly array $charactersPresent,
        public readonly ?int $locationId,
        public readonly array $payload,
        public readonly ?array $place = null,
    ) {
    }

    /**
     * Returns the payload as plain values.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'event_id' => $this->eventId,
            'playthrough_id' => $this->playthroughId,
            'event_type' => $this->eventType,
            'gamets' => $this->gamets,
            'characters_present' => $this->charactersPresent,
            'location_id' => $this->locationId,
            'payload' => $this->payload,
            'place' => $this->place,
        ];
    }

    /**
     * Rebuilds the payload from toArray().
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When a field is missing or of the wrong type.
     */
    public static function fromArray(array $data): static
    {
        return new static(
            DeferredData::int($data, 'event_id'),
            DeferredData::string($data, 'playthrough_id'),
            DeferredData::string($data, 'event_type'),
            DeferredData::int($data, 'gamets'),
            array_values(DeferredData::array($data, 'characters_present')),
            DeferredData::nullableInt($data, 'location_id'),
            DeferredData::array($data, 'payload'),
            // Events queued by an older server have no place.
            is_array($data['place'] ?? null) ? $data['place'] : null,
        );
    }
}
