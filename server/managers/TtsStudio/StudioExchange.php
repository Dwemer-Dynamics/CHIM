<?php

/**
 * Sends one bounded Studio administration request through the TTS HTTP transport.
 *
 * Speech uses the same transport. DELETE is only for removing a provider voice.
 * The reply is kept only up to the given size and is never logged here.
 */
declare(strict_types=1);

namespace Chim\Managers\TtsStudio;

use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\Http\TTSHttpRequest;
use Chim\Drivers\Tts\Http\TTSHttpTransportInterface;
use DomainException;

final class StudioExchange
{
    public function __construct(private readonly TTSHttpTransportInterface $transport)
    {
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, error: ?string, content_type: string, headers: array<string, ?string>}
     */
    public function send(
        string $method,
        string $url,
        array $headers,
        string $body,
        float $connectTimeout,
        float $totalTimeout,
        int $maxBytes,
        array $keepHeaders = [],
    ): array {
        try {
            $connection = $this->transport->open(new TTSHttpRequest(
                $method,
                $url,
                $headers,
                $body,
                $connectTimeout,
                $totalTimeout,
                $maxBytes,
            ));
        } catch (TTSException) {
            throw new DomainException('provider_failed');
        }

        $payload = '';
        try {
            while (!$connection->isFinished()) {
                $payload .= $connection->read(0.1);
                if (strlen($payload) > $maxBytes) {
                    throw new DomainException('too_large');
                }
            }
            $kept = [];
            foreach ($keepHeaders as $name) {
                $kept[$name] = $connection->getHeader($name);
            }

            return [
                'status' => $connection->getStatusCode(),
                'body' => $payload,
                'error' => $connection->getError(),
                'content_type' => $connection->getContentType(),
                'headers' => $kept,
            ];
        } finally {
            $connection->close();
        }
    }
}
