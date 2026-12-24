<?php

/**
 * Describes and speaks a narrator voice from local authoring settings without reading history or writing a draft.
 *
 * Readiness uses NpcVoice::forProfile(), the same connector route as
 * NarratorAudio. Speech uses VoicePreview's lock, directory, filter and
 * cleanup, with pronunciation left on and the text hook left off, which is
 * what NarratorAudio::prepare() already does. An effect filter is accepted
 * only for that one preview. It is not stored on the narrator.
 */
declare(strict_types=1);

namespace Chim\Managers\Narrator;

use Chim\Core\DbManager\Dao\NarratorAuthoredDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\TtsConnector;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\CharacterManager\NpcVoice;
use Chim\Managers\CharacterManager\VoicePreview;
use DomainException;
use JsonException;

final class NarratorVoicePreview
{
    public const MARKER = 'voice-preview';
    public const MAX_TEXT_CHARACTERS = 300;
    public const MAX_BODY_BYTES = 4096;

    public const ERRORS = [
        'forbidden' => [403, 'The server refused this request.'],
        'invalid_origin' => [403, 'Narrator voice preview only accepts requests from this server\'s own page.'],
        'length_required' => [411, 'Content-Length is required.'],
        'too_large' => [413, 'The request is too large.'],
        'invalid_input' => [400, 'Send a saved narrator, its playthrough, and a sample of 1 to 300 characters.'],
        'unknown_voice_filter' => [400, 'This voice filter is not offered by the server. Choose one from the list.'],
        'connector_missing' => [422, 'The TTS connector for this profile does not exist. Choose another profile.'],
        'connector_unusable' => [422, 'The TTS connector for this profile is not usable. Check its driver, URL and API key.'],
        'unknown_playthrough' => [404, 'This playthrough was not found.'],
        'unknown_narrator' => [404, 'This narrator was not found.'],
        'busy' => [429, 'Another voice preview is being generated. Try again when it finishes.'],
        'provider_failed' => [502, 'The TTS provider did not return usable audio. Try again or check the connector.'],
        'provider_timeout' => [504, 'The TTS provider took too long to answer.'],
        'filter_failed' => [500, 'The voice filter could not be applied, so no audio was returned. Try another filter or check that ffmpeg works on the server.'],
        'unavailable' => [503, 'Narrator voice preview is unavailable on the server right now.'],
    ];

    private const MAX_SHOWN_CHARACTERS = 128;

    /**
     * @param VoicePreview|null $speaker Shared preview speech. Tests pass one with a fake transport.
     */
    public function __construct(private readonly ?VoicePreview $speaker = null)
    {
    }

    /**
     * Returns why a preview request is refused, or null when it may go on.
     *
     * Access follows NPC voice preview. LocalAccess allows any browser that
     * reaches the server. A POST must also carry the preview marker and come from a page
     * of this server.
     *
     * @param array<string, mixed> $server
     */
    public static function refusal(array $server, string $method): ?string
    {
        if (!LocalAccess::allows($server)) {
            return 'forbidden';
        }

        return $method === 'POST' && !SameOriginRequest::check($server, self::MARKER) ? 'invalid_origin' : null;
    }

    /** Validates the two saved narrator coordinates used by both reads and auditions. */
    public static function readinessQuery(array $query): array
    {
        if (array_diff(array_keys($query), ['playthrough_id', 'narrator_id']) !== []) {
            throw new DomainException('invalid_input');
        }

        return [
            'playthrough_id' => self::uuid($query['playthrough_id'] ?? null),
            'narrator_id' => self::uuid($query['narrator_id'] ?? null),
        ];
    }

    /** Reads an explicit sample request. Connector and voice overrides are never accepted here. */
    public static function readInput(string $body): array
    {
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new DomainException('too_large');
        }
        try {
            $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException('invalid_input');
        }
        if (!is_array($input) || array_diff(array_keys($input), ['playthrough_id', 'narrator_id', 'text', 'voice_filter_preset']) !== []) {
            throw new DomainException('invalid_input');
        }
        $filter = $input['voice_filter_preset'] ?? VoiceFilterCatalog::NONE;
        if (!is_string($filter) || !VoiceFilterCatalog::isKnown($filter)) {
            throw new DomainException('unknown_voice_filter');
        }

        return self::readinessQuery(array_intersect_key($input, ['playthrough_id' => true, 'narrator_id' => true])) + [
            'text' => self::boundedLine($input['text'] ?? null),
            'voice_filter_preset' => $filter,
        ];
    }

    /** Uses the local authoring roster and its built-in record without reading a transcript or checkpoint. */
    public static function savedSettings(string $playthrough, string $narrator): array
    {
        $connection = Database::getEntityManager()->getConnection();
        if (!NarratorAuthoredDAO::playthroughExists($connection, $playthrough)) {
            throw new DomainException('unknown_playthrough');
        }
        $roster = new NarratorAuthoredDAO($connection, $playthrough);
        foreach (NarratorAuthoring::withShippedDefault($roster->items()) as $item) {
            if ($item['id'] === $narrator) {
                return ['profile_id' => $item['settings']['profile_id'], 'voice' => $item['settings']['voice']];
            }
        }

        throw new DomainException('unknown_narrator');
    }

    /**
     * Describes the connector and voice a preview would use, without contacting the provider.
     *
     * The catalogue is offered so a later preview can name one for that call only.
     * A missing or unusable connector is reported, not thrown.
     *
     * @return array<string, mixed>
     */
    public function describe(?int $profileId, string $voice): array
    {
        $choice = NpcVoice::forProfile($profileId);
        $connector = $choice['connector_id'] === null ? null : TtsConnector::findById($choice['connector_id']);
        $info = [
            'previewable' => false,
            'code' => 'no_connector',
            'connector' => $connector === null ? null : ['label' => self::shown((string) $connector->getLabel()), 'status' => 'ready'],
            'voice' => ['id' => self::shown($voice), 'source' => $voice === '' ? 'provider_default' : 'saved', 'mapped' => null],
            'voice_filter_presets' => VoiceFilterCatalog::options(),
        ];
        if ($connector === null) {
            return $info;
        }
        try {
            $this->speaker()->connectorVoice($connector, $voice);
            $info['code'] = null;
            $info['previewable'] = true;
        } catch (DomainException $exception) {
            if ($exception->getMessage() !== 'connector_unusable') {
                throw $exception;
            }
            $info['connector']['status'] = 'unusable';
            $info['code'] = 'connector_unusable';
        }

        return $info;
    }

    /**
     * Speaks the caller's line with the profile's connector and returns the WAV bytes.
     *
     * $filterId null and "none" leave the audio dry, as narrator speech does.
     * Any other catalogue id is applied for this response only. The line must
     * already be bounded like readInput()'s. Nothing is saved.
     *
     * @throws DomainException With a key of ERRORS.
     */
    public function synthesize(?int $profileId, string $voice, string $text, ?string $filterId = null): string
    {
        $filterId ??= VoiceFilterCatalog::NONE;
        if (!VoiceFilterCatalog::isKnown($filterId)) {
            throw new DomainException('unknown_voice_filter');
        }
        $choice = NpcVoice::forProfile($profileId);
        $connector = ($choice['connector_id'] === null ? null : TtsConnector::findById($choice['connector_id']))
            ?? throw new DomainException('connector_missing');
        $resolved = $this->speaker()->connectorVoice($connector, $voice);
        $audio = $this->speaker()->speakResolved(
            $connector,
            $resolved['provider_voice'],
            $text,
            $filterId,
            applyTextHook: false,
            applyPronunciation: true,
            omitPayloadLogs: true,
        );
        Logger::log(
            Logger::INFO,
            'NarratorVoicePreview',
            sprintf(
                'Previewed %d characters with connector #%d and voice filter "%s" (%d bytes).',
                mb_strlen($text, 'UTF-8'),
                (int) $choice['connector_id'],
                $filterId,
                strlen($audio)
            )
        );

        return $audio;
    }

    private function speaker(): VoicePreview
    {
        return $this->speaker ?? new VoicePreview();
    }

    /** Refuses empty, malformed, or nested IDs before any database read. */
    private static function uuid(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value) !== 1) {
            throw new DomainException('invalid_input');
        }

        return $value;
    }

    /**
     * @throws DomainException "invalid_input".
     */
    private static function boundedLine(mixed $text): string
    {
        if (!is_string($text)) {
            throw new DomainException('invalid_input');
        }
        $trimmed = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $text);
        $text = is_string($trimmed) ? $trimmed : '';
        $length = mb_strlen($text, 'UTF-8');
        if ($length < 1 || $length > self::MAX_TEXT_CHARACTERS || preg_match('/[^\P{Cc}\t\n]/u', $text) === 1) {
            throw new DomainException('invalid_input');
        }

        return $text;
    }

    private static function shown(string $value): string
    {
        $value = (string) preg_replace('/\p{Cc}/u', '', $value);

        return mb_substr($value, 0, self::MAX_SHOWN_CHARACTERS, 'UTF-8');
    }
}
