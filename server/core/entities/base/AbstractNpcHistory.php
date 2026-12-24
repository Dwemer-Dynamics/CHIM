<?php

/**
 * Stores the state an NPC had at one save point, so a load can restore it.
 *
 * The whole core_npc row is kept as JSON, so new NPC columns need no change
 * here. A row is only written when the NPC changed since its previous one.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_npc_history')]
#[ORM\Index(name: 'core_npc_history_saved_idx', columns: ['saved_gamets'])]
class AbstractNpcHistory
{
    #[ORM\Id]
    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Id]
    #[ORM\Column(name: 'saved_gamets', type: 'bigint')]
    protected int $savedGamets;

    #[ORM\Column(name: 'state_hash', type: 'text')]
    protected string $stateHash;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $state;
}
