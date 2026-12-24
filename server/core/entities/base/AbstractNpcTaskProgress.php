<?php

/**
 * Maps core_npc_task_progress: the explicit completion of one NPC task on the current save timeline.
 *
 * Unlike the task itself this is save state: a load deletes the rows made
 * after the loaded save. progress_seq orders rows by when they were written;
 * its sequence, the checks and the foreign key live in the migration, so
 * PostgreSQL test schemas create this table from it. The mapping is
 * read-only and declares columns only.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_npc_task_progress')]
class AbstractNpcTaskProgress
{
    #[ORM\Id]
    #[ORM\Column(name: 'task_id', type: 'guid')]
    protected string $taskId;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'progress_seq', type: 'bigint')]
    protected int $progressSeq;

    // Only "completed" exists.
    #[ORM\Column(type: 'text')]
    protected string $state;

    // The task revision the author marked complete.
    #[ORM\Column(name: 'definition_revision', type: 'bigint')]
    protected int $definitionRevision;

    #[ORM\Column(name: 'marked_at', type: PreciseDateTimeType::NAME, options: ['default' => 'CURRENT_TIMESTAMP'])]
    protected DateTimeImmutable $markedAt;
}
