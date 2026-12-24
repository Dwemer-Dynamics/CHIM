<?php

/**
 * Maps core_npc_schedule: one authored daily schedule of one NPC in one playthrough.
 *
 * NpcScheduleDAO writes every row with DBAL under a per-character lock, so
 * that overlapping windows are refused; the mapping is read-only and declares
 * columns only, and the CHECKs stay owned by the release schema.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_npc_schedule')]
#[ORM\Index(name: 'core_npc_schedule_owner_idx', columns: ['playthrough_id', 'character_id'])]
class AbstractNpcSchedule
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'schedule_id', type: 'bigint')]
    protected ?int $scheduleId = null;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    // Starts at 1 and moves on by exactly 1 with every change.
    #[ORM\Column(type: 'bigint')]
    protected int $revision;

    #[ORM\Column(type: 'text')]
    protected string $name;

    #[ORM\Column(type: 'string', length: 8)]
    protected string $kind;

    #[ORM\Column(name: 'destination_location_id', type: 'bigint')]
    protected int $destinationLocationId;

    // What the destination was when the schedule was written, compared again on every use.
    #[ORM\Column(name: 'destination_key', type: 'text')]
    protected string $destinationKey;

    #[ORM\Column(name: 'arrive_minute', type: 'smallint')]
    protected int $arriveMinute;

    #[ORM\Column(name: 'travel_minutes', type: 'smallint')]
    protected int $travelMinutes;

    #[ORM\Column(name: 'duration_minutes', type: 'smallint')]
    protected int $durationMinutes;

    #[ORM\Column(type: 'boolean')]
    protected bool $enabled;
}
