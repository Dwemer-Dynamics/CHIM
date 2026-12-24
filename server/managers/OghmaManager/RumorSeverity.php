<?php

/**
 * The one severity table of Dynamic Oghma rumors: how far a rumor travels and how long it lives, and the score
 * points a trigger gives a happening.
 *
 * | Severity  | Reach (default)                          | Lifetime (default) |
 * |-----------|------------------------------------------|--------------------|
 * | minor     | the witnesses                            | 2 days             |
 * | notable   | + the hold and the person's factions     | 7 days             |
 * | major     | + the neighbouring holds                 | 30 days            |
 * | legendary | + all of Skyrim (unless common_days is 0)| 90 days, then lore for good |
 *
 * With legendary_lore on, a legendary rumor leaves the rumors section after
 * its lifetime but stays in its articles' text. Other rumors are deleted
 * retire_after_days after they end (0: never).
 *
 * A trigger scores the happening (points); the score gives the rule
 * severity (thresholds). The rumor judge may confirm or change it; without a
 * judge the rule severity stands. Every number is a global
 * oghma.gameplay.rumors.* setting, read once per worker run by load(); the
 * constructor takes plain values so the table needs no database.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\WorldManager\WorldManager;

final class RumorSeverity
{
    public const MINOR = 'minor';
    public const NOTABLE = 'notable';
    public const MAJOR = 'major';
    public const LEGENDARY = 'legendary';
    public const SEVERITIES = [self::MINOR, self::NOTABLE, self::MAJOR, self::LEGENDARY];

    // The rumor steps each reach (ConfigManager::RUMOR_REACHES) takes after the witnesses.
    private const REACH_STEPS = [
        'witnesses' => [],
        'hold' => [OghmaGameplayRules::STEP_HOLD, OghmaGameplayRules::STEP_FACTION],
        'neighbours' => [OghmaGameplayRules::STEP_HOLD, OghmaGameplayRules::STEP_FACTION, OghmaGameplayRules::STEP_NEIGHBOUR],
        'skyrim' => [OghmaGameplayRules::STEP_HOLD, OghmaGameplayRules::STEP_FACTION, OghmaGameplayRules::STEP_NEIGHBOUR,
            OghmaGameplayRules::STEP_COMMON],
    ];

    // The setting of each severity's lifetime and reach.
    private const LIFETIME_KEYS = [
        self::MINOR => ConfigManager::OGHMA_GAMEPLAY_RUMORS_LIFETIME_MINOR,
        self::NOTABLE => ConfigManager::OGHMA_GAMEPLAY_RUMORS_LIFETIME_NOTABLE,
        self::MAJOR => ConfigManager::OGHMA_GAMEPLAY_RUMORS_LIFETIME_MAJOR,
        self::LEGENDARY => ConfigManager::OGHMA_GAMEPLAY_RUMORS_LIFETIME_LEGENDARY,
    ];
    private const REACH_KEYS = [
        self::MINOR => ConfigManager::OGHMA_GAMEPLAY_RUMORS_REACH_MINOR,
        self::NOTABLE => ConfigManager::OGHMA_GAMEPLAY_RUMORS_REACH_NOTABLE,
        self::MAJOR => ConfigManager::OGHMA_GAMEPLAY_RUMORS_REACH_MAJOR,
        self::LEGENDARY => ConfigManager::OGHMA_GAMEPLAY_RUMORS_REACH_LEGENDARY,
    ];
    // The lowest score of each severity above minor, highest first.
    private const THRESHOLD_KEYS = [
        self::LEGENDARY => ConfigManager::OGHMA_GAMEPLAY_RUMORS_THRESHOLD_LEGENDARY,
        self::MAJOR => ConfigManager::OGHMA_GAMEPLAY_RUMORS_THRESHOLD_MAJOR,
        self::NOTABLE => ConfigManager::OGHMA_GAMEPLAY_RUMORS_THRESHOLD_NOTABLE,
    ];
    // Score points: a happening's base by trigger, then what makes it bigger news.
    private const POINT_KEYS = [
        'death' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_DEATH,
        'murder' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_MURDER,
        'crime' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_CRIME,
        'assault' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_ASSAULT,
        'fight' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_FIGHT,
        'follower' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_FOLLOWER,
        'famous' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_FAMOUS,
        'settlement' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_SETTLEMENT,
        'witnessed' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_WITNESSED,
        'crowd' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_CROWD,
        'bounty' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_BOUNTY,
        'big_bounty' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_BIG_BOUNTY,
        // Each death of a group past the first, then the base of each happening a trigger writes on a place's article.
        'extra_death' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_EXTRA_DEATH,
        'dragon_kill' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_DRAGON_KILL,
        'stronger_kill' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_STRONGER_KILL,
        'dragon_soul' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_DRAGON_SOUL,
        'shout' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_SHOUT,
        'transform' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_TRANSFORM,
        'reanimate' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_REANIMATE,
        'jarl_change' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_JARL_CHANGE,
        'hold_side' => ConfigManager::OGHMA_GAMEPLAY_RUMORS_POINTS_HOLD_SIDE,
    ];

    /**
     * @param array<string, int> $lifetimeDays Game days a rumor is told as news, by severity.
     * @param array<string, string> $reaches How far a rumor travels, by severity (ConfigManager::RUMOR_REACHES).
     * @param array<string, int> $thresholds The lowest score of each severity above minor, highest first.
     * @param array<string, int> $points Score points by name (POINT_KEYS).
     * @param int $crowd Witnesses that make a crowd.
     * @param int $bounty Bounty gold that gives the bounty points.
     * @param int $bigBounty Bounty gold that gives the big bounty points instead.
     * @param bool $legendaryLore Whether a legendary rumor stays in its articles for good.
     * @param int $retireAfterDays Game days after a rumor stops being told before it is deleted; 0 never.
     */
    public function __construct(
        public readonly array $lifetimeDays,
        public readonly array $reaches,
        public readonly array $thresholds,
        public readonly array $points,
        public readonly int $crowd,
        public readonly int $bounty,
        public readonly int $bigBounty,
        public readonly bool $legendaryLore,
        public readonly int $retireAfterDays,
    ) {
    }

    /**
     * Reads the table from the global oghma.gameplay.rumors.* settings in one read.
     */
    public static function load(ConfigManager $config = new ConfigManager()): self
    {
        $values = $config->getMany(...[...array_values(self::LIFETIME_KEYS), ...array_values(self::REACH_KEYS), ...array_values(self::THRESHOLD_KEYS),
            ...array_values(self::POINT_KEYS), ConfigManager::OGHMA_GAMEPLAY_RUMORS_CROWD_SIZE, ConfigManager::OGHMA_GAMEPLAY_RUMORS_BOUNTY,
            ConfigManager::OGHMA_GAMEPLAY_RUMORS_BIG_BOUNTY, ConfigManager::OGHMA_GAMEPLAY_RUMORS_LEGENDARY_LORE,
            ConfigManager::OGHMA_GAMEPLAY_RUMORS_RETIRE_AFTER_DAYS]);
        $ints = static fn (array $keys): array => array_map(static fn (string $key): int => (int) $values[$key], $keys);

        return new self(
            $ints(self::LIFETIME_KEYS),
            array_map(static fn (string $key): string => (string) $values[$key], self::REACH_KEYS),
            $ints(self::THRESHOLD_KEYS),
            $ints(self::POINT_KEYS),
            (int) $values[ConfigManager::OGHMA_GAMEPLAY_RUMORS_CROWD_SIZE],
            (int) $values[ConfigManager::OGHMA_GAMEPLAY_RUMORS_BOUNTY],
            (int) $values[ConfigManager::OGHMA_GAMEPLAY_RUMORS_BIG_BOUNTY],
            $values[ConfigManager::OGHMA_GAMEPLAY_RUMORS_LEGENDARY_LORE] === true,
            (int) $values[ConfigManager::OGHMA_GAMEPLAY_RUMORS_RETIRE_AFTER_DAYS],
        );
    }

    /**
     * Tells whether a value is one of the severities.
     */
    public static function isSeverity(mixed $value): bool
    {
        return in_array($value, self::SEVERITIES, true);
    }

    /**
     * Returns the severity of a score.
     */
    public function fromScore(int $score): string
    {
        foreach ($this->thresholds as $severity => $lowest) {
            if ($score >= $lowest) {
                return $severity;
            }
        }

        return self::MINOR;
    }

    /**
     * Returns the score points of one name in POINT_KEYS.
     */
    public function points(string $name): int
    {
        return $this->points[$name] ?? 0;
    }

    /**
     * Returns the game days a rumor of this severity is told as news.
     */
    public function lifetime(string $severity): int
    {
        return $this->lifetimeDays[$severity] ?? $this->lifetimeDays[self::MINOR];
    }

    /**
     * Returns the game time a rumor of this severity, heard from $gamets on, stops being told.
     */
    public function expires(int $gamets, string $severity): int
    {
        return $gamets + $this->lifetime($severity) * WorldManager::GAMETS_PER_DAY;
    }

    /**
     * Returns the steps of a full spread plan a severity's reach allows; witnesses keeps a rumor with its witnesses.
     *
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public function capPlan(array $plan, string $severity): array
    {
        return array_intersect_key($plan, array_flip(self::REACH_STEPS[$this->reaches[$severity] ?? ''] ?? []));
    }

    /**
     * Returns the points a happening's witnesses give: some for being seen, more for a crowd.
     */
    public function witnessPoints(int $witnesses): int
    {
        return ($witnesses >= 1 ? $this->points('witnessed') : 0) + ($witnesses >= $this->crowd ? $this->points('crowd') : 0);
    }

    /**
     * Returns the points a crime's bounty gives.
     */
    public function bountyPoints(?int $bountyDelta): int
    {
        return match (true) {
            $bountyDelta === null => 0,
            $bountyDelta >= $this->bigBounty => $this->points('big_bounty'),
            $bountyDelta >= $this->bounty => $this->points('bounty'),
            default => 0,
        };
    }
}
