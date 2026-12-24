<?php

/**
 * Reports an operation, such as voice cloning, that the selected TTS driver does not offer.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Exception;

class TTSUnsupportedOperationException extends TTSException
{
}
