<?php

/**
 * Transcribes speech with the legacy local Whisper service (POST /api/v0/transcribe, multipart, JSON answer).
 *
 * The service takes one multipart field, "audio_file", and answers a JSON object
 * whose "text" is the transcript; any other fields it adds are ignored. It needs
 * no key and takes no language, model or hint. The URL is the endpoint itself,
 * such as http://127.0.0.1:9876/api/v0/transcribe; nothing is added to it.
 */
declare(strict_types=1);

namespace Chim\Drivers\Stt\Drivers;

use Chim\Drivers\Stt\Exception\STTException;
use Chim\Drivers\Stt\STTDriverInterface;
use CURLStringFile;
use stdClass;

final class LocalWhisperDriver implements STTDriverInterface
{
    public const NAME = 'localwhisper';
    // Nesting allowed in the answer, enough for segment and word details the service may add.
    private const MAX_JSON_DEPTH = 32;

    /**
     * Keeps the endpoint and time limit already checked by STTWrapper::fromConnector().
     */
    public function __construct(
        private readonly string $url,
        private readonly int $timeoutSeconds,
    ) {
    }

    /**
     * Returns the driver name stored in core_stt_connector.driver.
     */
    public function getName(): string
    {
        return self::NAME;
    }

    /**
     * Sends the recording as the "audio_file" field and returns the answer's "text", which may be empty.
     *
     * The service cannot be told the language, so $language is not sent. The audio
     * goes from memory, so no temporary file is written. One attempt only.
     *
     * @throws STTException When the service cannot be reached, fails, times out, or answers without text.
     */
    public function transcribe(string $wav, ?string $language): string
    {
        $fields = ['audio_file' => new CURLStringFile($wav, 'speech.wav', 'audio/wav')];
        // "Expect:" stops cURL from waiting for a 100 Continue before sending the audio.
        $body = TranscriptionHttpClient::post($this->url, $fields, ['Accept: application/json', 'Expect:'], $this->timeoutSeconds);

        $answer = json_decode($body, false, self::MAX_JSON_DEPTH);
        if (!$answer instanceof stdClass || !is_string($answer->text ?? null)) {
            throw new STTException('The speech provider answered without a text field.');
        }

        return $answer->text;
    }
}
