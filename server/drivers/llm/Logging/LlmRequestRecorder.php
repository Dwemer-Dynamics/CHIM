<?php

/**
 * Receives every request an LLMWrapper sends and how it ended, so requests can be kept for later analysis.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Logging;

use Chim\Drivers\Llm\DriverSettings;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\StreamHandle;
use Throwable;

interface LlmRequestRecorder
{
    /**
     * Records a request that has just been sent and returns its log ID, or null when it could not be recorded.
     *
     * The body is the exact body sent to the provider, or null when the request never left.
     *
     * @param array<string, mixed>|null $requestBody
     */
    public function started(LLMRequest $request, DriverSettings $settings, ?array $requestBody): ?int;

    /**
     * Records how a request ended: its status, reply, usage, and the error when there was one.
     *
     * The stream is null when the request failed before it was opened.
     */
    public function finished(int $logId, ?StreamHandle $stream, ?Throwable $error, float $seconds): void;
}
