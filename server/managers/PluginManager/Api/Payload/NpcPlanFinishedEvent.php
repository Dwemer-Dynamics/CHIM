<?php

/**
 * Sent with npc.plan.finished (deferred): an NPC plan or NPC script ended.
 *
 * kind is "plan" (one NPC's steps) or "script" (a saved or assistant script, which has no single NPC, so
 * characterId is null). status is completed, failed, cancelled or rewound (a load from before the plan was made).
 * reason is the short code it stopped with, such as "replaced", "cancelled" or "timeout", when there is one.
 * origin is who made it, for example the assistant.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\PluginManager\Api\DeferredEvent;
use InvalidArgumentException;

final class NpcPlanFinishedEvent implements DeferredEvent
{
    public const PLAN = 'plan';
    public const SCRIPT = 'script';

    /**
     * @param int|null $characterId The plan's NPC; null for a script.
     */
    public function __construct(
        public readonly string $playthroughId,
        public readonly string $planId,
        public readonly string $kind,
        public readonly ?int $characterId,
        public readonly string $status,
        public readonly ?string $reason,
        public readonly string $origin,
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
            'plan_id' => $this->planId,
            'kind' => $this->kind,
            'character_id' => $this->characterId,
            'status' => $this->status,
            'reason' => $this->reason,
            'origin' => $this->origin,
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
            DeferredData::string($data, 'plan_id'),
            DeferredData::string($data, 'kind'),
            DeferredData::nullableInt($data, 'character_id'),
            DeferredData::string($data, 'status'),
            DeferredData::nullableString($data, 'reason'),
            DeferredData::string($data, 'origin'),
        );
    }
}
