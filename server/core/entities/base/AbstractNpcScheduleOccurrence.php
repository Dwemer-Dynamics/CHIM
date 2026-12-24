<?php

/**
 * Maps core_npc_schedule_occurrence: one reserved occurrence of an NPC schedule, named by its token.
 *
 * NpcScheduleOccurrenceDAO writes every row with DBAL under the schedule's
 * per-character lock; the mapping is read-only and declares columns only, and
 * the release schema defines the checks and partial unique indexes.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_npc_schedule_occurrence')]
#[ORM\Index(name: 'core_npc_schedule_occurrence_owner_idx', columns: ['playthrough_id', 'character_id', 'occurrence_id'])]
#[ORM\UniqueConstraint(name: 'core_npc_schedule_occurrence_token_key', columns: ['token'])]
class AbstractNpcScheduleOccurrence
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'occurrence_id', type: 'bigint')]
    protected ?int $occurrenceId = null;

    // Names the occurrence in every command to and report from the game.
    #[ORM\Column(type: 'guid')]
    protected string $token;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Column(name: 'schedule_id', type: 'bigint')]
    protected int $scheduleId;

    #[ORM\Column(type: 'bigint')]
    protected int $revision;

    #[ORM\Column(type: 'bigint')]
    protected int $day;

    #[ORM\Column(type: 'string', length: 8)]
    protected string $kind;

    #[ORM\Column(name: 'destination_location_id', type: 'bigint')]
    protected int $destinationLocationId;

    #[ORM\Column(name: 'destination_key', type: 'text')]
    protected string $destinationKey;

    #[ORM\Column(name: 'travel_starts_at', type: 'bigint')]
    protected int $travelStartsAt;

    #[ORM\Column(name: 'arrives_at', type: 'bigint')]
    protected int $arrivesAt;

    #[ORM\Column(name: 'ends_at', type: 'bigint')]
    protected int $endsAt;

    #[ORM\Column(name: 'claimed_at', type: 'bigint')]
    protected int $claimedAt;

    // reserved, deferred, dispatched, arrived, missed or cancelled.
    #[ORM\Column(type: 'string', length: 10)]
    protected string $state;

    #[ORM\Column(name: 'defer_reason', type: 'string', length: 16, nullable: true)]
    protected ?string $deferReason = null;

    #[ORM\Column(name: 'deferred_at', type: 'bigint', nullable: true)]
    protected ?int $deferredAt = null;

    #[ORM\Column(name: 'dispatched_at', type: 'bigint', nullable: true)]
    protected ?int $dispatchedAt = null;

    // The load session the command was issued in; an arrival must come in the same one.
    #[ORM\Column(name: 'dispatch_session', type: 'guid', nullable: true)]
    protected ?string $dispatchSession = null;

    #[ORM\Column(name: 'arrived_at', type: 'bigint', nullable: true)]
    protected ?int $arrivedAt = null;

    #[ORM\Column(name: 'cancel_reason', type: 'string', length: 16, nullable: true)]
    protected ?string $cancelReason = null;
}
