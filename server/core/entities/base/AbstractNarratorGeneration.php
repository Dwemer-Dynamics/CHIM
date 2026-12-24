<?php

/**
 * Maps core_narrator_generation: the claim of one narrator reply that is being generated.
 *
 * NarratorDAO inserts the row with ON CONFLICT DO NOTHING, so only one request
 * per operation reaches the language model, and deletes it once the reply is
 * committed. session_id is the load that took it, cancelled marks an operation
 * the game gave up (that row is never deleted on release), and claimed_at lets
 * old kept claims be pruned. The mapping is read-only
 * and declares columns only.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_narrator_generation')]
class AbstractNarratorGeneration
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Id]
    #[ORM\Column(name: 'operation_id', type: 'guid')]
    protected string $operationId;

    #[ORM\Column(name: 'session_id', type: 'guid', nullable: true)]
    protected ?string $sessionId = null;

    #[ORM\Column(name: 'cancelled', type: 'boolean', options: ['default' => false])]
    protected bool $cancelled = false;

    #[ORM\Column(name: 'claimed_at', type: PreciseDateTimeType::NAME, insertable: false, updatable: false, options: ['default' => 'CURRENT_TIMESTAMP'])]
    protected DateTimeImmutable $claimedAt;
}
