<?php

/**
 * Lets the TTS Studio page list, hear and replace voice samples and audition a connector with one.
 *
 * overview() lists the stored samples and the TTS connectors from local
 * files and the database only, never contacting a provider. sample() returns
 * one stored sample. storeSample() converts an uploaded game or WAV file with
 * VoiceSampleConverter, as the DLL's export does, and stores it only when the
 * sample is still the one the page saw (VoiceSampleCache::storeIfCurrent()),
 * so neither the export nor another page is overwritten unseen. audition()
 * speaks one line with a connector and a voice that connector really speaks:
 * from its sample, or through its explicit voice map
 * (TTSWrapper::speaksGameVoice()). A voice it would replace with its provider
 * default is refused instead of being heard as if it were the sample. The
 * line goes through the voice preview's speech, so pronunciation rules and the
 * tts.text hook apply and the audio is deleted at once; nothing is saved or
 * assigned to an NPC.
 *
 * Every route needs LocalAccess, and a POST the page's marker and origin as
 * well (refusal()). Failures are DomainException whose message is a key of
 * ERRORS, so callers show fixed text; details only go to the server log.
 */
declare(strict_types=1);

namespace Chim\Managers\TtsStudio;

use Chim\Core\DbManager\Dao\TtsConnectorDAO;
use Chim\Core\Entities\Base\AbstractTtsConnector;
use Chim\Core\Entities\System\TtsConnector;
use Chim\Drivers\Tts\Audio\VoiceSampleConverter;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Drivers\Tts\Storage\VoiceSampleConflictException;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\SameOriginRequest;
use Closure;
use DomainException;
use InvalidArgumentException;
use JsonException;

final class TtsStudio
{
    // The value the page sends in X-Chim-Request with every POST.
    public const MARKER = 'tts-studio';
    public const MAX_TEXT_CHARACTERS = 300;
    public const MAX_AUDITION_BODY_BYTES = 4096;
    // JSON administration routes. Fallback saves name every race, so they have their own bound.
    public const MAX_ADMIN_BODY_BYTES = 16384;
    public const MAX_FALLBACK_BODY_BYTES = 32768;
    // Largest stored sample served or audition answered; converted samples are far smaller.
    public const MAX_SAMPLE_BYTES = 8 * 1024 * 1024;

    // HTTP status and fixed wording of every failure; the message of a DomainException names one.
    public const ERRORS = [
        'forbidden' => [403, 'The server refused this request.'],
        'invalid_origin' => [403, 'TTS Studio only accepts changes from this server\'s own Studio page.'],
        'not_found' => [404, 'Route not found.'],
        'method_not_allowed' => [405, 'Method not allowed.'],
        'length_required' => [411, 'Content-Length is required.'],
        'too_large' => [413, 'The request is too large.'],
        'invalid_input' => [400, 'The request does not have the fields this route takes, or one of them is not valid.'],
        'invalid_filler' => [422, 'Enter a short spoken line with no markup, up to 64 UTF-8 bytes.'],
        'duplicate_filler' => [409, 'That line is already in the library. Check disabled lines too.'],
        'filler_changed' => [409, 'This line is protected or has changed. Reload the library before trying again.'],
        'invalid_audio' => [422, 'The audio must be a Skyrim .fuz or .xwm file, or a WAV file.'],
        'ambiguous_voice' => [409, 'Several account voices match this name. Give each voice a unique name and try again.'],
        'unknown_sample' => [404, 'No voice sample is stored under this name.'],
        'sample_changed' => [409, 'The voice sample changed since the page read it, so it was kept. Reload it before replacing it.'],
        'connector_missing' => [404, 'No TTS connector has this ID.'],
        'connector_unusable' => [422, 'This TTS connector is not usable. Check its driver, URL and API key.'],
        'voice_not_spoken' => [422, 'This connector has neither a usable sample nor an explicit voice map entry for this voice, so it would not speak it.'],
        'studio_busy' => [409, 'Another provider voice operation is running. Try again when it finishes.'],
        'busy' => [429, 'Another preview is being generated. Try again when it finishes.'],
        'provider_failed' => [502, 'The TTS provider did not return usable audio. Try again or check the connector.'],
        'provider_timeout' => [504, 'The TTS provider took too long to answer.'],
        'unavailable' => [503, 'TTS Studio is unavailable on the server right now.'],
        'unsupported' => [422, 'This provider does not support that operation.'],
        'not_configured' => [422, 'This connector is missing a credential or workspace the provider requires.'],
        'not_managed' => [422, 'This voice is not marked as managed by this server, so it was not deleted. Forget the cached ID instead.'],
        'rate_limited' => [429, 'The TTS provider asked us to slow down. Wait, then try this voice again.'],
    ];

    // Longest connector label or source path shown, in characters.
    private const MAX_SHOWN_CHARACTERS = 512;

    /**
     * Creates the Studio service; only tests replace the sample cache and converter.
     *
     * @param Closure(TtsConnector, string, string): string|null $speak Speaks a line with a connector and a game
     *        voice and returns the WAV bytes, failing with a DomainException named like ERRORS; the voice preview's
     *        speech in production. Without it audition() is "unavailable".
     */
    public function __construct(
        private readonly ?VoiceSampleCache $voiceSamples = null,
        private readonly ?VoiceSampleConverter $converter = null,
        private readonly ?Closure $speak = null,
    ) {
    }

    /**
     * Returns why a Studio request is refused, or null when it may go on.
     *
     * Every request needs LocalAccess; a POST must also carry the Studio
     * marker and come from a page of this server (SameOriginRequest).
     *
     * @param array<string, mixed> $server The request's $_SERVER values.
     */
    public static function refusal(array $server, string $method): ?string
    {
        if (!LocalAccess::allows($server)) {
            return 'forbidden';
        }

        return $method === 'POST' && !SameOriginRequest::check($server, self::MARKER) ? 'invalid_origin' : null;
    }

    /**
     * Returns the largest body a Studio POST route takes, or null for routes without a body.
     */
    public static function maxBodyBytes(string $route, string $method): ?int
    {
        if ($method !== 'POST') {
            return null;
        }

        return match ($route) {
            // The largest game file plus its base64 growth and the JSON around it, as the DLL's export allows.
            'tts/studio/sample' => intdiv(VoiceSampleConverter::MAX_INPUT_BYTES * 4, 3) + 65536,
            'tts/studio/audition', 'tts/studio/pronunciation-test', 'tts/studio/provider-test' => self::MAX_AUDITION_BODY_BYTES,
            'tts/studio/fallbacks' => self::MAX_FALLBACK_BODY_BYTES,
            'tts/studio/provider/status', 'tts/studio/speakers', 'tts/studio/libraries',
            'tts/studio/voice', 'tts/studio/cache', 'tts/studio/fillers' => self::MAX_ADMIN_BODY_BYTES,
            default => null,
        };
    }

    /**
     * Reads an upload body: {"voice_id", "audio" (base64), "expected_sha256" (null or 64 hex digits)}.
     *
     * expected_sha256 is required: the SHA-256 of the sample the page shows,
     * or null when it shows none.
     *
     * @return array{voice_id: string, audio: string, expected_sha256: string|null}
     * @throws DomainException "too_large" or "invalid_input".
     */
    public static function readSampleInput(string $body): array
    {
        $input = self::decode($body, (int) self::maxBodyBytes('tts/studio/sample', 'POST'), ['voice_id', 'audio', 'expected_sha256']);
        $expected = $input['expected_sha256'];
        if (!is_string($input['audio']) || ($expected !== null && (!is_string($expected) || preg_match('/^[0-9a-f]{64}$/D', $expected) !== 1))) {
            throw new DomainException('invalid_input');
        }
        $audio = base64_decode($input['audio'], true);
        if ($audio === false || $audio === '' || strlen($audio) > VoiceSampleConverter::MAX_INPUT_BYTES) {
            throw new DomainException('invalid_input');
        }

        return ['voice_id' => self::voiceId($input['voice_id']), 'audio' => $audio, 'expected_sha256' => $expected];
    }

    /**
     * Reads an audition body: {"connector_id" (positive integer), "voice_id", "text" (1 to 300 characters)}.
     *
     * The text is trimmed, Unicode spaces included; tabs and line breaks are
     * the only control characters allowed.
     *
     * @return array{connector_id: int, voice_id: string, text: string}
     * @throws DomainException "too_large" or "invalid_input".
     */
    public static function readAuditionInput(string $body): array
    {
        $input = self::decode($body, self::MAX_AUDITION_BODY_BYTES, ['connector_id', 'voice_id', 'text']);
        if (!is_int($input['connector_id']) || $input['connector_id'] <= 0 || !is_string($input['text'])) {
            throw new DomainException('invalid_input');
        }
        $text = (string) preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $input['text']);
        $length = mb_strlen($text, 'UTF-8');
        if ($length < 1 || $length > self::MAX_TEXT_CHARACTERS || preg_match('/[^\P{Cc}\t\n]/u', $text) === 1) {
            throw new DomainException('invalid_input');
        }

        return ['connector_id' => $input['connector_id'], 'voice_id' => self::voiceId($input['voice_id']), 'text' => $text];
    }

    /**
     * Returns a voice name from a request in the form samples are stored under, or fails with "invalid_input".
     *
     * @throws DomainException
     */
    public static function voiceId(mixed $voiceId): string
    {
        try {
            return is_string($voiceId) ? VoiceSampleCache::normalizeVoiceId($voiceId) : throw new InvalidArgumentException();
        } catch (InvalidArgumentException) {
            throw new DomainException('invalid_input');
        }
    }

    /**
     * Lists the stored samples and the TTS connectors, without contacting any provider.
     *
     * A sample is {voice_id, sha256, bytes, source_path?}, its hash and size
     * taken from the file itself; source_path is the game file the export
     * named. A connector is {id, label, driver}: no URL, key or setting.
     * A sample that cannot be read or is too large is left out and logged.
     *
     * @param iterable<AbstractTtsConnector>|null $connectors The connectors; supported saved ones by default.
     * @return array{samples: list<array<string, mixed>>, connectors: list<array{id: int, label: string, driver: string}>}
     */
    public function overview(?iterable $connectors = null): array
    {
        $samples = [];
        foreach ($this->samples()->list() as $listed) {
            try {
                $sample = $this->samples()->read((string) $listed['voice_id'], self::MAX_SAMPLE_BYTES);
            } catch (InvalidArgumentException | TTSException $exception) {
                $sample = null;
            }
            if ($sample === null) {
                Logger::log(Logger::ERROR, 'TtsStudio', 'A stored voice sample is not listed: it cannot be read under its name or is too large.');
                continue;
            }
            $samples[] = self::described((string) $listed['voice_id'], $sample['audio'], $sample['details']['source_path'] ?? null);
        }

        $order = array_flip(TTSWrapper::driverNames());
        $shown = [];
        foreach ($connectors ?? TtsConnectorDAO::findAll() as $connector) {
            $driver = strtolower(trim((string) $connector->getDriver()));
            if ($connector->getId() !== null && isset($order[$driver])) {
                $shown[] = [
                    'id' => (int) $connector->getId(),
                    'label' => self::shown((string) $connector->getLabel()),
                    'driver' => $driver,
                ];
            }
        }
        usort($shown, static fn (array $first, array $second): int =>
            ($order[$first['driver']] <=> $order[$second['driver']]) ?: ($first['id'] <=> $second['id'])
        );

        return ['samples' => $samples, 'connectors' => $shown];
    }

    /**
     * Returns a stored sample's WAV audio and its SHA-256, or fails with "unknown_sample".
     *
     * @return array{audio: string, sha256: string}
     * @throws DomainException
     */
    public function sample(string $voiceId): array
    {
        try {
            $sample = $this->samples()->read($voiceId, self::MAX_SAMPLE_BYTES);
        } catch (TTSException $exception) {
            Logger::log(Logger::ERROR, 'TtsStudio', "Voice sample \"{$voiceId}\" cannot be read: {$exception->getMessage()}");
            throw new DomainException('unavailable');
        }
        if ($sample === null || !str_starts_with($sample['audio'], 'RIFF') || substr($sample['audio'], 8, 4) !== 'WAVE') {
            throw new DomainException('unknown_sample');
        }

        return ['audio' => $sample['audio'], 'sha256' => hash('sha256', $sample['audio'])];
    }

    /**
     * Converts an uploaded voice file and stores it as the voice's sample, unless the sample changed meanwhile.
     *
     * The file's own bytes tell its type: a .fuz ("FUZE"), an xWMA or a WAV
     * file. A conflict is left to the caller as VoiceSampleConflictException,
     * so it can show the sample that was kept.
     *
     * @return array{voice_id: string, sha256: string, bytes: int}
     * @throws DomainException "invalid_audio" or "unavailable".
     * @throws VoiceSampleConflictException
     */
    public function storeSample(string $voiceId, string $audio, ?string $expectedSha256): array
    {
        $format = self::formatOf($audio) ?? throw new DomainException('invalid_audio');
        try {
            $wav = ($this->converter ?? new VoiceSampleConverter())->convert($audio, $format);
        } catch (InvalidArgumentException $exception) {
            Logger::log(Logger::ERROR, 'TtsStudio', "Uploaded sample for \"{$voiceId}\" refused: {$exception->getMessage()}");
            throw new DomainException('invalid_audio');
        } catch (TTSException $exception) {
            Logger::log(Logger::ERROR, 'TtsStudio', "Uploaded sample for \"{$voiceId}\" not converted: {$exception->getMessage()}");
            throw new DomainException('unavailable');
        }
        try {
            $this->samples()->storeIfCurrent($voiceId, $wav, $expectedSha256, ['format' => $format]);
        } catch (InvalidArgumentException | TTSException $exception) {
            Logger::log(Logger::ERROR, 'TtsStudio', "Uploaded sample for \"{$voiceId}\" not stored: {$exception->getMessage()}");
            throw new DomainException('unavailable');
        }
        Logger::log(Logger::INFO, 'TtsStudio', "Stored uploaded voice sample \"{$voiceId}\" (" . strlen($wav) . ' bytes)');

        return self::described($voiceId, $wav, null);
    }

    /**
     * Returns the sample stored for a voice now, as overview() lists it, or null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public function currentSample(string $voiceId): ?array
    {
        try {
            $sample = $this->samples()->read($voiceId, self::MAX_SAMPLE_BYTES);
        } catch (InvalidArgumentException | TTSException) {
            return null;
        }

        return $sample === null ? null : self::described($voiceId, $sample['audio'], $sample['details']['source_path'] ?? null);
    }

    /**
     * Speaks a line with a connector and a voice it really speaks, and returns the WAV audio.
     *
     * The voice must have a sample this connector speaks from, or an
     * explicit entry in its voice map; otherwise "voice_not_spoken", so the
     * provider's default voice is never passed off as the sample. The check
     * reads local files and the connector only. Nothing is saved or assigned.
     *
     * @throws DomainException With a key of ERRORS.
     */
    public function audition(TtsConnector $connector, string $voiceId, string $text): string
    {
        try {
            $tts = TTSWrapper::fromConnector($connector, voiceSamples: $this->samples());
        } catch (TTSConfigurationException $exception) {
            Logger::log(Logger::ERROR, 'TtsStudio', "Connector #{$connector->getId()} is not usable: {$exception->getMessage()}");
            throw new DomainException('connector_unusable');
        }
        if (!$tts->speaksGameVoice($voiceId)) {
            throw new DomainException('voice_not_spoken');
        }
        $speak = $this->speak ?? throw new DomainException('unavailable');

        $audio = $speak($connector, $voiceId, $text);
        if (!is_string($audio) || strlen($audio) > self::MAX_SAMPLE_BYTES || !str_starts_with($audio, 'RIFF') || substr($audio, 8, 4) !== 'WAVE') {
            Logger::log(Logger::ERROR, 'TtsStudio', 'The audition audio is not a WAV file of at most ' . self::MAX_SAMPLE_BYTES . ' bytes.');
            throw new DomainException('provider_failed');
        }
        Logger::log(
            Logger::INFO,
            'TtsStudio',
            sprintf('Auditioned %d characters with connector #%d and voice "%s" (%d bytes).', mb_strlen($text, 'UTF-8'), (int) $connector->getId(), $voiceId, strlen($audio))
        );

        return $audio;
    }

    /**
     * Decodes a JSON object body that must have exactly the given keys.
     *
     * @param list<string> $keys
     * @return array<string, mixed>
     * @throws DomainException
     */
    private static function decode(string $body, int $maxBytes, array $keys): array
    {
        if (strlen($body) > $maxBytes) {
            throw new DomainException('too_large');
        }
        try {
            $input = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException('invalid_input');
        }
        if (!is_array($input) || array_is_list($input) || count($input) !== count($keys) || array_diff($keys, array_keys($input)) !== []) {
            throw new DomainException('invalid_input');
        }

        return $input;
    }

    /**
     * Returns the VoiceSampleConverter format of an uploaded file from its first bytes, or null for anything else.
     */
    private static function formatOf(string $audio): ?string
    {
        if (str_starts_with($audio, 'FUZE')) {
            return 'fuz';
        }

        return match (str_starts_with($audio, 'RIFF') ? substr($audio, 8, 4) : '') {
            'WAVE' => 'wav',
            'XWMA' => 'xwm',
            default => null,
        };
    }

    /**
     * Describes a sample from its audio, with the export's source path when it has a usable one.
     *
     * @return array<string, mixed>
     */
    private static function described(string $voiceId, string $audio, mixed $sourcePath): array
    {
        $sample = ['voice_id' => $voiceId, 'sha256' => hash('sha256', $audio), 'bytes' => strlen($audio)];
        if (is_string($sourcePath) && self::shown($sourcePath) !== '') {
            $sample['source_path'] = self::shown($sourcePath);
        }

        return $sample;
    }

    /**
     * Returns the voice samples dialogue uses.
     */
    private function samples(): VoiceSampleCache
    {
        return $this->voiceSamples ?? new VoiceSampleCache(VoiceSampleCache::getDefaultDirectory());
    }

    /**
     * Returns a stored text cut to a length the page can show, without control characters.
     */
    private static function shown(string $value): string
    {
        $value = (string) preg_replace('/\p{Cc}/u', '', $value);

        return mb_substr($value, 0, self::MAX_SHOWN_CHARACTERS, 'UTF-8');
    }
}
