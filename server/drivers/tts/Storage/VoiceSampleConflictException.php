<?php

/**
 * Reports that a voice sample was not stored because the current one is not the sample the caller saw.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Storage;

use RuntimeException;

final class VoiceSampleConflictException extends RuntimeException
{
    /**
     * @param string $voiceId The normalized voice name.
     * @param string|null $currentSha256 The SHA-256 of the sample kept, or null when the voice has none.
     */
    public function __construct(public readonly string $voiceId, public readonly ?string $currentSha256)
    {
        parent::__construct("The voice sample \"{$voiceId}\" changed since it was read; it was kept.");
    }
}
