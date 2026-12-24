<?php

/**
 * Says why the chat's Hypnosis did not change an NPC's profile, or why its Undo did not restore one.
 *
 * Nothing is stored for any reason. Only in_progress and the reasons found
 * before the model is asked spend no model call.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use RuntimeException;

final class NpcHypnosisRefused extends RuntimeException
{
    public const NOT_FOUND = 'not_found';
    public const NO_CONNECTOR = 'no_connector';
    public const LOCKED = 'profile_locked';
    // Another Hypnosis of this NPC is still waiting for the model.
    public const IN_PROGRESS = 'in_progress';
    // The profile was edited while the model answered, or since the Hypnosis an Undo names.
    public const CHANGED_MEANWHILE = 'changed_meanwhile';
    // The revision an Undo names is no longer kept for this NPC.
    public const NOTHING_TO_UNDO = 'nothing_to_undo';

    private const MESSAGES = [
        self::NOT_FOUND => 'NPC not found.',
        self::NO_CONNECTOR => 'No usable biography generation, large background, or Characters & World model is chosen.',
        self::LOCKED => "This NPC's profile is locked.",
        self::IN_PROGRESS => "This NPC's Hypnosis is still being written.",
        self::CHANGED_MEANWHILE => "The NPC's profile changed meanwhile; nothing was stored.",
        self::NOTHING_TO_UNDO => 'The profile from before this Hypnosis is no longer kept.',
    ];

    /**
     * Creates the refusal for one of the reason constants.
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::MESSAGES[$reason] ?? 'Hypnosis did not change the profile.');
    }
}
