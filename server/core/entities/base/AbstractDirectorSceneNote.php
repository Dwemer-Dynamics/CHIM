<?php

/**
 * Maps one public scene note the Director wrote for a load of a playthrough.
 *
 * Rows are written only by DirectorSceneNoteDAO's SQL, so the mapping is
 * read-only. The table's checks and keys are defined in the release schema and described in api/v1/dialogue/PLAN.md.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_director_scene_note')]
#[ORM\UniqueConstraint(name: 'core_director_scene_note_key', columns: ['playthrough_id', 'session_id', 'note_id'])]
#[ORM\Index(name: 'core_director_scene_note_read_idx', columns: ['playthrough_id', 'session_id', 'expires_at'])]
class AbstractDirectorSceneNote
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'session_id', type: 'guid')]
    protected string $sessionId;

    #[ORM\Column(name: 'note_id', type: 'guid')]
    protected string $noteId;

    #[ORM\Column(type: 'text')]
    protected string $text;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $expiresAt;
}
