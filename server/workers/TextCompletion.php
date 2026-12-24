<?php

/**
 * Sends a prompt to a language model and returns its text answer; tests replace it with scripted answers.
 */
declare(strict_types=1);

namespace Chim\Workers;

interface TextCompletion
{
    /**
     * Returns the model's answer to the messages.
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @param bool $json Whether the answer must be a JSON object.
     * @param array<string, mixed> $meta Labels for the LLM request log, such as the worker and the NPC.
     * @throws \Throwable When the request fails.
     */
    public function complete(array $messages, bool $json, array $meta): string;
}
