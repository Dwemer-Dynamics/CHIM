<?php

/**
 * Maps one stored override of a code-owned chim Interact recipe.
 *
 * The release schema creates the PostgreSQL table. NULL overrides mean the
 * code recipe at a new row revision. Application code reads and writes rows
 * through InteractCompositionDAO. Admitted runs keep their own plan snapshot.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_interact_composition')]
class AbstractInteractComposition
{
    #[ORM\Id]
    #[ORM\Column(name: 'composition_id', type: 'text')]
    protected string $compositionId;

    #[ORM\Column(type: 'bigint')]
    protected int $revision;

    #[ORM\Column(name: 'based_on_code_rev', type: 'integer')]
    protected int $basedOnCodeRev;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $overrides = null;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;
}
