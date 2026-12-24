<?php

/**
 * Maps core_combat_bark: when the last combat bark of one playthrough was admitted.
 *
 * CombatBarkDAO reads and writes the single row of a playthrough while the
 * caller holds the active playthrough lock. The mapping is read-only and
 * declares columns only, so the playthrough foreign key stays owned by
 * the release schema.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_combat_bark')]
class AbstractCombatBark
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    // The server's wall-clock time of the last admitted bark, shared by every speaker in the playthrough.
    #[ORM\Column(name: 'admitted_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $admittedAt;
}
