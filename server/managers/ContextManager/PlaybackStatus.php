<?php

/**
 * Lists how the game reports the playback of an NPC reply in dialogue.spoken.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

enum PlaybackStatus: string
{
    // The line was played to the end.
    case Spoken = 'spoken';
    // Playback started and was cut off; the player heard part of it, so it counts as spoken.
    case Interrupted = 'interrupted';
    // The line was never played, so it is cancelled.
    case Skipped = 'skipped';
}
