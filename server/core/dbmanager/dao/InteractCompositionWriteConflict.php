<?php

/**
 * Marks a composition write that lost the row, so the whole batch rolls back together.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use RuntimeException;

final class InteractCompositionWriteConflict extends RuntimeException
{
    /**
     * Records which change lost the row.
     */
    public function __construct(
        public readonly int $index,
        public readonly string $id,
    ) {
        parent::__construct('interact_composition_write_conflict');
    }
}
