<?php

/**
 * Stores every LLM request and its result in core_llm_request_log.
 *
 * Logging must never break a dialogue: any storage error is written to the
 * application log and the request carries on unrecorded.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Logging;

use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Drivers\Llm\DriverSettings;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\StreamHandle;
use Chim\Drivers\Llm\StreamState;
use Chim\Lib\Logger;
use Throwable;

final class DatabaseLlmRequestRecorder implements LlmRequestRecorder
{
    // A provider error body can be large; only the start of it is kept.
    private const MAX_RAW_BODY = 8000;

    /**
     * Stores the request, including the definition needed to replay it.
     *
     * The request labels come from LLMRequest::$meta: "purpose", "request_id"
     * (the application request it belongs to) and "replay_of" (a log ID).
     *
     * @param array<string, mixed>|null $requestBody
     */
    public function started(LLMRequest $request, DriverSettings $settings, ?array $requestBody): ?int
    {
        try {
            $entry = LlmRequestLog::start(
                $settings->driver,
                $settings->model,
                $settings->connectorId,
                $settings->toSnapshot(),
                self::describeRequest($request),
                $requestBody,
                self::stringMeta($request, 'purpose'),
                self::stringMeta($request, 'request_id'),
                is_int($request->meta['replay_of'] ?? null) ? $request->meta['replay_of'] : null
            );

            return $entry->getId();
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'LlmRequestLog', 'Could not record the request: ' . $exception->getMessage());

            return null;
        }
    }

    /**
     * Stores the outcome of the request, whole.
     *
     * Every reply is kept as the provider sent it, a dialogue reply that may
     * hold a private thought included: the request log is the complete record
     * of what was asked and answered. PrivateReplyAudit still applies to the
     * file payload logs (the drivers' omit_payload_logs), not to this table.
     */
    public function finished(int $logId, ?StreamHandle $stream, ?Throwable $error, float $seconds): void
    {
        try {
            $response = $stream?->getResponse();
            $envelope = $response?->envelope ?? $stream?->getEnvelope() ?? [];
            $content = $response?->content ?? $stream?->getContent();
            $data = $response?->data;
            $finishReason = $response?->getFinishReason();
            $errorMessage = $error?->getMessage();
            if (($content === null || $content === '') && $stream !== null && $stream->getBody() !== '') {
                $envelope['raw_body'] = substr($stream->getBody(), 0, self::MAX_RAW_BODY);
            }
            $usage = $response?->getUsage() ?? (is_array($envelope['usage'] ?? null) ? $envelope['usage'] : null);

            LlmRequestLog::finish(
                $logId,
                $error !== null ? 'failed' : self::statusOf($stream),
                (int) round($seconds * 1000),
                $stream?->getConnection()->getStatusCode(),
                $content,
                $data,
                $envelope === [] ? null : $envelope,
                $finishReason,
                $usage === [] ? null : $usage,
                $error === null ? null : $error::class,
                $errorMessage,
                self::firstTokenMs($stream)
            );
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'LlmRequestLog', "Could not record the result of request #{$logId}: " . $exception->getMessage());
        }
    }

    /**
     * Describes the request so it can be rebuilt: everything except the callbacks and the parser's state.
     *
     * @return array<string, mixed>
     */
    public static function describeRequest(LLMRequest $request): array
    {
        return [
            'messages' => $request->messages,
            'stream' => $request->stream,
            'json_mode' => $request->jsonMode,
            'json_schema' => $request->jsonSchema,
            'parser' => $request->responseParser === null ? null : $request->responseParser::class,
            'connect_timeout' => $request->connectTimeout,
            'read_timeout' => $request->readTimeout,
            'total_timeout' => $request->totalTimeout,
            'max_response_bytes' => $request->maxResponseBytes,
            'process_wait_seconds' => $request->processWaitSeconds,
            'options' => $request->options,
        ];
    }

    /**
     * Returns the whole milliseconds the provider took to send its first generated text, or null when it sent none.
     */
    private static function firstTokenMs(?StreamHandle $stream): ?int
    {
        $seconds = $stream?->getSecondsToFirstText();

        return $seconds === null ? null : (int) round($seconds * 1000);
    }

    /**
     * Maps how the stream ended to the stored status.
     */
    private static function statusOf(?StreamHandle $stream): string
    {
        return match ($stream?->getState()) {
            StreamState::Completed => 'completed',
            StreamState::Cancelled => 'cancelled',
            default => 'failed',
        };
    }

    /**
     * Reads a request label that must be text.
     */
    private static function stringMeta(LLMRequest $request, string $key): ?string
    {
        $value = $request->meta[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
