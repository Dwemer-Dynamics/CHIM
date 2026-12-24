<?php

/**
 * Maps one faction the game reported, with what the user saved about it.
 *
 * The faction is identified by its plugin and local FormID. game_name and
 * is_vendor follow the last registration or export that mentioned it;
 * editor_id is written only by the game's faction export. custom_name,
 * custom_description and visibility are written only on the Factions page and
 * stay NULL until then. The table is shared by every playthrough.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_faction')]
#[ORM\UniqueConstraint(name: 'core_faction_form_uidx', columns: ['plugin', 'local_formid'])]
class AbstractFaction
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    protected ?int $id = null;

    #[ORM\Column(type: 'string', length: 255)]
    protected string $plugin;

    #[ORM\Column(name: 'local_formid', type: 'string', length: 8)]
    protected string $localFormid;

    #[ORM\Column(name: 'game_name', type: 'string', length: 128, options: ['default' => ''])]
    protected string $gameName = '';

    #[ORM\Column(name: 'is_vendor', type: 'boolean', options: ['default' => false])]
    protected bool $isVendor = false;

    #[ORM\Column(name: 'editor_id', type: 'string', length: 255, nullable: true)]
    protected ?string $editorId = null;

    #[ORM\Column(name: 'custom_name', type: 'string', length: 128, nullable: true)]
    protected ?string $customName = null;

    #[ORM\Column(name: 'custom_description', type: 'string', length: 480, nullable: true)]
    protected ?string $customDescription = null;

    #[ORM\Column(type: 'string', length: 8, nullable: true)]
    protected ?string $visibility = null;
}
