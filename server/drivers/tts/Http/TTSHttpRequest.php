<?php

/**
 * Describes one HTTP request to a TTS provider together with its time and size limits.
 * GET and POST are the speech methods; DELETE is used by TTS Studio voice removal.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Http;

use InvalidArgumentException;
use SensitiveParameter;
use SensitiveParameterValue;

final class TTSHttpRequest
{
    // Headers carry the API key, so they are wrapped to keep them out of dumps and exports.
    private readonly SensitiveParameterValue $headers;

    /**
     * Creates the request. Header values may contain secrets and are never dumped.
     *
     * A GET or DELETE request has no body; a POST request sends the body as given.
     *
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        #[SensitiveParameter] array $headers,
        public readonly string $body,
        public readonly float $connectTimeout,
        public readonly float $totalTimeout,
        public readonly int $maxResponseBytes,
    ) {
        if (!in_array($method, ['GET', 'POST', 'DELETE'], true)) {
            throw new InvalidArgumentException("Unsupported HTTP method \"{$method}\"; use GET, POST or DELETE.");
        }
        if ($method === 'DELETE' && $body !== '') {
            throw new InvalidArgumentException('A DELETE request cannot send a body.');
        }

        $this->headers = new SensitiveParameterValue($headers);
    }

    /**
     * Returns the request headers, keyed by header name.
     *
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers->getValue();
    }
}
