<?php

/**
 * Names one immutable narrator manifest token for application code.
 *
 * Manifests are appended and read only through NarratorBranches.
 * This class adds no second way to save the rows.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\Entities\Base\AbstractNarratorCheckpoint;

final class NarratorCheckpoint extends AbstractNarratorCheckpoint
{
}
