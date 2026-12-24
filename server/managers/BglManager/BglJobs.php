<?php

/**
 * The jobs a Background Life NPC can work at, and what one run of work earns.
 *
 * Production is decided here, not by the model: the model only chooses to
 * work, and the server draws the gold from the job's range. One run of work
 * is a working shift of about 8 game hours. Miners and farmers bring back
 * items instead (PRODUCES): the NPC's bgl.job_item names which, and the count
 * is drawn from the job's range. Without a known item they earn gold.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

final class BglJobs
{
    // The setting value for an NPC without a job: it cannot work.
    public const NONE = 'none';

    // Every value bgl.job accepts, for the setting's choices; the same keys as JOBS, after none.
    public const KEYS_FOR_CONFIG = ['none', 'service', 'laborer', 'farmer', 'miner', 'hunter', 'smith', 'merchant', 'innkeeper', 'guard', 'scribe', 'bard'];

    // key => [what the NPC does, fewest gold, most gold] for one shift.
    public const JOBS = [
        'service' => ['offers a service for pay', 10, 30],
        'laborer' => ['does odd jobs for hire', 10, 20],
        'farmer' => ['works the fields', 8, 16],
        'miner' => ['works in a mine', 12, 24],
        'hunter' => ['hunts and sells hides and meat', 10, 25],
        'smith' => ['works at the forge', 20, 40],
        'merchant' => ['minds a stall or shop', 15, 35],
        'innkeeper' => ['serves at an inn', 15, 30],
        'guard' => ['stands watch for pay', 15, 25],
        'scribe' => ['copies and writes documents for others', 20, 40],
        'bard' => ['plays and sings for coin', 8, 30],
    ];

    // A driven NPC works by staying with the intent work: this many game hours of it since its last shift earn one shift.
    public const SHIFT_HOURS = 6;

    // key => [fewest, most] items one shift brings back, for the jobs that make the NPC's bgl.job_item.
    public const PRODUCES = [
        'miner' => [2, 5],
        'farmer' => [3, 8],
    ];

    /**
     * Returns a job by key, or null for none and unknown keys; produces is the item count range, or null for a paid job.
     *
     * @return array{key: string, does: string, min: int, max: int, produces: ?array{0: int, 1: int}}|null
     */
    public static function find(string $key): ?array
    {
        $job = self::JOBS[$key] ?? null;

        return $job === null ? null
            : ['key' => $key, 'does' => $job[0], 'min' => $job[1], 'max' => $job[2], 'produces' => self::PRODUCES[$key] ?? null];
    }
}
