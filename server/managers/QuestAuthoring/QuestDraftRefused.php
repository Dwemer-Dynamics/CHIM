<?php

/**
 * Says why a quest draft was not generated; no model was asked and nothing was stored.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestAuthoring;

use RuntimeException;

final class QuestDraftRefused extends RuntimeException
{
    public const DISABLED = 'creation_disabled';
    public const NO_CONNECTOR = 'no_connector';
    public const INVALID_PROMPT = 'invalid_prompt';
    public const INVALID_CHARACTERS = 'invalid_characters';

    private const MESSAGES = [
        self::DISABLED => 'Quest creation is switched off (quest.creation.enabled).',
        self::NO_CONNECTOR => 'No quest creation model is chosen (quest.creation.connector_id or llm.background.large_connector_id).',
        self::INVALID_PROMPT => 'The quest idea must be non-blank UTF-8 text within the length limit.',
        self::INVALID_CHARACTERS => 'Choose 1 to 8 different registered characters, each with an ID and a name.',
    ];

    /**
     * Creates the refusal for one of the reason constants.
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::MESSAGES[$reason] ?? 'The quest draft was not generated.');
    }
}
