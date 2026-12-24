<?php

/**
 * Thrown when a backup is asked for while another one is running.
 */
declare(strict_types=1);

namespace Chim\Managers\DatabaseBackups;

final class BackupBusy extends \RuntimeException
{
}
