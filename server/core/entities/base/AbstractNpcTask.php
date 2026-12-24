<?php

/**
 * Maps core_npc_task: one task an author assigned to one NPC in one playthrough.
 *
 * The definition is authored data: saves and loads never copy or rewind it.
 * Reads and writes are DBAL statements in NpcTaskDAO; the mapping is
 * read-only and declares columns only. The checks, the scope key and the
 * playthrough foreign key live in the migration, so PostgreSQL test schemas
 * create this table from it.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_npc_task')]
class AbstractNpcTask
{
    // Chosen by the client when it assigns the task, so a repeated request finds the same task.
    #[ORM\Id]
    #[ORM\Column(name: 'task_id', type: 'guid')]
    protected string $taskId;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    // The owner, a core_npc.character_id; it is never moved to another NPC.
    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    // The definition format; only 1 exists.
    #[ORM\Column(name: 'format_version', type: 'smallint', options: ['default' => 1])]
    protected int $formatVersion = 1;

    // "reminder" or "destination".
    #[ORM\Column(type: 'text')]
    protected string $kind;

    #[ORM\Column(name: 'reminder_text', type: 'text', nullable: true)]
    protected ?string $reminderText = null;

    // The destination's stable game location key: canonical plugin and local FormID.
    #[ORM\Column(name: 'destination_plugin', type: 'text', nullable: true)]
    protected ?string $destinationPlugin = null;

    #[ORM\Column(name: 'destination_baseid', type: 'text', nullable: true)]
    protected ?string $destinationBaseid = null;

    // "assigned" or "withdrawn"; a withdrawal is authored and survives loads.
    #[ORM\Column(name: 'authored_state', type: 'text', options: ['default' => 'assigned'])]
    protected string $authoredState = 'assigned';

    #[ORM\Column(type: 'bigint')]
    protected int $revision;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME, options: ['default' => 'CURRENT_TIMESTAMP'])]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME, options: ['default' => 'CURRENT_TIMESTAMP'])]
    protected DateTimeImmutable $updatedAt;
}
