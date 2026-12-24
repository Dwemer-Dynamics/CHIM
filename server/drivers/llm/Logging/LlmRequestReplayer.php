<?php

/**
 * Sends a logged LLM request again so its prompt and reply can be analysed.
 *
 * The request is rebuilt from the stored definition and sent through
 * LLMWrapper, so the replay is itself logged and linked to the original
 * through replay_of_id. It uses the connector as configured now (or another
 * one when given), so a changed connector can give a different request body;
 * the result tells whether the body matches the original. A replay only
 * writes its log entry: it is never queued for the game.
 *
 * Whether the original prompt was private is not stored, so every replay is
 * treated as private: its prompt and reply stay out of the file logs.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Logging;

use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMResponse;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\ResponseParser;
use InvalidArgumentException;
use Throwable;

final class LlmRequestReplayer
{
    /**
     * Rebuilds the request stored in a log entry.
     *
     * A response parser that cannot be created without arguments is left out and reported as a warning.
     * The rebuilt request always keeps its prompt and reply out of the file logs.
     *
     * @param array<int, string> $warnings Filled with anything that makes the rebuilt request differ from the original.
     * @throws InvalidArgumentException When the stored messages are not valid.
     */
    public function rebuild(LlmRequestLog $entry, array &$warnings = []): LLMRequest
    {
        $stored = $entry->getRequest();
        $parser = $this->createParser($stored['parser'] ?? null, $warnings);

        return new LLMRequest(
            messages: $stored['messages'] ?? [],
            stream: (bool) ($stored['stream'] ?? true),
            jsonMode: (bool) ($stored['json_mode'] ?? false),
            jsonSchema: is_array($stored['json_schema'] ?? null) ? $stored['json_schema'] : null,
            responseParser: $parser,
            connectTimeout: (float) ($stored['connect_timeout'] ?? 5.0),
            readTimeout: (float) ($stored['read_timeout'] ?? 30.0),
            totalTimeout: (float) ($stored['total_timeout'] ?? 60.0),
            maxResponseBytes: (int) ($stored['max_response_bytes'] ?? 1048576),
            processWaitSeconds: (float) ($stored['process_wait_seconds'] ?? 0.05),
            options: is_array($stored['options'] ?? null) ? $stored['options'] : [],
            meta: array_filter([
                'purpose' => $entry->getPurpose(),
                'request_id' => $entry->getCorrelationId(),
                'replay_of' => $entry->getId(),
                'omit_payload_logs' => true,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * Sends the logged request again and returns what came back.
     *
     * A provider failure is returned, not thrown, because analysing failures is
     * a main reason to replay. The log entry returned is the one this replay
     * wrote, read by the ID its recorder was given, so a replay of the same
     * request running at the same time can never be returned instead.
     *
     * @param int|null $connectorId Connector to use instead of the original one.
     * @param callable(\Chim\Drivers\Llm\StreamResult): (bool|null)|null $onUpdate Called with each streamed update.
     * @param (callable(int, LlmRequestRecorder): LLMWrapper)|null $wrapperFor Builds the wrapper of the connector with the
     *        given recorder, such as a checked or scripted one; by default the connector is loaded as it is stored.
     * @return array{
     *     log: LlmRequestLog|null,
     *     response: LLMResponse|null,
     *     error: DriverException|null,
     *     body_matches: bool|null,
     *     warnings: array<int, string>
     * }
     * @throws InvalidArgumentException When the entry does not exist or has no connector to use.
     */
    public function replay(int $logId, ?int $connectorId = null, ?callable $onUpdate = null, ?callable $wrapperFor = null): array
    {
        $original = LlmRequestLog::findById($logId)
            ?? throw new InvalidArgumentException("LLM request #{$logId} does not exist.");
        $connectorId ??= $original->getConnectorId()
            ?? throw new InvalidArgumentException("LLM request #{$logId} has no connector; pass one explicitly.");

        $warnings = [];
        $request = $this->rebuild($original, $warnings);
        $recorder = new CapturingLlmRequestRecorder();
        $wrapper = $wrapperFor === null
            ? LLMWrapper::fromConnectorId($connectorId, $recorder)
            : $wrapperFor($connectorId, $recorder);
        $response = null;
        $error = null;
        try {
            $response = $wrapper->run($request, $onUpdate ?? static fn (): bool => true);
        } catch (DriverException $exception) {
            $error = $exception;
        }

        $replayId = $recorder->lastLogId();
        $replay = $replayId === null ? null : LlmRequestLog::findById($replayId);
        $bodyMatches = $replay === null || $original->getRequestBody() === null || $replay->getRequestBody() === null
            ? null
            : $original->getRequestBody() == $replay->getRequestBody();
        if ($bodyMatches === false) {
            $warnings[] = 'The request body differs from the original: the connector settings have changed.';
        }

        return ['log' => $replay, 'response' => $response, 'error' => $error, 'body_matches' => $bodyMatches, 'warnings' => $warnings];
    }

    /**
     * Creates the stored response parser, or null when there was none or it cannot be created.
     *
     * @param array<int, string> $warnings
     */
    private function createParser(mixed $class, array &$warnings): ?ResponseParser
    {
        if (!is_string($class)) {
            return null;
        }
        if (!class_exists($class) || !is_subclass_of($class, ResponseParser::class)) {
            $warnings[] = "Response parser {$class} is not available; the request is sent without one.";

            return null;
        }

        try {
            return new $class();
        } catch (Throwable) {
            $warnings[] = "Response parser {$class} needs arguments; the request is sent without one.";

            return null;
        }
    }
}
