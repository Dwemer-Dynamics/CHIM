<?php

/**
 * Maps core_narrator_transcript: one immutable line of a narrator's private history.
 *
 * Each entry points to its parent entry of the same narrator, so branches
 * created by save loads share their common past. NarratorDAO appends entries
 * and reads a history with a recursive query; the mapping is read-only and
 * declares columns only, so the self-referencing foreign key stays owned by
 * the release schema.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_narrator_transcript')]
class AbstractNarratorTranscript
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Id]
    #[ORM\Column(name: 'narrator_id', type: 'guid')]
    protected string $narratorId;

    #[ORM\Id]
    #[ORM\Column(name: 'entry_id', type: 'guid')]
    protected string $entryId;

    #[ORM\Column(name: 'parent_id', type: 'guid', nullable: true)]
    protected ?string $parentId = null;

    // "player" or "narrator".
    #[ORM\Column(type: 'text')]
    protected string $role;

    #[ORM\Column(type: 'text')]
    protected string $body;
}
