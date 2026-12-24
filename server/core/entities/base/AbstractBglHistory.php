<?php

/**
 * Maps one entry of the Background Life log: what an NPC proposed or did, why, and what came of it.
 *
 * Every proposal gets a row, also a refused one, so the UI can show what the
 * NPC wanted and why the server said no. status is proposed, rejected,
 * executed or failed. A row belongs to one playthrough and one game time, so
 * loading an earlier save deletes the rows after it.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_bgl_history')]
#[ORM\Index(name: 'core_bgl_history_npc_idx', columns: ['playthrough_id', 'character_id', 'gamets'])]
class AbstractBglHistory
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

    #[ORM\Column(type: 'text')]
    protected string $action;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $args = [];

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $reason = null;

    #[ORM\Column(type: 'text')]
    protected string $status;

    #[ORM\Column(name: 'rejection_reason', type: 'text', nullable: true)]
    protected ?string $rejectionReason = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;
}
