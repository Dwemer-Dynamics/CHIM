<?php

/**
 * Tells how a dialogue line became spoken; stored in the event metadata as "speech_confirmation".
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

enum SpeechConfirmation: string
{
    // The game reported that the line was played.
    case Confirmed = 'confirmed';
    // The server treats the line as spoken without confirmation, such as for a rechat.
    case Assumed = 'assumed';

    // The reason stored with an assumed line that the next rechat request relies on.
    public const RECHAT_PREFETCH = 'rechat_prefetch';
}
