<?php

/** Stores authored reusable biographies outside save-dependent NPC state. */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_npc_biography_template')]
#[ORM\UniqueConstraint(name: 'core_npc_bio_template_name_key', columns: ['name_key'])]
#[ORM\UniqueConstraint(name: 'core_npc_bio_template_active_target', columns: ['target_key'], options: ['where' => 'enabled = 1 AND deleted = 0'])]
#[ORM\Index(name: 'core_npc_bio_template_target_idx', columns: ['target_key'])]
class AbstractNpcBiographyTemplate
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    protected string $id;

    #[ORM\Column(type: 'string', length: 128)]
    protected string $name;

    #[ORM\Column(name: 'name_key', type: 'string', length: 128)]
    protected string $nameKey;

    #[ORM\Column(name: 'target_key', type: 'string', length: 64, nullable: true)]
    protected ?string $targetKey = null;

    #[ORM\Column(type: 'integer')]
    protected int $revision = 1;

    #[ORM\Column(type: 'integer')]
    protected int $enabled = 0;

    #[ORM\Column(type: 'integer')]
    protected int $deleted = 0;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $document = [];

    // Where the template came from: 'manual' (typed or copied in the editor) or 'import' (an uploaded file).
    #[ORM\Column(type: 'text', options: ['default' => 'manual'])]
    protected string $origin = 'manual';
}
