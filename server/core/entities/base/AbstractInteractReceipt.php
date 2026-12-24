<?php

/**
 * Maps one durable per-step receipt for an Interact composition run.
 *
 * The primary key is the run. The foreign key removes the row with the
 * run, and refuses to drop the table while any receipt row remains.
 * Application code writes rows through InteractRunDAO.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_interact_receipt')]
class AbstractInteractReceipt
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: AbstractInteractRun::class)]
    #[ORM\JoinColumn(name: 'run_id', referencedColumnName: 'run_id', nullable: false, onDelete: 'CASCADE')]
    protected AbstractInteractRun $run;

    #[ORM\Column(type: 'text')]
    protected string $steps;

    #[ORM\Column(type: 'text')]
    protected string $narration;

    #[ORM\Column(name: 'recorded_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $recordedAt;
}
