<?php

/**
 * Reads the nicknames an NPC uses for the player.
 *
 * They live in the JSON metadata of the NPC's profile (core_profiles.metadata)
 * and of the NPC itself (core_npc.metadata), as a list under "player_aliases":
 *
 *   {"player_aliases": ["my love", "mi amor"]}
 *
 * The profile's aliases apply to every NPC of the profile; the NPC's own are added to them.
 */
declare(strict_types=1);

namespace Chim\Managers\ListenerManager;

use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Profile;

final class ListenerAliases
{
    public const METADATA_KEY = 'player_aliases';

    private const MAX_LENGTH = 100;

    /**
     * Returns the player aliases of an NPC: its profile's, then its own, each once.
     *
     * @return array<int, string>
     */
    public static function forNpc(int $characterId): array
    {
        $npc = Npc::findByCharacterId($characterId);
        if ($npc === null) {
            return [];
        }
        $profileId = $npc->getProfileId();
        $profile = $profileId === null ? null : Profile::findById($profileId);

        return self::merge(self::fromMetadata($profile?->getMetadata()), self::fromMetadata($npc->getMetadata()));
    }

    /**
     * Returns the valid aliases of one metadata object; entries that are not short printable text are skipped.
     *
     * @return array<int, string>
     */
    public static function fromMetadata(mixed $metadata): array
    {
        $stored = is_array($metadata) ? ($metadata[self::METADATA_KEY] ?? null) : null;
        $aliases = [];
        foreach (is_array($stored) ? $stored : [] as $alias) {
            $alias = is_string($alias) ? trim($alias) : '';
            if ($alias !== '' && mb_strlen($alias) <= self::MAX_LENGTH && preg_match('/[\x00-\x1F\x7F]/', $alias) !== 1) {
                $aliases[] = $alias;
            }
        }

        return self::merge($aliases, []);
    }

    /**
     * Joins alias lists, keeping each alias once (compared without case).
     *
     * @param array<int, string> ...$lists
     * @return array<int, string>
     */
    public static function merge(array ...$lists): array
    {
        $aliases = [];
        foreach (array_merge(...$lists) as $alias) {
            $aliases[mb_strtolower($alias)] ??= $alias;
        }

        return array_values($aliases);
    }

    /**
     * Returns the router's alias map: every alias stands for the player's name.
     *
     * @param array<int, string> $aliases
     * @return array<string, string>
     */
    public static function forPlayer(array $aliases, string $playerName): array
    {
        $playerName = trim($playerName);

        return $playerName === '' ? [] : array_fill_keys($aliases, $playerName);
    }
}
