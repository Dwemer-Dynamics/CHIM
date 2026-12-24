<?php

/**
 * Lists the stages a speech job can be in.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts;

enum TTSJobState: string
{
    case Open = 'open';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
