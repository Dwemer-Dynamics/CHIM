<?php

/**
 * One value a plugin keeps under a key, through PluginContext::globalStore().
 *
 * The store is not part of the save timeline: loading a save does not change
 * it. Data that must follow saves belongs in core_npc.plugins_data.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_plugin_store')]
class AbstractPluginStoreItem
{
    #[ORM\Id]
    #[ORM\Column(name: 'plugin_id', type: 'text')]
    protected string $pluginId;

    #[ORM\Id]
    #[ORM\Column(name: 'store_key', type: 'text')]
    protected string $storeKey;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected mixed $value = null;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;
}
