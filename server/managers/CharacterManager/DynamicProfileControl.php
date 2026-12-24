<?php

/**
 * Serves the NPC editor's dynamic profile controls: its status, "Update profile now", "Force update" and "Revert last update".
 *
 * Update profile now queues a request (core_npc_biography_request) that the
 * dynamic-biography worker handles before any other NPC, ignoring its event
 * thresholds and the interval between updates, but not
 * biography.dynamic.min_update_events: with fewer new events it is refused
 * (too_few_events), so the model is not asked to evolve a profile from
 * nothing. Force update queues the same request marked forced, which skips
 * that check too. It clears the NPC's retry
 * delay and wakes the worker through WorkerWake. It respects the global
 * switch and every condition of the worker, and is refused with a reason
 * when one does not hold. Revert puts the text and evolved fields of the
 * newest copy back, if the page names the current revision.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Core\Entities\System\NpcDynamicBiography;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Workers\DynamicBiography\DynamicBiographyWorker;
use Chim\Workers\Supervisor\WorkerWake;

final class DynamicProfileControl
{
    // The X-Chim-Request value of both write routes, as biography/generate uses its own.
    public const MARKER = 'biography-refresh';
    // What the request log once stored in place of a private dialogue request; such old rows hold no prompt.
    private const RETIRED_PRIVATE_REQUEST = 'private_npc_context';

    /**
     * Uses the installation's settings and wake signal unless a test passes others.
     */
    public function __construct(
        private readonly ConfigManager $config = new ConfigManager(),
        private readonly WorkerWake $wake = new WorkerWake(),
    ) {
    }

    /**
     * Returns what the editor shows: whether an update can be asked (and why not), the queued request, the last update and the revert state.
     *
     * @return array<string, mixed>
     * @throws DynamicProfileRefused With not_found when the NPC does not exist.
     */
    public function status(int $characterId): array
    {
        $npc = NpcDynamicBiography::findStatus($characterId) ?? throw new DynamicProfileRefused(DynamicProfileRefused::NOT_FOUND);
        $playthroughId = Playthrough::findActiveId();
        $document = NpcDynamicBiography::documentOf(json_decode($npc['stored'], true));
        $blocked = $this->refusal($characterId, $npc, $playthroughId);
        [$pending, $needed] = $blocked === null ? $this->pendingEvents($characterId, (string) $playthroughId) : [null, $this->minUpdateEvents()];
        $refusal = $blocked ?? ($pending < $needed ? DynamicProfileRefused::TOO_FEW_EVENTS : null);
        $copy = $playthroughId === null ? null : NpcDynamicBiography::findLatestCopy($characterId, $playthroughId);
        $updated = $document['updated_gamets'] >= 0 ? WorldManager::clock($document['updated_gamets']) : null;
        // Where the inherited value comes from, as ConfigManager explains it: profile, npc_defaults, global or default.
        $inherited = $this->config->explain(ConfigManager::BIOGRAPHY_DYNAMIC_NPC_DEFAULT, $characterId);

        return [
            'character_id' => $characterId,
            'dynamic_profile' => $npc['dynamic_profile'],
            'dynamic_own' => $npc['dynamic_own'],
            'inherited' => ['value' => $inherited['value'] === true, 'source' => $inherited['source'], 'profile_id' => $inherited['profile_id'] ?? null],
            'can_refresh' => $refusal === null,
            // Force update needs every condition but the fewest-events check.
            'can_force' => $blocked === null,
            // New events since the last update, counted up to min_update_events; null when the NPC cannot be updated at all.
            'pending_events' => $pending,
            'min_update_events' => $needed,
            'reason' => $refusal,
            'message' => $refusal === null ? null : (new DynamicProfileRefused($refusal))->getMessage(),
            'queued_at' => $playthroughId === null ? null : NpcDynamicBiography::findRequest($characterId, $playthroughId),
            'queued_forced' => $playthroughId !== null && NpcDynamicBiography::findRequestForced($characterId, $playthroughId),
            'updated_gamets' => $document['updated_gamets'] >= 0 ? $document['updated_gamets'] : null,
            'updated_game_time' => $updated === null ? null : "{$updated['date']}, {$updated['time']}",
            'profile' => (object) $document['profile'],
            'text' => $document['text'] === '' ? null : $document['text'],
            'revision' => NpcDynamicBiography::revisionOf($npc['stored']),
            'can_revert' => $copy !== null && !$npc['locked'],
            'copies' => $playthroughId === null ? 0 : NpcDynamicBiography::countCopies($characterId, $playthroughId),
            // The calls of the last update whose prompt can be read from GET .../biography/dynamic/prompts.
            'prompt_calls' => array_keys($document['prompts']),
        ];
    }

    /**
     * Returns the prompt and answer of each call of the NPC's last update, read from core_llm_request_log.
     *
     * Only the rows the stored document names are read, and a row is shown
     * only while it still has this worker's purpose and this NPC's
     * correlation (npc:<id>:<call>), so no other log entry can be reached
     * through this route. A row deleted from the log reads as unavailable. A
     * row the log once stored without its text, as private NPC context, only
     * says so.
     *
     * @return list<array<string, mixed>>
     * @throws DynamicProfileRefused With not_found when the NPC does not exist.
     */
    public function prompts(int $characterId): array
    {
        $npc = NpcDynamicBiography::findStatus($characterId) ?? throw new DynamicProfileRefused(DynamicProfileRefused::NOT_FOUND);
        $document = NpcDynamicBiography::documentOf(json_decode($npc['stored'], true));
        $items = [];
        foreach ($document['prompts'] as $call => $logId) {
            $entry = LlmRequestLog::findById($logId);
            $item = ['call' => $call, 'log_id' => $logId, 'available' => false, 'private' => false];
            if ($entry === null || $entry->getPurpose() !== NpcDynamicBiography::PROMPT_PURPOSE
                || $entry->getCorrelationId() !== "npc:{$characterId}:{$call}") {
                $items[] = $item;
                continue;
            }
            $request = $entry->getRequest();
            if (($request[self::RETIRED_PRIVATE_REQUEST] ?? null) === true) {
                $items[] = ['private' => true] + $item;
                continue;
            }
            $messages = [];
            foreach (is_array($request['messages'] ?? null) ? $request['messages'] : [] as $message) {
                if (is_array($message) && is_string($message['role'] ?? null) && is_string($message['content'] ?? null)) {
                    $messages[] = ['role' => $message['role'], 'content' => $message['content']];
                }
            }
            $items[] = [
                'available' => true,
                'created_at' => $entry->getCreatedAt()->format(DATE_ATOM),
                'status' => $entry->getStatus(),
                'model' => $entry->getModel(),
                'messages' => $messages,
                'response' => $entry->getResponseContent(),
            ] + $item;
        }

        return $items;
    }

    /**
     * Queues an update of an NPC's dynamic profile now, and returns the new status.
     *
     * Without $force it is refused while fewer than
     * biography.dynamic.min_update_events new events came since the last
     * update; with $force ("Force update") that check is skipped.
     *
     * @return array<string, mixed>
     * @throws DynamicProfileRefused When the switch is off, the NPC cannot be updated, or (without $force) too little happened.
     */
    public function refresh(int $characterId, bool $force = false, ?string $expectedPlaythrough = null, ?string $expectedSession = null): array
    {
        $npc = NpcDynamicBiography::findStatus($characterId) ?? throw new DynamicProfileRefused(DynamicProfileRefused::NOT_FOUND);
        $playthroughId = Playthrough::findActiveId();
        $refusal = $this->refusal($characterId, $npc, $playthroughId);
        if ($refusal === null && !$force) {
            [$pending, $needed] = $this->pendingEvents($characterId, (string) $playthroughId);
            $refusal = $pending < $needed ? DynamicProfileRefused::TOO_FEW_EVENTS : null;
        }
        if ($refusal !== null) {
            throw new DynamicProfileRefused($refusal);
        }
        $queued = Playthrough::withActivePlaythrough((string) $playthroughId, static function () use (
            $characterId, $playthroughId, $force, $expectedPlaythrough, $expectedSession
        ): string {
            // Check under the playthrough lock so a load cannot switch the session before the write.
            if (($expectedPlaythrough !== null || $expectedSession !== null)
                && ($expectedPlaythrough !== $playthroughId || $expectedSession === null
                    || !Playthrough::companionCommentSessionMatches((string) $playthroughId, $expectedSession))) {
                throw new DynamicProfileRefused(DynamicProfileRefused::NO_PLAYTHROUGH);
            }
            $requestedAt = NpcDynamicBiography::requestRefresh($characterId, (string) $playthroughId, $force);
            // A request is retried at once, not after the delay of earlier failures.
            WorkerUnit::clear(DynamicBiographyWorker::NAME, "npc:{$characterId}");

            return $requestedAt;
        });
        if ($queued['outcome'] !== Playthrough::ACCEPTED) {
            throw new DynamicProfileRefused(DynamicProfileRefused::NO_PLAYTHROUGH);
        }
        $this->wake->signal(DynamicBiographyWorker::NAME);

        return $this->status($characterId);
    }

    /**
     * Puts back the dynamic profile from before its last update, if $expectedRevision is still the current one.
     *
     * @return array<string, mixed>
     * @throws DynamicProfileRefused When nothing is kept, the profile is locked or the revision is stale.
     */
    public function revert(int $characterId, string $expectedRevision): array
    {
        $npc = NpcDynamicBiography::findStatus($characterId) ?? throw new DynamicProfileRefused(DynamicProfileRefused::NOT_FOUND);
        $playthroughId = Playthrough::findActiveId() ?? throw new DynamicProfileRefused(DynamicProfileRefused::NO_PLAYTHROUGH);
        if ($npc['locked']) {
            throw new DynamicProfileRefused(DynamicProfileRefused::LOCKED);
        }
        if (!hash_equals(NpcDynamicBiography::revisionOf($npc['stored']), $expectedRevision)) {
            throw new DynamicProfileRefused(DynamicProfileRefused::STALE_REVISION);
        }
        $reverted = Playthrough::withActivePlaythrough($playthroughId, static function () use ($characterId, $playthroughId, $npc): ?bool {
            $copy = NpcDynamicBiography::findLatestCopy($characterId, $playthroughId);

            return $copy === null ? null : NpcDynamicBiography::revertTo($characterId, $copy, $npc['stored']);
        });
        if ($reverted['outcome'] !== Playthrough::ACCEPTED) {
            throw new DynamicProfileRefused(DynamicProfileRefused::NO_PLAYTHROUGH);
        }
        if ($reverted['result'] === null) {
            throw new DynamicProfileRefused(DynamicProfileRefused::NOTHING_TO_REVERT);
        }
        if ($reverted['result'] !== true) {
            throw new DynamicProfileRefused(DynamicProfileRefused::STALE_REVISION);
        }

        return $this->status($characterId);
    }

    /**
     * Returns the NPC's new events since its last update, counted up to the fewest an update needs, and that number.
     *
     * @return array{0: int, 1: int}
     */
    private function pendingEvents(int $characterId, string $playthroughId): array
    {
        $needed = $this->minUpdateEvents();

        return [$needed === 0 ? 0 : NpcDynamicBiography::countPendingEvents($characterId, $playthroughId, $needed), $needed];
    }

    /**
     * Returns biography.dynamic.min_update_events, 0 when the check is off.
     */
    private function minUpdateEvents(): int
    {
        return max(0, (int) $this->config->get(ConfigManager::BIOGRAPHY_DYNAMIC_MIN_UPDATE_EVENTS));
    }

    /**
     * Returns why an update cannot be asked for now, or null when it can; the first failing condition wins.
     *
     * @param array<string, mixed> $npc What NpcDynamicBiography::findStatus() returned.
     */
    private function refusal(int $characterId, array $npc, ?string $playthroughId): ?string
    {
        [$enabled] = $this->config->getLocked(ConfigManager::BIOGRAPHY_DYNAMIC_ENABLED);
        $metadata = is_array($npc['metadata']) ? $npc['metadata'] : null;

        return match (true) {
            $enabled !== true => DynamicProfileRefused::DISABLED,
            !$npc['dynamic_profile'] => DynamicProfileRefused::NOT_DYNAMIC,
            $npc['locked'] => DynamicProfileRefused::LOCKED,
            $playthroughId === null => DynamicProfileRefused::NO_PLAYTHROUGH,
            !$npc['active'] => DynamicProfileRefused::INACTIVE,
            !$npc['has_actor'] => DynamicProfileRefused::NO_ACTOR,
            DynamicBiographyWorker::connectorId() === null => DynamicProfileRefused::NO_CONNECTOR,
            NpcDynamicBiography::selectionFor($metadata, $npc['profile_id'])['fields'] === [] => DynamicProfileRefused::NO_FIELDS,
            default => null,
        };
    }
}
