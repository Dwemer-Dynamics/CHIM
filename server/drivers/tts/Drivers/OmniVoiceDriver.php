<?php

/**
 * Produces speech with the maintained CHIM OmniVoice service (XTTS-compatible API, DwemerDistro port 8021).
 *
 * The service speaks with one active language library at a time and ignores
 * the request's language; only its own /active_language switch changes it,
 * which this driver never calls. A voice it cannot find, an empty voice, or a
 * name it only matches loosely (it compares names without case, punctuation or
 * a file extension) is answered with another voice, and the reply still
 * succeeds. So every reply must name, in its X-OmniVoice-Voice and
 * X-OmniVoice-Language headers, exactly the voice folder and language library
 * the connector asked for, or it is refused before anything is published.
 *
 * The driver never uploads samples, prepares, deletes or reloads voices, or
 * changes server settings. The reply is one 16-bit PCM WAV file, checked chunk
 * by chunk before it is published.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Drivers;

use Chim\Drivers\Tts\Audio\PcmWavValidator;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\Exception\TTSRequestException;
use Chim\Drivers\Tts\Exception\TTSUnsupportedOperationException;
use Chim\Drivers\Tts\Http\TTSHttpRequest;
use Chim\Drivers\Tts\Http\TTSHttpTransportInterface;
use Chim\Drivers\Tts\Storage\AudioCacheInterface;
use Chim\Drivers\Tts\TTSDriverSettings;
use Chim\Drivers\Tts\TTSJob;
use Chim\Drivers\Tts\TTSRequest;
use UnexpectedValueException;

final class OmniVoiceDriver extends AbstractHttpTtsDriver
{
    private const SPEECH_PATH = '/tts_to_audio';
    private const VOICE_HEADER = 'X-OmniVoice-Voice';
    private const LANGUAGE_HEADER = 'X-OmniVoice-Language';
    private const MAX_VOICE_ID_BYTES = 128;
    // The speed range the service's TTSRequest model accepts.
    private const MIN_SPEED = 0.5;
    private const MAX_SPEED = 1.5;
    /**
     * The names the maintained service (checked at e261f32) resolves to each of
     * its built-in language library IDs, in lower case: every ID, every
     * profile's listed aliases, and the display and model language names that
     * only one built-in profile uses. This is the table its resolve_profile()
     * builds from languages/*.json.
     */
    private const LANGUAGE_NAMES = [
        'cs' => 'cs', 'cz' => 'cs', 'cze' => 'cs', 'ces' => 'cs', 'cesky' => 'cs', 'čeština' => 'cs', 'cestina' => 'cs', 'czech' => 'cs',
        'de' => 'de', 'deutsch' => 'de', 'german' => 'de',
        'en' => 'en', 'eng' => 'en', 'english' => 'en',
        'es' => 'es', 'spa' => 'es', 'espanol' => 'es', 'español' => 'es', 'spanish' => 'es',
        'fr' => 'fr', 'francais' => 'fr', 'français' => 'fr', 'french' => 'fr',
        'hu' => 'hu', 'magyar' => 'hu', 'hungarian' => 'hu',
        'it' => 'it', 'italiano' => 'it', 'italian' => 'it',
        'ja' => 'ja', 'japanese' => 'ja',
        'ko' => 'ko', 'korean' => 'ko',
        'pl' => 'pl', 'polski' => 'pl', 'polska' => 'pl', 'polish' => 'pl',
        'pt-br' => 'pt-br', 'brasileiro' => 'pt-br', 'portugues brasileiro' => 'pt-br', 'brazilian portuguese' => 'pt-br',
        'pt' => 'pt', 'pt-pt' => 'pt', 'portugues' => 'pt', 'portuguese portugal' => 'pt',
        'ro' => 'ro', 'română' => 'ro', 'romana' => 'ro', 'romanian' => 'ro',
        'ru' => 'ru', 'русский' => 'ru', 'russian' => 'ru',
        'sk' => 'sk', 'slk' => 'sk', 'slovensky' => 'sk', 'slovenčina' => 'sk', 'slovencina' => 'sk', 'slovak' => 'sk',
        'uk' => 'uk', 'ukr' => 'uk', 'українська' => 'uk', 'ukrainian' => 'uk',
        'yue' => 'yue', 'cantonese chinese' => 'yue', 'cantonese' => 'yue',
        'zh' => 'zh', 'mandarin' => 'zh', 'cmn' => 'zh', 'chinese' => 'zh',
    ];
    // Names several built-in profiles use, which the service resolves to no library.
    private const AMBIGUOUS_LANGUAGE_NAMES = ['portuguese' => '"pt" and "pt-br"'];

    private readonly string $speechUrl;
    private readonly string $serviceLanguage;
    /** @var array<string, string> Imported CHIM voice names, in lower case, to service voice folder names. */
    private readonly array $voiceAliases;

    /**
     * Creates the driver and reads the service language and the optional imported voice names.
     *
     * @throws TTSConfigurationException When the URL, the service language or the imported voice map is unusable.
     */
    public function __construct(
        TTSDriverSettings $settings,
        TTSHttpTransportInterface $transport,
        AudioCacheInterface $audioCache,
    ) {
        parent::__construct($settings, $transport, $audioCache);

        $this->speechUrl = preg_replace('#/tts_to_audio/?$#', '', rtrim($settings->url, '/')) . self::SPEECH_PATH;
        $this->serviceLanguage = (string) self::resolveServiceLanguage($settings->getMetadataString('service_language'));
        $this->voiceAliases = ImportedVoiceMap::read(
            $settings,
            fn (string $voiceId) => $this->checkVoiceId($voiceId, ' in imported_chim_voice_compat.voice_map', TTSConfigurationException::class)
        );
    }

    /**
     * Returns the driver name stored in core_tts_connector.driver.
     */
    public function getName(): string
    {
        return 'omnivoice';
    }

    /**
     * Describes OmniVoice: the one configured service language, no emotion, no sounds, no prompt, no cloning operation.
     *
     * Voices are prepared on the service, so no voice sample is sent with requests.
     */
    public function getCapabilities(): array
    {
        return [
            'languages' => [$this->serviceLanguage],
            'supports_emotion' => false,
            'supports_non_verbal_sounds' => false,
            'prompt' => false,
            'cloning' => 'none',
            'voice_samples' => false,
        ];
    }

    /**
     * Returns no tags: OmniVoice reads text only.
     */
    public function getNonVerbalTags(): array
    {
        return [];
    }

    /**
     * Rejects cloning: voices are prepared in the OmniVoice service's language libraries, not through this driver.
     */
    public function cloneVoice(string $voiceId, string $audio, ?string $text = null): string
    {
        throw new TTSUnsupportedOperationException('The omnivoice driver cannot clone voices; prepare them in the OmniVoice service.');
    }

    /**
     * Rejects voice listing, which this driver does not use.
     */
    public function listVoices(): array
    {
        throw new TTSUnsupportedOperationException('The omnivoice driver cannot list voices.');
    }

    /**
     * Returns the service voice folder name for a requested voice.
     *
     * A connector imported from CHIM may map game voice names to voice folder
     * names under imported_chim_voice_compat.voice_map, looked up without regard
     * to case. Any other voice is a folder name and is returned as it is, with
     * its case kept. Resolving a result again returns it unchanged, because the
     * map refuses chained names.
     */
    public function resolveVoiceId(string $voiceId): string
    {
        $voiceId = trim($voiceId);

        return $this->voiceAliases[strtolower($voiceId)] ?? $voiceId;
    }

    /**
     * Tells whether imported_chim_voice_compat.voice_map names the game voice, an identity mapping included.
     */
    public function speaksGameVoice(string $voiceId, ?string $cachedSamplePath): bool
    {
        return isset($this->voiceAliases[strtolower(trim($voiceId))]);
    }

    /**
     * Requires a plain base URL and a service language library ID.
     */
    protected function validateSettings(): void
    {
        parent::validateSettings();

        if (parse_url($this->settings->url, PHP_URL_QUERY) !== null || parse_url($this->settings->url, PHP_URL_FRAGMENT) !== null) {
            throw new TTSConfigurationException("{$this->settings->describe()} needs a URL without a query or fragment.");
        }
        $language = $this->settings->getMetadataString('service_language');
        $ambiguous = self::AMBIGUOUS_LANGUAGE_NAMES[mb_strtolower(trim($language), 'UTF-8')] ?? null;
        if ($ambiguous !== null) {
            throw new TTSConfigurationException(
                "{$this->settings->describe()} has the metadata \"service_language\" \"{$language}\", which names both the"
                . " OmniVoice language libraries {$ambiguous}; use the ID of the active library."
            );
        }
        if (self::resolveServiceLanguage($language) === null) {
            throw new TTSConfigurationException(
                "{$this->settings->describe()} needs the metadata \"service_language\": the ID of the OmniVoice service's"
                . ' active language library, such as "sk", or a name the service knows for it, such as "slk".'
            );
        }
    }

    /**
     * Returns no settings: the language is fixed by the connector and the service decides the rest.
     */
    protected function getConfigurableOptions(): array
    {
        return [];
    }

    /**
     * Builds the request: the text, the voice folder name, the service language, and the speed when one is set.
     *
     * The request's language is not used: the service always speaks its active
     * library, which must be the connector's "service_language". The speed is
     * the request's, else the connector metadata "speed"; it is left out when
     * neither is set, and refused outside 0.5 to 1.5.
     */
    protected function buildSpeechRequest(TTSRequest $request): TTSHttpRequest
    {
        $voiceId = $this->resolveVoiceId($request->voiceId);
        if ($voiceId === '') {
            throw new TTSRequestException("{$this->settings->describe()} needs a voice prepared in the OmniVoice service for every request.");
        }
        $this->checkVoiceId($voiceId, '');

        $body = ['text' => $request->text, 'speaker_wav' => $voiceId, 'language' => $this->serviceLanguage];
        $speed = $request->speed ?? (is_numeric($this->settings->metadata['speed'] ?? null) ? (float) $this->settings->metadata['speed'] : null);
        if ($speed !== null) {
            if ($speed < self::MIN_SPEED || $speed > self::MAX_SPEED) {
                throw new TTSRequestException("{$this->settings->describe()} accepts a speed from 0.5 to 1.5, not {$speed}.");
            }
            $body['speed'] = $speed;
        }

        return new TTSHttpRequest(
            'POST',
            $this->speechUrl,
            ['Content-Type' => 'application/json', 'Accept' => 'audio/wav'],
            $this->encodeJson($body),
            $request->connectTimeout,
            $request->totalTimeout,
            $request->maxResponseBytes
        );
    }

    /**
     * Writes the received WAV bytes straight to the audio file.
     */
    protected function receiveAudio(TTSJob $job, string $data): void
    {
        $job->writeAudio($data);
    }

    /**
     * Checks that the reply is the requested voice and language, as one complete 16-bit PCM WAV file.
     *
     * The voice and language headers must each be sent once and match exactly;
     * a missing, repeated or different value means the service fell back or
     * speaks another library, and the reply is refused.
     */
    protected function finishAudio(TTSJob $job): void
    {
        $connection = $job->getConnection();
        $status = $connection?->getStatusCode();
        // The voice used is the speaker_wav sent, recorded by open().
        $this->checkReplyHeader($job->getVoiceUsed(), self::VOICE_HEADER, $connection?->getHeader(self::VOICE_HEADER), $status);
        $this->checkReplyHeader($this->serviceLanguage, self::LANGUAGE_HEADER, $connection?->getHeader(self::LANGUAGE_HEADER), $status);

        $contentType = (string) $connection?->getContentType();
        if ($contentType !== '' && !str_starts_with($contentType, 'audio/') && !str_starts_with($contentType, 'application/octet-stream')) {
            throw new TTSRequestException("{$this->settings->describe()} returned \"{$contentType}\" instead of audio.", $status);
        }

        // Closing flushes the file so it can be read back; process() closes it again safely.
        $job->closeFile();
        try {
            $format = PcmWavValidator::check((string) $job->getTemporaryPath(), $job->getRequest()->maxResponseBytes);
        } catch (UnexpectedValueException $exception) {
            throw new TTSRequestException(
                "{$this->settings->describe()} returned unusable WAV audio: {$exception->getMessage()}.",
                $status,
                $exception
            );
        }

        if ($format['format'] !== PcmWavValidator::FORMAT_PCM || $format['extensible'] || $format['bits'] !== 16) {
            $kind = ($format['extensible'] ? 'extensible ' : '') . $format['bits'] . '-bit ' . ($format['format'] === PcmWavValidator::FORMAT_FLOAT ? 'float' : 'PCM');
            throw new TTSRequestException(
                "{$this->settings->describe()} returned {$kind} WAV audio; OmniVoice sends 16-bit PCM (format tag 1), which CHIM lip syncs.",
                $status
            );
        }
    }

    /**
     * Explains HTTP 503 for a service whose active language library has no prepared voices.
     */
    protected function buildHttpError(int $status, string $body): TTSRequestException
    {
        $detail = json_decode($body, true)['detail'] ?? null;
        if ($status !== 503 || !is_array($detail) || ($detail['error'] ?? null) !== 'no_voices') {
            return parent::buildHttpError($status, $body);
        }

        $language = preg_replace('/[^\x20-\x7e]/', '?', substr((string) ($detail['language'] ?? ''), 0, 32));

        return new TTSRequestException(
            "{$this->settings->describe()} returned HTTP 503: the active language library \"{$language}\" has no prepared voices."
            . ' Prepare the voices in the OmniVoice service.',
            $status
        );
    }

    /**
     * Names the voice folder sent.
     */
    protected function describeVoice(array $body): string
    {
        return (string) ($body['speaker_wav'] ?? '');
    }

    /**
     * Refuses a reply whose header is missing, repeated or not exactly the expected value.
     *
     * Repeated headers are joined with ", ", and expected values never contain a comma.
     *
     * @throws TTSRequestException
     */
    private function checkReplyHeader(string $expected, string $name, ?string $actual, ?int $status): void
    {
        if ($expected !== '' && $actual === $expected) {
            return;
        }

        $describe = $this->settings->describe();
        if ($actual === null || $actual === '') {
            $problem = "did not send {$name}, so it may have used another voice or language; use the maintained OmniVoice service";
        } elseif (str_contains($actual, ',')) {
            $problem = "sent {$name} more than once";
        } else {
            // Only the start of the value is shown, so a long or binary header stays out of the log.
            $shown = preg_replace('/[^\x20-\x7e]/', '?', substr($actual, 0, 64));
            $problem = $name === self::VOICE_HEADER
                ? "spoke with the voice \"{$shown}\" instead of \"{$expected}\"; prepare \"{$expected}\" in the active library and use its exact folder name"
                : "speaks the language library \"{$shown}\", not the connector's service_language \"{$expected}\"";
        }

        throw new TTSRequestException("{$describe} {$problem}. The audio was not cached.", $status);
    }

    /**
     * Returns the language library ID the service reports for a service_language, or null when it names none.
     *
     * Like the service, the name is compared without surrounding spaces or
     * case. A built-in ID or a name in LANGUAGE_NAMES gives its built-in ID; a
     * name several built-in profiles share gives null. Any other value is taken
     * as the ID of a custom library, so it must follow the service's ID rule
     * (lower-case letters, digits, "_" or "-", starting with a letter or digit).
     */
    public static function resolveServiceLanguage(string $language): ?string
    {
        $language = mb_strtolower(trim($language), 'UTF-8');
        if (isset(self::LANGUAGE_NAMES[$language])) {
            return self::LANGUAGE_NAMES[$language];
        }
        if (isset(self::AMBIGUOUS_LANGUAGE_NAMES[$language]) || strlen($language) > 32 || preg_match('/^[a-z0-9][a-z0-9_-]*$/', $language) !== 1) {
            return null;
        }

        return $language;
    }

    /**
     * Refuses a voice name the service would not return unchanged in its voice header.
     *
     * Names are the exact voice folder names: printable ASCII (the header is
     * Latin-1), up to 128 bytes, with a letter or digit, no surrounding spaces,
     * and no "/", "\" or "." (the service keeps only the file stem) or ","
     * (repeated headers are joined with commas).
     *
     * @param string $where Where the name was found, for the message.
     * @param class-string<TTSRequestException|TTSConfigurationException> $exceptionClass
     * @throws TTSRequestException|TTSConfigurationException
     */
    private function checkVoiceId(string $voiceId, string $where, string $exceptionClass = TTSRequestException::class): void
    {
        if (
            strlen($voiceId) > self::MAX_VOICE_ID_BYTES
            || preg_match('#^[\x20-\x7e]+$#', $voiceId) !== 1
            || preg_match('#[/\\\\.,]#', $voiceId) === 1
            || preg_match('#[A-Za-z0-9]#', $voiceId) !== 1
            || trim($voiceId) !== $voiceId
        ) {
            // Only the start of an invalid name is shown, so a long or binary value stays out of the log.
            $shown = preg_replace('/[^\x20-\x7e]/', '?', substr($voiceId, 0, 64));
            throw new $exceptionClass(
                "The voice \"{$shown}\"{$where} is not an OmniVoice voice folder name: use the exact name of a voice prepared"
                . ' in the service, in printable ASCII up to 128 bytes, with a letter or digit and without "/", "\\", "." or ",".'
            );
        }
    }
}
