<?php

/** Runtime access to a profile's configured image-to-text connector. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\IttConnectorDAO;
use Chim\Core\Entities\Base\AbstractIttConnector;

class IttConnector extends AbstractIttConnector
{
    use CopiesMappedEntity;

    /** Reads the exact connector selected by the profile. */
    public static function findById(int $id): ?self
    {
        $connector = IttConnectorDAO::find($id);

        return $connector === null ? null : self::copyOf($connector);
    }

    /** Returns the connector's id, or null before it is stored. */
    public function getId(): ?int
    {
        return $this->id;
    }

    /** Returns the fields used by the vision driver without resolving secrets. */
    public function settings(): array
    {
        return [
            'driver' => $this->driver,
            'url' => $this->url,
            'model' => $this->metadata['model'] ?? null,
            'badgeId' => $this->apiBadgeId,
        ];
    }
}
