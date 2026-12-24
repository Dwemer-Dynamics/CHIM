<?php

declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_itt_connector')]
class AbstractIttConnector
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    protected ?int $id = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $driver = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $label = null;

    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $metadata = null;

    #[ORM\Column(name: 'api_badge_id', type: 'integer', nullable: true)]
    protected ?int $apiBadgeId = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $url = null;
}
