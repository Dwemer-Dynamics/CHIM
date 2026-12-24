<?php

/**
 * Stores the save-dependent state of one location in one playthrough: whether it is cleared.
 *
 * The catalog row is shared by every playthrough; what the player did there is
 * not. The last observation wins: a save load does not roll it back, and the
 * next visit or export refreshes it.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_location_state')]
class AbstractLocationState
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Id]
    #[ORM\Column(name: 'location_id', type: 'bigint')]
    protected int $locationId;

    #[ORM\Column(type: 'boolean')]
    protected bool $cleared;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns whether the location was cleared when last observed.
     */
    public function isCleared(): bool
    {
        return $this->cleared;
    }
}
