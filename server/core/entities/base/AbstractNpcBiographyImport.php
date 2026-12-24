<?php

/**
 * Records that one NPC received the factory biography of one catalog row (bin/npc-biographies.php).
 *
 * One row per NPC (character_id). Each catalog key allows one exact import
 * even if a namesake was imported first by name. The row
 * keeps the actor reference the identity map matched, the catalog digest,
 * the columns the import filled and those it left as they were. It lives
 * outside core_npc, so saves never copy it and loads never rewind it: a
 * field cleared after the import, or rewound by loading an older save, is
 * not filled again by a later run. The release schema creates
 * it with a foreign key to core_npc that deletes the row with its NPC.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_npc_biography_import')]
class AbstractNpcBiographyImport
{
    #[ORM\Id]
    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Column(name: 'npc_name', type: 'string', length: 128)]
    protected string $npcName;

    #[ORM\Column(type: 'string', length: 255)]
    protected string $plugin;

    #[ORM\Column(name: 'refid', type: 'string', length: 16)]
    protected string $refId;

    #[ORM\Column(name: 'base_plugin', type: 'text', nullable: true)]
    protected ?string $basePlugin = null;

    #[ORM\Column(name: 'base_formid', type: 'string', length: 16, nullable: true)]
    protected ?string $baseFormid = null;

    #[ORM\Column(name: 'catalog_digest', type: 'string', length: 64)]
    protected string $catalogDigest;

    // Columns of core_npc the import filled, and those it found already set and left as they were.
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $filled;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $kept;

    // Older imports have no matching details.
    #[ORM\Column(name: 'match_report', type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $matchReport = null;

    #[ORM\Column(name: 'imported_at', type: 'datetime_immutable')]
    protected DateTimeImmutable $importedAt;
}
