<?php

/**
 * Transcribes completed WAVs or opt-in live NPC speech through Deepgram.
 *
 * For completed takes the whole recording is the request body (Content-Type: audio/wav). The model,
 * the optional language and the hint terms go in the query string; each hint
 * term is one repeated "keyterm" value, encoded per RFC 3986. The key is sent as
 * stored, after "Authorization: Token"; it is never logged or stored here. The
 * transcript is results.channels[0].alternatives[0].transcript. STTWrapper only
 * accepts the fixed Deepgram endpoint, and redirects are not followed, so the
 * key and the audio go nowhere else.
 */
declare(strict_types=1);

namespace Chim\Drivers\Stt\Drivers;

use Chim\Drivers\Stt\Exception\STTConfigurationException;
use Chim\Drivers\Stt\Exception\STTException;
use Chim\Drivers\Stt\STTDriverInterface;
use Chim\Drivers\Stt\STTWrapper;

final class DeepgramTranscriptionDriver implements STTDriverInterface
{
    public const NAME = 'deepgram';
    // The only endpoint a Deepgram connector may use; STTWrapper refuses any other URL.
    public const ENDPOINT = 'https://api.deepgram.com/v1/listen';
    public const DEFAULT_MODEL = 'nova-3';
    // Deepgram documents keyterm prompting for its Nova-3 models only, so other models get no keyterm.
    private const KEYTERM_MODEL_PREFIX = 'nova-3';
    // Nesting allowed in the answer, enough for word timings and the metadata Deepgram adds.
    private const MAX_JSON_DEPTH = 32;
    // Model names and language codes are short identifiers such as "nova-3-general" or "en-US".
    private const IDENTIFIER_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/';

    /**
     * Keeps settings already checked by STTWrapper::fromConnector().
     *
     * $terms are the hint terms in order (the listener name and vocabulary),
     * already bounded by the wrapper; they become repeated keyterm values.
     *
     * @param list<string> $terms
     * @throws STTConfigurationException When the model, the language, the key or the terms cannot be used.
     */
    public function __construct(
        private readonly string $url,
        private readonly string $model,
        private readonly string $apiKey,
        private readonly int $timeoutSeconds,
        private readonly array $terms = [],
    ) {
        if (preg_match(self::IDENTIFIER_PATTERN, $model) !== 1) {
            throw new STTConfigurationException('The Deepgram speech driver needs a model name such as "nova-3".');
        }
        // A key with a control character could break the header, so it is refused rather than sent.
        if ($apiKey === '' || preg_match('/[\x00-\x1F\x7F]/', $apiKey) === 1) {
            throw new STTConfigurationException('The Deepgram speech driver needs an API badge with a usable key.');
        }
        if (!array_is_list($terms) || count($terms) > STTWrapper::MAX_VOCABULARY_TERMS) {
            throw new STTConfigurationException(
                'The Deepgram speech driver takes a list of at most ' . STTWrapper::MAX_VOCABULARY_TERMS . ' hint terms.'
            );
        }
        foreach ($terms as $index => $term) {
            if (!is_string($term) || strlen($term) > STTWrapper::MAX_VOCABULARY_TERM_BYTES) {
                throw new STTConfigurationException(
                    "Deepgram hint term {$index} is not a string of at most " . STTWrapper::MAX_VOCABULARY_TERM_BYTES . ' bytes.'
                );
            }
        }
    }

    /**
     * Tells whether a language code can be placed in the query string as written.
     */
    public static function isUsableLanguage(string $language): bool
    {
        // Codes such as "en", "en-US" or "multi"; anything else is refused when the connector is loaded.
        return preg_match(self::IDENTIFIER_PATTERN, $language) === 1;
    }

    /**
     * Returns the driver name stored in core_stt_connector.driver.
     */
    public function getName(): string
    {
        return self::NAME;
    }

    /**
     * Sends the recording as the raw request body and returns the first transcript, which may be empty.
     *
     * The query carries the model, punctuation, the language when given and,
     * for Nova-3 models, one keyterm per hint term. One attempt only; nothing
     * is written to disk or logged. An empty transcript means nothing was
     * heard; an answer without the nested transcript string is a failure.
     *
     * @throws STTException When the provider cannot be reached, fails, times out, or answers without a transcript.
     */
    public function transcribe(string $wav, ?string $language): string
    {
        $body = TranscriptionHttpClient::post($this->url . '?' . $this->query($language), $wav, [
            'Content-Type: audio/wav',
            'Accept: application/json',
            'Authorization: Token ' . $this->apiKey,
            // "Expect:" stops cURL from waiting for a 100 Continue before sending the audio.
            'Expect:',
        ], $this->timeoutSeconds);

        $answer = json_decode($body, true, self::MAX_JSON_DEPTH);
        $transcript = is_array($answer) ? ($answer['results']['channels'][0]['alternatives'][0]['transcript'] ?? null) : null;
        if (!is_string($transcript)) {
            throw new STTException('The speech provider answered without a results.channels[0].alternatives[0].transcript field.');
        }

        return $transcript;
    }

    /** Limit live audio to Nova-3. Other models keep their existing WAV path. */
    public function supportsStreaming(): bool
    {
        return $this->model === self::DEFAULT_MODEL;
    }

    /**
     * Keep authentication on the server and reuse the same language and vocabulary.
     * @param resource $input
     */
    public function transcribeStream($input, ?string $language): string
    {
        return (new DeepgramStream())->transcribe($input, $this->query($language), $this->apiKey);
    }

    /** Build identical model and recognition hints for live and recorded audio. */
    private function query(?string $language): string
    {
        $query = ['model=' . rawurlencode($this->model), 'punctuate=true'];
        if ($language !== null) {
            $query[] = 'language=' . rawurlencode($language);
        }
        if (str_starts_with(strtolower($this->model), self::KEYTERM_MODEL_PREFIX)) {
            foreach ($this->terms as $term) {
                // rawurlencode follows RFC 3986, so a space is %20 and every reserved character is escaped.
                $query[] = 'keyterm=' . rawurlencode($term);
            }
        }

        return implode('&', $query);
    }
}
