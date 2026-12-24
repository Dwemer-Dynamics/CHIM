<?php

/**
 * Sent with plugin.turn.completed (deferred): how one of the plugin's turns ended, once per turn.
 *
 * Every turn the plugin started (game()->startTurn(), a followUp() after an action) and every turn the game asked
 * for it (CHIM_API.RequestTurn) ends here with its turn id. Only the plugin that owns the turn receives it.
 * status is spoken (chim wrote the line and handed it to the game), skipped (no line: a busy moment, a muted NPC,
 * the plugin's own skip(), or the game refused it before asking; reason says which), failed (a line was due but
 * none was written, or the game reports it never played) or expired (the game never asked for it in time, or the
 * load changed). A turn cancelled by a newer player line or a cell change ends as failed with the reason cancelled
 * or no_reply, so no stale line ever follows it.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\PluginManager\Api\DeferredEvent;
use InvalidArgumentException;

final class TurnCompletedEvent implements DeferredEvent
{
    // How a turn may end.
    public const SPOKEN = 'spoken';
    public const SKIPPED = 'skipped';
    public const FAILED = 'failed';
    public const EXPIRED = 'expired';
    public const STATUSES = [self::SPOKEN, self::SKIPPED, self::FAILED, self::EXPIRED];
    // Where the turn came from.
    public const SOURCES = ['start_turn', 'follow_up', 'request'];

    /**
     * @param string $turnId The turn's id: the one startTurn() returned, or the one the game made for RequestTurn.
     * @param string $source One of SOURCES.
     * @param string $length "short" or "full".
     * @param int|null $speakerCharacterId The NPC that was to speak; null for the narrator.
     * @param string|null $eventType The event type of a turn the game asked for (plugin.<id>.<name>); null for the others.
     * @param string $status One of STATUSES.
     * @param string|null $reason A short reason code, such as busy, cancelled or the plugin's own skip reason.
     * @param string $recordedAt When chim recorded the end, UTC ISO 8601.
     */
    public function __construct(
        public readonly string $playthroughId,
        public readonly string $turnId,
        public readonly string $source,
        public readonly string $length,
        public readonly ?int $speakerCharacterId,
        public readonly ?string $eventType,
        public readonly string $status,
        public readonly ?string $reason,
        public readonly string $recordedAt,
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
            'playthrough_id' => $this->playthroughId,
            'turn_id' => $this->turnId,
            'source' => $this->source,
            'length' => $this->length,
            'speaker_character_id' => $this->speakerCharacterId,
            'event_type' => $this->eventType,
            'status' => $this->status,
            'reason' => $this->reason,
            'recorded_at' => $this->recordedAt,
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
            DeferredData::string($data, 'playthrough_id'),
            DeferredData::string($data, 'turn_id'),
            DeferredData::string($data, 'source'),
            DeferredData::string($data, 'length'),
            DeferredData::nullableInt($data, 'speaker_character_id'),
            DeferredData::nullableString($data, 'event_type'),
            DeferredData::string($data, 'status'),
            DeferredData::nullableString($data, 'reason'),
            DeferredData::string($data, 'recorded_at'),
        );
    }
}
