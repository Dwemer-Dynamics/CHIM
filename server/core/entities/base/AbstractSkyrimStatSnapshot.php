<?php

/**
 * Maps the one journal-stat snapshot kept for a playthrough.
 *
 * Rows are written only by SkyrimStatSnapshotDAO. The playthrough key removes
 * the snapshot with the playthrough.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_skyrim_stat_snapshot')]
class AbstractSkyrimStatSnapshot
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: AbstractPlaythrough::class)]
    #[ORM\JoinColumn(name: 'playthrough_id', referencedColumnName: 'playthrough_id', nullable: false, onDelete: 'CASCADE')]
    protected AbstractPlaythrough $playthrough;

    // The load the counters were taken from. A later load does not read this row.
    #[ORM\Column(name: 'session_id', type: 'guid')]
    protected string $sessionId;

    #[ORM\Column(name: 'captured_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $capturedAt;

    /** @var array<string, int|string|null> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $counters;
}
