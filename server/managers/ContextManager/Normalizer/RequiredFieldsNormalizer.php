<?php

/**
 * Handles the event types that only need some payload text and some character roles.
 *
 * A new simple type is declared with one line in ContextManager::createDefault()
 * instead of a class of its own. Types with their own rules, such as dialogue
 * or location, keep a dedicated normalizer.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager\Normalizer;

use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\DialogueStatus;
use Chim\Managers\ContextManager\SpeechConfirmation;

final class RequiredFieldsNormalizer implements ContextEventNormalizer
{
    /**
     * Describes what events of the type need.
     *
     * @param array<int, string> $payload Payload fields that must be non-empty text.
     * @param array<int, string> $roles Roles that some character must have.
     * @param bool $spokenOnCreation True for lines the game has already played, which start as spoken.
     */
    public function __construct(
        private readonly ContextEventType $eventType,
        private readonly array $payload = [],
        private readonly array $roles = [],
        private readonly bool $spokenOnCreation = false,
    ) {
    }

    /**
     * Returns the event type this instance handles.
     */
    public function eventType(): ContextEventType
    {
        return $this->eventType;
    }

    /**
     * Returns the fields and roles this instance was declared with.
     */
    public function requirements(): array
    {
        return ['payload' => array_values($this->payload), 'roles' => array_values($this->roles)];
    }

    /**
     * Checks the required fields and roles, and marks game-played lines as spoken.
     */
    public function normalize(ContextEventInput $input): array
    {
        foreach ($this->payload as $field) {
            EventRequirements::text($input, $field);
        }
        foreach ($this->roles as $role) {
            EventRequirements::role($input, $role);
        }

        if (!$this->spokenOnCreation) {
            return ['dialogue_status' => null, 'metadata' => []];
        }

        return [
            'dialogue_status' => DialogueStatus::Spoken,
            'metadata' => ['speech_confirmation' => SpeechConfirmation::Confirmed->value],
        ];
    }
}
