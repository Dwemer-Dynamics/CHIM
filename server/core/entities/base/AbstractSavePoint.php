<?php

/**
 * Records one save received from the DLL, so saves can be counted for retention even when no NPC changed.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_save_point')]
class AbstractSavePoint
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Id]
    #[ORM\Column(type: 'bigint')]
    protected int $gamets;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    protected DateTimeImmutable $createdAt;
}
