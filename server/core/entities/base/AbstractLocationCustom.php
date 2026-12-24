<?php

/**
 * Stores what the configuration page writes over one location: a name, a description, type tags and whether it is hidden from prompts.
 *
 * A game location's own row belongs to the export and is rewritten by every
 * re-export, so its overrides live here and survive it. A custom location
 * (curated or player) keeps only its description here; its name and tags are
 * on its own row. A NULL name or tags means the location's own value is used.
 * updated_at moves forward on every change and is the revision a game
 * location's overrides are edited against.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_location_custom')]
class AbstractLocationCustom
{
    #[ORM\Id]
    #[ORM\Column(name: 'location_id', type: 'bigint')]
    protected int $locationId;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $name = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $description = null;

    /** @var list<string>|null */
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $tags = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    protected bool $hidden = false;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns whether the location is left out of prompts.
     */
    public function isHidden(): bool
    {
        return $this->hidden;
    }
}
