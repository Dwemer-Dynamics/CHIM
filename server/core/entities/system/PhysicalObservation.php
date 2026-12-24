<?php

/**
 * Provides application-facing operations for the detail rows of item transfers and equipment changes.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\PhysicalObservationDAO;
use Chim\Core\Entities\Base\AbstractPhysicalObservation;

class PhysicalObservation extends AbstractPhysicalObservation
{
    /**
     * Stores a context event and its detail row atomically and returns the event.
     *
     * @param callable(): ContextEvent $recordEvent Stores the canonical context event.
     * @param array{0: int|null, 1: int|null} $subjects character_id and other_character_id.
     * @param array<string, mixed> $payload
     */
    public static function recordWith(callable $recordEvent, string $kind, array $subjects, int $gamets, int $gametm, array $payload): ContextEvent
    {
        return PhysicalObservationDAO::recordWith(
            static function () use ($recordEvent): array {
                $event = $recordEvent();

                return [(int) $event->getId(), $event];
            },
            $kind,
            $subjects[0],
            $subjects[1],
            $gamets,
            $gametm,
            $payload
        );
    }

    /**
     * Fills the detail row's still unknown NPC IDs; call it while the context event is locked.
     *
     * @param array{0: int|null, 1: int|null} $subjects character_id and other_character_id.
     */
    public static function fillSubjects(int $contextEventId, array $subjects): void
    {
        PhysicalObservationDAO::fillSubjects($contextEventId, $subjects[0], $subjects[1]);
    }

    /**
     * Returns the detail row of a context event, or null when it has none.
     *
     * @return array<string, mixed>|null
     */
    public static function findByContextEvent(int $contextEventId): ?array
    {
        return PhysicalObservationDAO::findByContextEvent($contextEventId);
    }
}
