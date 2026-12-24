<?php

/**
 * Selects the chat connector for an admitted dialogue request.
 *
 * Chat modes are the user's named list in core_chat_mode. llm.conversation_mode stores one mode's key, or Rotate.
 * Each mode names one Global LLM connector. A profile may choose its own connector for any mode
 * (core_profile_chat_mode); a mode it leaves out uses the mode's connector. A mode that has neither, or no longer
 * exists, uses Standard's route.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\Npc;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Managers\ConfigManager\ConfigManager;

final class NpcDialogueModel
{
    /** Connector a book comment uses when that reading stored no model. Not an NPC dialogue route. */
    public const COMPATIBILITY_CONNECTOR_ID = 1;
    public const STANDARD = 'standard';
    public const ROTATE = 'rotate';

    /**
     * Returns every chat mode in list order, keyed by mode key.
     *
     * @return array<string, array{key: string, name: string, connector_id: int|null, icon: string, color: string, in_rotation: bool}>
     */
    public static function modes(): array
    {
        $rows = Database::getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT mode_key, name, connector_id, icon, color, in_rotation FROM core_chat_mode ORDER BY position, id'
        );
        $modes = [];
        foreach ($rows as $row) {
            $modes[(string) $row['mode_key']] = [
                'key' => (string) $row['mode_key'],
                'name' => (string) $row['name'],
                'connector_id' => $row['connector_id'] === null ? null : (int) $row['connector_id'],
                'icon' => (string) $row['icon'],
                'color' => (string) $row['color'],
                'in_rotation' => (bool) $row['in_rotation'],
            ];
        }

        return $modes;
    }

    /**
     * Lists the modes the game and the chat menu offer: key, name, icon and colour, in list order.
     *
     * @return list<array{key: string, name: string, icon: string, color: string}>
     */
    public static function modeList(): array
    {
        return array_map(
            static fn (array $mode): array => ['key' => $mode['key'], 'name' => $mode['name'], 'icon' => $mode['icon'], 'color' => $mode['color']],
            array_values(self::modes())
        );
    }

    /** Reports the saved conversation mode, including Rotate. A mode that no longer exists reads as Standard. */
    public static function storedMode(): string
    {
        $mode = (new ConfigManager())->explain(ConfigManager::CONVERSATION_MODE)['value'];
        if ($mode === self::ROTATE || (is_string($mode) && isset(self::modes()[$mode]))) {
            return $mode;
        }

        return self::STANDARD;
    }

    /** Routes callers outside ordinary exchanges to Standard when Rotate is selected. */
    public static function activeMode(): string
    {
        $mode = self::storedMode();

        return $mode === self::ROTATE ? self::STANDARD : $mode;
    }

    /** Chooses the concrete mode to hold for this exchange and its Rechat replies. */
    public static function exchangeMode(?int $characterId): string
    {
        $mode = self::storedMode();
        if ($mode !== self::ROTATE) {
            return $mode;
        }
        if ($characterId === null || !(new ConfigManager())->isOn(ConfigManager::DIALOGUE_CONNECTOR_ROTATE, $characterId)) {
            return self::STANDARD;
        }
        $roles = self::eligibleRotationRoles($characterId);

        return $roles === [] ? self::STANDARD : $roles[array_rand($roles)];
    }

    /**
     * Returns the keys of the modes Rotate may pick, in list order: in rotation, with a usable chat connector.
     *
     * The connector is the one the NPC's profile chooses for the mode, else the mode's own. Two modes on the same
     * connector count once. Validation looks only at stored connector records, so admission never loads credentials
     * or calls a provider.
     *
     * @return list<string>
     */
    public static function eligibleRotationRoles(int $characterId): array
    {
        $chosen = self::profileConnectors(Npc::findByCharacterId($characterId)?->getProfileId());
        $modes = [];
        foreach (self::modes() as $key => $mode) {
            $mode['connector_id'] = $chosen[$key] ?? $mode['connector_id'];
            if ($mode['in_rotation'] && $mode['connector_id'] !== null) {
                $modes[$key] = $mode;
            }
        }
        $connectors = LlmConnector::findByIds(array_column($modes, 'connector_id'));
        $roles = [];
        foreach ($modes as $key => $mode) {
            $id = $mode['connector_id'];
            $connector = $connectors[$id] ?? null;
            if ($connector === null) {
                continue;
            }
            unset($connectors[$id]);
            $parts = parse_url(trim((string) $connector->getUrl()));
            if (!is_array($parts)
                || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
                || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
                || LLMWrapper::isDecisionOnly($connector->getModel(), $parts)) {
                continue;
            }
            $roles[] = $key;
        }

        return $roles;
    }

    /** Resolves one mode for an NPC's assigned profile without loading provider credentials or calling a provider. */
    public static function connectorFor(?int $characterId, string $mode = self::STANDARD): array
    {
        $profileId = $characterId === null ? null : Npc::findByCharacterId($characterId)?->getProfileId();

        return self::forProfile($profileId, $mode);
    }

    /**
     * Returns the profile's connector for the mode, else the mode's own, then the same for Standard.
     *
     * @return array{connector_id: int|null, source: string, profile_id: int|null, effective_mode: string}
     */
    public static function forProfile(?int $profileId, string $mode = self::STANDARD): array
    {
        $modes = self::modes();
        $chosen = self::profileConnectors($profileId);
        foreach ($mode === self::STANDARD ? [self::STANDARD] : [$mode, self::STANDARD] as $key) {
            if (isset($chosen[$key], $modes[$key])) {
                return ['connector_id' => $chosen[$key], 'source' => NpcVoice::SOURCE_NPC_PROFILE, 'profile_id' => $profileId, 'effective_mode' => $key];
            }
            $connectorId = $modes[$key]['connector_id'] ?? null;
            if ($connectorId !== null) {
                return ['connector_id' => $connectorId, 'source' => ConfigManager::SCOPE_GLOBAL, 'profile_id' => null, 'effective_mode' => $key];
            }
        }

        return ['connector_id' => null, 'source' => NpcVoice::SOURCE_UNSET, 'profile_id' => null, 'effective_mode' => self::STANDARD];
    }

    /**
     * Returns the connectors a profile chose for chat modes, keyed by mode key. None for no profile.
     *
     * @return array<string, int>
     */
    public static function profileConnectors(?int $profileId): array
    {
        if ($profileId === null) {
            return [];
        }
        $connection = Database::getEntityManager()->getConnection();
        $rows = $connection->fetchAllKeyValue(
            'SELECT mode_key, connector_id FROM core_profile_chat_mode WHERE profile_id = ?',
            [$profileId]
        );

        return array_map('intval', $rows);
    }
}
