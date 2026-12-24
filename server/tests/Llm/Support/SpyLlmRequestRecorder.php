<?php

/**
 * Passes requests on to another recorder and keeps what each one asked for, so tests can check request labels.
 */
declare(strict_types=1);

namespace Chim\Tests\Llm\Support;

use Chim\Drivers\Llm\DriverSettings;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\Logging\LlmRequestRecorder;
use Chim\Drivers\Llm\StreamHandle;
use Closure;
use Throwable;

final class SpyLlmRequestRecorder implements LlmRequestRecorder
{
    /** @var list<array<string, mixed>> The meta of every request started, in order. */
    public array $startedMeta = [];

    /**
     * Wraps the recorder that stores the requests.
     *
     * @param Closure(): void|null $afterFinished Runs once each request is recorded as ended, to simulate other work.
     */
    public function __construct(private readonly LlmRequestRecorder $recorder, private readonly ?Closure $afterFinished = null)
    {
    }

    /**
     * Keeps the request's meta and records it through the wrapped recorder.
     *
     * @param array<string, mixed>|null $requestBody
     */
    public function started(LLMRequest $request, DriverSettings $settings, ?array $requestBody): ?int
    {
        $this->startedMeta[] = $request->meta;

        return $this->recorder->started($request, $settings, $requestBody);
    }

    /**
     * Records how the request ended, then runs the simulated other work.
     */
    public function finished(int $logId, ?StreamHandle $stream, ?Throwable $error, float $seconds): void
    {
        $this->recorder->finished($logId, $stream, $error, $seconds);
        if ($this->afterFinished !== null) {
            ($this->afterFinished)();
        }
    }
}
