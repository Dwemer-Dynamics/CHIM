<?php

/**
 * Marks a metadata write that lost the row to another transaction, so the batch rolls back together.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use RuntimeException;

final class ActionMetadataWriteConflict extends RuntimeException
{
    public function __construct(
        public readonly int $index,
        public readonly string $owner,
        public readonly string $id,
    ) {
        parent::__construct('action_metadata_write_conflict');
    }
}
