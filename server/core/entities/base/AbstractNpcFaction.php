<?php

/**
 * Maps one faction an NPC belonged to when the game last registered it.
 *
 * The rows of an NPC are replaced as a whole by each npc.add that carries
 * factions. They are a reading of the running game, so saves and loads do not
 * copy or rewind them.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_npc_faction')]
#[ORM\Index(name: 'core_npc_faction_faction_idx', columns: ['faction_id'])]
class AbstractNpcFaction
{
    #[ORM\Id]
    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Id]
    #[ORM\Column(name: 'faction_id', type: 'integer')]
    protected int $factionId;

    #[ORM\Column(name: 'faction_rank', type: 'smallint', options: ['default' => 0])]
    protected int $factionRank = 0;

    #[ORM\Column(name: 'is_crime', type: 'boolean', options: ['default' => false])]
    protected bool $isCrime = false;
}
