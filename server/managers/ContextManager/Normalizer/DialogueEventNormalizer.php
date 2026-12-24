<?php

/**
 * Handles dialogue generated or received for an NPC interaction.
 *
 * It starts pending: the line is not context until the game confirms it was
 * spoken, or a rechat treats it as spoken. The chain_id is required so a
 * speculative line can be cancelled with its conversation.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager\Normalizer;

use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\DialogueStatus;
use InvalidArgumentException;

final class DialogueEventNormalizer implements ContextEventNormalizer
{
    /**
     * Pending text for a receipt-backed line. It is not prose. History hides it, and settlement replaces or removes it.
     */
    public const PENDING_PLACEHOLDER = "\u{E000}";

    /**
     * Returns the dialogue type.
     */
    public function eventType(): ContextEventType
    {
        return ContextEventType::Dialogue;
    }

    /**
     * Names the spoken text and the speaker; the chain_id it also needs is not part of the payload.
     */
    public function requirements(): array
    {
        return ['payload' => ['text'], 'roles' => ['speaker']];
    }

    /**
     * Requires the spoken text, a speaker, and the chain, and starts the line as pending.
     */
    public function normalize(ContextEventInput $input): array
    {
        EventRequirements::text($input, 'text');
        // The placeholder satisfies the text requirement without carrying the unproved line. Proof stays in metadata.
        EventRequirements::role($input, 'speaker');
        if ($input->chainId === null) {
            throw new InvalidArgumentException('A dialogue event needs a chain_id.');
        }

        return ['dialogue_status' => DialogueStatus::Pending, 'metadata' => []];
    }
}
