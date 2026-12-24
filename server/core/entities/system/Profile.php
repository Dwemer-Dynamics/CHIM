<?php

declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\ProfileDAO;
use Chim\Core\Entities\Base\AbstractProfile;
use Chim\Managers\ConfigManager\ConfigManager;
use InvalidArgumentException;

class Profile extends AbstractProfile
{
    use CopiesMappedEntity;

    /**
     * Finds an ordinary, assignable profile by its ID.
     *
     * The server-owned NPC defaults profile is not an assignable profile, so
     * its ID finds nothing here; read it through findNpcDefaults() instead.
     */
    public static function findById(int $id): ?self
    {
        $profile = ProfileDAO::find($id);

        return $profile === null || $profile->getSettingsRole() !== null ? null : self::copyOf($profile);
    }

    /** Says whether an ordinary, assignable profile with this ID is stored. */
    public static function exists(int $id): bool
    {
        return ProfileDAO::ordinaryExists($id);
    }

    /**
     * Finds the server-owned NPC defaults profile (role ConfigManager::NPC_DEFAULTS_ROLE).
     */
    public static function findNpcDefaults(): ?self
    {
        $profile = ProfileDAO::findNpcDefaults();

        return $profile === null ? null : self::copyOf($profile);
    }

    /** Copies one saved override to every other profile only after reviewing the complete set. */
    public static function copySetting(int $id, string $setting, array $body, bool $apply): array
    {
        if ($id < 1 || $id > 2147483647 || array_diff(array_keys($body), $apply ? ['preview_digest'] : []) !== []) {
            throw new InvalidArgumentException('Supply a valid profile ID and only the reviewed preview digest.');
        }
        $setting = ConfigManager::normalizeKey($setting);
        $manager = new ConfigManager();
        if (array_filter($manager->definitions(), static fn (array $definition): bool =>
            $definition['key'] === $setting && in_array('profile', $definition['scopes'], true)) === []) {
            throw new InvalidArgumentException('This setting cannot be copied at profile scope.');
        }
        $digest = $body['preview_digest'] ?? null;
        if ($apply && (!is_string($digest) || preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1)) {
            throw new InvalidArgumentException('Apply needs the reviewed preview digest.');
        }
        return ProfileDAO::copySetting($id, $setting, $manager, $apply ? $digest : null);
    }

    /**
     * Returns the backup dialogue connector this profile opted in to, or null when it has none.
     *
     * Only a profile whose metadata sets LLM_FALLBACK_ENABLED to true, and that
     * stores an llm_fallback_id, has one. As in the donor, any value PHP reads as
     * boolean true counts, including the string "1" its form stored; an absent,
     * false or unrecognised value leaves the backup off. The ID is returned as
     * stored, even when it is the profile's own conversation connector; the
     * caller compares it with the connector it actually uses.
     */
    public function dialogueFallbackConnectorId(): ?int
    {
        return filter_var($this->metadata['LLM_FALLBACK_ENABLED'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true
            ? $this->llmFallbackId
            : null;
    }

    /**
     * Returns the backup dialogue connector of an NPC's own profile, or null when that profile has none.
     *
     * The assigned profile alone can provide a backup. A missing backup never uses
     * another profile's backup or an implicit connector.
     */
    public static function findDialogueFallbackConnectorId(int $characterId): ?int
    {
        $profileId = Npc::findByCharacterId($characterId)?->getProfileId();

        return $profileId === null ? null : self::findById($profileId)?->dialogueFallbackConnectorId();
    }

    /** Returns the group guidance this profile adds to its NPCs' dialogue prompts, as stored. */
    public function getPrompt(): ?string
    {
        return $this->prompt;
    }

    /** Returns the vision connector selected by this profile. */
    public function getIttConnectorId(): ?int
    {
        return $this->ittConnectorId;
    }

}
