<?php

/** Persisted music options. Only local music servers have an editable origin. */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_music_connector')]
class AbstractMusicConnector
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    protected ?int $id = null;

    #[ORM\Column(type: 'text')]
    protected string $label = '';

    #[ORM\Column(type: 'text')]
    protected string $driver = '';

    #[ORM\Column(type: 'text')]
    protected string $model = '';

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $url = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    protected ?int $duration = null;

    #[ORM\Column(type: 'text')]
    protected string $style = '';

    #[ORM\Column(type: 'text')]
    protected string $conversion = 'off';
}
