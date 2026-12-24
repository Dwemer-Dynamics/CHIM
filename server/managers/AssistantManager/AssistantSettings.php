<?php

/**
 * The distro assistant's fixed identity and voice. It has no settings of its own.
 *
 * The assistant is always on, on the web pages and in game, and is always named DEFAULT_NAME. In game it speaks
 * with the NPC voice connector and VOICE. The assistant.* settings it once had are
 * retired (ConfigManager::RETIRED_SETTING_KEYS); rows an older install stored stay and are ignored.
 */
declare(strict_types=1);

namespace Chim\Managers\AssistantManager;

use Chim\Managers\ConfigManager\ConfigManager;

final class AssistantSettings
{
    public const DEFAULT_NAME = 'Assistant';
    /** The in-game voice: the male Nord voice, the default the retired assistant.voice setting had. */
    public const VOICE = 'malenord';

    /**
     * Returns the TTS connector id for in-game speech (the NPC voice connector), or null.
     */
    public static function ttsConnectorId(): ?int
    {
        return ConfigManager::globalConnectorId(ConfigManager::NPC_TTS_CONNECTOR_ID);
    }

    /**
     * Returns the fixed public part for /api/v1/health; it opens no database.
     *
     * @return array{enabled: bool, in_game: bool, name: string}
     */
    public static function publicPart(): array
    {
        return ['enabled' => true, 'in_game' => true, 'name' => self::DEFAULT_NAME];
    }
}
