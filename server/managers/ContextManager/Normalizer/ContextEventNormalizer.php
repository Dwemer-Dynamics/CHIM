<?php

/**
 * Checks what one event type needs and decides how such an event starts its life.
 *
 * Each event type has its own normalizer, so the ContextManager does not grow
 * a large conditional per type.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager\Normalizer;

use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\DialogueStatus;
use InvalidArgumentException;

interface ContextEventNormalizer
{
    /**
     * Returns the event type this normalizer handles.
     */
    public function eventType(): ContextEventType;

    /**
     * Tells which payload fields and character roles the type cannot do without, for the event type reference.
     *
     * It describes what normalize() checks; it never checks anything itself.
     *
     * @return array{payload: list<string>, roles: list<string>}
     */
    public function requirements(): array;

    /**
     * Validates the event-specific fields and returns its initial dialogue status and metadata.
     *
     * @return array{dialogue_status: DialogueStatus|null, metadata: array<string, mixed>}
     * @throws InvalidArgumentException When the event lacks something its type needs.
     */
    public function normalize(ContextEventInput $input): array;
}
