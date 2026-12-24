<?php

/**
 * Maps core_narrator_definition: one immutable version of a narrator's settings.
 *
 * Editing a narrator appends a new definition; checkpoint manifests name the
 * definition each narrator uses. NarratorDAO appends and reads the rows with
 * DBAL inside the active-playthrough transaction; the mapping is read-only and
 * declares columns only.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_narrator_definition')]
class AbstractNarratorDefinition
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Id]
    #[ORM\Column(name: 'narrator_id', type: 'guid')]
    protected string $narratorId;

    #[ORM\Id]
    #[ORM\Column(name: 'definition_id', type: 'guid')]
    protected string $definitionId;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $settings;
}
