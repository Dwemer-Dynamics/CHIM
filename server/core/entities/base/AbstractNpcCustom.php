<?php

/**
 * Stores the Custom text an author wrote for one NPC: their own guidance, shown in the prompt as written.
 *
 * One row per NPC, only while it has Custom text; clearing Custom deletes the
 * row. It lives outside core_npc, so saves never copy it, loads never rewind
 * it and the biography import never writes it. The editor reads and writes it
 * as the virtual "custom" field of an NPC (EntityEditor), through NpcDAO.
 * The release schema creates it with a foreign key to core_npc
 * that deletes the row with its NPC.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_npc_custom')]
class AbstractNpcCustom
{
    #[ORM\Id]
    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Column(type: 'text')]
    protected string $custom;
}
