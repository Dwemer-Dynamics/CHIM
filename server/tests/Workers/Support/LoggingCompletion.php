<?php

/**
 * Wraps a scripted completion and records each call in core_llm_request_log, as the real LLM recorder does, for the dynamic profile tests.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers\Support;

use Chim\Workers\TextCompletion;
use Closure;

/**
 * Answers through the wrapped completion and hands the call's correlation, messages and answer to a logger.
 */
final class LoggingCompletion implements TextCompletion
{
    /**
     * Keeps the completion that answers and the function that writes the log row.
     *
     * @param Closure(string, list<array{role: string, content: string}>, string): int $log
     */
    public function __construct(private readonly TextCompletion $inner, private readonly Closure $log)
    {
    }

    /**
     * Answers like the wrapped completion, then logs the call under its request_id.
     */
    public function complete(array $messages, bool $json, array $meta): string
    {
        $answer = $this->inner->complete($messages, $json, $meta);
        ($this->log)((string) ($meta['request_id'] ?? ''), $messages, $answer);

        return $answer;
    }
}
