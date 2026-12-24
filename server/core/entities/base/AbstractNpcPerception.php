<?php

/**
 * What one NPC last saw from its own eyes in one playthrough (core_npc_perception).
 *
 * tags is the checked scan the game sent: a list of {name, category, distance, bearing, height, flags, rid?,
 * leads_to?} objects, nearest and most notable first. session_id and gamets are the load and game time of the scan.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_npc_perception')]
class AbstractNpcPerception
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'string', length: 36)]
    protected string $playthroughId;

    #[ORM\Id]
    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Column(name: 'session_id', type: 'string', length: 64)]
    protected string $sessionId;

    #[ORM\Column(type: 'bigint')]
    protected int $gamets;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $cell = null;

    #[ORM\Column(type: 'json', options: ['jsonb' => true, 'default' => '[]'])]
    protected array $tags = [];

    #[ORM\Column(name: 'scanned_at', type: PreciseDateTimeType::NAME, options: ['default' => new CurrentTimestamp()])]
    protected DateTimeImmutable $scannedAt;

    // What the NPC's vision connector described in a frame from the NPC's point of view, and when.
    #[ORM\Column(name: 'pov_text', type: 'text', nullable: true)]
    protected ?string $povText = null;

    #[ORM\Column(name: 'pov_gamets', type: 'bigint', nullable: true)]
    protected ?int $povGamets = null;

    #[ORM\Column(name: 'pov_described_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $povDescribedAt = null;

    #[ORM\Column(name: 'pov_image_id', type: 'string', length: 36, nullable: true)]
    protected ?string $povImageId = null;

    // Sighting key => game time it was last written to the NPC's history.
    #[ORM\Column(type: 'json', options: ['jsonb' => true, 'default' => '{}'])]
    protected array $noticed = [];

    /**
     * Returns the NPC's character id.
     */
    public function getCharacterId(): int
    {
        return $this->characterId;
    }
}
