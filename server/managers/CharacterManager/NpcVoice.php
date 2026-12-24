<?php

/**
 * Chooses the TTS connector that voices an NPC, the one rule shared by dialogue and the voice preview.
 *
 * The NPC's stored voice is not chosen here: Npc::findVoiceId() is already its
 * single source, and a voice sent with a game dialogue request stays in the
 * dialogue API. fallbackCandidate() gives the preview its race and gender
 * candidate, under a stricter rule than dialogue's single actor link.
 * agreedGender() is the same kind of rule for the connector's per-gender default.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcActor;
use Chim\Core\Entities\System\Profile;
use Chim\Core\Entities\System\TtsConnector;
use Chim\Drivers\Tts\NpcVoiceFallback;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Throwable;

final class NpcVoice
{
    public const SOURCE_NPC_PROFILE = 'npc_profile';
    public const SOURCE_FALLBACK = 'fallback';
    // Nothing chose a connector: connector_id is null. Race and voice-name fallbackCandidate() is separate.
    public const SOURCE_UNSET = 'unset';

    /**
     * Returns the TTS connector that voices an NPC, or null when none is chosen.
     *
     * The assigned profile can override the Global voice. An unset voice stays silent.
     */
    public static function connectorId(?int $characterId): ?int
    {
        return self::connectorFor($characterId)['connector_id'];
    }

    /**
     * Uses the voice language for an Automatic spoken reply when opted in.
     * False means an audio route has not selected its connector yet. Capture
     * the same selection for synthesis when the prompt needs it first.
     */
    public static function replyLanguage(
        ConfigManager $config,
        int $npcId,
        int|false|null &$connectorId,
        ?string $language = null,
    ): string {
        $language ??= $config->getForCharacter(ConfigManager::DIALOGUE_REPLY_LANGUAGE, $npcId);
        if ($language !== 'auto' || $connectorId === null
            || !$config->getForCharacter(ConfigManager::DIALOGUE_REPLY_LANGUAGE_FROM_VOICE, $npcId)) {
            return $language;
        }

        try {
            if ($connectorId === false) {
                $connectorId = self::connectorId($npcId);
            }
            $connector = $connectorId === null ? null : TtsConnector::findById($connectorId);
            $voiceLanguage = $connector === null ? null : TTSWrapper::configuredSpeechLanguage($connector);

            return isset(ConfigManager::DIALOGUE_LANGUAGES[$voiceLanguage ?? '']) ? $voiceLanguage : $language;
        } catch (Throwable $failure) {
            Logger::log(Logger::INFO, 'NpcVoice', 'Voice language unavailable (' . $failure::class . ').');

            return $language;
        }
    }

    /**
     * Returns the connector connectorId() chooses, and which rule chose it, for the voice preview.
     *
     * @return array{connector_id: int|null, source: string, profile_id: int|null}
     */
    public static function connectorFor(?int $characterId): array
    {
        return self::forProfile($characterId === null ? null : Npc::findByCharacterId($characterId)?->getProfileId());
    }

    /**
     * Returns what connectorFor() returns for a speaker of the given profile (null for none), such as a narrator.
     *
     * @return array{connector_id: int|null, source: string, profile_id: int|null}
     */
    public static function forProfile(?int $profileId): array
    {
        $connectorId = $profileId === null ? null : Profile::findById($profileId)?->getTtsConnectorId();
        if ($connectorId !== null) {
            return ['connector_id' => $connectorId, 'source' => self::SOURCE_NPC_PROFILE, 'profile_id' => $profileId];
        }
        $connectorId = ConfigManager::globalConnectorId(ConfigManager::NPC_TTS_CONNECTOR_ID);
        if ($connectorId !== null) {
            return ['connector_id' => $connectorId, 'source' => ConfigManager::SCOPE_GLOBAL, 'profile_id' => null];
        }

        return ['connector_id' => null, 'source' => self::SOURCE_UNSET, 'profile_id' => null];
    }

    /**
     * Returns the legacy race and gender voice to try for an NPC without a saved voice, for the voice preview.
     *
     * A preview has no game request, so no single actor link to read; the
     * candidate (NpcVoiceFallback::candidate()) is given only when the NPC has
     * linked actors and every one of them yields the same non-null voice. No
     * link, a link without race or gender, or links that disagree give null.
     * Whether the connector speaks it is checked by NpcVoiceFallback::select().
     */
    public static function fallbackCandidate(int $characterId): ?string
    {
        $candidate = null;
        foreach (NpcActor::findByCharacterId($characterId) as $index => $actor) {
            $voice = NpcVoiceFallback::candidate($actor->getRace(), $actor->getGender());
            if ($voice === null || ($index > 0 && $voice !== $candidate)) {
                return null;
            }
            $candidate = $voice;
        }

        return $candidate;
    }

    /**
     * Returns the gender every linked actor shares, or null when they do not.
     *
     * Used for the connector's male or female default when a preview has no
     * single actor. No link, a link whose gender is unknown, or links that
     * disagree all give null; the caller then uses the male default. Race is
     * not consulted.
     *
     * @return 'male'|'female'|null
     */
    public static function agreedGender(int $characterId): ?string
    {
        $agreed = null;
        $found = false;
        foreach (NpcActor::findByCharacterId($characterId) as $actor) {
            $found = true;
            $gender = NpcVoiceFallback::knownGender($actor->getGender());
            if ($gender === null || ($agreed !== null && $gender !== $agreed)) {
                return null;
            }
            $agreed = $gender;
        }

        return $found ? $agreed : null;
    }

}
