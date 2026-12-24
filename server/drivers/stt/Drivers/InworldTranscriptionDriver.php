<?php

/**
 * Transcribes speech with Inworld's synchronous speech-to-text endpoint (JSON POST, JSON answer).
 *
 * The whole recording goes base64-encoded in one JSON request with the chosen
 * model (such as "inworld/inworld-stt-1"), and the answer's
 * transcription.transcript is the text. The key is sent as stored, after
 * "Authorization: Basic"; it is never encoded, logged or stored here. The URL is
 * the endpoint itself; nothing is added to it and redirects are not followed.
 */
declare(strict_types=1);

namespace Chim\Drivers\Stt\Drivers;

use Chim\Drivers\Stt\Exception\STTConfigurationException;
use Chim\Drivers\Stt\Exception\STTException;
use Chim\Drivers\Stt\SpeechWav;
use Chim\Drivers\Stt\STTDriverInterface;
use Chim\Drivers\Stt\STTWrapper;
use Chim\Lib\Logger;
use stdClass;

final class InworldTranscriptionDriver implements STTDriverInterface
{
    public const NAME = 'inworld';
    // Nesting allowed in the answer, enough for word timings and other details Inworld may add.
    private const MAX_JSON_DEPTH = 32;
    // A hint term Inworld accepts: Unicode letters and digits, ASCII spaces and . , ' ( ) : ! ? ; -
    private const SUPPORTED_TERM_PATTERN = "/^[\\p{L}\\p{N} .,'():!?;\\-]+$/u";

    /**
     * Keeps settings already checked by STTWrapper::fromConnector().
     *
     * $terms are the hint terms in order (the listener name and vocabulary), sent
     * as "prompts"; terms with characters Inworld does not accept are left out at
     * each call. The list itself must stay within the wrapper's vocabulary limits.
     *
     * @param list<string> $terms
     * @throws STTConfigurationException When the model, the key or the terms cannot be used.
     */
    public function __construct(
        private readonly string $url,
        private readonly string $model,
        private readonly string $apiKey,
        private readonly int $timeoutSeconds,
        private readonly array $terms = [],
    ) {
        if ($model === '') {
            throw new STTConfigurationException('The Inworld speech driver needs a model, such as "inworld/inworld-stt-1".');
        }
        // A key with a control character could break the header, so it is refused rather than sent.
        if ($apiKey === '' || preg_match('/[\x00-\x1F\x7F]/', $apiKey) === 1) {
            throw new STTConfigurationException('The Inworld speech driver needs an API badge with a usable key.');
        }
        if (!array_is_list($terms) || count($terms) > STTWrapper::MAX_VOCABULARY_TERMS) {
            throw new STTConfigurationException(
                'The Inworld speech driver takes a list of at most ' . STTWrapper::MAX_VOCABULARY_TERMS . ' hint terms.'
            );
        }
        foreach ($terms as $index => $term) {
            if (!is_string($term) || strlen($term) > STTWrapper::MAX_VOCABULARY_TERM_BYTES) {
                throw new STTConfigurationException(
                    "Inworld hint term {$index} is not a string of at most " . STTWrapper::MAX_VOCABULARY_TERM_BYTES . ' bytes.'
                );
            }
        }
    }

    /**
     * Returns the driver name stored in core_stt_connector.driver.
     */
    public function getName(): string
    {
        return self::NAME;
    }

    /**
     * Sends the whole recording in one JSON request and returns transcription.transcript, which may be empty.
     *
     * The audio is the full WAV, base64-encoded, with the format SpeechWav
     * guarantees. A language, when given, and the supported hint terms are added;
     * with no supported term there is no "prompts" field. How many terms were left
     * out is logged, never the terms. One attempt only; nothing is written to disk.
     *
     * @throws STTException When the provider cannot be reached, fails, times out, or answers without a transcript.
     */
    public function transcribe(string $wav, ?string $language): string
    {
        $prompts = array_values(array_filter(
            $this->terms,
            static fn (string $term): bool => preg_match(self::SUPPORTED_TERM_PATTERN, $term) === 1
        ));
        $leftOut = count($this->terms) - count($prompts);
        if ($leftOut > 0) {
            Logger::log(Logger::INFO, 'InworldTranscriptionDriver', "Left out {$leftOut} hint term(s) with characters Inworld does not accept.");
        }

        $config = [
            'modelId' => $this->model,
            'audioEncoding' => 'AUTO_DETECT',
            'sampleRateHertz' => SpeechWav::SAMPLE_RATE,
            'numberOfChannels' => 1,
        ];
        if ($language !== null) {
            $config['language'] = $language;
        }
        if ($prompts !== []) {
            $config['prompts'] = $prompts;
        }
        $request = json_encode(
            ['transcribeConfig' => $config, 'audioData' => ['content' => base64_encode($wav)]],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if ($request === false) {
            throw new STTException('The Inworld speech request could not be encoded as JSON.');
        }

        $body = TranscriptionHttpClient::post($this->url, $request, [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Basic ' . $this->apiKey,
            // "Expect:" stops cURL from waiting for a 100 Continue before sending the audio.
            'Expect:',
        ], $this->timeoutSeconds);

        $answer = json_decode($body, false, self::MAX_JSON_DEPTH);
        $transcription = $answer instanceof stdClass ? ($answer->transcription ?? null) : null;
        if (!$transcription instanceof stdClass || !is_string($transcription->transcript ?? null)) {
            throw new STTException('The speech provider answered without a transcription.transcript field.');
        }

        return $transcription->transcript;
    }
}
