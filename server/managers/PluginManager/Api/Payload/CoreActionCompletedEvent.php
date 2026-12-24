<?php

/**
 * Sent with core.action.completed (deferred): the game reported what it did with one of core's own
 * dialogue actions, such as consume, give_item_to or give_gold_to.
 *
 * It is sent once, when core first stores the game's action receipt; a repeated report sends nothing. Every
 * plugin that attaches a handler receives it. Plugin actions report through plugin.action.completed.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\PluginManager\Api\DeferredEvent;
use InvalidArgumentException;

final class CoreActionCompletedEvent implements DeferredEvent
{
    /**
     * @param int $actionMessageId The queued dialogue.action message the receipt names.
     * @param int|null $characterId The NPC that acted; null for a narrator action.
     * @param string $action The wire name, as ActionDefinitions lists it, for example consume.
     * @param string $outcome One of applied, refused, cancelled, expired, failed or unknown.
     * @param string|null $reason The game's short reason code, such as item_consumed, when it sent one.
     * @param array<string, mixed> $result The action's own published result field, for example
     *     ['consume' => ['base_rid' => '0003EB15', 'base_plugin' => 'Skyrim.esm']]; [] when it has none.
     * @param string $recordedAt When core stored the receipt, UTC ISO 8601.
     */
    public function __construct(
        public readonly int $actionMessageId,
        public readonly string $playthroughId,
        public readonly ?int $characterId,
        public readonly string $action,
        public readonly string $outcome,
        public readonly ?string $reason,
        public readonly array $result,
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
            'action_message_id' => $this->actionMessageId,
            'playthrough_id' => $this->playthroughId,
            'character_id' => $this->characterId,
            'action' => $this->action,
            'outcome' => $this->outcome,
            'reason' => $this->reason,
            'result' => $this->result,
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
            DeferredData::int($data, 'action_message_id'),
            DeferredData::string($data, 'playthrough_id'),
            DeferredData::nullableInt($data, 'character_id'),
            DeferredData::string($data, 'action'),
            DeferredData::string($data, 'outcome'),
            DeferredData::nullableString($data, 'reason'),
            DeferredData::array($data, 'result'),
            DeferredData::string($data, 'recorded_at'),
        );
    }
}
