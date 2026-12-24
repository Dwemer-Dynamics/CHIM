<?php

/**
 * A recorder that keeps nothing, for callers and tests that do not want requests logged.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Logging;

use Chim\Drivers\Llm\DriverSettings;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\StreamHandle;
use Throwable;

final class NullLlmRequestRecorder implements LlmRequestRecorder
{
    /**
     * Ignores the request.
     */
    public function started(LLMRequest $request, DriverSettings $settings, ?array $requestBody): ?int
    {
        return null;
    }

    /**
     * Ignores the result.
     */
    public function finished(int $logId, ?StreamHandle $stream, ?Throwable $error, float $seconds): void
    {
    }
}
