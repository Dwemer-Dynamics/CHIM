<?php

/**
 * Holds the structured context selected for one dialogue, before it is turned into LLM messages.
 *
 * It is not a prompt: the PromptManager decides how to write it for the model.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\ContextEvent;

final class DialogueContext
{
    /**
     * Keeps the selected context.
     *
     * @param array<int, ContextEvent> $recentEvents Events that happened, in game-time order.
     * @param array<int, ContextEvent> $pendingDialogue Lines of the current chain not yet spoken, in game-time order.
     * @param int $estimatedTokens Rough size of the selected events.
     * @param array<string, mixed> $sections The prompt sections: world, character, playerBackground, knowledge,
     *                                       memories, rumors, actions, nearbyActors, nearbyCreatures, party, nearbyItems,
     *                                       pointsOfInterest, history, roughHistoryTimestamps and newAcquaintance.
     */
    public function __construct(
        public readonly DialogueContextRequest $request,
        public readonly array $recentEvents,
        public readonly array $pendingDialogue,
        public readonly int $estimatedTokens,
        public readonly array $sections = [],
    ) {
    }

    /**
     * Returns the context as plain values, for logs and for the PromptManager.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $describe = static fn (ContextEvent $event): array => [
            'id' => $event->getId(),
            'event_type' => $event->getEventType(),
            'gamets' => $event->getGamets(),
            'gametm' => $event->getGametm(),
            'dialogue_status' => $event->getDialogueStatus(),
            'characters_present' => $event->getCharactersPresent(),
            'location_id' => $event->getLocationId(),
            'payload' => $event->getPayload(),
            'chain_id' => $event->getChainId(),
        ];

        return [
            'playthrough_id' => $this->request->playthroughId,
            'gamets' => $this->request->gamets,
            'gametm' => $this->request->gametm,
            'location_id' => $this->request->locationId,
            'characters_present' => $this->request->characterIds,
            'party' => $this->request->party,
            'recent_events' => array_map($describe, $this->recentEvents),
            'pending_dialogue' => array_map($describe, $this->pendingDialogue),
            'estimated_tokens' => $this->estimatedTokens,
            'sections' => $this->sections,
        ];
    }
}
