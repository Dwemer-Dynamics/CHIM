<?php

/** Distinguish shared model contention from a failed request. */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Exception;

/** Normal contention. No provider failed and a worker can retry from its existing source. */
final class ModelDeferred extends DriverException
{
}
