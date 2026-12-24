<?php

/**
 * Maps one Background Life task of an NPC, such as a manual run asked for from the UI.
 *
 * kind is manual_run, order, inception or letter.
 * state is pending, done or cancelled.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_bgl_task')]
#[ORM\Index(name: 'core_bgl_task_pending_idx', columns: ['playthrough_id', 'state', 'character_id'])]
class AbstractBglTask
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
    protected string $kind;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $args = [];

    #[ORM\Column(type: 'text')]
    protected string $state;

    #[ORM\Column(name: 'done_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $doneAt = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;
}
