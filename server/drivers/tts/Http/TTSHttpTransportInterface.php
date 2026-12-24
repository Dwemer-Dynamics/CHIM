<?php

/**
 * Opens HTTP connections for TTS drivers, so tests can replace the network.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Http;

use Chim\Drivers\Tts\Exception\TTSRequestException;

interface TTSHttpTransportInterface
{
    /**
     * Starts sending the request and returns a connection that delivers the reply.
     *
     * @throws TTSRequestException When the request cannot be started.
     */
    public function open(TTSHttpRequest $request): TTSHttpConnectionInterface;
}
