<?php

/** Calendar selectors for the arrival day of an NPC visit or stay. */
declare(strict_types=1);

namespace Chim\Managers\ScheduleManager;

use Chim\Managers\WorldManager\WorldManager;
use InvalidArgumentException;

final readonly class ScheduleRule {
    public const WEEK = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    /** A zero period represents a single date. Other offsets repeat modulo the period. */
    private function __construct(private int $period, private array $offsets, private int $first = 0) {
    }

    /** Compile a bounded rule once per lookup. Game day zero is Sundas. */
    public static function parse(mixed $rule): self {
        if ($rule === 'daily') {
            return new self(1, [0]);
        }
        if (!is_string($rule) || strlen($rule) > 100) {
            throw new InvalidArgumentException('Invalid schedule recurrence.');
        }
        if (preg_match('/^once:(\d{4}-\d\d-\d\d)$/D', $rule, $match)) {
            $day = WorldManager::dayForDate($match[1]);
            return new self(0, [$day], $day);
        }
        if (preg_match('/^every:([1-9]\d{0,2}):(\d{4}-\d\d-\d\d)$/D', $rule, $match)) {
            $day = WorldManager::dayForDate($match[2]);
            return new self((int) $match[1], [$day], $day);
        }
        [$type, $list] = array_pad(explode(':', $rule, 2), 2, '');
        $days = explode(',', $list);
        if (count(array_unique($days)) !== count($days)) {
            throw new InvalidArgumentException('Do not repeat a day in a schedule.');
        }
        if ($type === 'weekly' && !array_diff($days, self::WEEK)) {
            return new self(7, array_keys(array_intersect(self::WEEK, $days)));
        }
        if ($type === 'monthly' && !array_diff($days, range(1, 31))) {
            $offsets = [];
            for ($month = 1; $month <= 12; $month++) {
                foreach ($days as $day) {
                    $date = sprintf('0201-%02d-%02d', $month, $day);
                    if (WorldManager::isStartDate($date . ' 00:00:00')) {
                        $offsets[] = WorldManager::dayForDate($date);
                    }
                }
            }
            return new self(WorldManager::DAYS_PER_YEAR, $offsets);
        }
        throw new InvalidArgumentException('Invalid schedule recurrence. Check the date, interval or list of days.');
    }

    /** Find the first matching arrival on or after a day, even after long time skips. */
    public function next(int $day): ?int {
        if (!$this->period) {
            return $day <= $this->first ? $this->first : null;
        }
        $day = max($day, $this->first);
        $best = $this->period;
        foreach ($this->offsets as $offset) {
            $best = min($best, (($offset - $day) % $this->period + $this->period) % $this->period);
        }
        return $day + $best;
    }

    /** Can the second arrival fall exactly $shift days after the first, including across midnight? */
    public function intersects(self $other, int $shift): bool {
        if (!$this->period) {
            $day = $this->first + $shift;
            return $other->next($day) === $day;
        }
        if (!$other->period) {
            return $other->intersects($this, -$shift);
        }
        // Two repeating sequences meet iff their offsets agree modulo the greatest common divisor.
        $gcd = $this->period;
        $b = $other->period;
        while ($b) {
            [$gcd, $b] = [$b, $gcd % $b];
        }
        $seen = [];
        foreach ($this->offsets as $offset) {
            $seen[(($offset + $shift) % $gcd + $gcd) % $gcd] = true;
        }
        foreach ($other->offsets as $offset) {
            if (isset($seen[($offset % $gcd + $gcd) % $gcd])) {
                return true;
            }
        }
        return false;
    }

    /** Describe the stored rule for both NPC recall and the in-game schedule list. */
    public static function describe(string $rule): string {
        $parts = explode(':', $rule);
        return match ($parts[0]) {
            'once' => 'once on ' . $parts[1],
            'weekly' => 'weekly on ' . ucwords(str_replace(',', ', ', $parts[1])),
            'monthly' => 'monthly on ' . str_replace(',', ', ', $parts[1]),
            'every' => "every {$parts[1]} days from {$parts[2]}",
            default => 'every day',
        };
    }
}
