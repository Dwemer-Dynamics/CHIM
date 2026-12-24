<?php

/**
 * Maps one Background Life run of an NPC: when, in which mode and slot, why, and the inner thought it produced.
 *
 * status is done, or invalid when the model answered nothing usable. slot is
 * floor(gamets / period) for scheduled runs, so a slot runs once. A row belongs
 * to the timeline: loading an earlier save deletes the rows after it.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_bgl_run')]
#[ORM\Index(name: 'core_bgl_run_npc_idx', columns: ['playthrough_id', 'character_id', 'gamets'])]
class AbstractBglRun
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Column(type: 'bigint')]
    protected int $gamets;

    #[ORM\Column(type: 'bigint')]
    protected int $slot;

    #[ORM\Column(type: 'text')]
    protected string $mode;

    #[ORM\Column(type: 'text')]
    protected string $trigger;

    #[ORM\Column(type: 'text')]
    protected string $status;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $thought = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $error = null;


    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;
}
