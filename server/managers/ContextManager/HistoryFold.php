<?php

/**
 * Keeps repeated small events and back-to-back lines from filling an NPC's history.
 *
 * The history is folded when a prompt is built; stored events are never merged or changed, so memories,
 * diaries, rollback and the history editor still see every row. fold() works on history lines in
 * game-time order and does four things, in this order:
 *
 * - A start that is ended soon after by the same actor drops out with its end: sitting down and getting up
 *   from the same furniture, or drawing and sheathing a weapon, within PAIR_MAX_HOURS and PAIR_WINDOW lines.
 * - Back-to-back actions of one actor become one line: skill milestones of one skill ("Reece's Lockpicking
 *   skill rises from 20 to 100."), items eaten, gathered or picked up ("Reece gathers Frost Mirriam x2,
 *   Nirnroot."), and the same action written the same way ("Reece turns a puzzle pillar (6 times).").
 * - Back-to-back spoken lines of one speaker to the same listener within DIALOGUE_GAP_MINUTES become one line.
 * - A background line repeated word for word by the same speaker keeps only its newest copy.
 *
 * A folded line keeps the ids and the game time of its first line, so time headers and the cached prompt
 * prefix stay stable while the history grows.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Managers\WorldManager\WorldManager;

final class HistoryFold
{
    // The history line key that holds what an action line is folded from; fold() removes it.
    public const LINE_KEY = 'fold';
    // What each further event of a folded run costs toward the token budget: it adds a count or a name, not a line.
    public const FOLDED_MEMBER_TOKENS = 6;
    // Actions folded as a list of items with counts, and the verb of their line.
    private const ITEM_ACTIONS = ['consume_item' => 'consumes', 'harvest' => 'gathers', 'pick_up_item' => 'picks up'];
    // Ends that drop out together with the start before them, and the payload field both must share (furniture only).
    private const PAIR_ENDS = ['leave_furniture' => 'use_furniture', 'sheathe_weapon' => 'draw_weapon'];
    private const PAIR_MATCH_FIELDS = ['use_furniture' => 'furniture_rid', 'leave_furniture' => 'furniture_rid'];
    private const PAIR_MAX_HOURS = 1;
    private const PAIR_WINDOW = 8;
    // Most items one folded line names; a longer run starts another line.
    private const MAX_ITEMS = 8;
    private const DIALOGUE_GAP_MINUTES = 10;

    /**
     * Returns what an action event is folded from, or null for any other event.
     *
     * @return array{run: string, action: string, actor: string, actor_key: string, text: string, item?: string, count?: int, skill?: string, level?: int, match?: string}|null
     */
    public static function lineData(ContextEvent $event, ?string $actorName, string $text): ?array
    {
        $payload = $event->getPayload();
        $action = $payload['action'] ?? null;
        $actorKey = self::actorKey($event);
        if (!self::isAction($event) || !is_string($action) || $action === '' || $actorKey === null || $text === '') {
            return null;
        }
        $data = ['run' => self::runKey($event) ?? '', 'action' => $action, 'actor' => $actorName ?? '', 'actor_key' => $actorKey, 'text' => $text];
        if (isset(self::ITEM_ACTIONS[$action]) && is_string($payload['item_name'] ?? null) && $payload['item_name'] !== '') {
            $data['item'] = $payload['item_name'];
            $data['count'] = is_int($payload['count'] ?? null) && $payload['count'] > 0 ? $payload['count'] : 1;
        }
        if ($action === 'skill_increase' && is_string($payload['skill'] ?? null) && is_int($payload['level'] ?? null)) {
            $data['skill'] = $payload['skill'];
            $data['level'] = $payload['level'];
        }
        if (isset(self::PAIR_MATCH_FIELDS[$action])) {
            $field = self::PAIR_MATCH_FIELDS[$action];
            $data['match'] = is_string($payload[$field] ?? null) ? $payload[$field] : '';
        }

        return $data;
    }

    /**
     * Returns the key a run of this event shares with the events it folds with, or null when it folds with none.
     *
     * Selection counts a run once toward max_events by this key, so it must match what fold() joins.
     */
    public static function runKey(ContextEvent $event): ?string
    {
        $payload = $event->getPayload();
        $action = $payload['action'] ?? null;
        $actorKey = self::actorKey($event);
        if (!self::isAction($event) || !is_string($action) || $actorKey === null || isset(self::PAIR_ENDS[$action])
            || in_array($action, self::PAIR_ENDS, true)) {
            return null;
        }
        $base = $event->getEventType() . '|' . $actorKey . '|' . $action;
        if (isset(self::ITEM_ACTIONS[$action])) {
            return $base;
        }
        if ($action === 'skill_increase') {
            return $base . '|' . (is_string($payload['skill'] ?? null) ? $payload['skill'] : '');
        }
        $text = is_string($payload['text'] ?? null) ? trim($payload['text']) : '';

        return $text === '' ? null : $base . '|' . $text;
    }

    /**
     * Folds history lines in game-time order and removes their LINE_KEY.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    public static function fold(array $lines): array
    {
        return self::withoutRepeatedBarks(self::joinSpeech(self::joinRuns(self::withoutPairs($lines))));
    }

    /**
     * Drops each start that its own end follows closely, together with that end.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private static function withoutPairs(array $lines): array
    {
        $kept = [];
        foreach ($lines as $line) {
            $data = $line[self::LINE_KEY] ?? null;
            $startAction = is_array($data) ? (self::PAIR_ENDS[$data['action']] ?? null) : null;
            if ($startAction !== null) {
                // The newest open start of the same actor (and furniture) within the window ends here.
                for ($index = count($kept) - 1; $index >= max(0, count($kept) - self::PAIR_WINDOW); $index--) {
                    $open = $kept[$index][self::LINE_KEY] ?? null;
                    if (is_array($open) && $open['action'] === $startAction && $open['actor_key'] === $data['actor_key']
                        && ($open['match'] ?? null) === ($data['match'] ?? null)
                        && (int) $line['gamets'] - (int) $kept[$index]['gamets'] <= self::PAIR_MAX_HOURS * WorldManager::GAMETS_PER_HOUR) {
                        array_splice($kept, $index, 1);
                        continue 2;
                    }
                }
            }
            $kept[] = $line;
        }

        return $kept;
    }

    /**
     * Joins back-to-back action lines of one run, and removes LINE_KEY from every line.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private static function joinRuns(array $lines): array
    {
        $joined = [];
        $run = null;
        foreach ($lines as $line) {
            $data = $line[self::LINE_KEY] ?? null;
            unset($line[self::LINE_KEY]);
            $key = is_array($data) ? $data['run'] : '';
            if ($key === '' || $run === null || $run['key'] !== $key || (isset($data['item']) && !isset($run['items'][$data['item']]) && count($run['items']) >= self::MAX_ITEMS)) {
                $joined[] = $line;
                $run = $key === '' ? null : ['key' => $key, 'first' => $data, 'last' => $data, 'times' => 1, 'items' => isset($data['item']) ? [$data['item'] => $data['count']] : []];
                continue;
            }
            $run['last'] = $data;
            $run['times']++;
            if (isset($data['item'])) {
                $run['items'][$data['item']] = ($run['items'][$data['item']] ?? 0) + $data['count'];
            }
            $joined[count($joined) - 1]['text'] = self::runText($run);
        }

        return $joined;
    }

    /**
     * Writes the line of a run of two or more actions.
     *
     * @param array{first: array<string, mixed>, last: array<string, mixed>, times: int, items: array<string, int>} $run
     */
    private static function runText(array $run): string
    {
        $first = $run['first'];
        $actor = $first['actor'] !== '' ? $first['actor'] : 'Someone';
        if ($run['items'] !== []) {
            $items = [];
            foreach ($run['items'] as $name => $count) {
                $items[] = $count > 1 ? "{$name} x{$count}" : $name;
            }

            return "{$actor} " . self::ITEM_ACTIONS[$first['action']] . ' ' . implode(', ', $items) . '.';
        }
        if (isset($first['skill'], $first['level'], $run['last']['level'])) {
            return "{$actor}'s {$first['skill']} skill rises from {$first['level']} to {$run['last']['level']}.";
        }

        return rtrim($first['text'], '.') . " ({$run['times']} times).";
    }

    /**
     * Joins back-to-back spoken lines of one speaker to the same listener said close together.
     *
     * Only lines of the same type, conversation and scene line are joined, so a takeover or a reply stays apart;
     * the joined line keeps the first line's ids, time and reply fields.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private static function joinSpeech(array $lines): array
    {
        $joined = [];
        foreach ($lines as $line) {
            $last = $joined === [] ? null : $joined[count($joined) - 1];
            if ($last !== null && in_array($line['event_type'] ?? null, ContextManager::SPOKEN_EVENT_TYPES, true)
                && ($line['event_type'] ?? null) === ($last['event_type'] ?? null)
                && is_string($line['speaker'] ?? null) && ($line['speaker'] ?? null) === ($last['speaker'] ?? null)
                && ($line['listener'] ?? null) === ($last['listener'] ?? null)
                && ($line['own'] ?? false) === ($last['own'] ?? false)
                && ($line[ContextManager::CONVERSATION_ID] ?? null) === ($last[ContextManager::CONVERSATION_ID] ?? null)
                && ($line['scene_line'] ?? null) === ($last['scene_line'] ?? null)
                && ($line['text'] ?? '') !== '' && ($last['text'] ?? '') !== ''
                && (int) $line['gamets'] - (int) $last['gamets'] <= self::DIALOGUE_GAP_MINUTES * WorldManager::GAMETS_PER_HOUR / 60) {
                $joined[count($joined) - 1]['text'] = $last['text'] . ' ' . $line['text'];
                continue;
            }
            $joined[] = $line;
        }

        return $joined;
    }

    /**
     * Keeps only the newest copy of a background line one speaker said word for word more than once.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private static function withoutRepeatedBarks(array $lines): array
    {
        $seen = [];
        $kept = [];
        foreach (array_reverse($lines) as $line) {
            if (($line['event_type'] ?? null) === ContextEventType::AmbientDialogue->value && ($line['text'] ?? '') !== '') {
                $key = ($line['speaker'] ?? '') . "\n" . mb_strtolower(trim((string) $line['text']), 'UTF-8');
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }
            $kept[] = $line;
        }

        return array_reverse($kept);
    }

    /** True for the player's and NPCs' action events, the only ones whose runs fold. */
    private static function isAction(ContextEvent $event): bool
    {
        return in_array($event->getEventType(), [ContextEventType::PlayerAction->value, ContextEventType::NpcAction->value], true);
    }

    /** The actor of an action as a stable key: the player, a character id, or null when it has none. */
    private static function actorKey(ContextEvent $event): ?string
    {
        foreach ($event->getCharactersPresent() as $entry) {
            if (($entry['role'] ?? null) !== 'actor') {
                continue;
            }
            if (isset($entry['player'])) {
                return 'player';
            }
            if (is_int($entry['character_id'] ?? null)) {
                return 'npc:' . $entry['character_id'];
            }
        }

        return null;
    }
}
