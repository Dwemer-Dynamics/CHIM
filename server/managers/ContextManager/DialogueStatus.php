<?php

/**
 * Lists the lifecycle states of a dialogue event.
 *
 * Only dialogue and ambient dialogue events have a status; other events store NULL.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

enum DialogueStatus: string
{
    // Registered, but the game has not confirmed it was spoken.
    case Pending = 'pending';
    // Confirmed by the game, or deliberately treated as spoken (see SpeechConfirmation).
    case Spoken = 'spoken';
    // Superseded; never part of the context again.
    case Cancelled = 'cancelled';
}
