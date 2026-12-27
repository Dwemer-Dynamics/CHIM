<?php

/**
 * The single entry point application code uses to turn a push-to-talk recording into text.
 *
 * Speech input uses the STT connector chosen by the global stt.connector_id
 * setting (see drivers/stt/PLAN.md). The endpoint comes only from that stored
 * connector, never from a request. The caller boots the database first. The
 * caller may add the listener's name to the provider hint when it transcribes.
 * Each driver gets the hint in its own form: an OpenAI-compatible endpoint a
 * "Term, Term" prompt, Inworld a list of terms, Deepgram repeated keyterm
 * values, the local Whisper service none.
 */
declare(strict_types=1);

namespace Chim\Drivers\Stt;

use Chim\Core\Entities\Base\AbstractMediaRequestLog;
use Chim\Core\Entities\System\ApiBadge;
use Chim\Core\Entities\System\MediaRequestLog;
use Chim\Lib\SharedKeyUnavailableException;
use Chim\Core\Entities\System\SttConnector;
use Chim\Drivers\Stt\Drivers\DeepgramTranscriptionDriver;
use Chim\Drivers\Stt\Drivers\InworldTranscriptionDriver;
use Chim\Drivers\Stt\Drivers\LocalWhisperDriver;
use Chim\Drivers\Stt\Drivers\OpenAiTranscriptionDriver;
use Chim\Drivers\Stt\Exception\STTConfigurationException;
use Chim\Drivers\Stt\Exception\STTException;
use Closure;
use Throwable;

final class STTWrapper
{
    /** Lists the runtime-supported driver identifiers for configuration forms. */
    public static function driverNames(): array
    {
        return self::DRIVERS;
    }

    // The longest transcript passed on, in characters; the DLL's chat line limit is the same.
    public const MAX_TRANSCRIPT_CHARACTERS = 1000;
    public const DEFAULT_TIMEOUT_SECONDS = 15;
    public const MAX_TIMEOUT_SECONDS = 20;
    /** Stored connector metadata no longer sets the provider time limit. */
    private const RETIRED_TIMEOUT_METADATA_KEY = 'timeout_seconds';
    // Limits of metadata.vocabulary, the optional names sent to the provider as a hint.
    // The raw limits are checked first, so oversized input is refused before any other work.
    public const MAX_VOCABULARY_RAW_ENTRIES = 64;
    public const MAX_VOCABULARY_RAW_ENTRY_BYTES = 256;
    public const MAX_VOCABULARY_TERM_BYTES = 64;
    public const MAX_VOCABULARY_TERMS = 32;
    public const MAX_VOCABULARY_PROMPT_BYTES = 512;
    private const VOCABULARY_SEPARATOR = ', ';
    // The fixed terms the original CHIM prompt put after the character's name, in its order.
    private const LISTENER_HINT_TERMS = ['Dragonborn', 'Whiterun'];

    // Driver names allowed in core_stt_connector.driver; driverFactory() creates each one.
    private const DRIVERS = [
        OpenAiTranscriptionDriver::NAME,
        LocalWhisperDriver::NAME,
        InworldTranscriptionDriver::NAME,
        DeepgramTranscriptionDriver::NAME,
    ];
    // Drivers whose provider needs metadata.model; the local Whisper service takes none, Deepgram defaults to Nova-3.
    private const MODEL_DRIVERS = [OpenAiTranscriptionDriver::NAME, InworldTranscriptionDriver::NAME];
    // Metadata the local Whisper service cannot be given; a value there refuses the connector.
    private const LOCAL_WHISPER_REFUSED_METADATA = ['model', 'language', 'vocabulary'];

    /**
     * Keeps an already checked connector; use fromConnectorId() or fromConnector().
     *
     * $createDriver makes the driver for one call from that call's hint terms,
     * so the hint can start with the listener's name. $vocabularyTerms is the
     * checked metadata.vocabulary, in order and without repeats.
     *
     * @param Closure(list<string>): STTDriverInterface $createDriver
     * @param list<string> $vocabularyTerms
     */
    private function __construct(
        private readonly Closure $createDriver,
        private readonly ?string $language,
        private readonly array $vocabularyTerms,
        private readonly ?int $connectorId,
        private readonly string $driverName,
        private readonly string $model,
    ) {
    }

    /**
     * Loads the chosen STT connector from the database and creates a wrapper for it.
     *
     * 0 means speech input is turned off. A chosen connector that no longer
     * exists is an error too; no other connector is used in its place.
     *
     * @throws STTConfigurationException When speech input is off or the connector cannot be used.
     */
    public static function fromConnectorId(int $connectorId): self
    {
        if ($connectorId === 0) {
            throw new STTConfigurationException(
                'Speech input is turned off: stt.connector_id is 0. Create an STT connector and set stt.connector_id to its ID.'
            );
        }
        $connector = SttConnector::findById($connectorId);
        if ($connector === null) {
            throw new STTConfigurationException("STT connector #{$connectorId} chosen by stt.connector_id does not exist.");
        }

        return self::fromConnector($connector);
    }

    /**
     * Creates a wrapper for a connector, selecting the driver named in its "driver" column.
     *
     * The URL, the model, the vocabulary and the badge are checked here, before
     * the route looks at the recording, so a connector that cannot be used is
     * refused even for a silent recording; there is no fallback. The provider
     * time limit is DEFAULT_TIMEOUT_SECONDS. A stored timeout_seconds is ignored.
     *
     * @throws STTConfigurationException When the connector cannot be used.
     */
    public static function fromConnector(SttConnector $connector): self
    {
        $name = 'STT connector #' . ($connector->getId() ?? 'new');
        $driver = strtolower(trim((string) $connector->getDriver()));
        if (!in_array($driver, self::DRIVERS, true)) {
            throw new STTConfigurationException(
                "{$name} has driver \"{$driver}\"; supported drivers are " . implode(', ', self::DRIVERS) . '.'
            );
        }

        $url = trim((string) $connector->getUrl());
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        if (
            filter_var($url, FILTER_VALIDATE_URL) === false
            || !in_array($scheme, ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new STTConfigurationException("{$name} needs a full http:// or https:// endpoint URL without credentials.");
        }
        // The Deepgram key may only travel to Deepgram's own endpoint, so no other URL is accepted for it.
        if ($driver === DeepgramTranscriptionDriver::NAME && $url !== DeepgramTranscriptionDriver::ENDPOINT) {
            throw new STTConfigurationException("{$name} uses Deepgram, whose URL must be " . DeepgramTranscriptionDriver::ENDPOINT . '.');
        }

        $metadata = $connector->getMetadata() ?? [];
        if ($driver === LocalWhisperDriver::NAME) {
            // The service is set up on its own side; a value it would silently ignore is refused instead.
            foreach (self::LOCAL_WHISPER_REFUSED_METADATA as $key) {
                $value = $metadata[$key] ?? null;
                if (!in_array(is_string($value) ? trim($value) : $value, [null, '', []], true)) {
                    throw new STTConfigurationException(
                        "{$name} uses the local Whisper service, which takes no metadata.{$key}; remove it."
                    );
                }
            }
        }
        // Metadata is free-form JSON, so values that are not text count as missing.
        $model = is_scalar($metadata['model'] ?? null) ? trim((string) $metadata['model']) : '';
        if ($model === '' && $driver === DeepgramTranscriptionDriver::NAME) {
            $model = DeepgramTranscriptionDriver::DEFAULT_MODEL;
        }
        if ($model === '' && in_array($driver, self::MODEL_DRIVERS, true)) {
            $example = $driver === InworldTranscriptionDriver::NAME ? 'inworld/inworld-stt-1' : 'whisper-1';
            throw new STTConfigurationException("{$name} needs a model in its metadata, such as \"{$example}\".");
        }

        $language = is_scalar($metadata['language'] ?? null) ? trim((string) $metadata['language']) : '';
        $terms = self::vocabularyTerms($metadata['vocabulary'] ?? null, $name);

        return new self(
            self::driverFactory($driver, $name, $url, $model, $language, self::DEFAULT_TIMEOUT_SECONDS, $connector->getApiBadgeId()),
            $language === '' ? null : $language,
            $terms,
            $connector->getId(),
            $driver,
            $model,
        );
    }

    /**
     * Returns the function that creates the connector's driver for one call from that call's hint terms.
     *
     * Each driver gets only what its provider takes:
     * - openai: the model, the key (sent as Authorization: Bearer; none when
     *   this connector has no key) and the terms joined into one "Term, Term" prompt, or
     *   no prompt when there are none.
     * - localwhisper: the URL and the built-in time limit. The badge is not read, and no
     *   key, model, language or hint is ever sent.
     * - inworld: the model, the key (sent as Authorization: Basic) and
     *   the terms as a list. A usable key is required, and the
     *   model and the language must be valid UTF-8 because they are sent as
     *   JSON. One driver is created here so that its own checks refuse the
     *   connector now, before the route looks at the recording.
     * - deepgram: the model (Nova-3 by default), the key (sent as
     *   Authorization: Token) and the terms as repeated keyterm values. A
     *   usable key is required, and the language must be a plain code
     *   because it goes in the query string. Checked now, like Inworld.
     *
     * @return Closure(list<string>): STTDriverInterface
     * @throws STTConfigurationException When the driver's settings cannot be used.
     */
    private static function driverFactory(
        string $driver,
        string $name,
        string $url,
        string $model,
        string $language,
        int $timeout,
        ?int $badgeId,
    ): Closure {
        if ($driver === LocalWhisperDriver::NAME) {
            return static fn (array $terms): STTDriverInterface => new LocalWhisperDriver($url, $timeout);
        }

        $apiKey = self::resolveApiKey($badgeId, $name, $driver, $url);
        if ($driver === OpenAiTranscriptionDriver::NAME) {
            return static fn (array $terms): STTDriverInterface => new OpenAiTranscriptionDriver(
                $url,
                $model,
                $apiKey,
                $timeout,
                $terms === [] ? null : implode(self::VOCABULARY_SEPARATOR, $terms),
            );
        }

        if ($driver === DeepgramTranscriptionDriver::NAME) {
            if ($badgeId === null && $apiKey === '') {
                throw new STTConfigurationException("{$name} uses Deepgram, which needs an API badge with the Deepgram key.");
            }
            if ($language !== '' && !DeepgramTranscriptionDriver::isUsableLanguage($language)) {
                throw new STTConfigurationException("{$name} metadata.language must be a language code such as \"en\" or \"en-US\".");
            }
            try {
                new DeepgramTranscriptionDriver($url, $model, $apiKey, $timeout);
            } catch (STTConfigurationException $exception) {
                throw new STTConfigurationException("{$name}: {$exception->getMessage()}", 0, $exception);
            }

            return static fn (array $terms): STTDriverInterface => new DeepgramTranscriptionDriver($url, $model, $apiKey, $timeout, $terms);
        }

        if ($badgeId === null && $apiKey === '') {
            throw new STTConfigurationException("{$name} uses Inworld, which needs an API badge with the Inworld Basic key.");
        }
        foreach (['model' => $model, 'language' => $language] as $key => $value) {
            if (!mb_check_encoding($value, 'UTF-8')) {
                throw new STTConfigurationException("{$name} metadata.{$key} is not valid UTF-8.");
            }
        }
        try {
            new InworldTranscriptionDriver($url, $model, $apiKey, $timeout);
        } catch (STTConfigurationException $exception) {
            throw new STTConfigurationException("{$name}: {$exception->getMessage()}", 0, $exception);
        }

        return static fn (array $terms): STTDriverInterface => new InworldTranscriptionDriver($url, $model, $apiKey, $timeout, $terms);
    }

    /**
     * Drops the retired timeout from connector metadata and keeps every other key.
     *
     * An object that held only that key becomes null.
     *
     * @param array<mixed>|null $metadata
     * @return array<mixed>|null
     */
    public static function withoutRetiredTimeout(?array $metadata): ?array
    {
        if ($metadata === null || !array_key_exists(self::RETIRED_TIMEOUT_METADATA_KEY, $metadata)) {
            return $metadata;
        }
        unset($metadata[self::RETIRED_TIMEOUT_METADATA_KEY]);

        return $metadata === [] ? null : $metadata;
    }

    /** Only advertise models for which the live transport is implemented. */
    public function streamingMode(): ?string
    {
        $driver = ($this->createDriver)([]);
        if ($driver instanceof LocalWhisperDriver || ($driver instanceof OpenAiTranscriptionDriver && $driver->isParakeet())) {
            return 'local';
        }

        return $driver instanceof DeepgramTranscriptionDriver && $driver->supportsStreaming() ? 'live' : null;
    }

    /**
     * Preserve listener hints and the same final text limit used by recorded speech.
     * @param resource $input
     */
    public function transcribeStream($input, ?string $listenerName): string
    {
        $driver = ($this->createDriver)($this->hintTerms($listenerName));
        $started = microtime(true);
        try {
            if ($driver instanceof LocalWhisperDriver || ($driver instanceof OpenAiTranscriptionDriver && $driver->isParakeet())) {
                $text = trim($this->localStream($input, $driver));
            } elseif ($driver instanceof DeepgramTranscriptionDriver && $driver->supportsStreaming()) {
                $text = trim($driver->transcribeStream($input, $this->language));
            } else {
                throw new STTConfigurationException('The selected connector cannot stream speech.');
            }
        } catch (Throwable $error) {
            $this->recordCall($started, null, $listenerName, true, $error);
            throw $error;
        }
        $text = mb_substr($text, 0, self::MAX_TRANSCRIPT_CHARACTERS, 'UTF-8');
        $this->recordCall($started, $text, $listenerName, true);

        return $text;
    }

    /**
     * Local recognizers take WAVs. Start one tentative decode during a pause, then
     * discard it if speech resumes. Never concatenate fragments or commit before release.
     * @param resource $input
     */
    private function localStream($input, STTDriverInterface $driver): string
    {
        $deadline = microtime(true) + SpeechWav::MAX_SECONDS + 5;
        $pcm = '';
        $scanned = 0;
        $lastSound = 0;
        $attempted = false;
        $candidate = null;
        $frame = intdiv(SpeechWav::BYTES_PER_SECOND, 50); // 20 ms
        // Match the client's 100 ms blocks so PHP does not wait for an 8 KiB buffer.
        $block = 5 * $frame;
        stream_set_chunk_size($input, $block);
        while (!feof($input)) {
            $chunk = @fread($input, $block);
            if ($chunk === false || ($chunk === '' && !feof($input)) || microtime(true) > $deadline) {
                throw new STTException('Speech upload interrupted.');
            }
            $pcm .= $chunk;
            if (strlen($pcm) > SpeechWav::MAX_BYTES - SpeechWav::HEADER_BYTES + 8) {
                throw new \InvalidArgumentException('Speech stream too long.');
            }
            // Hold back the release marker until EOF, including across split HTTP chunks.
            $available = strlen($pcm) - 8;
            while ($scanned + $frame <= $available) {
                if (SpeechWav::hasSound(substr($pcm, $scanned, $frame))) {
                    $lastSound = $scanned + $frame;
                    $candidate = null;
                }
                $scanned += $frame;
            }
            if (!$attempted && $lastSound > 0 && $scanned >= SpeechWav::BYTES_PER_SECOND / 2
                && $scanned - $lastSound >= $block && !feof($input)) {
                $attempted = true;
                $candidate = $driver->transcribe(self::localWav(substr($pcm, 0, $scanned)), $this->language);
            }
        }

        $length = strlen($pcm) - 8;
        if ($length < SpeechWav::MIN_SECONDS * SpeechWav::BYTES_PER_SECOND || $length % 2 !== 0
            || substr($pcm, -8) !== 'END1' . pack('V', $length)) {
            throw new \InvalidArgumentException('Incomplete speech stream.');
        }
        $pcm = substr($pcm, 0, $length);
        if (SpeechWav::hasSound($pcm, $scanned)) {
            $candidate = null;
        } elseif ($lastSound === 0) {
            return '';
        }

        return $candidate ?? $driver->transcribe(self::localWav($pcm), $this->language);
    }

    /** Wrap 16 kHz mono PCM in the same canonical WAV header used by the plugin. */
    private static function localWav(string $pcm): string
    {
        $size = strlen($pcm);

        return 'RIFF' . pack('V', $size + 36) . 'WAVEfmt '
            . pack('VvvVVvv', 16, 1, 1, SpeechWav::SAMPLE_RATE, SpeechWav::BYTES_PER_SECOND, 2, 16)
            . 'data' . pack('V', $size) . $pcm;
    }

    /**
     * Both connector tests use the fixed WAV and the same nonblocking lock as live transcription.
     * Returns null if busy. A missing, invalid or silent sample fails before contacting a provider.
     */
    public function transcribeTestSample(): ?string
    {
        $wav = @file_get_contents(__DIR__ . '/../../api/v1/speech/fixtures/stt-test.wav');
        try {
            if (!is_string($wav) || SpeechWav::fromBytes($wav)->isSilent()) {
                throw new \DomainException('fixture_unavailable');
            }
        } catch (\InvalidArgumentException) {
            throw new \DomainException('fixture_unavailable');
        }

        // Another account may own the file. A read-only handle can still take the lock.
        $lockFile = __DIR__ . '/../../cache/stt.lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock === false && is_file($lockFile)) {
            $lock = @fopen($lockFile, 'r');
        }
        if ($lock === false) {
            throw new \RuntimeException('lock');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return null;
            }
            try {
                return $this->transcribe($wav);
            } finally {
                flock($lock, LOCK_UN);
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * Returns the recording's words, trimmed and cut to MAX_TRANSCRIPT_CHARACTERS; '' when none were heard.
     *
     * $listenerName, when given and usable, starts the provider hint (see
     * hintTerms()); without it the hint is the configured vocabulary alone.
     * The provider is called once either way. A provider that answers an empty
     * transcript heard nothing, which gives ''; an answer without the transcript
     * field is a provider failure, never ''.
     *
     * @throws STTException When the provider fails.
     */
    public function transcribe(string $wav, ?string $listenerName = null): string
    {
        $driver = ($this->createDriver)($this->hintTerms($listenerName));
        $started = microtime(true);
        try {
            $text = trim($driver->transcribe($wav, $this->language));
        } catch (Throwable $error) {
            $this->recordCall($started, null, $listenerName, false, $error, strlen($wav));
            throw $error;
        }
        $text = mb_substr($text, 0, self::MAX_TRANSCRIPT_CHARACTERS, 'UTF-8');
        $this->recordCall($started, $text, $listenerName, false, null, strlen($wav));

        return $text;
    }

    /**
     * Stores the transcript and how the call ended in the speech, transcription and vision log.
     *
     * The recording itself is never stored; a recorded upload keeps only its size.
     */
    private function recordCall(float $started, ?string $transcript, ?string $listenerName, bool $streamed, ?Throwable $error = null, ?int $audioBytes = null): void
    {
        $details = ['listener' => $listenerName, 'language' => $this->language, 'streamed' => $streamed];
        if ($audioBytes !== null) {
            $details['audio_bytes'] = $audioBytes;
        }
        MediaRequestLog::record(AbstractMediaRequestLog::KIND_STT, $started, $this->connectorId, $this->driverName, $this->model,
            null, $transcript, $details, $error);
    }

    /**
     * Returns the provider hint terms for one call, in order, or [] when there are none.
     *
     * A term stays whole even when it contains a comma; the byte limit is still
     * counted on the terms joined with ", ", the prompt an OpenAI-compatible
     * endpoint receives. Without a usable listener name the hint is the
     * configured vocabulary, exactly as before. With one, it is the name, Dragonborn and Whiterun (the
     * order of the original CHIM prompt), then the configured terms not already
     * in it. The first configured term that would pass MAX_VOCABULARY_TERMS or
     * MAX_VOCABULARY_PROMPT_BYTES ends the list, so the name and the two fixed
     * terms are always kept. The name must follow the rules of a configured
     * term; one that breaks a rule is left out rather than refused, because it
     * comes from the game, not from the administrator.
     *
     * @return list<string>
     */
    private function hintTerms(?string $listenerName): array
    {
        $name = $listenerName === null || self::vocabularyTermProblem($listenerName) !== null
            ? null
            : self::trimVocabularyTerm($listenerName);
        if ($name === null) {
            return $this->vocabularyTerms;
        }

        // At most 64 bytes of name and the two fixed terms: well inside both limits.
        $terms = array_values(array_unique([$name, ...self::LISTENER_HINT_TERMS]));
        $bytes = strlen(implode(self::VOCABULARY_SEPARATOR, $terms));
        foreach ($this->vocabularyTerms as $term) {
            if (in_array($term, $terms, true)) {
                continue;
            }
            $addedBytes = strlen(self::VOCABULARY_SEPARATOR) + strlen($term);
            if (count($terms) >= self::MAX_VOCABULARY_TERMS || $bytes + $addedBytes > self::MAX_VOCABULARY_PROMPT_BYTES) {
                break;
            }
            $terms[] = $term;
            $bytes += $addedBytes;
        }

        return $terms;
    }

    /**
     * Turns metadata.vocabulary into its terms, or [] when there is none.
     *
     * Missing, null and an empty list mean no hint. Anything else must be a list
     * of strings, each following vocabularyTermProblem(); each is trimmed, and
     * exact repeats (case-sensitive) are dropped, keeping the first. Too much is
     * refused, never cut. Errors name the entry and the rule only, never the term.
     *
     * @return list<string>
     * @throws STTConfigurationException When the vocabulary cannot be used.
     */
    private static function vocabularyTerms(mixed $vocabulary, string $name): array
    {
        if ($vocabulary === null || $vocabulary === []) {
            return [];
        }
        $field = "{$name} metadata.vocabulary";
        if (!is_array($vocabulary) || !array_is_list($vocabulary)) {
            throw new STTConfigurationException("{$field} must be a list of strings.");
        }
        if (count($vocabulary) > self::MAX_VOCABULARY_RAW_ENTRIES) {
            throw new STTConfigurationException(
                "{$field} has more than " . self::MAX_VOCABULARY_RAW_ENTRIES . ' entries.'
            );
        }

        $terms = [];
        foreach ($vocabulary as $index => $raw) {
            $entry = "{$field}[{$index}]";
            if (!is_string($raw)) {
                throw new STTConfigurationException("{$entry} is not a string.");
            }
            $problem = self::vocabularyTermProblem($raw);
            if ($problem !== null) {
                throw new STTConfigurationException("{$entry} {$problem}");
            }
            $term = self::trimVocabularyTerm($raw);
            // The first of exact repeats is kept, so the order stays as written.
            if (!in_array($term, $terms, true)) {
                $terms[] = $term;
            }
        }

        if (count($terms) > self::MAX_VOCABULARY_TERMS) {
            throw new STTConfigurationException(
                "{$field} has more than " . self::MAX_VOCABULARY_TERMS . ' different terms.'
            );
        }
        if (strlen(implode(self::VOCABULARY_SEPARATOR, $terms)) > self::MAX_VOCABULARY_PROMPT_BYTES) {
            throw new STTConfigurationException(
                "{$field} is longer than " . self::MAX_VOCABULARY_PROMPT_BYTES . ' bytes once joined.'
            );
        }

        return $terms;
    }

    /**
     * Returns the rule a vocabulary term breaks, such as "is empty.", or null when it can be used.
     *
     * The raw value must fit MAX_VOCABULARY_RAW_ENTRY_BYTES, be valid UTF-8 and
     * have no control character; this is checked before trimming, so a control
     * character at either end is not hidden. Once trimmed it must not be empty
     * and must fit MAX_VOCABULARY_TERM_BYTES. The answer never quotes the term.
     */
    private static function vocabularyTermProblem(string $raw): ?string
    {
        if (strlen($raw) > self::MAX_VOCABULARY_RAW_ENTRY_BYTES) {
            return 'is longer than ' . self::MAX_VOCABULARY_RAW_ENTRY_BYTES . ' bytes.';
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            return 'is not valid UTF-8.';
        }
        if (preg_match('/\p{Cc}/u', $raw) === 1) {
            return 'contains a control character.';
        }
        $term = self::trimVocabularyTerm($raw);
        if ($term === '') {
            return 'is empty.';
        }
        if (strlen($term) > self::MAX_VOCABULARY_TERM_BYTES) {
            return 'is longer than ' . self::MAX_VOCABULARY_TERM_BYTES . ' bytes after trimming.';
        }

        return null;
    }

    /**
     * Removes the spaces around a term already checked for control characters.
     */
    private static function trimVocabularyTerm(string $raw): string
    {
        // Control characters are already refused, so the only spacing left to trim is Unicode separators.
        return (string) preg_replace('/^\p{Z}+|\p{Z}+$/u', '', $raw);
    }

    /**
     * Returns the key for this connector, or '' when it has no badge and no single matching global key.
     *
     * An OpenAI-compatible connector with no key calls the provider without
     * one; a provider that needs one then refuses the call, which is reported
     * as a provider failure. An Inworld or Deepgram connector still needs a key.
     * A badge linked to a global key is resolved for this driver at $url, the
     * exact URL the driver posts to; a linked key that cannot be used refuses
     * the connector, with no fallback to a local value. With no badge, the one
     * matching global key is used when there is exactly one.
     *
     * @throws STTConfigurationException When a set badge is missing or has no key, or the selected global key cannot be used.
     */
    private static function resolveApiKey(?int $badgeId, string $name, string $driver, string $url): string
    {
        try {
            $apiKey = ApiBadge::connectorKey($badgeId, 'stt', ['driver' => $driver, 'url' => $url]);
        } catch (SharedKeyUnavailableException) {
            if ($badgeId === null) {
                throw new STTConfigurationException("{$name} has no API badge, and its matching global key is unavailable for this connector.");
            }
            throw new STTConfigurationException("API badge #{$badgeId} used by {$name} is linked to a global key that is unavailable for this connector.");
        }
        if ($badgeId === null) {
            return $apiKey === null ? '' : trim($apiKey);
        }
        $apiKey = $apiKey === null ? '' : trim($apiKey);
        if ($apiKey === '') {
            throw new STTConfigurationException("API badge #{$badgeId} used by {$name} does not exist or has no key.");
        }

        return $apiKey;
    }
}
