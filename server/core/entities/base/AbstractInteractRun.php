<?php

/**
 * Maps one admitted Interact composition run.
 *
 * The release schema creates the PostgreSQL table, its JSONB plan, and the
 * playthrough foreign key. Application code writes rows through InteractRunDAO.
 * The plan column is text here so the SQLite tests can store the same JSON.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_interact_run')]
#[ORM\UniqueConstraint(name: 'core_interact_run_request', columns: ['session_id', 'request_id'])]
class AbstractInteractRun
{
    #[ORM\Id]
    #[ORM\Column(name: 'run_id', type: 'guid')]
    protected string $runId;

    #[ORM\Column(name: 'request_id', type: 'guid')]
    protected string $requestId;

    #[ORM\ManyToOne(targetEntity: AbstractPlaythrough::class)]
    #[ORM\JoinColumn(name: 'playthrough_id', referencedColumnName: 'playthrough_id', nullable: false, onDelete: 'CASCADE')]
    protected AbstractPlaythrough $playthrough;

    #[ORM\Column(name: 'session_id', type: 'guid')]
    protected string $sessionId;

    #[ORM\Column(name: 'composition_id', type: 'text')]
    protected string $compositionId;

    #[ORM\Column(name: 'composition_rev', type: 'integer')]
    protected int $compositionRev;

    #[ORM\Column(name: 'target_rid', type: 'text')]
    protected string $targetRid;

    #[ORM\Column(type: 'text')]
    protected string $plan;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $expiresAt;
}
