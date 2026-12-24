<?php

/**
 * Reads how each LLM connector has been doing from the request log, for the configuration pages and dialogue routing.
 *
 * Health is never measured on its own: nothing polls a provider and nothing is
 * stored besides the request log entries every LLM request already writes. A
 * connector's health is the outcome of its newest finished requests. Requests the
 * caller cancelled say nothing about the provider and are not counted.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm;

use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Exception\DriverTimeoutException;
use Chim\Drivers\Llm\Exception\FirstTextTimeoutException;
use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Lib\Logger;
use DateTimeImmutable;
use Throwable;

final class ConnectorHealth
{
    // The configuration pages summarise this window and at most this many requests per connector.
    public const WINDOW_SECONDS = 86400;
    public const SAMPLE_SIZE = 20;
    // Dialogue tries the backup first while the primary's newest FAILING_STREAK requests in this window all failed.
    public const FAILING_WINDOW_SECONDS = 120;
    public const FAILING_STREAK = 2;

    /**
     * Summarises each connector's newest requests: state, counts, newest success and failure, typical first-text time.
     *
     * States: ok (no failure in the sample), degraded (some failures), down (the newest
     * FAILING_STREAK requests all failed) and unknown (no finished request in the window).
     * Failure categories are fixed words, never provider text. A log that cannot be read
     * gives unknown for every connector.
     *
     * @param list<int> $connectorIds
     * @return array<int, array{state: string, requests: int, failures: int, last_success_at: string|null,
     *                          last_failure_at: string|null, last_failure: string|null, first_text_ms: int|null}>
     */
    public static function summaries(array $connectorIds): array
    {
        $ids = array_values(array_unique(array_filter($connectorIds, static fn (mixed $id): bool => is_int($id) && $id > 0)));
        $byConnector = array_fill_keys($ids, []);
        foreach (self::readOutcomes($ids, self::WINDOW_SECONDS, self::SAMPLE_SIZE) as $row) {
            $byConnector[$row['connector_id']][] = $row;
        }

        $summaries = [];
        foreach ($byConnector as $id => $rows) {
            $summaries[$id] = self::summarise($rows);
        }

        return $summaries;
    }

    /**
     * Returns whether the connector's newest requests of the last two minutes all failed.
     *
     * Dialogue then asks its backup first, so the player does not wait for a connector
     * that is known to be failing. Once the window passes, the connector is first again.
     */
    public static function isFailing(int $connectorId): bool
    {
        $rows = self::readOutcomes([$connectorId], self::FAILING_WINDOW_SECONDS, self::FAILING_STREAK);

        return self::failureStreak($rows) >= self::FAILING_STREAK;
    }

    /**
     * Names the reason a logged request failed with one fixed word.
     */
    public static function failureCategory(?string $errorClass, ?int $httpStatus): string
    {
        $class = $errorClass ?? '';

        return match (true) {
            is_a($class, FirstTextTimeoutException::class, true) => 'slow_first_text',
            is_a($class, DriverTimeoutException::class, true) => 'timeout',
            is_a($class, DriverConfigurationException::class, true) => 'configuration',
            is_a($class, ResponseParseException::class, true) => 'invalid_reply',
            $httpStatus === 401, $httpStatus === 403 => 'auth',
            $httpStatus === 429 => 'rate_limited',
            $httpStatus !== null && $httpStatus >= 400 => 'http_error',
            default => 'unreachable',
        };
    }

    /**
     * Builds one connector's summary from its rows, newest first.
     *
     * @param list<array{status: string, created_at: string, http_status: int|null, error_class: string|null,
     *                   first_token_ms: int|null}> $rows
     * @return array{state: string, requests: int, failures: int, last_success_at: string|null,
     *               last_failure_at: string|null, last_failure: string|null, first_text_ms: int|null}
     */
    private static function summarise(array $rows): array
    {
        $counted = array_values(array_filter($rows, static fn (array $row): bool => $row['status'] !== 'cancelled'));
        $failures = 0;
        $lastSuccess = null;
        $lastFailure = null;
        $firstTextTimes = [];
        foreach ($counted as $row) {
            if ($row['status'] === 'completed') {
                $lastSuccess ??= $row;
                if ($row['first_token_ms'] !== null) {
                    $firstTextTimes[] = $row['first_token_ms'];
                }
                continue;
            }
            $failures++;
            $lastFailure ??= $row;
        }
        sort($firstTextTimes);

        return [
            'state' => match (true) {
                $counted === [] => 'unknown',
                self::failureStreak($counted) >= self::FAILING_STREAK => 'down',
                $failures > 0 => 'degraded',
                default => 'ok',
            },
            'requests' => count($counted),
            'failures' => $failures,
            'last_success_at' => self::isoTime($lastSuccess['created_at'] ?? null),
            'last_failure_at' => self::isoTime($lastFailure['created_at'] ?? null),
            'last_failure' => $lastFailure === null ? null : self::failureCategory($lastFailure['error_class'], $lastFailure['http_status']),
            'first_text_ms' => $firstTextTimes === [] ? null : $firstTextTimes[intdiv(count($firstTextTimes), 2)],
        ];
    }

    /**
     * Counts the failures at the start of the rows (newest first), skipping cancelled requests.
     *
     * @param list<array{status: string}> $rows
     */
    private static function failureStreak(array $rows): int
    {
        $streak = 0;
        foreach ($rows as $row) {
            if ($row['status'] === 'cancelled') {
                continue;
            }
            if ($row['status'] !== 'failed') {
                break;
            }
            $streak++;
        }

        return $streak;
    }

    /**
     * Reads the newest outcomes from the request log; an unreadable log reads as no outcomes.
     *
     * Health only informs routing and the pages, so a read failure must never stop a request.
     *
     * @param list<int> $connectorIds
     * @return list<array{connector_id: int, status: string, created_at: string, http_status: int|null,
     *                    error_class: string|null, first_token_ms: int|null}>
     */
    private static function readOutcomes(array $connectorIds, int $windowSeconds, int $perConnector): array
    {
        if ($connectorIds === []) {
            return [];
        }
        try {
            return LlmRequestLog::recentOutcomes(
                $connectorIds,
                new DateTimeImmutable('-' . $windowSeconds . ' seconds'),
                $perConnector
            );
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'ConnectorHealth', ['event' => 'log_unreadable', 'error' => $exception::class]);

            return [];
        }
    }

    /**
     * Converts a database timestamp to ISO 8601, or null when there is none or it cannot be read.
     */
    private static function isoTime(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->format(DATE_ATOM);
        } catch (Throwable) {
            return null;
        }
    }
}
