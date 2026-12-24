<?php

/**
 * Lets the configuration UI check an NPC's saved voice settings and hear a short line spoken with them.
 *
 * describe() reports which TTS connector, voice and voice filter an NPC speaks
 * with, without contacting the provider. An NPC without a saved voice speaks
 * with the legacy race and gender voice only when every linked actor gives the
 * same one (NpcVoice::fallbackCandidate()) and the connector speaks it
 * (NpcVoiceFallback::select(), no provider call). Otherwise the connector's
 * explicit default_male_voice_id or default_female_voice_id is used for the
 * gender every linked actor agrees on (NpcVoice::agreedGender()), or the male
 * default when they do not, since the character has already been verified.
 * With no such default the provider default is used.
 * The saved filter is the core_npc.voicefilter column,
 * read through Npc::findVoiceFilter() as dialogue does. synthesize() speaks
 * one line through TTSWrapper the way dialogue does (the shared pronunciation
 * rules and the tts.text hook apply in TTSWrapper::open()), applies the voice filter with VoiceFilter
 * (the saved one, or one the request names to audition it) and returns the
 * WAV bytes. It writes nothing else: no message, game command, event, memory
 * or NPC change; an auditioned filter is never saved. Only the tts.text hook
 * of server plugins runs, as for every spoken line.
 *
 * Preview audio never goes to the dialogue audio cache (cache/audio), which is
 * served by URL and reused for game lines. Each line is requested under a
 * random key in cache/tts-preview; the driver publishes it under the effective
 * key derived from that one ("<sha256>.wav"), and the file is read back and
 * deleted at once, so every Preview is a new provider call. A filtered copy is
 * published in the same directory under VoiceFilter's own key and deleted
 * with the dry file. When the filter fails, the preview fails with
 * "filter_failed": the dry audio is never returned in place of the filtered
 * one. One preview runs at a time, under cache/tts-preview.lock.
 *
 * speakWith() speaks a line the same way with a connector and a game voice
 * chosen directly, for the TTS Studio's sample audition: no NPC, no voice
 * filter, and a voice the connector does not really speak is refused with
 * "voice_not_spoken" instead of falling back to the provider default.
 * auditionConfigured() is the connector Test dialog, not Studio: it speaks
 * a saved connector with the voice the user typed, resolved by
 * resolveVoiceId(), and an empty voice is the provider default. It does not
 * accept a URL or credentials, and it does not relax speakWith().
 *
 * connectorVoice() and speakResolved() are the narrator preview seam. They
 * share this lock, directory, filter and cleanup. The narrator chooses the
 * connector and the voice itself, skips the text hook, and keeps pronunciation.
 *
 * NPC preview, the Studio audition and the connector test are kept for a user
 * any browser (LocalAccess is open), as TTS Studio
 * is, and a POST must also come from the configuration page (refusal()). The
 * connector test sends the same voice-preview marker.
 *
 * Failures are reported as DomainException whose message is a key of ERRORS,
 * or of CONNECTOR_TEST_ERRORS for the connector test, so callers show fixed
 * text; provider details only go to the server log.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\TtsConnector;
use Chim\Drivers\Tts\Audio\VoiceFilter;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\Exception\TTSFileException;
use Chim\Drivers\Tts\Exception\TTSTimeoutException;
use Chim\Drivers\Tts\Http\TTSHttpTransportInterface;
use Chim\Drivers\Tts\NpcVoiceFallback;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Drivers\Tts\TTSProcessResult;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\SameOriginRequest;
use DomainException;
use InvalidArgumentException;
use JsonException;
use Throwable;

final class VoicePreview
{
    // The value the page sends in X-Chim-Request with every POST.
    public const MARKER = 'voice-preview';
    public const MAX_TEXT_CHARACTERS = 300;
    public const MAX_BODY_BYTES = 4096;
    public const MAX_AUDIO_BYTES = 8 * 1024 * 1024;

    // HTTP status and fixed wording of every failure; the message of a DomainException names one.
    public const ERRORS = [
        'forbidden' => [403, 'The server refused this request.'],
        'invalid_origin' => [403, 'Voice preview only accepts requests from this server\'s own configuration page.'],
        'length_required' => [411, 'Content-Length is required.'],
        'too_large' => [413, 'The request is too large.'],
        'invalid_input' => [400, 'Send only character_id, a line of 1 to 300 characters without control characters, and optionally voice_filter_preset.'],
        'unknown_voice_filter' => [400, 'This voice filter is not offered by the server. Choose one from the list.'],
        'unknown_npc' => [404, 'No NPC has this ID.'],
        'connector_missing' => [422, 'The TTS connector chosen for this NPC does not exist. Choose another in its profile.'],
        'connector_unusable' => [422, 'The TTS connector chosen for this NPC is not usable. Check its driver, URL and API key.'],
        'busy' => [429, 'Another voice preview is being generated. Try again when it finishes.'],
        'voice_not_spoken' => [422, 'This connector has neither a usable sample nor an explicit voice map entry for this voice, so it would not speak it.'],
        'provider_failed' => [502, 'The TTS provider did not return usable audio. Try again or check the connector.'],
        'provider_timeout' => [504, 'The TTS provider took too long to answer.'],
        'filter_failed' => [500, 'The voice filter could not be applied, so no audio was returned. Try another filter or check that ffmpeg works on the server.'],
        'unavailable' => [503, 'Voice preview is unavailable on the server right now.'],
    ];

    // Fixed wording of POST /api/v1/tts/connector-test. Same codes as the speech it reuses, without NPC or Studio rules.
    public const CONNECTOR_TEST_ERRORS = [
        'forbidden' => [403, 'Open the authenticated configuration address and sign in to the web server, or use localhost on the server.'],
        'invalid_origin' => [403, 'Open the configuration page at this server\'s address, then run the test again.'],
        'method_not_allowed' => [405, 'Method not allowed.'],
        'length_required' => [411, 'Content-Length is required.'],
        'too_large' => [413, 'The request is too large.'],
        'invalid_input' => [400, 'Send only connector_id, voice_id and text: a positive integer, a voice of at most 128 bytes (empty for the provider default) and a line of 1 to 300 characters without control characters.'],
        'connector_missing' => [404, 'No TTS connector has this ID.'],
        'connector_unusable' => [422, 'This TTS connector is not usable. Check its driver, URL and API key.'],
        'busy' => [429, 'Another preview is being generated. Try again when it finishes.'],
        'provider_failed' => [502, 'The TTS provider did not return usable audio. Try again or check the connector.'],
        'provider_timeout' => [504, 'The TTS provider took too long to answer.'],
        'unavailable' => [503, 'The connector test is unavailable on the server right now.'],
    ];

    // Longest connector label or voice name shown, in characters.
    private const MAX_SHOWN_CHARACTERS = 128;
    // Longest user-typed connector-test voice, in bytes, matching the drivers' voice ID limit.
    private const MAX_CONNECTOR_VOICE_BYTES = 128;
    // The random key a preview is requested under; earlier versions also published under it.
    private const KEY_PATTERN = '/^preview-[0-9a-f]{32}\.wav$/D';
    // The effective key the driver publishes under: a SHA-256 followed by ".wav".
    private const EFFECTIVE_KEY_PATTERN = '/^[0-9a-f]{64}\.wav$/D';
    // AudioCache temporary files of either key: ".<key>.<16 hex>.part".
    private const TEMPORARY_PATTERN = '/^\.(?:preview-[0-9a-f]{32}|[0-9a-f]{64})\.wav\.[0-9a-f]{16}\.part$/D';

    /**
     * Creates the preview service; only tests replace the defaults.
     *
     * @param string|null $directory Where preview audio is written briefly; cache/tts-preview by default.
     * @param string|null $lockFile Held while a preview is generated; cache/tts-preview.lock by default.
     * @param array{float, float, float} $timeouts Connect, read and total seconds of the provider call.
     * @param string $ffmpeg The ffmpeg program the voice filter runs.
     */
    public function __construct(
        private readonly ?string $directory = null,
        private readonly ?string $lockFile = null,
        private readonly ?TTSHttpTransportInterface $transport = null,
        private readonly ?VoiceSampleCache $voiceSamples = null,
        private readonly array $timeouts = [5.0, 20.0, 45.0],
        private readonly string $ffmpeg = 'ffmpeg',
    ) {
    }

    /**
     * Returns why a preview request is refused, or null when it may go on.
     *
     * Every request needs LocalAccess; a POST must also carry the preview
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
     * Reads a preview request body and returns its NPC, trimmed line and auditioned filter, or fails with "invalid_input".
     *
     * The body must be a JSON object with character_id (a positive integer)
     * and text: 1 to 300 characters after trimming, where tabs and line breaks
     * are the only control characters allowed. It may also have
     * voice_filter_preset, a string that must be exactly a VoiceFilterCatalog
     * ID, never normalized ("unknown_voice_filter" otherwise). Without it
     * voice_filter_preset is null, and the NPC's saved filter is used.
     *
     * @return array{character_id: int, text: string, voice_filter_preset: string|null}
     * @throws DomainException
     */
    public static function readInput(string $body): array
    {
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new DomainException('too_large');
        }
        try {
            $input = json_decode($body, true, 3, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException('invalid_input');
        }
        $hasFilter = is_array($input) && array_key_exists('voice_filter_preset', $input);
        if (!is_array($input) || count($input) !== ($hasFilter ? 3 : 2) || !array_key_exists('character_id', $input) || !array_key_exists('text', $input)) {
            throw new DomainException('invalid_input');
        }
        $characterId = $input['character_id'];
        $text = $input['text'];
        $filterId = $hasFilter ? $input['voice_filter_preset'] : null;
        if (!is_int($characterId) || $characterId <= 0 || !is_string($text) || ($hasFilter && !is_string($filterId))) {
            throw new DomainException('invalid_input');
        }
        if ($filterId !== null && !VoiceFilterCatalog::isKnown($filterId)) {
            throw new DomainException('unknown_voice_filter');
        }

        return ['character_id' => $characterId, 'text' => self::boundedLine($text), 'voice_filter_preset' => $filterId];
    }

    /**
     * Reads a connector-test body and returns its saved connector ID, typed voice and trimmed line.
     *
     * The body must be a JSON object with exactly connector_id (a positive
     * integer), voice_id (text, empty for the provider default) and text.
     * No URL, key or other field is accepted. The voice is trimmed and may
     * be empty; otherwise it is at most 128 bytes of UTF-8 without control
     * characters. The line is trimmed like a voice preview: 1 to 300
     * characters, and tabs and line breaks are the only control characters.
     *
     * @return array{connector_id: int, voice_id: string, text: string}
     * @throws DomainException "too_large" or "invalid_input".
     */
    public static function readConnectorTestInput(string $body): array
    {
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new DomainException('too_large');
        }
        try {
            $input = json_decode($body, true, 3, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException('invalid_input');
        }
        if (
            !is_array($input)
            || array_is_list($input)
            || count($input) !== 3
            || !array_key_exists('connector_id', $input)
            || !array_key_exists('voice_id', $input)
            || !array_key_exists('text', $input)
        ) {
            throw new DomainException('invalid_input');
        }
        $connectorId = $input['connector_id'];
        $voiceId = $input['voice_id'];
        $text = $input['text'];
        if (!is_int($connectorId) || $connectorId <= 0 || !is_string($voiceId) || !is_string($text)) {
            throw new DomainException('invalid_input');
        }
        if (!mb_check_encoding($voiceId, 'UTF-8')) {
            throw new DomainException('invalid_input');
        }
        $voiceId = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $voiceId);
        if (!is_string($voiceId) || strlen($voiceId) > self::MAX_CONNECTOR_VOICE_BYTES || preg_match('/\p{Cc}/u', $voiceId) === 1) {
            throw new DomainException('invalid_input');
        }
        $text = self::boundedLine($text);

        return ['connector_id' => $connectorId, 'voice_id' => $voiceId, 'text' => $text];
    }

    /**
     * Returns a preview or connector-test line trimmed to 1..300 characters, or fails with "invalid_input".
     *
     * Unicode spaces are trimmed too, and the length counts characters. Tabs
     * and line breaks are the only control characters allowed.
     *
     * @throws DomainException
     */
    private static function boundedLine(string $text): string
    {
        $trimmed = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $text);
        $text = is_string($trimmed) ? $trimmed : '';
        $length = mb_strlen($text, 'UTF-8');
        if ($length < 1 || $length > self::MAX_TEXT_CHARACTERS || preg_match('/[^\P{Cc}\t\n]/u', $text) === 1) {
            throw new DomainException('invalid_input');
        }

        return $text;
    }

    /**
     * Describes the voice an NPC speaks with, from saved settings only and without contacting the provider.
     *
     * Only display values are returned: the connector's ID, label, driver and
     * the rule that chose it, the stored and provider voices, two sample
     * flags, the race and gender voice used without a saved one
     * (fallback_voice, null when none is used), the saved voice filter
     * (Npc::findVoiceFilter(), so "none" when missing or unknown) and the
     * filters a preview may audition
     * (VoiceFilterCatalog::options(), without filter graphs). URLs, keys,
     * paths and connector settings are never included.
     * A missing or unusable connector is reported, not thrown.
     *
     * @return array<string, mixed>
     * @throws DomainException "unknown_npc" when the NPC does not exist.
     */
    public function describe(int $characterId): array
    {
        [$choice, $storedVoice, $candidate, $savedFilter, $gender] = $this->savedVoice($characterId);
        // No chosen connector (source unset) is reported as a missing one.
        $connector = $choice['connector_id'] === null ? null : TtsConnector::findById($choice['connector_id']);
        $info = [
            'type' => 'tts.voice_preview.info',
            'character_id' => $characterId,
            'connector' => [
                'id' => $choice['connector_id'],
                'label' => $connector === null ? null : self::shown((string) $connector->getLabel()),
                'driver' => null,
                'source' => $choice['source'],
                'profile_id' => $choice['profile_id'],
                'status' => $connector === null ? 'connector_missing' : 'ok',
            ],
            'stored_voice' => $storedVoice === null ? null : self::shown($storedVoice),
            'fallback_voice' => null,
            'provider_voice' => null,
            'speaks_from_samples' => null,
            'exported_sample' => null,
            'previewable' => false,
            'voice_filter_preset' => $savedFilter,
            'voice_filter_presets' => VoiceFilterCatalog::options(),
        ];
        if ($connector === null) {
            return $info;
        }

        try {
            $tts = $this->wrapper($connector);
            [$voice, $fallbackVoice] = self::voiceFor($tts, $storedVoice, $candidate, $gender);
            // The provider voice is resolved before the sample lookup, as dialogue does.
            $providerVoice = $tts->resolveVoiceId($voice);
            $info['connector']['driver'] = $tts->getDriverName();
            $info['fallback_voice'] = $fallbackVoice;
            $info['provider_voice'] = $providerVoice === '' ? null : self::shown($providerVoice);
            $info['speaks_from_samples'] = ($tts->getCapabilities()['voice_samples'] ?? false) === true;
            $info['exported_sample'] = $providerVoice !== '' && $this->samples()->find($providerVoice) !== null;
            $info['previewable'] = true;
        } catch (TTSConfigurationException $exception) {
            Logger::log(Logger::ERROR, 'VoicePreview', "Connector #{$choice['connector_id']} of character {$characterId} is not usable: {$exception->getMessage()}");
            $info['connector']['status'] = 'connector_unusable';
        }

        return $info;
    }

    /**
     * Speaks a line with the NPC's saved voice and voice filter and returns the WAV audio.
     *
     * $filterId auditions another filter for this preview only, without
     * saving it; null uses the saved one. Only one preview runs at a time; a
     * second one fails at once with "busy" instead of waiting. The dry and
     * filtered files are deleted before returning, also when the provider or
     * the filter fails. A preview uses readInput(). Private diary sections
     * are bounded by DiaryAudio and bypass text hooks and payload logging.
     *
     * @throws DomainException With a key of ERRORS.
     */
    public function synthesize(int $characterId, string $text, ?string $filterId = null, bool $privateText = false): string
    {
        if ($filterId !== null && !VoiceFilterCatalog::isKnown($filterId)) {
            throw new DomainException('unknown_voice_filter');
        }
        [$choice, $storedVoice, $candidate, $savedFilter, $gender] = $this->savedVoice($characterId);
        $filterId ??= $savedFilter;
        $connector = ($choice['connector_id'] === null ? null : TtsConnector::findById($choice['connector_id']))
            ?? throw new DomainException('connector_missing');

        try {
            $tts = $this->wrapper($connector);
            $voiceId = $tts->resolveVoiceId(self::voiceFor($tts, $storedVoice, $candidate, $gender)[0]);
        } catch (TTSConfigurationException $exception) {
            Logger::log(Logger::ERROR, 'VoicePreview', "Connector #{$choice['connector_id']} is not usable: {$exception->getMessage()}");
            throw new DomainException('connector_unusable');
        }

        if ($privateText && trim($voiceId) === '') {
            throw new DomainException('voice_not_spoken');
        }
        return $this->whileLocked(function () use ($tts, $voiceId, $text, $filterId, $characterId, $choice, $privateText): string {
            $audio = $this->speak($tts, $voiceId, $text, $filterId, applyTextHook: !$privateText, omitPayloadLogs: $privateText);
            Logger::log(
                Logger::INFO,
                'VoicePreview',
                sprintf('Previewed %d characters for character %d with connector #%d and voice filter "%s" (%d bytes).', mb_strlen($text, 'UTF-8'), $characterId, $choice['connector_id'], $filterId, strlen($audio))
            );

            return $audio;
        });
    }

    /**
     * Speaks a line with a connector and a game voice it really speaks, without a voice filter, and returns the WAV audio.
     *
     * The voice must have a sample this connector speaks from, or an
     * explicit entry in its voice map (TTSWrapper::speaksGameVoice(), no
     * provider call); otherwise "voice_not_spoken", and the provider is not
     * contacted, so its default voice is never heard instead. Everything else
     * is synthesize()'s: the lock, the preview directory, the pronunciation
     * rules and tts.text hook, the WAV check and the cleanup. Nothing is saved
     * or assigned to an NPC. The line must already be bounded like
     * readInput()'s.
     *
     * @throws DomainException With a key of ERRORS.
     */
    public function speakWith(TtsConnector $connector, string $voiceId, string $text, bool $applyPronunciation = true): string
    {
        try {
            $tts = $this->wrapper($connector);
            if (!$tts->speaksGameVoice($voiceId)) {
                throw new DomainException('voice_not_spoken');
            }
            $providerVoice = $tts->resolveVoiceId($voiceId);
        } catch (TTSConfigurationException $exception) {
            Logger::log(Logger::ERROR, 'VoicePreview', "Connector #{$connector->getId()} is not usable: {$exception->getMessage()}");
            throw new DomainException('connector_unusable');
        }

        return $this->whileLocked(fn (): string => $this->speak($tts, $providerVoice, $text, VoiceFilterCatalog::NONE, $applyPronunciation));
    }

    /**
     * Speaks a line with a saved connector and the voice the user typed, and returns the WAV audio.
     *
     * This is the connector Test dialog. The voice goes through
     * resolveVoiceId(); an empty voice is that connector's provider default.
     * A voice Studio would refuse is still requested here, and speakWith() is
     * unchanged. No voice filter is applied. The lock, preview directory,
     * pronunciation rules, tts.text hook, size and WAV checks, and cleanup are
     * the same as a preview. Nothing is saved. The connector must already be
     * the saved row for the requested ID: this method takes no URL or key.
     * The line and voice must already be bounded like readConnectorTestInput().
     *
     * @throws DomainException With a key of CONNECTOR_TEST_ERRORS.
     */
    public function auditionConfigured(TtsConnector $connector, string $voiceId, string $text): string
    {
        try {
            $tts = $this->wrapper($connector);
            $providerVoice = $tts->resolveVoiceId($voiceId);
        } catch (TTSConfigurationException $exception) {
            Logger::log(Logger::ERROR, 'VoicePreview', "Connector #{$connector->getId()} is not usable: {$exception->getMessage()}");
            throw new DomainException('connector_unusable');
        }

        return $this->whileLocked(function () use ($tts, $providerVoice, $text, $connector): string {
            $audio = $this->speak($tts, $providerVoice, $text, VoiceFilterCatalog::NONE);
            Logger::log(
                Logger::INFO,
                'VoicePreview',
                sprintf('Auditioned %d characters with saved connector #%d (%d bytes).', mb_strlen($text, 'UTF-8'), (int) $connector->getId(), strlen($audio))
            );

            return $audio;
        });
    }

    /**
     * Resolves a voice on a saved connector without contacting the provider.
     *
     * Narrator readiness uses this so the displayed voice is the one
     * resolveVoiceId() would speak, including an empty voice's male default.
     *
     * @return array{driver: string, provider_voice: string}
     * @throws DomainException "connector_unusable" when the connector cannot be built.
     */
    public function connectorVoice(TtsConnector $connector, string $voice): array
    {
        try {
            $tts = $this->wrapper($connector);

            return ['driver' => $tts->getDriverName(), 'provider_voice' => $tts->resolveVoiceId($voice)];
        } catch (TTSConfigurationException $exception) {
            Logger::log(Logger::ERROR, 'VoicePreview', "Connector #{$connector->getId()} is not usable: {$exception->getMessage()}");
            throw new DomainException('connector_unusable');
        }
    }

    /**
     * Speaks one already bounded line with a resolved voice and returns the WAV bytes.
     *
     * The lock, preview directory, size and WAV checks, filter and cleanup are
     * synthesize()'s. $applyTextHook and $applyPronunciation are passed through
     * to TTSWrapper::open(); narrator speech turns the hook off and leaves
     * pronunciation on. $filterId must already be a catalogue id. Nothing is saved.
     *
     * @throws DomainException With a key of ERRORS.
     */
    public function speakResolved(
        TtsConnector $connector,
        string $voiceId,
        string $text,
        string $filterId,
        bool $applyTextHook = true,
        bool $applyPronunciation = true,
        bool $omitPayloadLogs = false,
    ): string {
        if (!VoiceFilterCatalog::isKnown($filterId)) {
            throw new DomainException('unknown_voice_filter');
        }
        try {
            $tts = $this->wrapper($connector);
        } catch (TTSConfigurationException $exception) {
            Logger::log(Logger::ERROR, 'VoicePreview', "Connector #{$connector->getId()} is not usable: {$exception->getMessage()}");
            throw new DomainException('connector_unusable');
        }

        return $this->whileLocked(
            fn (): string => $this->speak($tts, $voiceId, $text, $filterId, $applyPronunciation, $applyTextHook, $omitPayloadLogs)
        );
    }

    /**
     * Returns how the NPC's connector was chosen, its stored voice, its race and gender candidate, its saved voice filter and the agreed gender.
     *
     * The candidate and the gender are looked up only without a stored voice.
     * The gender is set only when every linked actor agrees. Fails with "unknown_npc".
     *
     * @return array{0: array{connector_id: int|null, source: string, profile_id: int|null}, 1: string|null, 2: string|null, 3: string, 4: 'male'|'female'|null}
     * @throws DomainException
     */
    private function savedVoice(int $characterId): array
    {
        Npc::findByCharacterId($characterId) ?? throw new DomainException('unknown_npc');
        $storedVoice = Npc::findVoiceId($characterId);

        return [
            NpcVoice::connectorFor($characterId),
            $storedVoice,
            $storedVoice === null ? NpcVoice::fallbackCandidate($characterId) : null,
            Npc::findVoiceFilter($characterId),
            $storedVoice === null ? NpcVoice::agreedGender($characterId) : null,
        ];
    }

    /**
     * Returns the voice to request and the race voice used, or null when the race voice is not used.
     *
     * The order is dialogue's (NpcVoiceFallback::requestedVoice()): the stored
     * voice, including '', else the candidate the connector speaks, else the
     * connector's explicit default for the agreed gender, or male when there
     * is none. A preview has no requested voice.
     *
     * @param 'male'|'female'|null $gender
     * @return array{0: string, 1: string|null}
     */
    private static function voiceFor(TTSWrapper $tts, ?string $storedVoice, ?string $candidate, ?string $gender): array
    {
        $proposal = ['voice_id' => $storedVoice ?? '', 'fallback_voice_id' => $storedVoice === null ? $candidate : null];
        if ($storedVoice === null) {
            $proposal['default_gender'] = $gender ?? 'male';
        }

        return NpcVoiceFallback::requestedVoice($tts, $proposal);
    }

    /**
     * Runs one provider call through open, process and close, applies the voice filter, and returns the WAV bytes.
     *
     * Every published file is deleted in every case: the effective one named
     * by the job, the requested one earlier versions published, and the
     * filtered copy. Audio reported outside the preview directory is not read.
     * "none" returns the dry audio without running ffmpeg. Errors become
     * "provider_timeout", "connector_unusable", "provider_failed",
     * "unavailable" when the audio file cannot be written here, or
     * "filter_failed" (see filter()).
     *
     * @throws DomainException
     */
    private function speak(
        TTSWrapper $tts,
        string $voiceId,
        string $text,
        string $filterId,
        bool $applyPronunciation = true,
        bool $applyTextHook = true,
        bool $omitPayloadLogs = false,
    ): string {
        [$connectTimeout, $readTimeout, $totalTimeout] = $this->timeouts;
        $request = new TTSRequest(
            text: $text,
            cacheKey: 'preview-' . bin2hex(random_bytes(16)) . '.wav',
            voiceId: $voiceId,
            connectTimeout: $connectTimeout,
            readTimeout: $readTimeout,
            totalTimeout: $totalTimeout,
            maxResponseBytes: self::MAX_AUDIO_BYTES,
            omitPayloadLogs: $omitPayloadLogs,
        );
        $audioPaths = [$this->previewPath($request->cacheKey)];

        try {
            $job = $tts->open($request, applyTextHook: $applyTextHook, applyPronunciation: $applyPronunciation);
            $audioPaths[] = $this->previewPath($job->getCacheKey());
            try {
                $result = $tts->process($job);
            } finally {
                $tts->close($job);
            }
            if (!$result->isCompleted() || $result->audioPath === null) {
                throw new TTSException('The provider did not complete the preview audio.');
            }
            $audioPaths[] = $this->previewPath($result->cacheKey);
            if ($result->audioPath !== end($audioPaths)) {
                throw new TTSFileException('The preview audio was not published as a preview file in the preview directory.');
            }
            if ($filterId !== VoiceFilterCatalog::NONE) {
                $result = $this->filter($result, $filterId, $audioPaths);
            }
            $size = filesize($result->audioPath);
            $audio = $size !== false && $size <= self::MAX_AUDIO_BYTES ? file_get_contents($result->audioPath) : false;
            if (!is_string($audio) || !str_starts_with($audio, 'RIFF') || substr($audio, 8, 4) !== 'WAVE') {
                throw new TTSException('The preview audio is not a WAV file of at most ' . self::MAX_AUDIO_BYTES . ' bytes.');
            }

            return $audio;
        } catch (TTSTimeoutException $exception) {
            Logger::log(Logger::ERROR, 'VoicePreview', 'Preview timed out: ' . $exception->getMessage());
            throw new DomainException('provider_timeout');
        } catch (TTSConfigurationException $exception) {
            Logger::log(Logger::ERROR, 'VoicePreview', 'Preview connector not usable: ' . $exception->getMessage());
            throw new DomainException('connector_unusable');
        } catch (TTSFileException $exception) {
            // The audio file could not be written here: a server fault, not the provider's.
            Logger::log(Logger::ERROR, 'VoicePreview', 'Preview audio file failed: ' . $exception->getMessage());
            throw new DomainException('unavailable');
        } catch (TTSException $exception) {
            Logger::log(Logger::ERROR, 'VoicePreview', 'Preview failed: ' . $exception->getMessage());
            throw new DomainException('provider_failed');
        } finally {
            foreach (array_unique(array_filter($audioPaths)) as $audioPath) {
                if (!is_link($audioPath) && is_file($audioPath) && !@unlink($audioPath)) {
                    Logger::log(Logger::ERROR, 'VoicePreview', 'A preview audio file could not be removed; it is removed by the next preview.');
                }
            }
        }
    }

    /**
     * Applies the voice filter to the dry preview audio and returns the filtered result.
     *
     * VoiceFilter works in the preview directory's own AudioCache, never the
     * dialogue cache, and its output is limited to MAX_AUDIO_BYTES. The
     * filtered file's path is added to $audioPaths, so speak() deletes it with
     * the dry file; VoiceFilter removes its own temporary files, and anything
     * an interrupted run left is removed by the next preview. Every failure
     * becomes "filter_failed": the dry audio is never returned instead.
     *
     * @param list<string|null> $audioPaths
     * @throws DomainException
     */
    private function filter(TTSProcessResult $dry, string $filterId, array &$audioPaths): TTSProcessResult
    {
        try {
            $filter = new VoiceFilter(new AudioCache($this->previewDirectory()), $this->ffmpeg, maxOutputBytes: self::MAX_AUDIO_BYTES + 1);
            $filtered = $filter->apply($dry, $filterId);
            $audioPaths[] = $this->previewPath($filtered->cacheKey);
            if ($filtered === $dry || !$filtered->isCompleted() || $filtered->audioPath !== end($audioPaths)) {
                throw new TTSFileException('The filtered preview audio was not published as a preview file in the preview directory.');
            }

            return $filtered;
        } catch (TTSException | InvalidArgumentException $exception) {
            Logger::log(Logger::ERROR, 'VoicePreview', "Voice filter \"{$filterId}\" failed: {$exception->getMessage()}");
            throw new DomainException('filter_failed');
        }
    }

    /**
     * Runs the preview while holding the preview lock, after removing files an interrupted preview left behind.
     *
     * The lock is non-blocking, so a second preview fails with "busy" at once.
     * The lock file is opened without truncation; when another account
     * created it and it is not writable here, a read-only handle can still be
     * locked. A lock or directory this process cannot use is "unavailable".
     *
     * @param callable(): string $preview
     * @throws DomainException
     */
    private function whileLocked(callable $preview): string
    {
        $lockFile = $this->lockFile ?? dirname(__DIR__, 2) . '/cache/tts-preview.lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock === false && is_file($lockFile)) {
            $lock = @fopen($lockFile, 'r');
        }
        if ($lock === false) {
            Logger::log(Logger::ERROR, 'VoicePreview', "The preview lock file cannot be opened: {$lockFile}");
            throw new DomainException('unavailable');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $heldElsewhere)) {
                if ($heldElsewhere !== 1) {
                    Logger::log(Logger::ERROR, 'VoicePreview', "The preview lock file cannot be locked: {$lockFile}");
                }
                throw new DomainException($heldElsewhere === 1 ? 'busy' : 'unavailable');
            }
            try {
                $this->prepareDirectory();

                return $preview();
            } finally {
                flock($lock, LOCK_UN);
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * Creates the preview directory, or removes what an interrupted preview left in it.
     *
     * Only regular files named like preview audio, under its requested or its
     * effective key (filtered copies have keys of the same form), or like its
     * temporary files are removed; anything else,
     * links included, is left alone. The lock is held, so no other preview is
     * using them.
     *
     * @throws DomainException "unavailable" when the directory cannot be used.
     */
    private function prepareDirectory(): void
    {
        $directory = $this->previewDirectory();
        if (is_link($directory)) {
            Logger::log(Logger::ERROR, 'VoicePreview', "The preview directory is a link and is not used: {$directory}");
            throw new DomainException('unavailable');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0770) && !is_dir($directory)) {
            Logger::log(Logger::ERROR, 'VoicePreview', "The preview directory cannot be created: {$directory}");
            throw new DomainException('unavailable');
        }
        $entries = @scandir($directory);
        if ($entries === false || !is_writable($directory) || !is_executable($directory)) {
            Logger::log(Logger::ERROR, 'VoicePreview', "The preview directory cannot be used: {$directory}");
            throw new DomainException('unavailable');
        }
        foreach ($entries as $entry) {
            $path = $directory . '/' . $entry;
            $isPreviewFile = self::isPreviewKey($entry) || preg_match(self::TEMPORARY_PATTERN, $entry) === 1;
            if ($isPreviewFile && !is_link($path) && is_file($path) && !@unlink($path)) {
                Logger::log(Logger::ERROR, 'VoicePreview', "A leftover preview file could not be removed: {$entry}");
            }
        }
    }

    /**
     * Creates the TTS wrapper for a connector, writing audio to the preview directory.
     *
     * @throws TTSConfigurationException When the connector cannot be used.
     */
    private function wrapper(TtsConnector $connector): TTSWrapper
    {
        return TTSWrapper::fromConnector($connector, $this->transport, new AudioCache($this->previewDirectory()), $this->samples());
    }

    /**
     * Returns the voice samples exported from the game, the same ones dialogue uses.
     */
    private function samples(): VoiceSampleCache
    {
        return $this->voiceSamples ?? new VoiceSampleCache(VoiceSampleCache::getDefaultDirectory());
    }

    /**
     * Returns the directory preview audio is written to.
     */
    private function previewDirectory(): string
    {
        // Without a trailing slash, as AudioCache builds its paths.
        return rtrim($this->directory ?? dirname(__DIR__, 2) . '/cache/tts-preview', '/');
    }

    /**
     * Returns the path of preview audio published under a key in the preview directory, or null for any other name.
     */
    private function previewPath(string $cacheKey): ?string
    {
        return self::isPreviewKey($cacheKey) ? $this->previewDirectory() . '/' . $cacheKey : null;
    }

    /**
     * Returns whether a file name is a requested or an effective preview key.
     */
    private static function isPreviewKey(string $name): bool
    {
        return preg_match(self::KEY_PATTERN, $name) === 1 || preg_match(self::EFFECTIVE_KEY_PATTERN, $name) === 1;
    }

    /**
     * Returns a stored name cut to a length the page can show, without control characters.
     */
    private static function shown(string $value): string
    {
        $value = (string) preg_replace('/\p{Cc}/u', '', $value);

        return mb_substr($value, 0, self::MAX_SHOWN_CHARACTERS, 'UTF-8');
    }
}
