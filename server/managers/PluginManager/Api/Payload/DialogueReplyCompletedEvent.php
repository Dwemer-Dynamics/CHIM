<?php

/**
 * Sent with dialogue.reply.completed (deferred): every line of an NPC reply reached the game.
 *
 * $data holds the answer fields after the chosen action ran, including the
 * chosen "action" and any extra fields from dialogue.response.schema.
 * It is sent for every AI turn; turnKind() says which (TurnKind). A narrator line
 * has no NPC: both character ids are null. $turnId names a plugin turn
 * (startTurn(), a followUp() or RequestTurn), the same id plugin.turn.completed
 * carries; it is null for every other turn.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\PluginManager\Api\DeferredEvent;
use Chim\Managers\PluginManager\Api\TurnKind;
use InvalidArgumentException;

final class DialogueReplyCompletedEvent implements DeferredEvent
{
    /**
     * @param string|null $playthroughId The active playthrough, when there was one.
     * @param int|null $speakerCharacterId Who spoke to the NPC: null for the player or an unknown actor.
     * @param int|null $npcCharacterId The NPC that answered, when it is registered.
     * @param string $text Everything the NPC said, before it was split into lines.
     * @param array<string, mixed> $data
     * @param int $gamets In-game time of the dialogue request.
     * @param string $turnKind One of TurnKind's kinds.
     * @param string|null $turnId The plugin turn this reply ended, or null.
     */
    public function __construct(
        public readonly string $requestId,
        public readonly ?string $playthroughId,
        public readonly ?int $speakerCharacterId,
        public readonly ?int $npcCharacterId,
        public readonly string $text,
        public readonly array $data,
        public readonly int $gamets,
        private readonly string $turnKind = TurnKind::PLAYER,
        public readonly ?string $turnId = null,
    ) {
    }

    /**
     * Returns the kind of AI turn this reply ended (TurnKind).
     */
    public function turnKind(): string
    {
        return $this->turnKind;
    }

    /**
     * Returns the payload as plain values.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'request_id' => $this->requestId,
            'playthrough_id' => $this->playthroughId,
            'speaker_character_id' => $this->speakerCharacterId,
            'npc_character_id' => $this->npcCharacterId,
            'text' => $this->text,
            'data' => $this->data,
            'gamets' => $this->gamets,
            'turn_kind' => $this->turnKind,
            'turn_id' => $this->turnId,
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
            DeferredData::string($data, 'request_id'),
            DeferredData::nullableString($data, 'playthrough_id'),
            DeferredData::nullableInt($data, 'speaker_character_id'),
            DeferredData::nullableInt($data, 'npc_character_id'),
            DeferredData::string($data, 'text'),
            DeferredData::array($data, 'data'),
            DeferredData::int($data, 'gamets'),
            DeferredData::string($data, 'turn_kind'),
            DeferredData::nullableString($data, 'turn_id'),
        );
    }
}
