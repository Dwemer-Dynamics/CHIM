<?php

/**
 * Raised inside an edit undo when an archived row cannot come back as it was; the undo is then refused as a conflict.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use RuntimeException;

final class EditArchiveConflict extends RuntimeException
{
}
