<?php

/**
 * Represents a TTS connector used by application code.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\TtsConnectorDAO;
use Chim\Core\Entities\Base\AbstractTtsConnector;
use LogicException;

class TtsConnector extends AbstractTtsConnector
{
    use CopiesMappedEntity;

    /**
     * Returns the TTS connector with the given identifier, or null when it does not exist.
     */
    public static function findById(int $id): ?self
    {
        $connector = TtsConnectorDAO::find($id);

        return $connector === null ? null : self::copyOf($connector);
    }

    /** Returns the saved connectors as application entities. */
    public static function listAll(): array
    {
        return array_map(static fn (AbstractTtsConnector $row): self => self::copyOf($row), TtsConnectorDAO::findAll());
    }

    /**
     * Saves the changes made to this connector, such as new metadata.
     *
     * The values are written onto the connector Doctrine tracks for the same ID,
     * and that one is saved.
     *
     * @throws LogicException When the connector was never stored or no longer exists.
     */
    public function save(): void
    {
        $id = $this->getId() ?? throw new LogicException('Only stored TTS connectors can be saved; creating new ones is not supported yet.');
        $stored = TtsConnectorDAO::find($id) ?? throw new LogicException("TTS connector #{$id} no longer exists.");

        $this->copyValuesTo($stored);
        TtsConnectorDAO::save($stored);
    }
}
