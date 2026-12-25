<?php

/**
 * Tells plugins and game mods about core's own happenings: memories stored, diary entries written,
 * NPC plans that ended, NPC records saved (npc.saved, plugins only) and Background Life events stored
 * (bgl.event.recorded, plugins only).
 *
 * Each happening is one deferred hook for the plugins that declared it, and, when at least one enabled plugin
 * listed its name in the manifest's "game_events", one plugin.core_event push: the game sends a fixed mod event
 * (GAME_EVENTS) to Papyrus once, with a JSON object of at most 4 KiB as strArg and the NPC as sender. Callers
 * publish only after the happening is committed. Nothing here ever fails the caller.
 *
 * The same happenings feed NPC script triggers (memory, diary, script_finished): while a trigger of the
 * kind is active (NpcScriptTriggers::listening(), a file check), each is queued for the npc-plan worker's trigger pass,
 * which starts the scripts. With no such trigger and no plugin listening, nothing is read or written.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Dao\MemoryDAO;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Lib\Logger;
use Chim\Managers\NpcPlanManager\NpcScriptTriggers;
use Chim\Managers\PluginManager\Api\DeferredEvent;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\DiaryPublishedEvent;
use Chim\Managers\PluginManager\Api\Payload\GameEventRecordedEvent;
use Chim\Managers\PluginManager\Api\Payload\MemoryRecordedEvent;
use Chim\Managers\PluginManager\Api\Payload\NpcPlanFinishedEvent;
use Chim\Managers\PluginManager\Api\Payload\NpcSavedEvent;
use Throwable;

final class CoreEvents
{
    // The mod event of each "game_events" name; ManifestReader accepts exactly these names.
    public const GAME_EVENTS = [
        'memory' => 'CHIM_MemoryAdded',
        'diary' => 'CHIM_DiaryWritten',
        'plan' => 'CHIM_PlanFinished',
    ];
    // The game's limit on a mod event's strArg.
    public const MAX_JSON_BYTES = 4096;
    // The most memories one memory.recorded event lists, and the most CHIM_MemoryAdded lists (numArg is the full count).
    private const MAX_MEMORIES = 50;
    private const MAX_GAME_MEMORIES = 5;

    // The plugin whose core() write is running now (writtenBy()); npc.saved is not sent back to it.
    private static ?string $writer = null;

    /**
     * Runs a core write a plugin asked for, so the npc.saved it causes skips that plugin and cannot loop.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function writtenBy(string $pluginId, callable $work): mixed
    {
        $previous = self::$writer;
        self::$writer = $pluginId;
        try {
            return $work();
        } finally {
            self::$writer = $previous;
        }
    }

    /**
     * Tells whether a plugin declared the hook or listed the game event, so callers can skip reading what they would send.
     */
    public static function heard(string $hook, string $gameEvent): bool
    {
        try {
            $host = PluginHost::shared();

            return $host->isUsed($hook) || $host->gameEventListeners($gameEvent) !== [];
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', "Could not check who hears {$hook}: " . $exception->getMessage());

            return false;
        }
    }

    /**
     * Queues the hook for the plugins that declared it, then announces the happening to the game when a plugin opted in.
     *
     * $json is the mod event's strArg object. When it encodes to more than MAX_JSON_BYTES, every "text" in it is cut
     * until it fits, and it is dropped from the push when it still does not. $pushDelaySeconds above 0 leaves the push
     * to the plugin-events worker, for callers on the dialogue path.
     *
     * @param array<string, mixed> $json
     */
    public static function publish(
        string $hook,
        DeferredEvent $event,
        string $gameEvent,
        string $playthroughId,
        array $json,
        ?int $characterId,
        float $num = 0.0,
        int $pushDelaySeconds = 0,
    ): void
    {
        try {
            $host = PluginHost::shared();
            $host->defer($hook, $event);
            $listeners = $host->gameEventListeners($gameEvent);
            if ($listeners === []) {
                return;
            }
            $encoded = self::fitted($json);
            if ($encoded === null) {
                Logger::log(Logger::WARN, 'Plugins', "Core event {$gameEvent} was not announced: its JSON is over " . self::MAX_JSON_BYTES . ' bytes.');
                return;
            }
            (new GameBridge())->coreEvent(self::GAME_EVENTS[$gameEvent], $playthroughId, $encoded, $num, $characterId, $listeners, $pushDelaySeconds);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', "Could not publish {$hook}: " . $exception->getMessage());
        }
    }

    /**
     * Publishes memory.recorded and CHIM_MemoryAdded for batches a memory worker just committed.
     *
     * The stored rows are read back only when someone listens, so the workers keep their own write paths. $script names
     * the running NPC script whose remember node stored them, so a memory trigger does not hear its own script.
     *
     * @param list<string> $sourceKeys
     */
    public static function memoriesStored(string $playthroughId, string $source, array $sourceKeys, ?string $script = null): void
    {
        $heard = self::heard(Hooks::MEMORY_RECORDED, 'memory');
        $triggered = NpcScriptTriggers::listening('memory');
        if (!$heard && !$triggered) {
            return;
        }
        try {
            $rows = MemoryDAO::findStoredBatches($playthroughId, $source, $sourceKeys, MemoryRecordedEvent::MAX_TEXT_CHARACTERS, self::MAX_MEMORIES);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', 'Could not read the stored memories for memory.recorded: ' . $exception->getMessage());
            return;
        }
        if ($rows === []) {
            return;
        }
        $memories = array_map(static fn (array $row): array => array_diff_key($row, ['gamets' => true, 'source_key' => true]), $rows);
        if ($triggered) {
            NpcScriptTriggers::happened($playthroughId, 'memory', array_map(static fn (array $memory): array => [
                'character_id' => $memory['owner_character_id'] ?? ($memory['character_ids'][0] ?? null), 'character_ids' => $memory['character_ids'],
                'type' => $memory['type'], 'text' => $memory['text'], 'source' => $source,
            ] + ($script === null ? [] : ['script' => $script]), $memories));
        }
        if (!$heard) {
            return;
        }
        $event = new MemoryRecordedEvent($playthroughId, $source, implode(',', $sourceKeys), max(array_column($rows, 'gamets')), $memories);
        $owner = $memories[0]['owner_character_id'] ?? ($memories[0]['character_ids'][0] ?? null);
        self::publish(Hooks::MEMORY_RECORDED, $event, 'memory', $playthroughId, [
            'source' => $source,
            'gamets' => $event->gamets,
            'memories' => array_map(static fn (array $memory): array => [
                'id' => $memory['id'], 'character_id' => $memory['owner_character_id'], 'type' => $memory['type'], 'text' => $memory['text'],
            ], array_slice($memories, 0, self::MAX_GAME_MEMORIES)),
        ], $owner, (float) count($memories));
    }

    /**
     * Publishes diary.published and CHIM_DiaryWritten for one stored entry.
     *
     * @param array{id: int, gamets: int, text: string} $entry The stored entry, as the diary stores return it.
     * @param int|null $characterId The NPC that wrote it; null for the player's diary.
     */
    public static function diaryWritten(string $playthroughId, string $source, array $entry, ?int $characterId): void
    {
        if (NpcScriptTriggers::listening('diary')) {
            NpcScriptTriggers::happened($playthroughId, 'diary', [['character_id' => $characterId, 'source' => $source, 'text' => (string) $entry['text']]]);
        }
        if (!self::heard(Hooks::DIARY_PUBLISHED, 'diary')) {
            return;
        }
        $event = new DiaryPublishedEvent($playthroughId, $source, (int) $entry['id'], $characterId, (int) $entry['gamets'],
            mb_substr((string) $entry['text'], 0, DiaryPublishedEvent::MAX_TEXT_CHARACTERS));
        self::publish(Hooks::DIARY_PUBLISHED, $event, 'diary', $playthroughId, [
            'source' => $source, 'entry_id' => $event->entryId, 'character_id' => $characterId, 'gamets' => $event->gamets, 'text' => $event->text,
        ], $characterId);
    }

    /**
     * Publishes npc.plan.finished and CHIM_PlanFinished for one NPC plan or script that ended.
     *
     * @param array{playthrough_id: string, plan_id: string, kind?: string, name?: string|null, character_id: int|null, status: string, reason?: string|null, origin: string} $plan
     *     The stored row, with its final status and reason.
     */
    public static function planFinished(array $plan): void
    {
        if (($plan['kind'] ?? null) === NpcPlanFinishedEvent::SCRIPT && NpcScriptTriggers::listening('script_finished')) {
            NpcScriptTriggers::happened((string) $plan['playthrough_id'], 'script_finished', [[
                'script_id' => (string) $plan['plan_id'], 'script' => (string) ($plan['name'] ?? ''), 'status' => (string) $plan['status'], 'reason' => $plan['reason'] ?? null,
            ]]);
        }
        if (!self::heard(Hooks::NPC_PLAN_FINISHED, 'plan')) {
            return;
        }
        $event = new NpcPlanFinishedEvent((string) $plan['playthrough_id'], (string) $plan['plan_id'], (string) ($plan['kind'] ?? NpcPlanFinishedEvent::PLAN),
            $plan['character_id'] === null ? null : (int) $plan['character_id'], (string) $plan['status'], $plan['reason'] ?? null, (string) $plan['origin']);
        self::publish(Hooks::NPC_PLAN_FINISHED, $event, 'plan', $event->playthroughId, [
            'plan_id' => $event->planId, 'kind' => $event->kind, 'status' => $event->status, 'reason' => $event->reason, 'origin' => $event->origin,
        ], $event->characterId, $event->status === 'completed' ? 1.0 : 0.0);
    }

    /**
     * Tells whether an enabled plugin declared the hook, so callers can skip reading what they would send.
     */
    public static function listening(string $hook): bool
    {
        try {
            return PluginHost::shared()->isUsed($hook);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', "Could not check who hears {$hook}: " . $exception->getMessage());

            return false;
        }
    }

    /**
     * Queues npc.saved when an NPC save (EntityEditor::update()) changed one or more of the columns it was sent.
     *
     * $before and $after are the NPC record as the editor reads it; $sent the column names the save was given. Only
     * plugins hear it; there is no game event.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param list<string> $sent
     */
    public static function npcSaved(array $before, array $after, array $sent): void
    {
        // The voice filter preset is written to voicefilter.
        if (in_array('voice_filter_preset', $sent, true)) {
            $sent[] = 'voicefilter';
        }
        // metadata_revision and expected_* only guard the save; they are not NPC fields.
        $fields = array_values(array_filter(array_unique($sent), static fn (string $field): bool => $field !== 'metadata_revision'
            && !str_starts_with($field, 'expected_') && array_key_exists($field, $after) && ($before[$field] ?? null) !== $after[$field]));
        if ($fields === [] || !is_int($after['character_id'] ?? null)) {
            return;
        }
        sort($fields);
        try {
            PluginHost::shared()->defer(
                Hooks::NPC_SAVED,
                new NpcSavedEvent($after['character_id'], (string) ($after['canonical_name'] ?? ''), $fields),
                exceptId: self::$writer
            );
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', 'Could not publish ' . Hooks::NPC_SAVED . ': ' . $exception->getMessage());
        }
    }

    /**
     * Queues bgl.event.recorded for a context event Background Life just stored (bgl.thought, bgl.diary,
     * bgl.conversation, bgl.travel or bgl.trade). Callers store these themselves, so game.event.recorded never sees
     * them. Only plugins hear it; there is no game event.
     */
    public static function bglRecorded(ContextEvent $event): void
    {
        try {
            $host = PluginHost::shared();
            if (!$host->isUsed(Hooks::BGL_EVENT_RECORDED)) {
                return;
            }
            $host->defer(Hooks::BGL_EVENT_RECORDED, new GameEventRecordedEvent(
                (int) $event->getId(),
                $event->getPlaythroughId(),
                $event->getEventType(),
                $event->getGamets(),
                array_values($event->getCharactersPresent()),
                $event->getLocationId(),
                $event->getPayload()
            ));
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', 'Could not publish ' . Hooks::BGL_EVENT_RECORDED . ': ' . $exception->getMessage());
        }
    }

    /**
     * Encodes the strArg object, cutting its "text" values to fewer characters until it fits; null when it never does.
     *
     * @param array<string, mixed> $json
     */
    private static function fitted(array $json): ?string
    {
        foreach ([null, 500, 200, 0] as $limit) {
            $cut = $limit === null ? $json : self::cutTexts($json, $limit);
            $encoded = json_encode((object) $cut, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (strlen($encoded) <= self::MAX_JSON_BYTES) {
                return $encoded;
            }
        }

        return null;
    }

    /**
     * Returns $value with every "text" string, at any depth, cut to $limit characters.
     *
     * @param array<mixed> $value
     * @return array<mixed>
     */
    private static function cutTexts(array $value, int $limit): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::cutTexts($item, $limit);
            } elseif ($key === 'text' && is_string($item)) {
                $value[$key] = mb_substr($item, 0, $limit);
            }
        }

        return $value;
    }
}
