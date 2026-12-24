<?php

/**
 * One SQL migration file of a plugin that was already run on this database.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_plugin_migrations')]
class AbstractPluginMigration
{
    #[ORM\Id]
    #[ORM\Column(name: 'plugin_id', type: 'text')]
    protected string $pluginId;

    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $name;

    #[ORM\Column(name: 'applied_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $appliedAt;
}
