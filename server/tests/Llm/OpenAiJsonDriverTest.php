<?php

/**
 * Tests the OpenAI-compatible and OpenRouter drivers against scripted provider replies.
 */
declare(strict_types=1);

namespace Chim\Tests\Llm;

use Chim\Drivers\Llm\DriverSettings;
use Chim\Drivers\Llm\Drivers\OpenAiJsonDriver;
use Chim\Drivers\Llm\Drivers\OpenRouterJsonDriver;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Exception\DriverRequestException;
use Chim\Drivers\Llm\Exception\DriverTimeoutException;
use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\Response\DialogueResponseParser;
use Chim\Drivers\Llm\StreamHandle;
use Chim\Drivers\Llm\StreamResult;
use Chim\Drivers\Llm\StreamState;
use Chim\Tests\Llm\Support\FakeTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OpenAiJsonDriverTest extends TestCase
{
    private const API_KEY = 'sk-or-v1-test-secret-key';
    private const MESSAGES = [
        ['role' => 'system', 'content' => 'You are Xana.'],
        ['role' => 'user', 'content' => 'Hello.'],
    ];

    /**
     * Opening, doing other work, processing to the end, and closing gives a validated reply.
     */
    public function testStreamLifecycle(): void
    {
        $transport = FakeTransport::fromFile(__DIR__ . '/fixtures/openrouter-dialogue.sse', 40);
        $driver = new OpenRouterJsonDriver($this->settings(), $transport);

        $stream = $driver->open(LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser()));
        $this->assertSame(0, $transport->lastConnection->readCount, 'open() must not read the reply.');

        $results = $this->processToEnd($driver, $stream);
        $driver->close($stream);
        $driver->close($stream);

        $expected = json_decode((string) file_get_contents(__DIR__ . '/fixtures/dialogue.json'), true);
        $response = $stream->getResponse();
        $this->assertSame(StreamState::Completed, $stream->getState());
        $this->assertSame($expected, $response->data);
        $this->assertSame('stop', $response->getFinishReason());
        $this->assertSame(180, $response->getUsage()['total_tokens']);
        $this->assertSame(1, $transport->lastConnection->closeCount, 'The connection is closed exactly once.');

        $message = implode('', array_map(static fn (StreamResult $result): string => $result->getFragment('message'), $results));
        $this->assertSame($expected['message'], $message);
    }

    /**
     * Speech fields arrive in earlier processing steps than the end of the reply.
     */
    public function testSpeechFieldsArriveBeforeCompletion(): void
    {
        $transport = FakeTransport::fromFile(__DIR__ . '/fixtures/openrouter-dialogue.sse', 40);
        $driver = new OpenRouterJsonDriver($this->settings(), $transport);
        $stream = $driver->open(LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser()));

        $firstSeenAtStep = [];
        foreach ($this->processToEnd($driver, $stream) as $step => $result) {
            foreach (array_keys($result->fields) as $name) {
                $firstSeenAtStep[$name] = $step;
            }
            $lastStep = $step;
        }

        foreach (['character', 'listener', 'emotion', 'emotion_intensity'] as $name) {
            $this->assertLessThan($firstSeenAtStep['message'], $firstSeenAtStep[$name], "{$name} arrives before message.");
        }
        $this->assertLessThan($lastStep, $firstSeenAtStep['message']);
    }

    /**
     * Lists network chunk sizes, from single bytes to the whole stream at once.
     *
     * @return array<string, array{int}>
     */
    public static function chunkSizes(): array
    {
        return ['1 byte' => [1], '7 bytes' => [7], '113 bytes' => [113], 'whole stream' => [100000]];
    }

    /**
     * The reply is the same however the network splits the event stream.
     */
    #[DataProvider('chunkSizes')]
    public function testNetworkFragmentationDoesNotChangeTheReply(int $chunkSize): void
    {
        $transport = FakeTransport::fromFile(__DIR__ . '/fixtures/openrouter-dialogue.sse', $chunkSize);
        $driver = new OpenRouterJsonDriver($this->settings(), $transport);
        $stream = $driver->open(LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser()));
        $this->processToEnd($driver, $stream);

        $this->assertSame('Xana', $stream->getResponse()->getField('character'));
        $this->assertSame('en', $stream->getResponse()->getField('lang'));
    }

    /**
     * OpenRouter adds routing, sampling, and attribution options that plain OpenAI requests leave out.
     */
    public function testOpenRouterAndOpenAiRequestDifferences(): void
    {
        $request = LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser());
        $settings = $this->settings(topK: 40, minP: 0.05, reasoningModel: true, metadata: ['block_none' => true]);

        $openRouterTransport = new FakeTransport([]);
        (new OpenRouterJsonDriver($settings, $openRouterTransport))->open($request);
        $openRouterBody = $openRouterTransport->lastBody();
        $openRouterHeaders = $openRouterTransport->requests[0]->getHeaders();

        $openAiTransport = new FakeTransport([]);
        (new OpenAiJsonDriver($this->settings(driver: 'openaijson', jsonSchema: false), $openAiTransport))->open($request);
        $openAiBody = $openAiTransport->lastBody();

        $this->assertSame(['order' => ['google']], $openRouterBody['provider']);
        $this->assertSame(40, $openRouterBody['top_k']);
        $this->assertSame(0.05, $openRouterBody['min_p']);
        $this->assertSame(['exclude' => true], $openRouterBody['reasoning']);
        $this->assertSame(['include' => true], $openRouterBody['usage']);
        $this->assertCount(4, $openRouterBody['safety_settings']);
        $this->assertSame('json_schema', $openRouterBody['response_format']['type']);
        $this->assertSame('dialogue_response', $openRouterBody['response_format']['json_schema']['name']);
        $this->assertSame('CHIM', $openRouterHeaders['X-Title']);
        $this->assertSame('Bearer ' . self::API_KEY, $openRouterHeaders['Authorization']);

        $this->assertSame(['type' => 'json_object'], $openAiBody['response_format']);
        $this->assertTrue($openAiBody['stream']);
        $this->assertSame(250, $openAiBody['max_tokens']);
        foreach (['provider', 'top_k', 'min_p', 'reasoning', 'usage', 'safety_settings'] as $key) {
            $this->assertArrayNotHasKey($key, $openAiBody);
        }
    }

    /**
     * metadata.reasoning becomes OpenRouter's reasoning object; max_tokens wins over effort.
     *
     * @param array<string, mixed> $metadata
     * @param array<string, mixed>|null $expected
     */
    #[DataProvider('reasoningSettings')]
    public function testOpenRouterReasoningSettings(array $metadata, bool $reasoningModel, ?array $expected): void
    {
        $transport = new FakeTransport([]);
        $settings = $this->settings(reasoningModel: $reasoningModel, metadata: $metadata);
        (new OpenRouterJsonDriver($settings, $transport))->open(LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser()));

        if ($expected === null) {
            $this->assertArrayNotHasKey('reasoning', $transport->lastBody());
        } else {
            $this->assertSame($expected, $transport->lastBody()['reasoning']);
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool, 2: array<string, mixed>|null}>
     */
    public static function reasoningSettings(): array
    {
        return [
            'nothing set' => [[], false, null],
            'reasoning model fix only' => [[], true, ['exclude' => true]],
            'effort and mode' => [['reasoning' => ['effort' => 'low', 'mode' => 'pro']], false, ['effort' => 'low', 'mode' => 'pro']],
            'max tokens wins over effort' => [['reasoning' => ['effort' => 'high', 'max_tokens' => 800]], false, ['max_tokens' => 800]],
            'explicit exclude false beats the fix' => [['reasoning' => ['enabled' => true, 'exclude' => false]], true, ['enabled' => true, 'exclude' => false]],
            'disabled sends only enabled and exclude' => [['reasoning' => ['enabled' => false, 'effort' => 'high', 'mode' => 'pro']], true, ['enabled' => false, 'exclude' => true]],
            'empty object' => [['reasoning' => []], false, null],
        ];
    }

    /**
     * A reasoning value OpenRouter would refuse is reported when the driver is created.
     */
    #[DataProvider('invalidReasoningSettings')]
    public function testInvalidOpenRouterReasoningIsRejected(mixed $reasoning, string $message): void
    {
        $this->expectException(DriverConfigurationException::class);
        $this->expectExceptionMessage($message);

        new OpenRouterJsonDriver($this->settings(metadata: ['reasoning' => $reasoning]), new FakeTransport([]));
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function invalidReasoningSettings(): array
    {
        return [
            'not an object' => ['high', 'must be an object'],
            'unknown key' => [['budget' => 100], 'unknown keys: budget'],
            'effort' => [['effort' => 'extreme'], 'effort must be one of'],
            'max tokens' => [['max_tokens' => 0], 'max_tokens must be a whole number'],
            'enabled' => [['enabled' => 'yes'], 'enabled must be true or false'],
            'mode' => [['mode' => 'deep'], 'mode must be standard or pro'],
        ];
    }

    /**
     * Request options can add parameters but never replace the model, messages, or stream flag.
     */
    public function testRequestOptionsCannotReplaceCoreParameters(): void
    {
        $transport = new FakeTransport([]);
        $request = new LLMRequest(self::MESSAGES, options: ['model' => 'other', 'stream' => false, 'seed' => 7]);
        (new OpenAiJsonDriver($this->settings(driver: 'openaijson'), $transport))->open($request);

        $body = $transport->lastBody();
        $this->assertSame('google/gemini-2.5-flash', $body['model']);
        $this->assertTrue($body['stream']);
        $this->assertSame(7, $body['seed']);
    }

    /** Short jobs can override a connector's token limit without changing its saved reasoning settings. */
    public function testShortJobReasoningDefaults(): void
    {
        $hidden = ['exclude' => true];
        $off = ['enabled' => false, 'exclude' => true];
        foreach ([
            ['player_auto_chat_suggestions', 128, [], [], $off],
            ['player_auto_chat_continue', 384, [], [], $off],
            ['narrator_reply', 384, [], [], $off],
            ['combat_bark', 300, [], [], $off],
            ['decision.speech.target', 400, [], [], $off],
            ['interact_planner', 500, [], [], $off],
            ['player_auto_chat', 384, ['enabled' => true], [], ['enabled' => true] + $hidden],
            ['player_respeech', 384, ['exclude' => false], [], ['exclude' => false]],
            ['npc_greeting', 500, [], ['reasoning' => ['effort' => 'low']], ['effort' => 'low']],
            ['npc_bored.instruction', 500, [], ['reasoning_effort' => 'high'], $hidden],
            ['narrator_reply', 500, [], [], $hidden],
            ['decision.scene.classifier', 1500, [], [], $hidden],
            ['decision.plugin.example.test', 500, [], [], $hidden],
            ['worker.memory-individual', 500, [], [], $hidden],
        ] as [$purpose, $limit, $reasoning, $options, $expected]) {
            $settings = new DriverSettings(
                driver: 'openrouterjson',
                url: $this->settings()->url,
                model: 'deepseek/deepseek-v4.1-flash',
                apiKey: self::API_KEY,
                maxTokens: 500,
                reasoningModel: true,
                metadata: ['reasoning' => $reasoning],
            );
            $transport = new FakeTransport([]);
            $options += $limit === 500 ? [] : ['max_tokens' => $limit];
            $request = new LLMRequest(self::MESSAGES, options: $options, meta: ['purpose' => $purpose]);
            (new OpenRouterJsonDriver($settings, $transport))->open($request);
            $this->assertSame($expected, $transport->lastBody()['reasoning'], $purpose);
            $this->assertSame($limit, $transport->lastBody()['max_tokens'], $purpose);
        }
    }

    /**
     * A fast request is not streamed, needs no parser, and returns the provider body as the envelope.
     */
    public function testFastRequestReturnsCompleteReply(): void
    {
        $body = json_encode([
            'id' => 'gen-2',
            'model' => 'google/gemini-2.5-flash',
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'A short answer.'], 'finish_reason' => 'stop']],
            'usage' => ['total_tokens' => 12],
        ]);
        $transport = new FakeTransport(str_split($body, 10));
        $driver = new OpenRouterJsonDriver($this->settings(), $transport);

        $response = $driver->fastRequest(LLMRequest::forText(self::MESSAGES));

        $this->assertFalse($transport->lastBody()['stream']);
        $this->assertSame('application/json', $transport->requests[0]->getHeaders()['Accept']);
        $this->assertSame('A short answer.', $response->content);
        $this->assertNull($response->data);
        $this->assertSame('gen-2', $response->envelope['id']);
        $this->assertArrayNotHasKey('content', $response->envelope['choices'][0]['message']);
        $this->assertSame('stop', $response->getFinishReason());
        $this->assertSame(1, $transport->lastConnection->closeCount);
    }

    /**
     * An HTTP error is reported with the provider's message, and an echoed API key is removed.
     */
    public function testHttpErrorIsReportedWithoutTheApiKey(): void
    {
        $errorBody = json_encode(['error' => ['message' => 'Invalid key ' . self::API_KEY, 'code' => 401]]);
        $transport = new FakeTransport([$errorBody], 401);
        $driver = new OpenRouterJsonDriver($this->settings(), $transport);
        $stream = $driver->open(LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser()));

        try {
            $this->processToEnd($driver, $stream);
            $this->fail('The HTTP error should have been reported.');
        } catch (DriverRequestException $exception) {
            $this->assertSame(401, $exception->getHttpStatus());
            $this->assertStringContainsString('returned HTTP 401: Invalid key [redacted]', $exception->getMessage());
            $this->assertStringNotContainsString(self::API_KEY, $exception->getMessage());
        }

        $this->assertSame(StreamState::Failed, $stream->getState());
        $this->assertSame(1, $transport->lastConnection->closeCount);
    }

    /**
     * The upstream provider's own explanation is included next to OpenRouter's generic message.
     */
    public function testUpstreamErrorTextIsIncluded(): void
    {
        $googleError = json_encode(['error' => ['code' => 400, 'message' => 'Invalid value at schema type "float"']]);
        $errorBodies = [
            'JSON detail' => [$googleError, 'Provider returned error (Google AI Studio: Invalid value at schema type "float")'],
            'text detail' => ['upstream timeout', 'Provider returned error (Google AI Studio: upstream timeout)'],
        ];

        foreach ($errorBodies as $case => [$raw, $expectedText]) {
            $body = json_encode(['error' => [
                'message' => 'Provider returned error',
                'code' => 400,
                'metadata' => ['raw' => $raw, 'provider_name' => 'Google AI Studio'],
            ]]);
            $driver = new OpenRouterJsonDriver($this->settings(), new FakeTransport([$body], 400));

            try {
                $driver->fastRequest(LLMRequest::forText(self::MESSAGES));
                $this->fail("The provider error should have been reported ({$case}).");
            } catch (DriverRequestException $exception) {
                $this->assertStringContainsString("returned HTTP 400: {$expectedText}", $exception->getMessage(), $case);
            }
        }
    }

    /**
     * An error event in the middle of a stream stops the request.
     */
    public function testProviderErrorDuringStream(): void
    {
        $transport = new FakeTransport([
            "data: {\"choices\":[{\"delta\":{\"content\":\"{\\\"char\"}}]}\n\n",
            "data: {\"error\":{\"message\":\"Upstream overloaded\"},\"choices\":[{\"finish_reason\":\"error\"}]}\n\n",
        ]);
        $driver = new OpenRouterJsonDriver($this->settings(), $transport);
        $stream = $driver->open(LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser()));

        $this->expectException(DriverRequestException::class);
        $this->expectExceptionMessageIsOrContains('reported an error during the reply: Upstream overloaded');
        $this->processToEnd($driver, $stream);
    }

    /**
     * A stream that stops without a finish signal is reported as incomplete.
     */
    public function testStreamEndingWithoutFinishSignal(): void
    {
        $transport = new FakeTransport(["data: {\"choices\":[{\"delta\":{\"content\":\"{}\"}}]}\n\n"]);
        $driver = new OpenAiJsonDriver($this->settings(driver: 'openaijson'), $transport);
        $stream = $driver->open(new LLMRequest(self::MESSAGES));

        $this->expectException(DriverRequestException::class);
        $this->expectExceptionMessageIsOrContains('ended before the provider finished it');
        $this->processToEnd($driver, $stream);
    }

    /**
     * Empty, malformed, and truncated model output fails validation and releases the connection.
     */
    #[DataProvider('invalidModelOutput')]
    public function testInvalidModelOutputIsRejected(string $content, string $finishReason, string $expectedMessage): void
    {
        $transport = new FakeTransport([$this->sseEvent($content, $finishReason) . "data: [DONE]\n\n"]);
        $driver = new OpenRouterJsonDriver($this->settings(), $transport);
        $stream = $driver->open(LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser()));

        try {
            $this->processToEnd($driver, $stream);
            $this->fail('The invalid reply should have been rejected.');
        } catch (ResponseParseException $exception) {
            $this->assertStringContainsString($expectedMessage, $exception->getMessage());
        }

        $this->assertSame(StreamState::Failed, $stream->getState());
        $this->assertSame(1, $transport->lastConnection->closeCount);
    }

    /**
     * Lists invalid model output, how the provider ended it, and the expected error.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function invalidModelOutput(): array
    {
        return [
            'empty' => ['', 'stop', 'did not contain a JSON object'],
            'prose' => ['I cannot answer that.', 'stop', 'before the JSON object'],
            'truncated by token limit' => ['{"character": "Xana", "message": "Hel', 'length', 'max_tokens limit'],
            'missing speech fields' => ['{"character": "Xana", "message": "Hi"}', 'stop', 'Required field "listener" is missing'],
        ];
    }

    /**
     * A provider that stops sending data is timed out and the connection is released.
     */
    public function testIdleProviderTimesOut(): void
    {
        $transport = new FakeTransport([": OPENROUTER PROCESSING\n\n"], stallAtEnd: true);
        $driver = new OpenRouterJsonDriver($this->settings(), $transport);
        $request = new LLMRequest(self::MESSAGES, readTimeout: 0.05, processWaitSeconds: 0);
        $stream = $driver->open($request);
        $driver->process($stream);
        usleep(80000);

        try {
            $driver->process($stream);
            $this->fail('The request should have timed out.');
        } catch (DriverTimeoutException $exception) {
            $this->assertStringContainsString('sent no data for 0.05 seconds', $exception->getMessage());
        }

        $this->assertSame(1, $transport->lastConnection->closeCount);
    }

    /**
     * Data that arrived while the caller was busy is used instead of causing a timeout.
     */
    public function testDataWaitingAfterLongPauseIsStillUsed(): void
    {
        $transport = FakeTransport::fromFile(__DIR__ . '/fixtures/openrouter-dialogue.sse', 100000);
        $driver = new OpenRouterJsonDriver($this->settings(), $transport);
        $request = new LLMRequest(
            self::MESSAGES,
            jsonMode: true,
            responseParser: new DialogueResponseParser(),
            readTimeout: 0.05
        );
        $stream = $driver->open($request);
        usleep(80000);

        $result = $driver->process($stream);

        $this->assertSame(StreamState::Completed, $result->state);
        $this->assertSame('Xana', $result->response->getField('character'));
    }

    /**
     * The cancel check stops the request and releases the connection without an error.
     */
    public function testCancellationReleasesTheConnection(): void
    {
        $cancelled = false;
        $transport = FakeTransport::fromFile(__DIR__ . '/fixtures/openrouter-dialogue.sse', 40);
        $driver = new OpenRouterJsonDriver($this->settings(), $transport);
        $request = new LLMRequest(self::MESSAGES, cancelWhen: static function () use (&$cancelled): bool {
            return $cancelled;
        });
        $stream = $driver->open($request);

        $driver->process($stream);
        $cancelled = true;
        $result = $driver->process($stream);
        $driver->close($stream);

        $this->assertTrue($result->isCancelled());
        $this->assertNull($stream->getResponse());
        $this->assertSame(1, $transport->lastConnection->closeCount);
    }

    /**
     * With prefill enabled the model is asked to continue an object that starts with "{".
     */
    public function testJsonPrefill(): void
    {
        $content = '"character": "A", "listener": "B", "emotion": "", "emotion_intensity": "", "gesture": "", "message": "Hi"}';
        $transport = new FakeTransport([$this->sseEvent($content, 'stop')]);
        $driver = new OpenRouterJsonDriver($this->settings(prefillJson: true), $transport);
        $stream = $driver->open(LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser()));
        $this->processToEnd($driver, $stream);

        $this->assertSame(['role' => 'assistant', 'content' => '{'], end($transport->lastBody()['messages']));
        $this->assertSame('Hi', $stream->getResponse()->getField('message'));
        $this->assertSame('{' . $content, $stream->getResponse()->content);
    }

    /**
     * The time to the first generated text is taken once, from the provider's text and never from a prefill.
     */
    public function testFirstTextTimeIsRecordedOnce(): void
    {
        $content = '"character": "A", "listener": "B", "emotion": "", "emotion_intensity": "", "gesture": "", "message": "Hi"}';
        $firstEvent = 'data: ' . json_encode(['choices' => [['delta' => ['content' => substr($content, 0, 18)], 'finish_reason' => null]]]) . "\n\n";
        $transport = new FakeTransport([$firstEvent, $this->sseEvent(substr($content, 18), 'stop')]);
        $driver = new OpenRouterJsonDriver($this->settings(prefillJson: true), $transport);

        $stream = $driver->open(LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser()));
        $this->assertNull($stream->getSecondsToFirstText(), 'The prefilled "{" is not text from the provider.');

        $driver->process($stream);
        $first = $stream->getSecondsToFirstText();
        $this->assertNotNull($first);
        $this->assertGreaterThanOrEqual(0.0, $first);

        $this->processToEnd($driver, $stream);
        $this->assertSame($first, $stream->getSecondsToFirstText(), 'Later text does not move the first-text time.');
        $this->assertLessThanOrEqual($stream->getSecondsSinceStart(), $first);
    }

    /**
     * A network failure is reported as a request error.
     */
    public function testNetworkErrorIsReported(): void
    {
        $transport = new FakeTransport([], 0, 'Could not resolve host: openrouter.ai');
        $driver = new OpenRouterJsonDriver($this->settings(), $transport);
        $stream = $driver->open(new LLMRequest(self::MESSAGES));

        try {
            $driver->process($stream);
            $this->fail('The network failure should have been reported.');
        } catch (DriverRequestException $exception) {
            $this->assertNotInstanceOf(DriverTimeoutException::class, $exception);
            $this->assertStringContainsString('failed: Could not resolve host', $exception->getMessage());
        }
        $this->assertSame(StreamState::Failed, $stream->getState());
    }

    /**
     * A time limit reached by the network layer is reported as a timeout and the connection is released.
     */
    public function testNetworkTimeoutIsReportedAsTimeout(): void
    {
        $transport = new FakeTransport([], 0, 'The request timed out: Operation timed out', timedOut: true);
        $driver = new OpenRouterJsonDriver($this->settings(), $transport);
        $stream = $driver->open(new LLMRequest(self::MESSAGES));

        try {
            $driver->process($stream);
            $this->fail('The request should have timed out.');
        } catch (DriverTimeoutException $exception) {
            $this->assertStringContainsString('failed: The request timed out', $exception->getMessage());
            $this->assertNull($exception->getHttpStatus());
        }
        $this->assertSame(StreamState::Failed, $stream->getState());
        $this->assertSame(1, $transport->lastConnection->closeCount);
    }

    /**
     * OpenRouter refuses to work without an API key; plain OpenAI-compatible servers may not need one.
     */
    public function testOpenRouterRequiresApiKey(): void
    {
        new OpenAiJsonDriver($this->settings(driver: 'openaijson', apiKey: ''), new FakeTransport([]));

        $this->expectException(DriverConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('needs an API key');
        new OpenRouterJsonDriver($this->settings(apiKey: ''), new FakeTransport([]));
    }

    /**
     * The API key never appears when settings or HTTP requests are dumped, exported, or encoded.
     */
    public function testSecretsAreHiddenFromDumps(): void
    {
        $transport = new FakeTransport([]);
        (new OpenRouterJsonDriver($this->settings(), $transport))->open(new LLMRequest(self::MESSAGES));

        $this->assertStringNotContainsString(self::API_KEY, print_r($this->settings(), true));
        $this->assertStringNotContainsString(self::API_KEY, var_export($this->settings(), true));
        $this->assertStringNotContainsString(self::API_KEY, (string) json_encode($this->settings()));
        $this->assertStringNotContainsString(self::API_KEY, print_r($transport->requests[0], true));
        $this->assertStringNotContainsString(self::API_KEY, var_export($transport->requests[0], true));
    }

    /**
     * Calls process() until the request is complete and returns every result.
     *
     * @return array<int, StreamResult>
     */
    private function processToEnd(OpenAiJsonDriver $driver, StreamHandle $stream): array
    {
        $results = [];
        for ($step = 0; !$stream->isComplete() && $step < 100000; $step++) {
            $results[] = $driver->process($stream);
        }

        return $results;
    }

    /**
     * Encodes one streamed event carrying model text and a finish reason.
     */
    private function sseEvent(string $content, string $finishReason): string
    {
        $event = ['choices' => [['delta' => ['content' => $content], 'finish_reason' => $finishReason]]];

        return 'data: ' . json_encode($event) . "\n\n";
    }

    /**
     * Creates driver settings for an OpenRouter connector, with selected values replaced.
     *
     * @param array<string, mixed> $metadata
     */
    private function settings(
        string $driver = 'openrouterjson',
        string $apiKey = self::API_KEY,
        bool $jsonSchema = true,
        bool $prefillJson = false,
        bool $reasoningModel = false,
        ?int $topK = null,
        ?float $minP = null,
        array $metadata = [],
    ): DriverSettings {
        return new DriverSettings(
            driver: $driver,
            url: 'https://openrouter.ai/api/v1/chat/completions',
            model: 'google/gemini-2.5-flash',
            apiKey: $apiKey,
            connectorId: 5,
            provider: 'google',
            maxTokens: 250,
            temperature: 1.0,
            topK: $topK,
            minP: $minP,
            enforceJson: true,
            prefillJson: $prefillJson,
            jsonSchema: $jsonSchema,
            reasoningModel: $reasoningModel,
            metadata: $metadata,
        );
    }
}
