<?php

/**
 * Decides, once per idle check, whether an NPC's bored line goes ahead at the chance its profile allows.
 *
 * The caller resolves the effective chance from the NPC's profile first and passes it in as a whole
 * percentage; it is clamped to 0..100. A chance of 0 never passes and draws nothing. Otherwise one
 * roll between 0 and 99 is drawn and the gate passes when the roll is below the chance, so 100 always
 * passes and 1 passes on a roll of 0 only.
 *
 * One call is one gate, whichever branch the caller already selected for the event: the gate does not
 * know or choose the branch, the speaker or the profile. Skipping duplicates, routing the line and
 * cancelling it stay with the caller.
 *
 * A roll that is not a whole number in 0..99 from a supplied roll source throws DomainException('invalid_roll') instead of
 * being clamped, so a broken test or source is not silently read as a pass or a miss.
 */
declare(strict_types=1);

namespace Chim\Managers\Narrator;

use Closure;
use DomainException;

final class BoredEventGate
{
    public const MIN_CHANCE = 0;
    public const MAX_CHANCE = 100;
    public const MIN_ROLL = 0;
    public const MAX_ROLL = 99;

    /** @var Closure(): int */
    private readonly Closure $roll;

    /**
     * Uses random_int(0, 99) unless a test supplies its own roll source.
     *
     * @param (Closure(): int)|null $roll Returns one whole number between 0 and 99, both included.
     */
    public function __construct(?Closure $roll = null)
    {
        $this->roll = $roll ?? static fn (): int => random_int(self::MIN_ROLL, self::MAX_ROLL);
    }

    /**
     * Returns whether this one idle check passes at the given effective profile chance, in percent.
     *
     * The chance is clamped first; a clamped chance of 0 returns false before any roll is drawn.
     */
    public function passes(int $chance): bool
    {
        $chance = max(self::MIN_CHANCE, min(self::MAX_CHANCE, $chance));
        if ($chance === self::MIN_CHANCE) {
            return false;
        }

        // Exactly one draw per call; a roll that is not a whole number in range is a fault of the source, not a result.
        $roll = ($this->roll)();
        if (!is_int($roll) || $roll < self::MIN_ROLL || $roll > self::MAX_ROLL) {
            throw new DomainException('invalid_roll');
        }
        return $roll < $chance;
    }
}
