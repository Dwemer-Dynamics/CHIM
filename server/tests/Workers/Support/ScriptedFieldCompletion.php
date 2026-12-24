<?php

/**
 * Answers each dynamic profile call by the field its request_id names, for the dynamic-biography worker tests.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers\Support;

use Chim\Workers\TextCompletion;

/**
 * Records each call and returns the answer of the field its request_id ends with.
 */
final class ScriptedFieldCompletion implements TextCompletion
{
    /** @var list<array{messages: array<int, array{role: string, content: string}>, json: bool, meta: array<string, mixed>}> */
    public array $calls = [];

    /**
     * Uses a function from the field name (or recent_developments) to the answer.
     *
     * @param callable(string): string $answer
     */
    public function __construct(private readonly mixed $answer)
    {
    }

    /**
     * Records the call and returns the scripted answer of its field.
     */
    public function complete(array $messages, bool $json, array $meta): string
    {
        $this->calls[] = ['messages' => $messages, 'json' => $json, 'meta' => $meta];
        $field = substr((string) strrchr((string) $meta['request_id'], ':'), 1);

        return ($this->answer)($field);
    }

    /**
     * Returns all the text sent in one call.
     */
    public function promptText(int $call): string
    {
        return implode("\n", array_column($this->calls[$call]['messages'], 'content'));
    }
}
