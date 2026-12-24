<?php

/**
 * Stores one NPC's runtime for one playthrough while another playthrough is active.
 *
 * core_npc keeps the runtime of the playthrough that is active now, together
 * with the shared authored profile. This row is the same runtime document a
 * save copies into core_npc_runtime_history, so leaving a playthrough can put it back
 * later. The mapping declares columns only; PlaythroughDAO writes the rows.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_npc_runtime')]
class AbstractNpcRuntime
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Id]
    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Column(name: 'state_hash', type: 'text')]
    protected string $stateHash;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $state;
}
