<?php

/** Maps the rules used to choose a profile when registering a new NPC. */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_npc_profile_rule')]
class AbstractNpcProfileRule
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    protected ?int $id = null;

    #[ORM\Column(length: 100)]
    protected string $label;

    #[ORM\Column(type: 'boolean')]
    protected bool $enabled = true;

    #[ORM\Column(type: 'integer')]
    protected int $priority = 0;

    #[ORM\Column(name: 'profile_id', type: 'integer', nullable: true)]
    protected ?int $profileId = null;

    #[ORM\Column(length: 128, nullable: true)]
    protected ?string $race = null;

    #[ORM\Column(length: 6, nullable: true)]
    protected ?string $gender = null;

    #[ORM\Column(name: 'actor_class', length: 128, nullable: true)]
    protected ?string $actorClass = null;

    #[ORM\Column(length: 255, nullable: true)]
    protected ?string $plugin = null;

    #[ORM\Column(name: 'local_formid', length: 8, nullable: true)]
    protected ?string $localFormid = null;

    // A faction name, or "plugin|local FormID", that the NPC must belong to.
    #[ORM\Column(length: 255, nullable: true)]
    protected ?string $faction = null;
}
