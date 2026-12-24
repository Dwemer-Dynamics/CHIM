<?php

/**
 * Records requests like another recorder and remembers the log ID of the last one it started.
 *
 * A replay uses it to read back exactly its own log entry, even when another
 * replay of the same request is logged at the same time.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Logging;

use Chim\Drivers\Llm\DriverSettings;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\StreamHandle;
use Throwable;

final class CapturingLlmRequestRecorder implements LlmRequestRecorder
{
    private ?int $lastLogId = null;

    /**
     * Wraps the recorder that stores the requests; by default the request log in the database.
     */
    public function __construct(private readonly LlmRequestRecorder $recorder = new DatabaseLlmRequestRecorder())
    {
    }

    /**
     * Records the request through the wrapped recorder and keeps the log ID it was given.
     *
     * @param array<string, mixed>|null $requestBody
     */
    public function started(LLMRequest $request, DriverSettings $settings, ?array $requestBody): ?int
    {
        $this->lastLogId = $this->recorder->started($request, $settings, $requestBody);

        return $this->lastLogId;
    }

    /**
     * Records how the request ended through the wrapped recorder.
     */
    public function finished(int $logId, ?StreamHandle $stream, ?Throwable $error, float $seconds): void
    {
        $this->recorder->finished($logId, $stream, $error, $seconds);
    }

    /**
     * Returns the log ID of the last request started, or null when none was recorded.
     */
    public function lastLogId(): ?int
    {
        return $this->lastLogId;
    }
}
