<?php

/** A script used a variable holding a reference the game no longer has after a load (stale_ref). */
declare(strict_types=1);

namespace Chim\Managers\NpcPlanManager;

use RuntimeException;

final class StaleReferenceException extends RuntimeException
{
}
