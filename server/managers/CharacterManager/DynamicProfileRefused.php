<?php

/**
 * Says why an "Update profile now" or "Revert last update" of an NPC's dynamic profile was refused; nothing was written.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use RuntimeException;

final class DynamicProfileRefused extends RuntimeException
{
    public const NOT_FOUND = 'not_found';
    public const DISABLED = 'disabled';
    public const NOT_DYNAMIC = 'not_dynamic';
    public const LOCKED = 'profile_locked';
    public const INACTIVE = 'inactive';
    public const NO_ACTOR = 'no_actor';
    public const NO_CONNECTOR = 'no_connector';
    public const NO_FIELDS = 'no_fields';
    public const NO_PLAYTHROUGH = 'no_playthrough';
    // Fewer new events than biography.dynamic.min_update_events: Update profile now would make things up; Force update may still run.
    public const TOO_FEW_EVENTS = 'too_few_events';
    public const NOTHING_TO_REVERT = 'nothing_to_revert';
    // The profile changed since the page read it (an update, a load or another revert); the page must read it again.
    public const STALE_REVISION = 'stale_revision';

    private const MESSAGES = [
        self::NOT_FOUND => 'NPC not found.',
        self::DISABLED => 'Dynamic profiles are turned off (biography.dynamic.enabled).',
        self::NOT_DYNAMIC => 'This NPC has no dynamic profile: its Dynamic Profile is No, or it inherits off from its profile, NPC defaults or Global.',
        self::LOCKED => "This NPC's profile is locked.",
        self::INACTIVE => 'This NPC is not active in the current playthrough.',
        self::NO_ACTOR => 'This NPC is not linked to an actor in the game.',
        self::NO_CONNECTOR => 'No large background or Characters & World model is chosen (llm.background.large_connector_id, llm.character_connector_id).',
        self::NO_FIELDS => 'This NPC updates no profile fields: pick some in Dynamic Profile fields.',
        self::NO_PLAYTHROUGH => 'No playthrough is active; load a save in the game first.',
        self::TOO_FEW_EVENTS => 'Too few new events since the last update (biography.dynamic.min_update_events). Use Force update to update anyway.',
        self::NOTHING_TO_REVERT => 'No earlier version of this dynamic profile is kept in this playthrough.',
        self::STALE_REVISION => 'The dynamic profile changed since this page read it. Reload it and try again.',
    ];

    /**
     * Creates the refusal for one of the reason constants.
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::MESSAGES[$reason] ?? 'The dynamic profile was not changed.');
    }
}
