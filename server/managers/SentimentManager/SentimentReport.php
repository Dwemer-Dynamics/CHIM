<?php

/**
 * Replays one NPC's sentiment history step by step and renders the detailed HTML report.
 *
 * Used by tests/sentiments-recalculate.php and by the editor's report button. The replay starts from a given state
 * (normally where the pair's history starts) with the NPC's current settings, so with unchanged settings it ends
 * where the worker's snapshot is. With a cache-only evaluator it costs nothing and stops at the first answer the
 * cache does not hold; the rest is counted, not evaluated.
 */
declare(strict_types=1);

namespace Chim\Managers\SentimentManager;

use Chim\Core\Entities\System\Npc;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Workers\Sentiments\SentimentWorker;
use Closure;

final class SentimentReport
{
    public const STOP_LIMIT = 'limit';
    public const STOP_NOT_CACHED = 'not_cached';

    private const HOSTILE = ['Fear', 'Distrust', 'Resentment', 'Hate', 'Contempt', 'Jealousy'];

    /**
     * Replays the history of one NPC toward the player from $state.
     *
     * $maxEvaluations stops after that many evaluations, $maxRequests after that many model requests (null: no
     * limit). $onStep receives each timeline row with its item, as it happens. $atGamets is the game time "now" for
     * the fade section (normally the newest event of the save); null uses the last item read.
     *
     * @param array<string, mixed> $state
     * @param (Closure(array<string, mixed>, array<string, mixed>): void)|null $onStep
     * @return array{npc: string, id: int, player: string, vector: array<string, int>, labels: list<array<string, mixed>>, evaluations: int,
     *     timeline: list<array<string, mixed>>, state: array<string, mixed>, stopped: string|null, remaining: int, remaining_complete: bool, settings: array<string, mixed>,
     *     fade: array<string, mixed>|null}
     */
    public static function replay(
        string $playthroughId,
        int $characterId,
        SentimentEvaluator $evaluator,
        SentimentParameters $parameters,
        array $state,
        ?int $maxEvaluations = null,
        ?int $maxRequests = null,
        ?Closure $onStep = null,
        ?int $now = null,
        ?int $atGamets = null,
    ): array {
        $npcName = Npc::findByCharacterId($characterId)?->getCanonicalName() ?: "NPC #{$characterId}";
        $names = SentimentManager::playerNamesFor($playthroughId);
        $player = $names['display'];
        $sources = new SentimentSources($characterId, $npcName, $player, $names['match']);
        $engine = new SentimentEngine($evaluator, $parameters);
        $requests = $evaluator->requests;
        $timeline = [];
        $stopped = null;
        while ($stopped === null) {
            $input = SentimentWorker::inputsAfter($playthroughId, $characterId, $state['cursor']);
            $items = $sources->items($input['events'], $input['diaries'], $now ?? time());
            if ($items === []) {
                break;
            }
            foreach ($items as $item) {
                $evaluated = in_array($item['kind'], ['chain', 'reflection', 'combat'], true);
                if ($evaluated && (($maxEvaluations !== null && $engine->evaluations >= $maxEvaluations)
                    || ($maxRequests !== null && $evaluator->requests - $requests >= $maxRequests))) {
                    $stopped = self::STOP_LIMIT;
                    break;
                }
                $before = SentimentEngine::vectorAt($state, $item['gamets'], $parameters);
                $labelsBefore = SentimentEngine::labelsAt($state, $item['gamets'], $item['gametm'], $parameters);
                try {
                    $state = $engine->apply($state, $item, $npcName, $player);
                } catch (SentimentNotCached) {
                    $stopped = self::STOP_NOT_CACHED;
                    break;
                }
                if ($item['kind'] === 'skip') {
                    continue;
                }
                $after = SentimentEngine::vectorAt($state, $item['gamets'], $parameters);
                $labels = SentimentEngine::labelsAt($state, $item['gamets'], $item['gametm'], $parameters);
                $changes = [];
                foreach (SentimentClassifier::DIMENSIONS as $key) {
                    if ($after[$key] !== $before[$key]) {
                        $changes[$key] = $after[$key] - $before[$key];
                    }
                }
                $row = ['gamets' => (int) $item['gamets'], 'time' => self::gameTime((int) $item['gamets']), 'kind' => $item['kind'], 'text' => self::describe($item),
                    'changes' => $changes, 'before' => $before, 'after' => $after, 'labels' => $labels,
                    'labels_changed' => array_column($labels, 'displayName') !== array_column($labelsBefore, 'displayName')];
                $timeline[] = $row;
                if ($onStep !== null) {
                    $onStep($row, $item);
                }
            }
        }
        $remaining = $stopped === null ? ['evaluations' => 0, 'complete' => true] : SentimentRecalculation::countAfter($playthroughId, $characterId, $state['cursor']);
        $cursor = $state['cursor'];
        $at = max((int) $cursor['event']['gamets'], (int) $cursor['diary']['gamets']);

        return [
            'npc' => $npcName,
            'id' => $characterId,
            'player' => $player,
            'vector' => SentimentEngine::vectorAt($state, $at, $parameters),
            'labels' => SentimentEngine::labelsAt($state, $at, 0, $parameters),
            'evaluations' => (int) $state['interactions'],
            'timeline' => $timeline,
            'state' => $state,
            'stopped' => $stopped,
            'remaining' => $remaining['evaluations'],
            'remaining_complete' => $remaining['complete'],
            'settings' => $parameters->summary(),
            // Shown only for a replay that reached the end: stopped early, "now" would mix in feelings not learned yet.
            'fade' => $stopped === null ? self::fade($state, max($at, $atGamets ?? $at), $parameters) : null,
        ];
    }

    /**
     * Renders replays as one self-contained HTML page; every text is escaped.
     *
     * @param list<array<string, mixed>> $entries Results of replay(), each optionally with 'written'.
     * @param list<string> $notes Plain-text lines shown under the title.
     */
    public static function html(array $entries, string $player, array $notes, bool $showStrength = false): string
    {
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $e('Sentiment Report: ' . implode(', ', array_column($entries, 'npc')) . ' → ' . $player) . '</title><style>'
            . 'body{font:14px/1.45 system-ui,sans-serif;margin:24px;color:#222;background:#fafafa}h1{font-size:22px}h2{font-size:18px;margin-top:32px}'
            . '.chip{display:inline-block;border:1px solid #c80;border-radius:10px;padding:1px 8px;margin:2px;color:#840}'
            . 'table{border-collapse:collapse;width:100%;background:#fff}td,th{border:1px solid #ddd;padding:4px 6px;vertical-align:top;text-align:left}'
            . '.bar{display:inline-block;height:8px;background:#3a3;vertical-align:middle}.bar.h{background:#c33}.n{white-space:nowrap}'
            . '.track{position:relative;display:block;height:10px}.track .bar{position:absolute;left:0;top:1px}.bar.was{background:transparent;border:1px dashed #3a3;height:6px}'
            . '.bar.h.was{border-color:#c33}.up{color:#286b28}.down{color:#a22}'
            . '.warn{background:#fff3cd;border:1px solid #e0c36a;padding:8px 10px}'
            . '</style></head><body><h1>' . $e('Sentiment Report: Feelings Toward ' . $player) . '</h1>';
        foreach ($notes as $note) {
            $html .= '<p>' . $e($note) . '</p>';
        }
        foreach ($entries as $entry) {
            $html .= '<h2>' . $e("{$entry['npc']} (#{$entry['id']}) → {$player}") . '</h2>';
            if (($entry['settings'] ?? []) !== []) {
                $html .= '<p>' . $e('Settings: ' . implode(', ', array_map(static fn (string $key, mixed $value): string => str_replace('_', ' ', $key) . ' ' . $value,
                    array_keys($entry['settings']), $entry['settings']))) . '</p>';
            }
            if (($entry['stopped'] ?? null) !== null) {
                $rest = ($entry['remaining_complete'] ? '' : 'at least ') . $entry['remaining'] . ($entry['remaining'] === 1 && $entry['remaining_complete'] ? ' evaluation follows' : ' evaluations follow');
                $html .= '<p class="warn">' . $e($entry['stopped'] === self::STOP_NOT_CACHED
                    ? "The report stops here: the next answer is not in the cache yet ({$rest}). The worker has not reached them, or they were evaluated with another model. The feelings below are those up to this point."
                    : "The report stops at its limit; {$rest}. The feelings below are those up to this point.") . '</p>';
            }
            $chips = static fn (array $labels): string => $labels === [] ? 'No sentiment label.' : implode('', array_map(
                static fn (array $label): string => '<span class="chip">' . $e(($label['displayName'] ?? $label['type']) . ($showStrength && isset($label['strength']) ? ' ' . $label['strength'] : '')) . '</span>',
                $labels
            ));
            $fade = $entry['fade'] ?? null;
            $labels = $fade === null ? $entry['labels'] : $fade['now']['labels'];
            $html .= '<p>' . ($labels === [] ? 'No sentiment label yet.' : $chips($labels))
                . ' Evaluations: ' . (int) $entry['evaluations'] . (($entry['written'] ?? null) !== null ? '. Write: ' . $e((string) $entry['written']) : '') . '</p>';
            $bar = static fn (string $key, int $value, string $extra = ''): string => '<span class="bar' . (in_array($key, self::HOSTILE, true) ? ' h' : '') . $extra
                . '" style="width:' . max(0, min(100, $value)) . '%"></span>';
            if ($fade === null) {
                $html .= '<table>';
                foreach ($entry['vector'] as $key => $value) {
                    $value = max(0, min(100, (int) $value));
                    $html .= '<tr><td class="n">' . $e((string) $key) . '</td><td class="n">' . $value . '</td><td style="width:70%">' . $bar((string) $key, $value) . '</td></tr>';
                }
            } else {
                // Like the POC's final sentiments: the feelings at the last evaluation (the player was present) beside
                // the feelings now, after fading for the time apart.
                $html .= '<h3>Fading Since The Last Interaction</h3><p>' . $e(sprintf(
                    'Last interaction with %s present: %s. Now: %s, %s later. %s',
                    $player, $fade['last']['time'], $fade['now']['time'], $fade['elapsed'],
                    $fade['fade_days'] <= 0 ? 'Fade Time is off, so the feelings do not fade.'
                        : sprintf('With a Fade Time of %s game days the feelings have faded %d%% of the way to zero.', $fade['fade_days'], $fade['faded_percent'])
                )) . '</p>';
                $lastNames = array_column($fade['last']['labels'], 'displayName');
                $html .= array_column($fade['now']['labels'], 'displayName') === $lastNames
                    ? '<p>Labels unchanged by the fade.</p>'
                    : '<p>Labels at the last interaction: ' . $chips($fade['last']['labels']) . '<br>Labels now: ' . $chips($fade['now']['labels']) . '</p>';
                $html .= '<table><tr><th>Feeling</th><th>At Last Interaction</th><th>Now</th><th>Faded</th><th style="width:55%">Now (Outline: Last Interaction)</th></tr>';
                foreach ($fade['now']['vector'] as $key => $value) {
                    $then = max(0, min(100, (int) $fade['last']['vector'][$key]));
                    $value = max(0, min(100, (int) $value));
                    $html .= '<tr><td class="n">' . $e((string) $key) . '</td><td class="n">' . $then . '</td><td class="n">' . $value . '</td><td class="n'
                        . ($value < $then ? ' down">' . ($value - $then) : '">—') . '</td><td><span class="track">' . ($value < $then ? $bar((string) $key, $then, ' was') : '') . $bar((string) $key, $value, ' now') . '</span></td></tr>';
                }
            }
            $html .= '</table><h3>Timeline</h3>';
            if ($entry['timeline'] === []) {
                $html .= '<p>Nothing evaluated.</p>';
                continue;
            }
            $html .= '<table><tr><th>Game Time</th><th>Source</th><th>What Happened</th><th>Changes</th><th>Labels</th></tr>';
            foreach ($entry['timeline'] as $row) {
                $changes = implode('<br>', array_map(static fn (string $key, int $change): string => '<span class="' . ($change > 0 ? 'up' : 'down') . '">'
                    . $e(sprintf('%s %+d', $key, $change)) . '</span>', array_keys($row['changes']), $row['changes']));
                $html .= '<tr><td class="n">' . $e($row['time']) . '</td><td>' . $e($row['kind']) . '</td><td>' . $e($row['text']) . '</td><td class="n">'
                    . ($changes === '' ? '—' : $changes) . '</td><td>' . ($row['labels_changed'] ? $e(self::labelText($row['labels'], $showStrength)) : '') . '</td></tr>';
            }
            $html .= '</table>';
        }

        return $html . '</body></html>';
    }

    /**
     * How the feelings faded since the last evaluation: the vector and labels at that evaluation (the player was
     * present) and at $gamets, the game time between them and how much of the Fade Time it used.
     * Null when the state was never evaluated.
     *
     * @param array<string, mixed> $state
     * @return array{last: array{gamets: int, time: string, vector: array<string, int>, labels: list<array<string, mixed>>},
     *     now: array{gamets: int, time: string, vector: array<string, int>, labels: list<array<string, mixed>>},
     *     elapsed_gamets: int, elapsed: string, faded_percent: int, fade_days: float}|null
     */
    public static function fade(array $state, int $gamets, SentimentParameters $parameters): ?array
    {
        $anchor = $state['anchor'] ?? null;
        if (!is_array($anchor)) {
            return null;
        }
        $last = (int) $anchor['gamets'];
        $gamets = max($gamets, $last);
        $elapsed = $gamets - $last;
        $point = static fn (int $at): array => ['gamets' => $at, 'time' => self::gameTime($at),
            'vector' => SentimentEngine::vectorAt($state, $at, $parameters), 'labels' => SentimentEngine::labelsAt($state, $at, 0, $parameters)];

        return [
            'last' => $point($last),
            'now' => $point($gamets),
            'elapsed_gamets' => $elapsed,
            'elapsed' => self::duration($elapsed),
            'faded_percent' => $parameters->fadeGamets <= 0 ? 0 : (int) min(100, round($elapsed * 100 / $parameters->fadeGamets)),
            'fade_days' => round($parameters->fadeDays(), 2),
        ];
    }

    /** A game time span in days and hours. */
    public static function duration(int $gamets): string
    {
        $hours = (int) round(max(0, $gamets) * 24 / WorldManager::GAMETS_PER_DAY);
        [$days, $hours] = [intdiv($hours, 24), $hours % 24];
        $parts = [];
        if ($days > 0) {
            $parts[] = $days . ($days === 1 ? ' day' : ' days');
        }
        if ($hours > 0 || $parts === []) {
            $parts[] = $hours . ($hours === 1 ? ' hour' : ' hours');
        }

        return implode(' ', $parts);
    }

    /** In-game day and time of a gamets. */
    public static function gameTime(int $gamets): string
    {
        $day = intdiv($gamets, WorldManager::GAMETS_PER_DAY);
        $minutes = intdiv(($gamets % WorldManager::GAMETS_PER_DAY) * 1440, WorldManager::GAMETS_PER_DAY);

        return sprintf('day %d %02d:%02d', $day, intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * Label names, with their strengths when asked.
     *
     * @param list<array<string, mixed>> $labels
     */
    public static function labelText(array $labels, bool $strength): string
    {
        if ($labels === []) {
            return 'none';
        }

        return implode(', ', array_map(static fn (array $label): string => ($label['displayName'] ?? $label['type'])
            . ($strength && isset($label['strength']) ? ' (' . $label['strength'] . ')' : ''), $labels));
    }

    /**
     * What an item is about, in one line.
     *
     * @param array<string, mixed> $item
     */
    public static function describe(array $item): string
    {
        return match ($item['kind']) {
            'chain' => implode(' / ', array_map(static fn (array $line): string => $line['speaker'] . ': ' . self::excerpt($line['text'], 120), $item['lines'])),
            'reflection' => ($item['thought'] ? 'Thought: ' : 'Diary: ') . self::excerpt($item['text'], 240),
            'combat' => 'Combat start against the player (event #' . $item['id'] . ')',
            'transfer' => (string) $item['evidence'],
            default => '',
        };
    }

    /** One line of text, clipped. */
    private static function excerpt(string $text, int $length): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1) . '…' : $text;
    }
}
