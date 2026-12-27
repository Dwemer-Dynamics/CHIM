<?php

/**
 * Turns one NPC's stored events and diary entries into the ordered items the sentiment engine evaluates.
 *
 * Phase 1 reads the NPC -> player direction only:
 * - a dialogue chain (rows sharing chain_id) with at least one line the NPC said to the player is one "chain"
 *   item: those lines are evaluated together, the chain's other lines are context only (as in the POC);
 * - a background thought (bgl.thought, NPC actor) or a written diary entry that names the player is a "reflection";
 * - a combat_start with the NPC as actor and the player as target is a "combat";
 * - an items_transferred between the NPC and the player that is a trade or moves gold is a "transfer" (no model).
 * Every spoken line the NPC took part in is also kept as a "line" for the combat context.
 *
 * A chain is only evaluated once it has settled: its last line was recorded at least SETTLE_SECONDS ago. The
 * first unsettled chain stops the list, so nothing after it is read out of order; the worker comes back later.
 */
declare(strict_types=1);

namespace Chim\Managers\SentimentManager;

use Chim\Lib\PlayerName;
use Chim\Managers\ContextManager\PhysicalFact;

final class SentimentSources
{
    public const SETTLE_SECONDS = 120;
    // Lines of one chain sent as context, newest kept.
    public const CHAIN_CONTEXT_LINES = 24;

    /**
     * @param int $characterId The NPC whose feelings are read.
     * @param string $npcName Its display name, used when a line carries none.
     * @param string $playerName The player's display name.
     * @param string $playerMatchName The player's name for the save (PlayerName::forSave()), or '' when unknown: then
     *     only the generic words ("the player") mark a reflection as being about the player, and are left as they are.
     */
    public function __construct(
        private readonly int $characterId,
        private readonly string $npcName,
        private readonly string $playerName,
        private readonly string $playerMatchName,
    ) {
    }

    /**
     * Returns the items in time order, each with its cursor, stopping before the first unsettled chain.
     *
     * @param list<array<string, mixed>> $events Rows of ContextEventDAO::findSentimentSources(), oldest first.
     * @param list<array<string, mixed>> $diaries Rows of RequestedDiaryDAO::findWrittenAfter(), oldest first.
     * @return list<array<string, mixed>>
     */
    public function items(array $events, array $diaries, int $now): array
    {
        $chains = [];
        $items = [];
        foreach ($events as $index => $row) {
            $kind = $this->kindOf($row);
            if ($kind === 'line') {
                $line = $this->line($row);
                if ($line === null) {
                    continue;
                }
                $chainKey = $row['chain_id'] ?? ('event:' . $row['id']);
                if (!isset($chains[$chainKey])) {
                    $chains[$chainKey] = count($items);
                    $items[] = ['kind' => 'chain', 'lines' => [], 'events' => []];
                }
                $item = &$items[$chains[$chainKey]];
                $item['lines'][] = $line;
                $item['events'][] = $row;
                unset($item);
                continue;
            }
            $item = match ($kind) {
                'thought' => $this->thought($row),
                'combat' => $this->combat($row),
                'transfer' => $this->transfer($row),
                default => null,
            };
            $items[] = $item ?? ['kind' => 'skip'];
            $items[array_key_last($items)]['events'] = [$row];
        }

        $ordered = [];
        foreach ($items as $item) {
            $last = $item['events'][array_key_last($item['events'])];
            if ($item['kind'] === 'chain') {
                $recordedAt = strtotime((string) $last['recorded_at']);
                if ($recordedAt !== false && $now - $recordedAt < self::SETTLE_SECONDS) {
                    // Everything from this chain's first line on waits for a later run.
                    $first = $item['events'][0];
                    $ordered[] = ['kind' => 'wait', 'gamets' => (int) $first['gamets'], 'gametm' => (int) $first['gametm'], 'order' => (int) $first['id']];
                    break;
                }
            }
            $ordered[] = $item + [
                'gamets' => (int) $last['gamets'],
                'gametm' => (int) $last['gametm'],
                'order' => (int) $last['id'],
                'cursor' => ['type' => 'event', 'id' => (int) $last['id'], 'gamets' => (int) $last['gamets'], 'gametm' => (int) $last['gametm']],
            ];
        }
        foreach ($diaries as $diary) {
            $ordered[] = [
                'kind' => $this->mentionsPlayer($diary['text']) ? 'reflection' : 'skip',
                'thought' => false,
                'text' => $this->named(trim($diary['text'])),
                'gamets' => $diary['gamets'],
                'gametm' => $diary['gametm'],
                'order' => $diary['id'],
                'id' => $diary['id'],
                'cursor' => ['type' => 'diary', 'id' => $diary['id'], 'gamets' => $diary['gamets'], 'gametm' => $diary['gametm']],
            ];
        }
        // Events and diaries merged on game time; at the same time an event comes first.
        usort($ordered, static fn (array $a, array $b): int => [$a['gamets'], $a['gametm'], isset($a['cursor']) && $a['cursor']['type'] === 'diary', $a['order']]
            <=> [$b['gamets'], $b['gametm'], isset($b['cursor']) && $b['cursor']['type'] === 'diary', $b['order']]);
        $result = [];
        foreach ($ordered as $item) {
            if ($item['kind'] === 'wait') {
                break;
            }
            unset($item['events'], $item['order']);
            $result[] = $item;
        }

        return $result;
    }

    /**
     * Returns the chain item's evaluation input: the NPC's lines to the player, combined, and the other lines.
     *
     * @param array<string, mixed> $item
     * @return array{text: string, history: list<array<string, mixed>>, mood: ?string, intensity: ?string, context: string}|null
     */
    public static function chainInput(array $item): ?array
    {
        $evaluated = array_values(array_filter($item['lines'], static fn (array $line): bool => $line['to_player'] && $line['by_npc']));
        if ($evaluated === []) {
            return null;
        }
        $history = [];
        foreach ($item['lines'] as $line) {
            if (!($line['to_player'] && $line['by_npc'])) {
                $history[] = ['speaker' => $line['speaker'], 'listener' => $line['listener'], 'text' => $line['text'], 'mood' => $line['mood']]
                    + (($line['voice'] ?? false) ? ['speech_recognition' => true] : []);
            }
        }
        $mood = null;
        $intensity = null;
        foreach ($evaluated as $line) {
            if ($line['mood'] !== null) {
                $mood = $line['mood'];
                $intensity = $line['intensity'];
            }
        }
        $contexts = array_values(array_unique(array_column($evaluated, 'context')));

        return [
            'text' => implode("\n", array_column($evaluated, 'text')),
            'history' => array_slice($history, -self::CHAIN_CONTEXT_LINES),
            'mood' => $mood,
            'intensity' => $intensity,
            'context' => implode(' ', $contexts),
        ];
    }

    /**
     * Tells which item a row becomes.
     *
     * @param array<string, mixed> $row
     */
    private function kindOf(array $row): string
    {
        return match ($row['event_type']) {
            'dialogue', 'menu_dialogue', 'bgl.conversation' => 'line',
            'bgl.thought' => 'thought',
            'npc.action' => match ($row['payload']['action'] ?? null) {
                'combat_start' => 'combat',
                PhysicalFact::ITEMS_TRANSFERRED => 'transfer',
                default => 'skip',
            },
            default => 'skip',
        };
    }

    /**
     * A spoken line with its sides, or null for an empty line or a menu topic token.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function line(array $row): ?array
    {
        $payload = $row['payload'];
        $text = trim((string) ($payload['text'] ?? ''));
        if ($text === '' || ($row['event_type'] === 'menu_dialogue' && preg_match('/\A[A-Z0-9_]+\z/', $text) === 1)) {
            return null;
        }
        $speaker = $this->side($row['characters_present'], 'speaker');
        $listener = $this->side($row['characters_present'], 'listener');
        $mood = trim((string) ($payload['mood'] ?? ''));
        $topic = trim((string) ($payload['topic'] ?? ''));

        return [
            'speaker' => $this->named(trim((string) ($payload['speaker_name'] ?? ''))) ?: $this->nameOf($speaker),
            'listener' => $this->named(trim((string) ($payload['listener_name'] ?? ''))) ?: $this->nameOf($listener),
            'text' => $this->named($text),
            'mood' => $mood === '' ? null : $mood,
            'intensity' => $mood !== '' && isset($payload['emotion_intensity']) ? (string) $payload['emotion_intensity'] : null,
            'by_npc' => $speaker === $this->characterId,
            'to_player' => $listener === 'player',
            'voice' => ($payload['input_mode'] ?? null) === 'voice',
            'context' => match ($row['event_type']) {
                'menu_dialogue' => 'Real in-game menu dialogue' . ($topic === '' ? '.' : ' (topic: ' . $topic . ').'),
                'bgl.conversation' => 'Real NPC-to-NPC conversation.',
                default => 'Real in-game dialogue.',
            },
            'gamets' => (int) $row['gamets'],
        ];
    }

    /**
     * A thought that names the player, else a skipped item.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function thought(array $row): ?array
    {
        $text = trim((string) ($row['payload']['text'] ?? ''));
        if ($text === '' || $this->side($row['characters_present'], 'actor') !== $this->characterId || !$this->mentionsPlayer($text)) {
            return null;
        }

        return ['kind' => 'reflection', 'thought' => true, 'text' => $this->named($text), 'id' => (int) $row['id']];
    }

    /**
     * A combat start by the NPC against the player, else null.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function combat(array $row): ?array
    {
        if ($this->side($row['characters_present'], 'actor') !== $this->characterId
            || $this->side($row['characters_present'], 'target') !== 'player') {
            return null;
        }

        return ['kind' => 'combat', 'id' => (int) $row['id']];
    }

    /**
     * A trade or gold transfer between the NPC and the player, else null.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function transfer(array $row): ?array
    {
        $actor = $this->side($row['characters_present'], 'actor');
        $target = $this->side($row['characters_present'], 'target');
        if (!(($actor === $this->characterId && $target === 'player') || ($actor === 'player' && $target === $this->characterId))) {
            return null;
        }
        $payload = $row['payload'];
        $gold = 0;
        foreach (is_array($payload['items'] ?? null) ? $payload['items'] : [] as $item) {
            if (is_array($item) && ($item['form_id'] ?? null) === PhysicalFact::GOLD_FORM_ID) {
                $gold += max(1, (int) ($item['count'] ?? 1));
            }
        }
        $trade = ($payload['trade'] ?? false) === true;
        if (!$trade && $gold === 0) {
            return null;
        }
        $giver = ($payload['direction'] ?? null) === PhysicalFact::TAKE ? $target : $actor;
        $from = $giver === 'player' ? $this->playerName : $this->npcName;
        $to = $giver === 'player' ? $this->npcName : $this->playerName;
        $evidence = $trade
            ? sprintf('Recorded items_transferred event #%d records a trade between %s and %s.', $row['id'], $this->npcName, $this->playerName)
            : sprintf('Recorded items_transferred event #%d records a transfer of %d Gold from %s to %s.', $row['id'], $gold, $from, $to);

        return ['kind' => 'transfer', 'id' => (int) $row['id'], 'evidence' => $evidence];
    }

    /**
     * The character ID of the only entry with a role, 'player' for the player, or null when none or several.
     *
     * @param list<array<string, mixed>> $present
     */
    private function side(array $present, string $role): int|string|null
    {
        $found = [];
        foreach ($present as $entry) {
            if (!is_array($entry) || ($entry['role'] ?? null) !== $role) {
                continue;
            }
            if (!empty($entry['player'])) {
                $found[] = 'player';
            } elseif (is_int($entry['character_id'] ?? null)) {
                $found[] = $entry['character_id'];
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * A display name for a side of a line.
     */
    private function nameOf(int|string|null $side): string
    {
        return match (true) {
            $side === 'player' => $this->playerName,
            $side === $this->characterId => $this->npcName,
            default => 'Someone',
        };
    }

    /**
     * Writes the player's name for the generic words, as CHIM does in prompts (PlayerName::substitute()).
     */
    private function named(string $text): string
    {
        return PlayerName::substituteWith($text, $this->playerMatchName);
    }

    /**
     * Tells whether a private text names the player: the generic words, the full name or its first word.
     */
    private function mentionsPlayer(string $text): bool
    {
        if (preg_match(PlayerName::GENERIC_WORDS, $text) === 1) {
            return true;
        }
        if ($this->playerMatchName === '') {
            return false;
        }
        $names = [$this->playerMatchName];
        $first = preg_split('/\s+/u', $this->playerMatchName)[0] ?? '';
        if (mb_strlen($first) >= 3 && $first !== $this->playerMatchName) {
            $names[] = $first;
        }
        foreach ($names as $name) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu', $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
