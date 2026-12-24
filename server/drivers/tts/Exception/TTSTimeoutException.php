<?php

/**
 * Reports a TTS request that took longer than its configured time limits.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Exception;

class TTSTimeoutException extends TTSException
{
}
