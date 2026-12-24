<?php

/**
 * Says why a first biography was not generated for an NPC; nothing was written and no model was asked, except for "changed_meanwhile".
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use RuntimeException;

final class BiographyGenerationRefused extends RuntimeException
{
    public const NOT_FOUND = 'not_found';
    public const NO_CONNECTOR = 'no_connector';
    public const LOCKED = 'profile_locked';
    public const NO_ACTOR = 'no_actor';
    public const HAS_BIOGRAPHY = 'has_biography';
    public const TEMPLATE_AVAILABLE = 'template_available';
    // The model answered, but authored text was saved or the profile was locked while it did; the answer was dropped.
    public const CHANGED_MEANWHILE = 'changed_meanwhile';
    // Another request is already writing this NPC's biography; no second model call is made.
    public const IN_PROGRESS = 'in_progress';

    private const MESSAGES = [
        self::NOT_FOUND => 'NPC not found.',
        self::NO_CONNECTOR => 'No biography generation, large background, or Characters & World model is chosen (biography.generation.connector_id, llm.background.large_connector_id, llm.character_connector_id).',
        self::LOCKED => "This NPC's profile is locked.",
        self::NO_ACTOR => 'This NPC is not linked to an actor in the game, so the server holds no game data to write from.',
        self::HAS_BIOGRAPHY => 'This NPC already has biography text; generation never replaces it.',
        self::TEMPLATE_AVAILABLE => 'This NPC has a matching biography template or stock profile.',
        self::CHANGED_MEANWHILE => 'The NPC was edited or locked while the biography was being written; nothing was stored.',
        self::IN_PROGRESS => "This NPC's biography is already being written; wait for it to finish.",
    ];

    /**
     * Creates the refusal for one of the reason constants.
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::MESSAGES[$reason] ?? 'The biography was not generated.');
    }
}
