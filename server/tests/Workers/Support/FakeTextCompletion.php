<?php

/**
 * Answers worker prompts with scripted text and records every prompt, so worker tests need no LLM.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers\Support;

use Chim\Workers\TextCompletion;
use Closure;
use RuntimeException;

final class FakeTextCompletion implements TextCompletion
{
    /** @var array<int, array{messages: array<int, array{role: string, content: string}>, json: bool, meta: array<string, mixed>}> */
    public array $calls = [];

    /**
     * Uses a function that builds each answer from the call number; it may throw to simulate a failure.
     *
     * @param Closure(int): string $answer
     */
    public function __construct(private readonly Closure $answer)
    {
    }

    /**
     * Returns a completion that always gives the same answer.
     */
    public static function always(string $answer): self
    {
        return new self(static fn (int $call): string => $answer);
    }

    /**
     * Returns a completion whose every request fails.
     */
    public static function failing(): self
    {
        return new self(static fn (int $call): string => throw new RuntimeException('LLM unavailable'));
    }

    /**
     * Records the prompt and returns the scripted answer.
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @param array<string, mixed> $meta
     */
    public function complete(array $messages, bool $json, array $meta): string
    {
        $this->calls[] = ['messages' => $messages, 'json' => $json, 'meta' => $meta];

        return ($this->answer)(count($this->calls));
    }

    /**
     * Returns all the text sent in one call, for checking what the prompt contained.
     */
    public function promptText(int $call): string
    {
        return implode("\n", array_column($this->calls[$call]['messages'], 'content'));
    }
}
