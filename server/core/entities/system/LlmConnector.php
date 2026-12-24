<?php

/**
 * Represents an LLM connector used by application code.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\LlmConnectorDAO;
use Chim\Core\Entities\Base\AbstractLlmConnector;

class LlmConnector extends AbstractLlmConnector
{
    use CopiesMappedEntity;

    /**
     * Returns the LLM connector with the given identifier, or null when it does not exist.
     */
    public static function findById(int $id): ?self
    {
        $connector = LlmConnectorDAO::find($id);

        return $connector === null ? null : self::copyOf($connector);
    }

    /**
     * Returns every LLM connector, for read-only listings such as the distro assistant's.
     *
     * @return list<self>
     */
    public static function listAll(): array
    {
        return array_values(array_map(static fn (AbstractLlmConnector $row): self => self::copyOf($row), LlmConnectorDAO::findAll()));
    }

    /**
     * Returns the requested connectors that exist, keyed by id.
     *
     * One query. Missing ids are absent. No provider is contacted.
     *
     * @param list<int> $ids
     * @return array<int, self>
     */
    public static function findByIds(array $ids): array
    {
        $wanted = [];
        foreach ($ids as $id) {
            if (is_int($id) && $id > 0) {
                $wanted[$id] = $id;
            }
        }
        $found = [];
        foreach ($wanted === [] ? [] : LlmConnectorDAO::findByIds(array_values($wanted)) as $connector) {
            $copy = self::copyOf($connector);
            $found[(int) $copy->getId()] = $copy;
        }

        return $found;
    }
}
