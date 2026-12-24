<?php

/**
 * Counts how a driven Background Life NPC spent its recent game hours, for the 8/8/8 rule.
 *
 * An NPC should roughly spend each game day 8 hours sleeping, 8 working and 8
 * eating, socializing or relaxing. It is advice, not a hard rule: the counts
 * become hints in the run's prompt, and only past bgl.needs.max_awake_hours
 * without sleep are travels refused.
 *
 * The hours come from the NPC's executed drive rows (core_bgl_history): each
 * row lasts until the next one. A travel counts as travel, a stay as its
 * intent (relax when it has none), and a release as the NPC's own routine,
 * which is taken to include its sleep (the vanilla schedule puts it to bed).
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\Entities\System\BglHistory;
use Chim\Managers\WorldManager\WorldManager;

final class BglNeeds
{
    // What a stay may be for; each maps to a package of the slot (see BglDrive::modeFor()).
    public const INTENTS = ['work', 'socialize', 'relax', 'sleep', 'eat'];
    public const DEFAULT_INTENT = 'relax';
    // The window the hours are counted over.
    public const WINDOW_HOURS = 48;
    // Night, when most people sleep: from 22:00 to 06:00.
    public const NIGHT_FROM = 22;
    public const NIGHT_UNTIL = 6;
    // From this many hours awake the prompt says so.
    public const TIRED_HOURS = 16;
    // A driven NPC asleep is left to sleep this many game hours; then a run wakes it.
    public const SLEEP_HOURS = 6;
    // Activities that are not a stay's intent.
    public const TRAVEL = 'travel';
    public const OWN = 'own';

    /**
     * Returns the hour of the game day (0 to 23) at a game time.
     */
    public static function hour(int $gamets): int
    {
        return intdiv(($gamets % WorldManager::GAMETS_PER_DAY) * 24, WorldManager::GAMETS_PER_DAY);
    }

    /**
     * Tells whether a game time is at night.
     */
    public static function isNight(int $gamets): bool
    {
        $hour = self::hour($gamets);

        return $hour >= self::NIGHT_FROM || $hour < self::NIGHT_UNTIL;
    }

    /**
     * Counts the hours per activity over the last WINDOW_HOURS, and the hours awake since the NPC last slept.
     *
     * awake is null when no executed drive row is known (the NPC lives its own routine); slept is the
     * unbroken sleep up to now (see sleptHours()), null when the NPC is not asleep.
     *
     * @param list<array<string, mixed>> $rows Drive rows of the NPC, in any order; only executed travel, stay and release count.
     * @return array{hours: array<string, float>, awake: ?float, activity: ?string, slept?: ?float}
     */
    public static function account(array $rows, int $now): array
    {
        $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['status'] === BglHistory::EXECUTED
            && in_array($row['action'], [BglDrive::TRAVEL, BglDrive::STAY, BglDrive::RELEASE], true) && (int) $row['gamets'] <= $now));
        usort($rows, static fn (array $a, array $b): int => [(int) $a['gamets'], (int) $a['id']] <=> [(int) $b['gamets'], (int) $b['id']]);
        $hour = WorldManager::GAMETS_PER_HOUR;
        $from = $now - self::WINDOW_HOURS * $hour;
        $hours = [];
        $lastRest = null;
        $activity = null;
        foreach ($rows as $index => $row) {
            $activity = self::activityOf($row);
            $start = (int) $row['gamets'];
            $end = isset($rows[$index + 1]) ? (int) $rows[$index + 1]['gamets'] : $now;
            $counted = max(0, min($end, $now) - max($start, $from));
            if ($counted > 0) {
                $hours[$activity] = round(($hours[$activity] ?? 0.0) + $counted / $hour, 1);
            }
            if ($activity === 'sleep' || $activity === self::OWN) {
                $lastRest = $end;
            }
        }
        if ($rows === []) {
            return ['hours' => [], 'awake' => null, 'activity' => null, 'slept' => null];
        }
        // Never seen resting since the drive began: awake since its first row.
        $awakeSince = $lastRest ?? (int) $rows[0]['gamets'];

        return ['hours' => $hours, 'awake' => round(max(0, $now - $awakeSince) / $hour, 1), 'activity' => $activity,
            'slept' => self::sleptHours($rows, $now)];
    }

    /**
     * Counts the game hours spent at one activity between two game times, from the NPC's executed drive rows.
     *
     * Each row lasts until the next executed one, so a refused stay (already_staying) does not cut the one going on.
     *
     * @param list<array<string, mixed>> $rows Drive rows of the NPC, in any order.
     */
    public static function hoursAt(array $rows, string $activity, int $since, int $now): float
    {
        $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['status'] === BglHistory::EXECUTED
            && in_array($row['action'], [BglDrive::TRAVEL, BglDrive::STAY, BglDrive::RELEASE], true) && (int) $row['gamets'] <= $now));
        usort($rows, static fn (array $a, array $b): int => [(int) $a['gamets'], (int) $a['id']] <=> [(int) $b['gamets'], (int) $b['id']]);
        $counted = 0;
        foreach ($rows as $index => $row) {
            if (self::activityOf($row) !== $activity) {
                continue;
            }
            $end = isset($rows[$index + 1]) ? (int) $rows[$index + 1]['gamets'] : $now;
            $counted += max(0, min($end, $now) - max((int) $row['gamets'], $since));
        }

        return round($counted / WorldManager::GAMETS_PER_HOUR, 1);
    }

    /**
     * Returns the game hours the NPC has slept without a break up to now, or null when it is not asleep.
     *
     * @param list<array<string, mixed>> $rows Drive rows of the NPC, in any order.
     */
    public static function sleptHours(array $rows, int $now): ?float
    {
        $since = self::asleepSince($rows, $now);

        return $since === null ? null : round(($now - $since) / WorldManager::GAMETS_PER_HOUR, 1);
    }

    /**
     * Returns the game time the NPC fell asleep, when it is asleep now; null otherwise.
     *
     * The stretch starts at the first executed sleep stay after its last other activity; a refused stay
     * (already_staying) is not executed, so choosing sleep again does not restart it.
     *
     * @param list<array<string, mixed>> $rows Drive rows of the NPC, in any order.
     */
    public static function asleepSince(array $rows, int $now): ?int
    {
        $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['status'] === BglHistory::EXECUTED
            && in_array($row['action'], [BglDrive::TRAVEL, BglDrive::STAY, BglDrive::RELEASE], true) && (int) $row['gamets'] <= $now));
        usort($rows, static fn (array $a, array $b): int => [(int) $b['gamets'], (int) $b['id']] <=> [(int) $a['gamets'], (int) $a['id']]);
        $since = null;
        foreach ($rows as $row) {
            if (self::activityOf($row) !== 'sleep') {
                break;
            }
            $since = (int) $row['gamets'];
        }

        return $since;
    }

    /**
     * Returns the hours for the NPC's drive rows in the playthrough.
     *
     * @return array{hours: array<string, float>, awake: ?float, activity: ?string, slept?: ?float}
     */
    public static function forNpc(string $playthroughId, int $characterId, int $now): array
    {
        return self::account(BglHistory::findRecent($playthroughId, $characterId, 200), $now);
    }

    /**
     * Returns what a drive row has the NPC do: travel, a stay's intent, or own (its own routine).
     *
     * @param array<string, mixed> $row
     */
    public static function activityOf(array $row): string
    {
        return match ($row['action']) {
            BglDrive::TRAVEL => self::TRAVEL,
            BglDrive::STAY => in_array($row['args']['intent'] ?? null, self::INTENTS, true) ? $row['args']['intent'] : self::DEFAULT_INTENT,
            default => self::OWN,
        };
    }

    /**
     * Writes the prompt's lines about the time of day and the NPC's needs; empty when there is nothing to say.
     *
     * @param array{hours: array<string, float>, awake: ?float, activity: ?string, slept?: ?float} $needs
     * @return list<string>
     */
    public static function promptLines(array $needs, int $now, string $name, float $maxAwake): array
    {
        $lines = [];
        $clock = WorldManager::clock($now);
        if (self::isNight($now)) {
            $lines[] = "It is night ({$clock['time']}): most people are asleep, and few set out on the road.";
        }
        $slept = $needs['slept'] ?? null;
        if ($slept !== null && $slept >= self::SLEEP_HOURS) {
            $lines[] = "{$name} has slept about " . (int) round($slept) . ' hours and wakes up now: enough sleep for the night, so the day starts again.';
        }
        if ($needs['awake'] !== null && $needs['awake'] >= self::TIRED_HOURS) {
            $lines[] = "{$name} has been awake for about " . (int) round($needs['awake']) . ' hours.';
        }
        if ($needs['hours'] !== []) {
            $names = [self::TRAVEL => 'travelling', 'work' => 'working', 'socialize' => 'with others', 'relax' => 'resting',
                'sleep' => 'sleeping', 'eat' => 'eating', self::OWN => 'on the usual day'];
            $parts = [];
            foreach ($names as $key => $label) {
                if (($needs['hours'][$key] ?? 0.0) > 0.0) {
                    $parts[] = self::hoursText($needs['hours'][$key]) . " {$label}";
                }
            }
            $lines[] = 'The last ' . self::WINDOW_HOURS . " hours of {$name}'s plan: " . implode(', ', $parts)
                . '. A day is roughly 8 hours of sleep, 8 of work and 8 of meals, company and rest.';
        }
        if (self::exhausted($needs, $maxAwake)) {
            $lines[] = "{$name} is exhausted: only sleeping, eating or going home fit now, not a new journey.";
        }

        return $lines;
    }

    /**
     * Tells whether the NPC has been awake for maxAwake hours or more, when only rest is offered.
     *
     * @param array{awake: ?float} $needs
     */
    public static function exhausted(array $needs, float $maxAwake): bool
    {
        return $needs['awake'] !== null && $needs['awake'] >= $maxAwake;
    }

    /**
     * Writes a number of hours for the prompt: "3 h", "1.5 h".
     */
    private static function hoursText(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.') . ' h';
    }
}
