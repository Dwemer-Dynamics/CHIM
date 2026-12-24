<?php

/**
 * Maps core_npc_task_save_mark: the highest task progress number that existed when one save of a playthrough was recorded.
 *
 * A load deletes the task progress above the mark of the loaded point. Marks
 * are kept per playthrough, across switches, and PlaythroughDAO bounds them
 * like save points; the foreign key to core_playthrough lives in the
 * migration, so PostgreSQL test schemas create this table from it. The
 * mapping is read-only and declares columns only.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_npc_task_save_mark')]
class AbstractNpcTaskSaveMark
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Id]
    #[ORM\Column(type: 'bigint')]
    protected int $gamets;

    #[ORM\Column(name: 'progress_watermark', type: 'bigint')]
    protected int $progressWatermark;
}
