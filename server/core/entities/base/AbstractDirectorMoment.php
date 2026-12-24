<?php

/**
 * Maps one quiet moment the game reported that the automatic director acted on.
 *
 * An offered moment names a roster and a direction the game may turn into a
 * scene once; a declined one records a model judgement that chose nothing.
 * Rows are written only by DirectorMomentDAO's SQL. The release schema
 * creates the table with its checks.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_director_moment')]
#[ORM\Index(name: 'core_director_moment_recent_idx', columns: ['playthrough_id', 'created_at'])]
class AbstractDirectorMoment
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    protected string $id;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'session_id', type: 'guid')]
    protected string $sessionId;

    #[ORM\Column(type: 'string', length: 16)]
    protected string $source;

    #[ORM\Column(type: 'boolean')]
    protected bool $judged = false;

    #[ORM\Column(type: 'string', length: 16)]
    protected string $status;

    /** @var list<array<string, mixed>> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $roster = [];

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $direction = null;

    #[ORM\Column(type: 'string', length: 200, nullable: true)]
    protected ?string $reason = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'claimed_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $claimedAt = null;
}
