<?php

/** Maps a named snapshot of native profile settings; it is separate from profiles and their transfer files. */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_profile_settings_preset')]
#[ORM\UniqueConstraint(name: 'core_profile_settings_preset_name_key', columns: ['name_key'])]
class AbstractProfileSettingsPreset
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    protected int $id;

    #[ORM\Column(type: 'string', length: 60)]
    protected string $name;

    #[ORM\Column(name: 'name_key', type: 'string', length: 180)]
    protected string $nameKey;

    #[ORM\Column(type: 'integer')]
    protected int $revision = 1;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $snapshot = [];

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;
}
