<?php

/**
 * Advances the sentiment state of one directed pair item by item, as the proof of concept's replay did.
 *
 * The state is a plain array stored in the snapshot (version 1):
 * - anchor: the vector right after the pair's last evaluation and its gamets; the current vector is the anchor
 *   faded for the silence since (SentimentRules::decay), so no write is needed while nothing happens;
 * - interactions: evaluations so far, which shrink the reaction multiplier;
 * - combat_offsets: what combat changed and has not recovered yet;
 * - evidence: the explicit label records (Transactional, Foe, Enthralled and the diary labels), each with its
 *   game time; attitude_streaks: consecutive diary confirmations of a relational attitude;
 * - reflections: the pair's last two private reflections, sent as context and used to damp repeats;
 * - recent: the NPC's last spoken lines, the context of a combat start;
 * - cursor: the last event and diary consumed.
 * Each evaluation asks the decision model through SentimentEvaluator (cached), then applies SentimentRules.
 */
declare(strict_types=1);

namespace Chim\Managers\SentimentManager;

use Chim\Managers\WorldManager\WorldManager;

final class SentimentEngine
{
    public const VERSION = 1;

    // Spoken lines kept as combat context.
    private const RECENT_LINES = 8;
    // Private reflections kept as context.
    private const REFLECTIONS = 2;
    // A reflection this close to the previous one moves feelings half as much (the POC halved every repeat).
    private const REPEAT_WINDOW_GAMETS = WorldManager::GAMETS_PER_DAY;
    // Enthralled records kept; it needs two.
    private const MAX_ENTHRALLED = 4;
    // Diary attitude labels need this many consecutive entries.
    private const ATTITUDE_CONFIRMATIONS = 2;
    // Longest text of one line, reflection or combined chain sent to the model.
    private const MAX_TEXT = 4000;

    public int $evaluations = 0;

    private readonly SentimentParameters $parameters;

    public function __construct(private readonly SentimentEvaluator $evaluator, ?SentimentParameters $parameters = null)
    {
        $this->parameters = $parameters ?? new SentimentParameters();
    }

    /**
     * The state of a pair that has never been evaluated, reading from the beginning or after a start event
     * (Sentiments backfill: the last days, or from now).
     *
     * @param array{id: int, gamets: int, gametm: int}|null $start
     * @return array<string, mixed>
     */
    public static function initialState(?array $start = null): array
    {
        $cursor = $start === null ? ['id' => 0, 'gamets' => 0, 'gametm' => 0]
            : ['id' => (int) $start['id'], 'gamets' => (int) $start['gamets'], 'gametm' => (int) $start['gametm']];

        return [
            'version' => self::VERSION,
            'anchor' => null,
            'interactions' => 0,
            'combat_offsets' => [],
            'evidence' => [],
            'attitude_streaks' => [],
            'reflections' => [],
            'recent' => [],
            'cursor' => [
                'event' => $cursor,
                'diary' => ['id' => 0, 'gamets' => $cursor['gamets'], 'gametm' => $cursor['gametm']],
            ],
            // Where the history this state learned from begins: a recalculation starts here again.
            'start' => $start === null ? null : $cursor,
        ];
    }

    /**
     * Returns the vector at a game time: the anchor faded for the silence since, or all zeros.
     *
     * @param array<string, mixed> $state
     * @return array<string, int>
     */
    public static function vectorAt(array $state, int $gamets, ?SentimentParameters $parameters = null): array
    {
        $anchor = $state['anchor'] ?? null;
        if (!is_array($anchor)) {
            return SentimentClassifier::zeroVector();
        }

        return SentimentRules::decay(array_map('intval', $anchor['vector']), $gamets - (int) $anchor['gamets'],
            ($parameters ?? new SentimentParameters())->fadeGamets);
    }

    /**
     * Returns the labels of the state at a game time.
     *
     * @param array<string, mixed> $state
     * @return list<array<string, mixed>>
     */
    public static function labelsAt(array $state, int $gamets, int $gametm = 0, ?SentimentParameters $parameters = null): array
    {
        $parameters ??= new SentimentParameters();

        return $parameters->classifier()->classify(self::vectorAt($state, $gamets, $parameters), $state['evidence'] ?? [], ['gamets' => $gamets, 'gametm' => $gametm]);
    }

    /**
     * Applies one item of SentimentSources::items() and moves the cursor past it.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    public function apply(array $state, array $item, string $npc, string $player): array
    {
        $state = match ($item['kind']) {
            'chain' => $this->chain($state, $item, $npc, $player),
            'reflection' => $this->reflection($state, $item, $npc, $player),
            'combat' => $this->combat($state, $item, $npc, $player),
            'transfer' => $this->transfer($state, $item),
            default => $state,
        };
        $cursor = $item['cursor'];
        $state['cursor'][$cursor['type']] = ['id' => $cursor['id'], 'gamets' => $cursor['gamets'], 'gametm' => $cursor['gametm']];

        return $state;
    }

    /**
     * Evaluates the NPC's lines to the player in one chain, then recovers combat changes after a warm line.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function chain(array $state, array $item, string $npc, string $player): array
    {
        foreach ($item['lines'] as $line) {
            $state['recent'][] = sprintf('%s -> %s: "%s"', $line['speaker'], $line['listener'], self::clip($line['text'], 400));
        }
        $state['recent'] = array_slice($state['recent'], -self::RECENT_LINES);
        $input = SentimentSources::chainInput($item);
        if ($input === null) {
            return $state;
        }
        $history = array_map(static fn (array $line): array => ['text' => self::clip($line['text'], 600)] + $line, $input['history']);
        $text = self::clip($input['text'], self::MAX_TEXT);
        $build = static fn (array $history, string $text): array => SentimentQuestions::dialogueState(
            $npc, $player, $text, $input['context'], $history, $input['mood'], $input['intensity']);
        $answers = $this->evaluator->ask($build($history, $text), SentimentQuestions::dialogueQuestions(),
            static function () use (&$history, &$text, $build): ?array {
                if ($history !== []) {
                    array_shift($history);
                } elseif (mb_strlen($text) > 200) {
                    $text = mb_substr($text, 0, (int) (mb_strlen($text) * 0.7)) . '…';
                } else {
                    return null;
                }

                return $build($history, $text);
            });
        $scores = SentimentQuestions::scoresFrom($answers);
        $time = ['gamets' => $item['gamets'], 'gametm' => $item['gametm']];
        $before = self::vectorAt($state, $item['gamets'], $this->parameters);
        $applied = SentimentRules::applyScores($before, $scores, $this->multiplier($state));
        $recovered = SentimentRules::recoverCombat($before, $applied['after'], $state['combat_offsets'], $scores, $this->parameters->combatRecovery);
        foreach (SentimentQuestions::presentLabels($answers, 'dialogue', SentimentQuestions::DIALOGUE_EVIDENCE_LABELS) as $label) {
            $state = $this->addEvidence($state, $label, $text, 'dialogue', $time);
        }
        $state['combat_offsets'] = $recovered['offsets'];

        return $this->settle($state, $recovered['after'], $item['gamets']);
    }

    /**
     * Evaluates a diary entry or thought that names the player, with its evidence questions.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function reflection(array $state, array $item, string $npc, string $player): array
    {
        $text = self::clip($item['text'], self::MAX_TEXT);
        $previous = array_map(static fn (array $entry): array => ['speaker' => $npc, 'listener' => $player, 'text' => self::clip($entry['text'], 1500)], $state['reflections']);
        $build = static fn (array $previous, string $text): array => SentimentQuestions::diaryState($npc, $player, $text, $previous, $item['thought']);
        $answers = $this->evaluator->ask($build($previous, $text), SentimentQuestions::diaryQuestions(),
            static function () use (&$previous, &$text, $build): ?array {
                if ($previous !== []) {
                    array_shift($previous);
                } elseif (mb_strlen($text) > 200) {
                    $text = mb_substr($text, 0, (int) (mb_strlen($text) * 0.7)) . '…';
                } else {
                    return null;
                }

                return $build($previous, $text);
            });
        $scores = SentimentQuestions::scoresFrom($answers);
        $last = $state['reflections'] === [] ? null : $state['reflections'][array_key_last($state['reflections'])];
        $factor = $last !== null && $item['gamets'] - (int) $last['gamets'] < self::REPEAT_WINDOW_GAMETS ? $this->parameters->repeatedDiaryFactor : 1.0;
        $before = self::vectorAt($state, $item['gamets'], $this->parameters);
        $applied = SentimentRules::applyScores($before, $scores, $this->multiplier($state), $factor);
        $recovered = SentimentRules::recoverCombat($before, $applied['after'], $state['combat_offsets'], $scores, $this->parameters->combatRecovery);
        $state['combat_offsets'] = $recovered['offsets'];

        $time = ['gamets' => $item['gamets'], 'gametm' => $item['gametm']];
        $present = SentimentQuestions::presentLabels($answers, 'diary', SentimentQuestions::DIARY_EVIDENCE_LABELS);
        foreach ($present as $label) {
            if (SentimentClassifier::LABEL_METADATA[$label]['category'] === 'RelationalAttitude') {
                $state['attitude_streaks'][$label] = (int) ($state['attitude_streaks'][$label] ?? 0) + 1;
                if ($label !== 'Enthralled' && $state['attitude_streaks'][$label] < self::ATTITUDE_CONFIRMATIONS) {
                    continue;
                }
            }
            $state = $this->addEvidence($state, $label, $text, $item['thought'] ? 'thought' : 'diary', $time);
        }
        foreach (array_keys($state['attitude_streaks']) as $label) {
            if (!in_array($label, $present, true)) {
                unset($state['attitude_streaks'][$label]);
            }
        }
        $state['reflections'][] = ['text' => $text, 'gamets' => $item['gamets']];
        $state['reflections'] = array_slice($state['reflections'], -self::REFLECTIONS);

        return $this->settle($state, $recovered['after'], $item['gamets']);
    }

    /**
     * Asks whether the NPC's attack on the player was friendly, then applies it; a hostile one is Foe evidence.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function combat(array $state, array $item, string $npc, string $player): array
    {
        $before = $state['recent'];
        $answers = $this->evaluator->ask(SentimentQuestions::combatState($npc, $player, $before), SentimentQuestions::combatQuestions(),
            static function () use (&$before, $npc, $player): ?array {
                if ($before === []) {
                    return null;
                }
                array_shift($before);

                return SentimentQuestions::combatState($npc, $player, $before);
            });
        $friendly = SentimentQuestions::friendlyFrom($answers);
        $vector = self::vectorAt($state, $item['gamets'], $this->parameters);
        $applied = SentimentRules::applyCombat($vector, $state['combat_offsets'], (int) $state['interactions'], $friendly, $this->parameters);
        $state['combat_offsets'] = $applied['offsets'];
        if (!$friendly) {
            $state = $this->addEvidence($state, 'Foe', sprintf('Recorded npc.action combat_start event #%d identifies %s as attacking %s.', $item['id'], $npc, $player),
                null, ['gamets' => $item['gamets'], 'gametm' => $item['gametm']]);
        }
        // A combat start is not an interaction: the multiplier keeps its value, as in the POC.
        $state['anchor'] = ['vector' => $applied['after'], 'gamets' => $item['gamets']];
        $this->evaluations++;

        return $state;
    }

    /**
     * Records a trade or gold transfer as Transactional evidence; no model is asked.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function transfer(array $state, array $item): array
    {
        return $this->addEvidence($state, 'Transactional', $item['evidence'], null, ['gamets' => $item['gamets'], 'gametm' => $item['gametm']]);
    }

    /**
     * The reaction multiplier of the next interaction of a pair.
     *
     * @param array<string, mixed> $state
     */
    private function multiplier(array $state): float
    {
        return SentimentRules::multiplier((int) $state['interactions'], $this->parameters->reactionStrength, $this->parameters->minimumReaction);
    }

    /**
     * Stores the vector after an evaluation as the new anchor and counts the interaction.
     *
     * @param array<string, mixed> $state
     * @param array<string, int> $vector
     * @return array<string, mixed>
     */
    private function settle(array $state, array $vector, int $gamets): array
    {
        $state['anchor'] = ['vector' => $vector, 'gamets' => $gamets];
        $state['interactions'] = (int) $state['interactions'] + 1;
        $this->evaluations++;

        return $state;
    }

    /**
     * Adds an evidence record; a label already recorded keeps its first text but takes the newer game time,
     * so a fading label (Hirer) restarts when it is confirmed again. Enthralled keeps separate records.
     *
     * @param array<string, mixed> $state
     * @param array{gamets: int, gametm: int} $time
     * @return array<string, mixed>
     */
    private function addEvidence(array $state, string $label, string $text, ?string $origin, array $time): array
    {
        $record = [
            'type' => $label,
            // A recorded trade is history, as in the POC; other labels take their first valid source.
            'source' => $label === 'Transactional' ? 'History' : SentimentClassifier::LABEL_METADATA[$label]['sources'][0],
            'evidence' => self::clip($text, 500),
            'game_time' => $time,
        ] + ($origin === null ? [] : ['origin' => $origin === 'thought' ? 'diary' : $origin]);
        if ($label === 'Enthralled') {
            $state['evidence'][] = $record;
            $enthralled = array_keys(array_filter($state['evidence'], static fn (array $entry): bool => $entry['type'] === 'Enthralled'));
            foreach (array_slice($enthralled, 0, max(0, count($enthralled) - self::MAX_ENTHRALLED)) as $index) {
                unset($state['evidence'][$index]);
            }
            $state['evidence'] = array_values($state['evidence']);

            return $state;
        }
        foreach ($state['evidence'] as $index => $entry) {
            if ($entry['type'] === $label) {
                $state['evidence'][$index]['game_time'] = $time;

                return $state;
            }
        }
        $state['evidence'][] = $record;

        return $state;
    }

    /**
     * Cuts a text to a length, marking the cut.
     */
    private static function clip(string $text, int $length): string
    {
        return mb_strlen($text) <= $length ? $text : mb_substr($text, 0, $length - 1) . '…';
    }
}
