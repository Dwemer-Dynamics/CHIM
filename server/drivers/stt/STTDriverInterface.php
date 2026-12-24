<?php

/**
 * The operation every speech-to-text driver offers, so the wrapper can use any provider the same way.
 */
declare(strict_types=1);

namespace Chim\Drivers\Stt;

use Chim\Drivers\Stt\Exception\STTException;

interface STTDriverInterface
{
    /**
     * Returns the driver name stored in core_stt_connector.driver, such as "openai".
     */
    public function getName(): string;

    /**
     * Returns the words spoken in a validated SpeechWav recording, as the provider wrote them.
     *
     * @param string|null $language Language code such as "en", or null to let the provider detect it.
     * @throws STTException When the provider cannot be reached, fails, times out, or answers without text.
     */
    public function transcribe(string $wav, ?string $language): string;
}
