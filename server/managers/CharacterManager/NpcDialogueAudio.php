<?php

/** Synthesizes NPC dialogue with the selected connector, voice, language and filter. */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\Entities\System\TtsConnector;
use Chim\Drivers\Tts\Audio\VoiceFilter;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Drivers\Tts\DeliveryCues;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\NpcVoiceFallback;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\Logger;
use Chim\Lib\PronunciationScope;
use Chim\Managers\TtsStudio\StudioVoiceBindings;
use DomainException;

final class NpcDialogueAudio
{
    // After a failed link or clone, lines of that voice skip it for this long instead of retrying on every line.
    private const ACCOUNT_VOICE_RETRY_SECONDS = 600;
    private const INWORLD_RETRY_SECONDS = 30;

    /**
     * Resolves a fallback once and returns the same cache payload for replies and reading passages.
     *
     * A proposed race voice the connector speaks replaces voice_id. Otherwise a
     * default_gender on the same proposal (the exact actor, or a verified
     * preview, using male when its gender is unknown) may supply that
     * connector's explicit default ID. The result is written back as
     * voice_id with no fallback, so a later line or a book
     * passage that already holds this array requests the same voice.
     * resolveVoiceId() then supplies the cache identity. An array without a
     * fallback or default_gender is left as it was, including an explicit ''.
     *
     * @param array{voice_id: string, fallback_voice_id: string|null, default_gender?: 'male'|'female', fallback_actor?: array{race: mixed, gender: mixed}} $voice
     */
    public static function synthesize(
        array $input,
        array $data,
        string $text,
        array &$voice,
        ?int $connectorId,
        ?VoiceFilter $voiceFilter = null,
        string $voiceFilterId = VoiceFilterCatalog::NONE,
        string $requestId = '',
        ?PronunciationScope $scope = null,
        ?string $soundTag = null,
        bool $protectInlineTags = false,
        bool $dialogueCues = false,
    ): array {
        return self::start(
            $input, $data, $text, $voice, $connectorId, $voiceFilter, $voiceFilterId, $requestId, $scope, $soundTag, $protectInlineTags, $dialogueCues
        )->finish();
    }

    /**
     * Sends the line to the TTS provider and returns at once, so its audio generates while other work goes on.
     *
     * The voice is resolved as in synthesize() and written back to $voice, so the later lines of a reply use the
     * same voice. Collect the audio with finish() on the returned job; a job never collected is closed when dropped.
     *
     * @param array{voice_id: string, fallback_voice_id: string|null, default_gender?: 'male'|'female', fallback_actor?: array{race: mixed, gender: mixed}} $voice
     * @throws TTSException When no connector is chosen or the request cannot be started.
     */
    public static function start(
        array $input,
        array $data,
        string $text,
        array &$voice,
        ?int $connectorId,
        ?VoiceFilter $voiceFilter = null,
        string $voiceFilterId = VoiceFilterCatalog::NONE,
        string $requestId = '',
        ?PronunciationScope $scope = null,
        ?string $soundTag = null,
        bool $protectInlineTags = false,
        bool $dialogueCues = false,
    ): PendingNpcAudio {
        // NpcVoice chose no connector: the line has no audio, as when its connector is missing.
        $tts = TTSWrapper::fromConnectorId($connectorId ?? throw new TTSConfigurationException('No NPC voice connector is chosen.'));
        // Try the proposed game voice before requestedVoice discards an unlinked race fallback.
        // A saved empty choice still means the provider default. Never clone that default as a game voice.
        $inworld = $tts->getDriverName() === 'inworld';
        // Inworld reads the original cue to select its delivery. Other voices get only the words.
        if ($dialogueCues && !$inworld) {
            $text = DeliveryCues::display($text);
        }
        $candidate = $voice['voice_id'] !== '' ? $voice['voice_id'] : ($voice['fallback_voice_id'] ?? '');
        if ($inworld && $candidate !== '' && !str_contains($candidate, '__') && !$tts->speaksGameVoice($candidate)) {
            if (self::prepareAccountVoice($connectorId, $candidate, $missing)) {
                $tts = TTSWrapper::fromConnectorId($connectorId);
            } elseif ($missing && isset($voice['fallback_actor'])) {
                // Only a confirmed account miss can replace an unfamiliar saved ID.
                $alternate = NpcVoiceFallback::choose(null, null, $voice['fallback_actor'], true);
                $raceVoice = $alternate['fallback_voice_id'];
                if ($raceVoice !== null && strcasecmp($candidate, $raceVoice) !== 0 && !$tts->speaksGameVoice($raceVoice)
                    && self::prepareAccountVoice($connectorId, $raceVoice, lookupOnly: true)) {
                    $tts = TTSWrapper::fromConnectorId($connectorId);
                }
                // Keep a direct ID usable if no substitute exists. Leave the NPC's saved choice untouched.
                $replacement = NpcVoiceFallback::requestedVoice($tts, $alternate)[0];
                if ($replacement !== '' || $tts->resolveVoiceId('') !== '') {
                    $voice = ['voice_id' => $replacement, 'fallback_voice_id' => null];
                }
            } elseif ($voice['voice_id'] !== '' && $tts->isGameVoiceName($candidate)) {
                $voice['voice_id'] = '';
            }
        }
        if ($voice['fallback_voice_id'] !== null || (array_key_exists('default_gender', $voice) && $voice['voice_id'] === '')) {
            $voice = ['voice_id' => NpcVoiceFallback::requestedVoice($tts, $voice)[0], 'fallback_voice_id' => null];
        }
        if ($tts->getDriverName() === 'cartesia' && self::prepareAccountVoice($connectorId, $voice['voice_id'])) {
            $tts = TTSWrapper::fromConnectorId($connectorId);
        }
        $voiceId = $tts->resolveVoiceId($voice['voice_id']);
        $request = new TTSRequest(
            text: $text,
            cacheKey: hash('sha256', $text . '|' . ($data['character'] ?? '') . '|' . $connectorId . '|' . $voiceId . ($soundTag === null ? '' : '|' . $soundTag)) . '.wav',
            voiceId: $voiceId,
            mood: (string) ($input['dialogue']['mood'] ?? ''),
            emotion: ['emotion' => (string) ($data['emotion'] ?? ''), 'intensity' => (string) ($data['emotion_intensity'] ?? '')],
            language: TTSRequest::optionalLanguage($data['lang'] ?? null),
        );
        $job = $tts->open($request, scope: $scope, soundTag: $soundTag, protectInlineTags: $protectInlineTags);

        return new PendingNpcAudio($tts, $job, $voiceFilter, $voiceFilterId, $requestId);
    }

    /**
     * Links or clones the account voice of an Inworld or Cartesia connector for a game voice (StudioVoiceBindings::prepare()).
     *
     * Returns true when a binding was added, so the caller reloads the connector. A failure
     * is logged and the line goes on as before; the voice is then not tried again for
     * the provider retry interval, so a missing workspace or sample never costs a provider
     * call or a log entry on every line. A busy Studio lock is retried on the next line.
     *
     * @param bool|null $missing Reports a completed lookup with no usable account voice.
     * @param bool $lookupOnly Allow a link but never create a substitute voice.
     */
    private static function prepareAccountVoice(
        int $connectorId,
        string $voiceId,
        ?bool &$missing = null,
        bool $lookupOnly = false
    ): bool {
        $missing = false;
        if (trim($voiceId) === '') {
            return false;
        }
        $connector = TtsConnector::findById($connectorId);
        if ($connector === null) {
            return false;
        }
        // Changing the workspace, endpoint or credential ID must invalidate an earlier failure.
        $scope = StudioVoiceBindings::scope($connector);
        $marker = sys_get_temp_dir() . '/chim-account-voice-' . hash('sha256', $connectorId . '|' . $scope . '|' . strtolower(trim($voiceId)));
        $inworld = strtolower((string) $connector->getDriver()) === 'inworld';
        $retry = $inworld ? self::INWORLD_RETRY_SECONDS : self::ACCOUNT_VOICE_RETRY_SECONDS;
        // Remember confirmed misses across replies without mistaking a timeout for a missing voice.
        if ($lookupOnly) {
            $marker .= '.lookup';
        }
        $missMarker = $marker . '.missing';
        if ($inworld && is_file($missMarker) && time() - (int) filemtime($missMarker) < $retry) {
            $missing = true;

            return false;
        }
        if (is_file($marker) && time() - (int) filemtime($marker) < $retry) {
            return false;
        }
        try {
            $added = StudioVoiceBindings::prepare($connector, $voiceId, $lookupOnly);
        } catch (DomainException $exception) {
            $missing = $inworld && in_array($exception->getMessage(), ['unknown_sample', 'voice_not_found'], true);
            Logger::log($missing ? Logger::WARN : Logger::ERROR, 'NpcDialogueAudio',
                "Account voice for \"{$voiceId}\" on connector #{$connectorId} not prepared: {$exception->getMessage()}");
            if ($exception->getMessage() !== 'studio_busy') {
                @touch($missing ? $missMarker : $marker);
            }

            return false;
        }
        if ($added) {
            Logger::log(Logger::INFO, 'NpcDialogueAudio', "Account voice for \"{$voiceId}\" on connector #{$connectorId} linked or cloned.");
        }

        return $added;
    }
}
