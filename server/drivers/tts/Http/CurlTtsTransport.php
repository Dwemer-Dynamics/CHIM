<?php

/**
 * Opens real HTTP connections for TTS drivers using cURL.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Http;

final class CurlTtsTransport implements TTSHttpTransportInterface
{
    /**
     * Starts the request and returns the running connection.
     */
    public function open(TTSHttpRequest $request): TTSHttpConnectionInterface
    {
        return CurlTtsConnection::start($request);
    }
}
