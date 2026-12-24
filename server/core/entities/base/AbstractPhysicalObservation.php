<?php

/**
 * Maps the detail row of one item transfer or equipment change; the canonical fact is its core_context_event row.
 *
 * Every row belongs to exactly one npc.action context event (items_transferred
 * or equipment_changed) and goes with it: the foreign key cascades, so a load
 * that discards the event discards its detail too. character_id is the NPC
 * side of the fact and other_character_id the second NPC of an NPC to NPC
 * transfer; either is NULL while its actor is unresolved, and both are NULL
 * for an equipment change of the player. They are not foreign keys to
 * core_npc, so deleting an NPC is never blocked. The migration also checks
 * kind; the test schema adds that check, which a mapping cannot express.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_physical_observation')]
#[ORM\Index(name: 'core_physical_observation_character_idx', columns: ['character_id', 'gamets'])]
#[ORM\UniqueConstraint(name: 'core_physical_observation_context_event_idx', columns: ['context_event_id'])]
class AbstractPhysicalObservation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'character_id', type: 'integer', nullable: true)]
    protected ?int $characterId = null;

    #[ORM\Column(name: 'other_character_id', type: 'integer', nullable: true)]
    protected ?int $otherCharacterId = null;

    #[ORM\Column(type: 'text')]
    protected string $kind;

    #[ORM\Column(type: 'bigint')]
    protected int $gamets;

    #[ORM\Column(type: 'bigint')]
    protected int $gametm;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $payload = [];

    #[ORM\ManyToOne(targetEntity: AbstractContextEvent::class)]
    #[ORM\JoinColumn(name: 'context_event_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    protected AbstractContextEvent $contextEvent;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;
}
