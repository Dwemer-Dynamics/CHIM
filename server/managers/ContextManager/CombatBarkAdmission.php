<?php

/**
 * Decides whether a combat bark may be spoken now, from one wall-clock time shared by every speaker in the world.
 *
 * The active world keeps a single time: when the last combat bark was
 * admitted. A bark is refused while fewer seconds than the speaker's own
 * period have passed since then, so one NPC's bark also silences every other
 * NPC, each for as long as its own period says. There is no time per actor.
 * A refused bark leaves the time alone; only an admitted one moves it to the
 * given "now".
 *
 * The caller chooses the period (the NPC's value, else its profile's, else
 * the global one; 30 seconds by default, 10 to 600 allowed) and the current
 * time, and gives two functions that read and write the stored time. To make
 * the check and the new time one step, the caller runs admit() inside the
 * same transaction that records the admitted bark, after locking the active
 * playthrough row, so two barks never both pass on the same old time.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Closure;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class CombatBarkAdmission
{
    public const DEFAULT_SECONDS = 30;
    public const MIN_SECONDS = 10;
    public const MAX_SECONDS = 600;

    /**
     * Uses the given functions to read and write the time of the last admitted combat bark in the active world.
     *
     * The reader returns null when no bark was ever admitted. Both must work
     * on the caller's open transaction, so a rollback also undoes the write.
     *
     * @param Closure(): ?DateTimeImmutable $readLastAdmitted
     * @param Closure(DateTimeImmutable): void $writeLastAdmitted
     */
    public function __construct(
        private readonly Closure $readLastAdmitted,
        private readonly Closure $writeLastAdmitted,
    ) {
    }

    /**
     * Admits a bark and stores $now as the last admitted time when the speaker's period has passed; false and nothing written otherwise.
     *
     * @throws InvalidArgumentException When the period is outside 10 to 600 seconds.
     */
    public function admit(int $periodSeconds, DateTimeImmutable $now): bool
    {
        // Checked first, so an invalid period never reads or writes the stored time.
        self::checkPeriod($periodSeconds);
        if (!self::periodHasPassed(($this->readLastAdmitted)(), $periodSeconds, $now)) {
            return false;
        }
        ($this->writeLastAdmitted)($now);

        return true;
    }

    /**
     * Tells whether at least $periodSeconds have passed between the last admitted bark and $now; true when there was none.
     *
     * The period ends exactly $periodSeconds after the last bark, to the
     * microsecond. The seconds are elapsed seconds, added in UTC, so a stored
     * time in a zone that changes its clock (daylight saving) still ends the
     * period after exactly that many real seconds. A stored time later than
     * $now (the clock went back) is not reset, so barks wait until the clock
     * reaches the stored time plus $periodSeconds.
     *
     * @throws InvalidArgumentException When the period is outside 10 to 600 seconds.
     */
    public static function periodHasPassed(?DateTimeImmutable $lastAdmitted, int $periodSeconds, DateTimeImmutable $now): bool
    {
        self::checkPeriod($periodSeconds);

        if ($lastAdmitted === null) {
            return true;
        }

        return $now >= $lastAdmitted
            ->setTimezone(new DateTimeZone('UTC'))
            ->add(new DateInterval('PT' . $periodSeconds . 'S'));
    }

    /**
     * Refuses a period outside the allowed 10 to 600 seconds.
     */
    private static function checkPeriod(int $periodSeconds): void
    {
        if ($periodSeconds < self::MIN_SECONDS || $periodSeconds > self::MAX_SECONDS) {
            throw new InvalidArgumentException(sprintf(
                'The combat bark period must be %d to %d seconds, %d given.',
                self::MIN_SECONDS,
                self::MAX_SECONDS,
                $periodSeconds
            ));
        }
    }
}
