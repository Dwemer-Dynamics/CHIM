<?php

/**
 * Stores one previous NPC profile so an author can restore biography text and goals.
 *
 * This is not core_npc_history. Save and load keep using that table to recover
 * a whole NPC from a game save. A row here is written only when an ordinary
 * profile edit changes an allowlisted field, and it holds those fields as they
 * were before the edit. The current profile stays on core_npc.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_npc_profile_revision')]
#[ORM\Index(name: 'core_npc_profile_revision_npc_idx', columns: ['character_id', 'revision_id'])]
class AbstractNpcProfileRevision
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'revision_id', type: 'integer')]
    protected ?int $revisionId = null;

    #[ORM\ManyToOne(targetEntity: AbstractNpc::class)]
    #[ORM\JoinColumn(name: 'character_id', referencedColumnName: 'character_id', nullable: false, onDelete: 'CASCADE')]
    protected AbstractNpc $npc;

    // The allowlisted biography, profile text and goals from before the edit.
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $profile;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected \DateTimeImmutable $createdAt;
}
