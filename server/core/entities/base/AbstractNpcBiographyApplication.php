<?php

/** Keeps the template revision used for one newly created NPC outside save history. */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_npc_biography_application')]
class AbstractNpcBiographyApplication
{
    #[ORM\Id]
    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Column(name: 'template_id', type: 'string', length: 36)]
    protected string $templateId;

    #[ORM\Column(name: 'template_revision', type: 'integer')]
    protected int $templateRevision;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $report = [];
}
