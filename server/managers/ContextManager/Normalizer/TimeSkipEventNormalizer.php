<?php

/**
 * Handles a jump of game time: the player waited or slept.
 *
 * The game measures the skip itself, from the game time when the wait or the
 * sleep began to the time it ended, and sends it as payload.hours with the
 * cause (wait or sleep) and, optionally, whether it was interrupted. The
 * narrative text is written by NarrativeText from these fields.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager\Normalizer;

use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextEventType;
use InvalidArgumentException;

final class TimeSkipEventNormalizer implements ContextEventNormalizer
{
    // What made the time pass.
    public const CAUSES = ['wait', 'sleep'];
    // Longest skip accepted, in game hours: a month of waiting is already far more than the game allows at once.
    public const MAX_HOURS = 24 * 31;

    /**
     * Returns the time.skip type.
     */
    public function eventType(): ContextEventType
    {
        return ContextEventType::TimeSkip;
    }

    /**
     * Names the cause and the hours; nobody has to be present for time to pass.
     */
    public function requirements(): array
    {
        return ['payload' => ['cause', 'hours'], 'roles' => []];
    }

    /**
     * Checks the cause, the hours and the interrupted flag.
     *
     * @throws InvalidArgumentException When a field is missing or out of range.
     */
    public function normalize(ContextEventInput $input): array
    {
        $payload = $input->payload;
        if (!in_array($payload['cause'] ?? null, self::CAUSES, true)) {
            throw new InvalidArgumentException('A time.skip event needs payload.cause as one of: ' . implode(', ', self::CAUSES) . '.');
        }
        $hours = $payload['hours'] ?? null;
        if ((!is_int($hours) && !is_float($hours)) || !is_finite((float) $hours) || $hours < 0 || $hours > self::MAX_HOURS) {
            throw new InvalidArgumentException('A time.skip event needs payload.hours as a number from 0 to ' . self::MAX_HOURS . '.');
        }
        if (array_key_exists('interrupted', $payload) && !is_bool($payload['interrupted'])) {
            throw new InvalidArgumentException('payload.interrupted of a time.skip event must be true or false.');
        }

        return ['dialogue_status' => null, 'metadata' => []];
    }
}
