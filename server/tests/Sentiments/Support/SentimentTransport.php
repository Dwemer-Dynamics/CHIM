<?php

/**
 * A decisions endpoint for tests: answers every question of a request, scores with a fixed number per question ID
 * (2 by default) and choices with a fixed key per question ID (the last key by default), with a usage block.
 */
declare(strict_types=1);

namespace Chim\Tests\Sentiments\Support;

use Chim\Drivers\Llm\Http\HttpConnectionInterface;
use Chim\Drivers\Llm\Http\HttpRequest;
use Chim\Drivers\Llm\Http\HttpTransportInterface;
use Chim\Tests\Llm\Support\FakeConnection;

final class SentimentTransport implements HttpTransportInterface
{
    /** @var list<array<string, mixed>> */
    public array $bodies = [];

    /**
     * @param array<string, float> $scores Score per question ID.
     * @param array<string, string> $choices Choice per question ID.
     */
    public function __construct(public array $scores = [], public array $choices = [])
    {
    }

    public function open(HttpRequest $request): HttpConnectionInterface
    {
        $body = json_decode($request->body, true, 512, JSON_THROW_ON_ERROR);
        $this->bodies[] = $body;
        $answers = [];
        foreach ($body['questions'] as $id => $question) {
            if ($question['type'] === 'score') {
                $answers[$id] = ['type' => 'score', 'score' => $this->scores[$id] ?? 2.0, 'legend' => $question['criteria'],
                    'probabilities' => [0.1, 0.2, 0.4, 0.2, 0.1], 'confidence' => 0.6];
                continue;
            }
            $keys = array_keys($question['criteria']);
            $choice = $this->choices[$id] ?? $keys[array_key_last($keys)];
            $answers[$id] = ['type' => 'choice', 'choice' => $choice,
                'probabilities' => array_map(static fn (string $key): float => $key === $choice ? 1.0 : 0.0, array_combine($keys, $keys))];
        }
        $reply = json_encode([
            'id' => 'gen-test', 'model' => $body['model'] . '-20261216', 'provider' => 'Test',
            'answers' => $answers, 'usage' => ['input_tokens' => 2419, 'output_tokens' => 278, 'cost' => 0.0000508],
        ], JSON_THROW_ON_ERROR);

        return new FakeConnection([$reply], 200, null, false, false);
    }
}
