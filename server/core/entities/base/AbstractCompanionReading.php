<?php

/** Maps the transient state table; CompanionReadingDAO owns its row locks and writes. */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_companion_reading')]
class AbstractCompanionReading
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: AbstractPlaythrough::class)]
    #[ORM\JoinColumn(name: 'playthrough_id', referencedColumnName: 'playthrough_id', nullable: false, onDelete: 'CASCADE')]
    protected AbstractPlaythrough $playthrough;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $state;
}
