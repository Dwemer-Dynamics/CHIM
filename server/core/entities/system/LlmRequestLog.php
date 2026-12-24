<?php

/**
 * Represents a logged LLM request used by application code.
 *
 * LlmRequestRecorder writes entries; the replay tools read them.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\LlmRequestLogDAO;
use Chim\Core\Entities\Base\AbstractLlmRequestLog;
use DateTimeImmutable;

class LlmRequestLog extends AbstractLlmRequestLog
{
    use CopiesMappedEntity;

    /** Presents recorded amounts as USD and keeps missing costs distinct from recorded zero. */
    public static function costBreakdown(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $summary = [
            'request_count' => 0,
            'missing_cost_count' => 0,
            'zero_cost_count' => 0,
            'currency' => 'USD',
            'total_amount' => null,
            'totals' => [],
        ];
        foreach (LlmRequestLogDAO::costBreakdown($start, $end) as $row) {
            if ((int) $row['overall'] === 1) {
                $summary['request_count'] = (int) $row['requests'];
                $summary['missing_cost_count'] = (int) $row['requests'] - (int) $row['recorded'];
                $summary['zero_cost_count'] = (int) $row['zeros'];
                $summary['total_amount'] = $row['total'];
            } else {
                $summary['totals'][] = [
                    'purpose' => $row['purpose'],
                    'amount' => $row['total'],
                    'request_count' => (int) $row['recorded'],
                ];
            }
        }
        return $summary;
    }

    /**
     * Stores a request that has just been sent and returns it with its assigned ID.
     *
     * @param array<string, mixed> $connectorSettings Connector settings without the API key.
     * @param array<string, mixed> $request
     * @param array<string, mixed>|null $requestBody
     */
    public static function start(
        string $driver,
        string $model,
        ?int $connectorId,
        array $connectorSettings,
        array $request,
        ?array $requestBody,
        ?string $purpose,
        ?string $correlationId,
        ?int $replayOfId
    ): self {
        $entry = new AbstractLlmRequestLog(
            new DateTimeImmutable(),
            $driver,
            $model,
            $connectorId,
            $connectorSettings,
            $request,
            $requestBody,
            $purpose,
            $correlationId,
            $replayOfId
        );
        LlmRequestLogDAO::add($entry);

        return self::copyOf($entry);
    }

    /**
     * Stores how a logged request ended. Returns false when the entry does not exist.
     *
     * @param int|null $firstTokenMs Milliseconds until the first generated text, or null when none arrived.
     * @param array<string, mixed>|null $responseData
     * @param array<string, mixed>|null $responseEnvelope
     * @param array<string, mixed>|null $usage
     */
    public static function finish(
        int $id,
        string $status,
        int $durationMs,
        ?int $httpStatus,
        ?string $responseContent,
        ?array $responseData,
        ?array $responseEnvelope,
        ?string $finishReason,
        ?array $usage,
        ?string $errorClass,
        ?string $errorMessage,
        ?int $firstTokenMs = null
    ): bool {
        return LlmRequestLogDAO::finish(
            $id,
            $status,
            new DateTimeImmutable(),
            $durationMs,
            $httpStatus,
            $responseContent,
            $responseData,
            $responseEnvelope,
            $finishReason,
            $usage,
            $errorClass,
            $errorMessage,
            $firstTokenMs
        );
    }

    /**
     * Returns the entry with the given ID, or null when it does not exist.
     */
    public static function findById(int $id): ?self
    {
        $entry = LlmRequestLogDAO::find($id);

        return $entry === null ? null : self::copyOf($entry);
    }

    /**
     * Returns the newest entries first, optionally only for one purpose or application request.
     *
     * @return array<int, self>
     */
    public static function findRecent(int $limit = 20, ?string $purpose = null, ?string $correlationId = null): array
    {
        return array_map(
            static fn (AbstractLlmRequestLog $entry): self => self::copyOf($entry),
            LlmRequestLogDAO::findRecent($limit, $purpose, $correlationId)
        );
    }

    /**
     * Returns the newest finished outcomes of each given connector since $since, at most $perConnector each.
     *
     * @param list<int> $connectorIds
     * @return list<array{connector_id: int, status: string, created_at: string, http_status: int|null,
     *                    error_class: string|null, first_token_ms: int|null}>
     */
    public static function recentOutcomes(array $connectorIds, DateTimeImmutable $since, int $perConnector): array
    {
        return LlmRequestLogDAO::recentOutcomes($connectorIds, $since, $perConnector);
    }

    /**
     * Returns the newest Turbo race reports of one connector since $since, at most $limit, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function recentTurboReports(int $connectorId, DateTimeImmutable $since, int $limit): array
    {
        return LlmRequestLogDAO::recentTurboReports($connectorId, $since, $limit);
    }

    /**
     * Returns the entries that replayed this one, newest first.
     *
     * @return array<int, self>
     */
    public static function findReplays(int $id, int $limit = 10): array
    {
        return array_map(
            static fn (AbstractLlmRequestLog $entry): self => self::copyOf($entry),
            LlmRequestLogDAO::findReplays($id, $limit)
        );
    }
}
