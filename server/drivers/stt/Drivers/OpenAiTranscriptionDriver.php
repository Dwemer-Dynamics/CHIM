<?php

/**
 * Transcribes speech with an OpenAI-compatible transcription endpoint (multipart POST, JSON answer).
 *
 * Works with OpenAI's /v1/audio/transcriptions and with local servers that copy
 * it, such as parakeet-api-server, faster-whisper-server, speaches and
 * whisper.cpp's server. The URL is the endpoint itself; nothing is added to it
 * and redirects are not followed.
 */
declare(strict_types=1);

namespace Chim\Drivers\Stt\Drivers;

use Chim\Drivers\Stt\Exception\STTException;
use Chim\Drivers\Stt\STTDriverInterface;
use CURLStringFile;

final class OpenAiTranscriptionDriver implements STTDriverInterface
{
    public const NAME = 'openai';

    /**
     * Keeps settings already checked by STTWrapper::fromConnector().
     *
     * $prompt is the optional vocabulary hint ("Term, Term"); null or '' sends no prompt field.
     */
    public function __construct(
        private readonly string $url,
        private readonly string $model,
        private readonly string $apiKey,
        private readonly int $timeoutSeconds,
        private readonly ?string $prompt = null,
    ) {
    }

    /**
     * Returns the driver name stored in core_stt_connector.driver.
     */
    public function getName(): string
    {
        return self::NAME;
    }

    /** Only the unkeyed Dwemer Parakeet connector may receive speculative WAVs. */
    public function isParakeet(): bool
    {
        return $this->model === 'parakeet-tdt-0.6b-v3' && $this->apiKey === ''
            && parse_url($this->url, PHP_URL_PATH) === '/v1/audio/transcriptions';
    }

    /**
     * Sends the recording as the "file" field of a multipart form and returns the answer's "text".
     *
     * A configured vocabulary goes as the "prompt" field; the provider may use it,
     * ignore it or refuse it, and a refusal is reported like any other failure.
     *
     * The audio goes from memory (CURLStringFile), so no temporary file is written,
     * and neither the audio nor the key is ever logged. TranscriptionHttpClient
     * makes the one attempt: a failure is reported, not retried. An empty "text"
     * is returned as it is; an answer without "text" is a failure.
     *
     * @throws STTException When the provider cannot be reached, fails, times out, or answers without text.
     */
    public function transcribe(string $wav, ?string $language): string
    {
        $fields = [
            'file' => new CURLStringFile($wav, 'speech.wav', 'audio/wav'),
            'model' => $this->model,
            'response_format' => 'json',
        ];
        if ($language !== null) {
            $fields['language'] = $language;
        }
        if ($this->prompt !== null && $this->prompt !== '') {
            $fields['prompt'] = $this->prompt;
        }
        // "Expect:" stops cURL from waiting for a 100 Continue before sending the audio.
        $headers = ['Accept: application/json', 'Expect:'];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }

        $body = TranscriptionHttpClient::post($this->url, $fields, $headers, $this->timeoutSeconds);

        $answer = json_decode($body, true, 8);
        if (!is_array($answer) || !is_string($answer['text'] ?? null)) {
            throw new STTException('The speech provider answered without a text field.');
        }

        return $answer['text'];
    }
}
