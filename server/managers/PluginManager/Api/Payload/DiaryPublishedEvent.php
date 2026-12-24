<?php

/**
 * Sent with diary.published (deferred): a diary entry was written and stored.
 *
 * source tells which diary: "requested" (an NPC entry the player asked for), "wait" (an NPC entry written while
 * the player waited or slept) or "player" (the player's own diary; characterId is null). Entry ids are unique
 * within the NPC diaries ("requested" and "wait") and within the player diary, not across both.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\PluginManager\Api\DeferredEvent;
use InvalidArgumentException;

final class DiaryPublishedEvent implements DeferredEvent
{
    public const REQUESTED = 'requested';
    public const WAIT = 'wait';
    public const PLAYER = 'player';
    // The longest entry text a handler receives.
    public const MAX_TEXT_CHARACTERS = 4000;

    /**
     * @param int|null $characterId The NPC that wrote it; null for the player's diary.
     * @param int $gamets In-game time of the entry.
     */
    public function __construct(
        public readonly string $playthroughId,
        public readonly string $source,
        public readonly int $entryId,
        public readonly ?int $characterId,
        public readonly int $gamets,
        public readonly string $text,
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
            'source' => $this->source,
            'entry_id' => $this->entryId,
            'character_id' => $this->characterId,
            'gamets' => $this->gamets,
            'text' => $this->text,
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
            DeferredData::string($data, 'source'),
            DeferredData::int($data, 'entry_id'),
            DeferredData::nullableInt($data, 'character_id'),
            DeferredData::int($data, 'gamets'),
            DeferredData::string($data, 'text'),
        );
    }
}
