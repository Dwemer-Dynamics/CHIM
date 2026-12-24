<?php

/**
 * Lists the stages an opened LLM request can be in.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm;

enum StreamState: string
{
    case Open = 'open';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
