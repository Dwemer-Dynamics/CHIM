<?php

/**
 * Maps one Director scene plan for a load of a playthrough.
 *
 * Rows are written only by DirectorScenePlanDAO, so the mapping is read-only.
 * The release schema creates the table. The plan document is the
 * checked scene, not a command list.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_director_scene_plan')]
#[ORM\UniqueConstraint(name: 'core_director_scene_plan_key', columns: ['playthrough_id', 'session_id', 'plan_id'])]
#[ORM\UniqueConstraint(name: 'core_director_scene_plan_request_key', columns: ['request_id'])]
#[ORM\Index(name: 'core_director_scene_plan_load_idx', columns: ['playthrough_id', 'session_id', 'status'])]
class AbstractDirectorScenePlan
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'plan_id', type: 'guid')]
    protected string $planId;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'session_id', type: 'guid')]
    protected string $sessionId;

    #[ORM\Column(name: 'request_id', type: 'guid')]
    protected string $requestId;

    #[ORM\Column(name: 'schema_version', type: 'smallint')]
    protected int $schemaVersion;

    #[ORM\Column(type: 'text')]
    protected string $status;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $document;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;
}
