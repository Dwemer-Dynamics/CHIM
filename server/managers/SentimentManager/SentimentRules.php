<?php

/**
 * The arithmetic of sentiment changes, ported from the proof of concept: no database, no model, no clock.
 *
 * A model score is 0..4 per dimension, 2 meaning no change; the delta is round((score - 2) * multiplier), and the
 * multiplier shrinks with each earlier interaction of the pair (4 / sqrt(n + 1), never below 0.9). A hostile
 * combat start raises Distrust, Resentment, Hate and Contempt and lowers Trust by 4 times that; a friendly one
 * raises only Rivalry. Combat-made changes are tracked as offsets and recover by 20% after each warm line.
 * Silence fades every dimension linearly to zero over 90 in-game days (CHIM gamets, not seconds).
 * These numbers are the defaults; SentimentParameters carries an NPC's own.
 */
declare(strict_types=1);

namespace Chim\Managers\SentimentManager;

use Chim\Managers\WorldManager\WorldManager;
use InvalidArgumentException;

final class SentimentRules
{
    public const INITIAL_MULTIPLIER = 4.0;
    public const MIN_MULTIPLIER = 0.9;
    public const COMBAT_MULTIPLIER = 4.0;
    public const COMBAT_RECOVERY_RATE = 0.20;
    // The proof of concept meant 90 days but counted gamets as seconds (7,776,000 * 100 gamets is about 78 days).
    public const SILENCE_DECAY_GAMETS = 90 * WorldManager::GAMETS_PER_DAY;
    // A repeated private reflection moves feelings half as much.
    public const REPEATED_DIARY_FACTOR = 0.5;

    private const RECONCILIATION = ['Trust', 'Affection', 'Love', 'Loyalty', 'Gratitude'];
    private const HOSTILE = ['Distrust', 'Resentment', 'Hate', 'Contempt'];

    /**
     * Returns the reaction multiplier after $prior earlier interactions of the pair.
     */
    public static function multiplier(int $prior, float $initial = self::INITIAL_MULTIPLIER, float $minimum = self::MIN_MULTIPLIER): float
    {
        if ($prior < 0 || !is_finite($initial) || $initial <= 0 || !is_finite($minimum) || $minimum < 0) {
            throw new InvalidArgumentException('The interaction count must be non-negative and the multiplier positive.');
        }

        return max(min($minimum, $initial), $initial / sqrt($prior + 1));
    }

    /**
     * Applies model scores (0..4) with a multiplier and an optional damping factor.
     *
     * @param array<string, int> $vector
     * @param array<string, float> $scores
     * @return array{after: array<string, int>, deltas: array<string, int>}
     */
    public static function applyScores(array $vector, array $scores, float $multiplier, float $factor = 1.0): array
    {
        SentimentClassifier::validate($vector);
        $after = [];
        $deltas = [];
        foreach (SentimentClassifier::DIMENSIONS as $dimension) {
            $score = $scores[$dimension] ?? null;
            if (!is_float($score) && !is_int($score) || $score < 0 || $score > 4) {
                throw new InvalidArgumentException("The score of {$dimension} must be a number from 0 to 4.");
            }
            $delta = (int) round(($score - 2.0) * $multiplier);
            if ($factor !== 1.0) {
                $delta = (int) round($delta * $factor);
            }
            $after[$dimension] = self::clamp($vector[$dimension] + $delta);
            $deltas[$dimension] = $after[$dimension] - $vector[$dimension];
        }

        return ['after' => $after, 'deltas' => $deltas];
    }

    /**
     * Applies a combat start the actor began, hostile or friendly, and returns the changed offsets too.
     *
     * @param array<string, int> $vector
     * @param array<string, int> $offsets
     * @return array{after: array<string, int>, offsets: array<string, int>}
     */
    public static function applyCombat(array $vector, array $offsets, int $prior, bool $friendly, ?SentimentParameters $parameters = null): array
    {
        SentimentClassifier::validate($vector);
        $parameters ??= new SentimentParameters();
        $change = (int) round(2 * self::multiplier($prior, $parameters->reactionStrength, $parameters->minimumReaction) * $parameters->combatStrength);
        $requested = $friendly ? ['Rivalry' => $change] : array_fill_keys(self::HOSTILE, $change) + ['Trust' => -$change];
        $after = $vector;
        foreach ($requested as $dimension => $delta) {
            $after[$dimension] = self::clamp($vector[$dimension] + $delta);
            $actual = $after[$dimension] - $vector[$dimension];
            if (!$friendly && $actual !== 0) {
                $offsets[$dimension] = ($offsets[$dimension] ?? 0) + $actual;
            }
        }

        return ['after' => $after, 'offsets' => array_filter($offsets, static fn (int $offset): bool => $offset !== 0)];
    }

    /**
     * Reverses part of the combat-made changes after a line, as the proof of concept did after dialogue.
     *
     * A line that already moved a dimension back counts as recovery; after a warm line (a reconciliation score of
     * at least 3) every remaining offset moves back by 20%, at least 1.
     *
     * @param array<string, int> $before
     * @param array<string, int> $after
     * @param array<string, int> $offsets
     * @param array<string, float> $scores
     * @return array{after: array<string, int>, offsets: array<string, int>, recovered: array<string, int>}
     */
    public static function recoverCombat(array $before, array $after, array $offsets, array $scores, float $rate = self::COMBAT_RECOVERY_RATE): array
    {
        $warm = false;
        foreach (self::RECONCILIATION as $dimension) {
            $warm = $warm || (float) ($scores[$dimension] ?? 2.0) >= 3.0;
        }
        foreach ($offsets as $dimension => $offset) {
            $delta = $after[$dimension] - $before[$dimension];
            if ($offset > 0 && $delta < 0) {
                $offsets[$dimension] = max(0, $offset + $delta);
            } elseif ($offset < 0 && $delta > 0) {
                $offsets[$dimension] = min(0, $offset + $delta);
            }
        }
        $recovered = [];
        if ($warm) {
            $base = $after;
            foreach ($offsets as $dimension => $offset) {
                if ($offset === 0) {
                    continue;
                }
                if ($rate <= 0.0) {
                    break;
                }
                $step = max(1, (int) ceil(abs($offset) * $rate));
                $after[$dimension] = self::clamp($after[$dimension] + ($offset > 0 ? -$step : $step));
                $actual = $after[$dimension] - $base[$dimension];
                if ($actual !== 0) {
                    $offsets[$dimension] += $actual;
                    $recovered[$dimension] = $actual;
                }
            }
        }

        return ['after' => $after, 'offsets' => array_filter($offsets, static fn (int $offset): bool => $offset !== 0), 'recovered' => $recovered];
    }

    /**
     * Fades a vector linearly toward zero for the in-game time since it was last touched; a fade time of 0 keeps it.
     *
     * @param array<string, int> $vector
     * @return array<string, int>
     */
    public static function decay(array $vector, int $elapsedGamets, int $fadeGamets = self::SILENCE_DECAY_GAMETS): array
    {
        SentimentClassifier::validate($vector);
        if ($fadeGamets <= 0) {
            return $vector;
        }
        $factor = max(0.0, 1.0 - max(0, $elapsedGamets) / $fadeGamets);

        return array_map(static fn (int $value): int => (int) round($value * $factor), $vector);
    }

    private static function clamp(int $value): int
    {
        return max(0, min(100, $value));
    }
}
