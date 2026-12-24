<?php

/** The turn expired or lost its owner before acquiring a generation slot. */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use DomainException;

final class GenerationCancelled extends DomainException {
}
