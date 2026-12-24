<?php

/**
 * Maps core_narrator_checkpoint: one immutable narrator manifest per token.
 *
 * Every change appends a child of the parent token, and saved games keep the
 * tokens. operation_id is unique per playthrough so a retried request finds
 * its earlier answer. NarratorDAO appends and reads the rows with DBAL; the
 * mapping is read-only and declares columns only, so the self-referencing
 * foreign key stays owned by the release schema.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_narrator_checkpoint')]
#[ORM\UniqueConstraint(name: 'core_narrator_checkpoint_playthrough_id_operation_id_key', columns: ['playthrough_id', 'operation_id'])]
class AbstractNarratorCheckpoint
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    protected string $token;

    #[ORM\Column(name: 'parent_token', type: 'guid', nullable: true)]
    protected ?string $parentToken = null;

    #[ORM\Column(name: 'operation_id', type: 'guid')]
    protected string $operationId;

    #[ORM\Column(name: 'session_id', type: 'guid')]
    protected string $sessionId;

    #[ORM\Column(type: 'text')]
    protected string $action;

    // SHA-256 of the request, compared when the same operation is retried.
    #[ORM\Column(name: 'input_digest', type: 'string', length: 64, options: ['fixed' => true])]
    protected string $inputDigest;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $manifest;
}
