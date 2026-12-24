<?php

/**
 * Builds LLM connector entities in memory for tests, without the database.
 */
declare(strict_types=1);

namespace Chim\Tests\Llm\Support;

use Chim\Core\Entities\System\LlmConnector;

final class TestLlmConnector extends LlmConnector
{
    /**
     * Creates a connector from column values, starting from a working OpenRouter setup.
     *
     * @param array<string, mixed> $values Property names and values that replace the defaults.
     */
    public function __construct(array $values = [])
    {
        $defaults = [
            'id' => 5,
            'driver' => 'openrouterjson',
            'url' => 'https://openrouter.ai/api/v1/chat/completions',
            'model' => 'google/gemini-2.5-flash',
            'provider' => 'google',
            'service' => 'openrouter',
            'maxTokens' => 250,
            'temperature' => '1.0000',
            'enforceJson' => 1,
            'jsonSchema' => 1,
            'apiBadgeId' => null,
            'metadata' => [],
        ];

        foreach (array_replace($defaults, $values) as $property => $value) {
            $this->{$property} = $value;
        }
    }
}
