<?php

/**
 * Stores the state an NPC had at one save point, so a load can restore it.
 *
 * The JSON is the NPC's runtime at that save of one playthrough, not the
 * shared authored profile. A row is written only when that runtime changed
 * since the NPC's previous copy on the same playthrough. Copies of other
 * playthroughs stay when the active one changes.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_npc_runtime_history')]
#[ORM\Index(name: 'core_npc_runtime_history_playthrough_saved_idx', columns: ['playthrough_id', 'saved_gamets'])]
class AbstractNpcRuntimeHistory
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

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
