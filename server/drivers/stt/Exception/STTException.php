<?php

/**
 * Base class for every failure raised by the speech-to-text driver layer.
 */
declare(strict_types=1);

namespace Chim\Drivers\Stt\Exception;

use RuntimeException;

class STTException extends RuntimeException
{
}
