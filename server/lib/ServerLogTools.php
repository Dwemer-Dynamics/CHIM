<?php

/**
 * Read-only diagnostic tools over the server logs and the LLM request log.
 *
 * Shared by the Server Logs "Diagnose" assistant and the MCP adapter. Every tool
 * reads through ServerLogReader (bounded, redacted) or the LLM request log, and
 * returns compact text for a model plus a short summary for people. Nothing here
 * writes, runs SQL supplied by a caller, or opens a path supplied by a caller.
 */
declare(strict_types=1);

namespace Chim\Lib;

use Chim\Core\Entities\System\LlmRequestLog;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class ServerLogTools
{
    public const MAX_TOOL_CHARS = 6000;
    public const MAX_LINES = 60;
    public const MAX_REQUESTS = 15;
    private const LINE_DETAIL_CHARS = 600;
    private const FIELD_CHARS = 1500;
    private const OVERVIEW_SOURCES = ['server', 'application', 'php', 'php-fpm', 'apache-error'];

    /**
     * The tools, with their arguments described for a model.
     *
     * @return array<string, array{description: string, args: array<string, string>}>
     */
    public static function definitions(): array
    {
        return [
            'overview' => [
                'description' => 'Error and warning counts of the last hour in the main logs, with the newest errors, and the server build.',
                'args' => [],
            ],
            'read_log' => [
                'description' => 'Reads one log, newest first.',
                'args' => [
                    'source' => 'One of: ' . implode(', ', array_column(ServerLogReader::discover(), 'id')) . '.',
                    'levels' => 'Optional comma list of error, warn, info, debug.',
                    'query' => 'Optional search text (message, event, component or ID), up to 80 characters.',
                    'minutes' => 'Optional: only entries from the last N minutes (1-10080).',
                    'limit' => 'Optional row count, 1-' . self::MAX_LINES . ' (default 30).',
                ],
            ],
            'trace_id' => [
                'description' => 'Every journal event with one exact request, chain or session ID.',
                'args' => ['id' => 'The ID.'],
            ],
            'recent_llm_requests' => [
                'description' => 'The newest LLM requests: purpose, model, status, timing and error, without payloads.',
                'args' => ['limit' => 'Optional, 1-' . self::MAX_REQUESTS . ' (default 10).', 'failed_only' => 'Optional true to list only failed requests.'],
            ],
            'llm_request' => [
                'description' => 'One LLM request log entry: status, error, model, timing, the last prompt message and the reply, shortened and redacted.',
                'args' => ['id' => 'The request log ID (a whole number).'],
            ],
        ];
    }

    /**
     * Runs one tool.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string, link: array<string, string>|null}
     * @throws InvalidArgumentException When the tool or an argument is not accepted.
     */
    public static function call(string $name, array $args, ?string $logDirectory = null): array
    {
        return match ($name) {
            'overview' => self::overview($logDirectory),
            'read_log' => self::readLog($args, $logDirectory),
            'trace_id' => self::traceId($args, $logDirectory),
            'recent_llm_requests' => self::recentRequests($args),
            'llm_request' => self::request($args),
            default => throw new InvalidArgumentException('Unknown tool.'),
        };
    }

    /** @return array{summary: string, text: string, link: array<string, string>|null} */
    private static function overview(?string $directory): array
    {
        $since = (new DateTimeImmutable('-1 hour', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        $lines = ['Server build: ' . self::build(), 'Last hour (UTC since ' . $since . '):'];
        $total = 0;
        foreach (self::OVERVIEW_SOURCES as $source) {
            try {
                $page = self::page(['source' => $source, 'severity' => 'error,warn', 'since' => $since, 'limit' => '50'], $directory);
            } catch (Throwable $exception) {
                $lines[] = "- {$source}: unavailable (" . self::failureText($exception) . ')';
                continue;
            }
            $errors = count(array_filter($page['items'], static fn (array $row): bool => $row['severity'] === 'error'));
            $warnings = count($page['items']) - $errors;
            $total += $errors;
            $more = $page['next_cursor'] !== null ? '+' : '';
            $lines[] = "- {$source}: {$errors}{$more} errors, {$warnings} warnings";
            $newest = array_slice(array_values(array_filter($page['items'], static fn (array $row): bool => $row['severity'] === 'error')), 0, 3);
            foreach ($newest as $row) {
                $lines[] = '    ' . self::line($row, 300);
            }
        }

        return ['summary' => "Checked the main logs: {$total} errors in the last hour", 'text' => self::cap(implode("\n", $lines)), 'link' => null];
    }

    /**
     * @param array<mixed> $args
     * @return array{summary: string, text: string, link: array<string, string>|null}
     */
    private static function readLog(array $args, ?string $directory): array
    {
        self::onlyKeys($args, ['source', 'levels', 'query', 'minutes', 'limit']);
        $source = $args['source'] ?? null;
        if (!is_string($source) || !in_array($source, array_column(ServerLogReader::discover(), 'id'), true)) {
            throw new InvalidArgumentException('Unknown log source.');
        }
        $query = ['source' => $source, 'limit' => (string) self::intArg($args, 'limit', 1, self::MAX_LINES, 30)];
        $levels = $args['levels'] ?? '';
        if (!is_string($levels)) {
            throw new InvalidArgumentException('levels must be text.');
        }
        $levels = implode(',', array_filter(array_map('trim', explode(',', strtolower($levels)))));
        if ($levels !== '') {
            $query['severity'] = $levels;
        }
        $term = $args['query'] ?? '';
        if (!is_string($term)) {
            throw new InvalidArgumentException('query must be text.');
        }
        if (trim($term) !== '') {
            $query['q'] = trim($term);
        }
        $minutes = self::intArg($args, 'minutes', 1, 10080, 0);
        if ($minutes > 0) {
            $query['since'] = (new DateTimeImmutable("-{$minutes} minutes", new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        }
        $page = self::page($query, $directory);
        $text = self::rows($page['items']);
        if ($page['next_cursor'] !== null) {
            $text .= "\n(older entries exist)";
        }
        $what = $levels !== '' ? $levels . ' ' : '';
        $link = array_filter(['source' => $source, 'level' => $levels, 'q' => $query['q'] ?? '']);

        return ['summary' => 'Read ' . count($page['items']) . " {$what}entries from {$source}" . (isset($query['q']) ? " matching \"{$query['q']}\"" : ''),
            'text' => self::cap($text === '' ? '(no matching entries)' : $text), 'link' => $link];
    }

    /**
     * @param array<mixed> $args
     * @return array{summary: string, text: string, link: array<string, string>|null}
     */
    private static function traceId(array $args, ?string $directory): array
    {
        self::onlyKeys($args, ['id']);
        $id = $args['id'] ?? null;
        if (!is_string($id) && !is_int($id)) {
            throw new InvalidArgumentException('id is required.');
        }
        $page = self::page(['source' => 'server', 'id' => (string) $id, 'limit' => (string) self::MAX_LINES], $directory);
        $text = self::rows($page['items']);

        return ['summary' => 'Traced ' . count($page['items']) . " events for ID {$id}", 'text' => self::cap($text === '' ? '(no events with this ID)' : $text),
            'link' => ['id' => (string) $id]];
    }

    /**
     * @param array<mixed> $args
     * @return array{summary: string, text: string, link: array<string, string>|null}
     */
    private static function recentRequests(array $args): array
    {
        self::onlyKeys($args, ['limit', 'failed_only']);
        $limit = self::intArg($args, 'limit', 1, self::MAX_REQUESTS, 10);
        $failedOnly = ($args['failed_only'] ?? false) === true;
        $entries = LlmRequestLog::findRecent($failedOnly ? self::MAX_REQUESTS * 2 : $limit);
        $lines = [];
        foreach ($entries as $entry) {
            if ($failedOnly && in_array($entry->getStatus(), ['success', 'running'], true) && $entry->getErrorClass() === null) {
                continue;
            }
            $lines[] = self::requestLine($entry);
            if (count($lines) >= $limit) {
                break;
            }
        }

        return ['summary' => 'Listed ' . count($lines) . ($failedOnly ? ' failed' : '') . ' recent LLM requests',
            'text' => self::cap($lines === [] ? '(no requests)' : implode("\n", $lines)), 'link' => null];
    }

    /**
     * @param array<mixed> $args
     * @return array{summary: string, text: string, link: array<string, string>|null}
     */
    private static function request(array $args): array
    {
        self::onlyKeys($args, ['id']);
        $id = self::intArg($args, 'id', 1, 2147483647, 0);
        $entry = LlmRequestLog::findById($id);
        if ($entry === null) {
            return ['summary' => "LLM request #{$id} was not found", 'text' => '(not found)', 'link' => null];
        }
        $lines = [self::requestLine($entry)];
        $lines[] = 'driver=' . $entry->getDriver() . ' http=' . ($entry->getHttpStatus() ?? '-') . ' finish=' . ($entry->getFinishReason() ?? '-')
            . ' tokens=' . ($entry->getPromptTokens() ?? '-') . '/' . ($entry->getCompletionTokens() ?? '-');
        if ($entry->getErrorMessage() !== null) {
            $lines[] = 'error: ' . self::text($entry->getErrorMessage(), self::FIELD_CHARS);
        }
        $request = $entry->getRequest();
        $messages = is_array($request['messages'] ?? null) ? $request['messages'] : [];
        $last = end($messages);
        if (is_array($last) && is_string($last['content'] ?? null)) {
            $lines[] = 'last prompt message (' . ($last['role'] ?? '?') . ', ' . count($messages) . ' messages in total): ' . self::text($last['content'], self::FIELD_CHARS);
        }
        if ($entry->getResponseContent() !== null) {
            $lines[] = 'reply: ' . self::text($entry->getResponseContent(), self::FIELD_CHARS);
        }

        return ['summary' => "Read LLM request #{$id}", 'text' => self::cap(implode("\n", $lines)), 'link' => ['request_log' => (string) $id]];
    }

    private static function requestLine(LlmRequestLog $entry): string
    {
        $created = $entry->getCreatedAt()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $error = $entry->getErrorClass() === null ? '' : ' error=' . self::text((string) $entry->getErrorClass(), 120)
            . ($entry->getErrorMessage() !== null ? ': ' . self::text($entry->getErrorMessage(), 240) : '');

        return '#' . $entry->getId() . ' ' . $created . ' ' . self::text((string) ($entry->getPurpose() ?? '-'), 80) . ' model=' . self::text($entry->getModel(), 80)
            . ' status=' . $entry->getStatus() . ' ms=' . ($entry->getDurationMs() ?? '-') . $error;
    }

    /**
     * @param array<string, string> $query
     * @return array{items: list<array<string, int|string>>, next_cursor: ?string}
     */
    private static function page(array $query, ?string $directory): array
    {
        $filters = ServerLogReader::parseQuery($query);

        return ServerLogReader::page($directory ?? ServerLogReader::defaultDirectory($filters['source']), $filters);
    }

    /** @param list<array<string, int|string>> $rows */
    private static function rows(array $rows): string
    {
        return implode("\n", array_map(static fn (array $row): string => self::line($row, self::LINE_DETAIL_CHARS), $rows));
    }

    /** One compact line: time, level, component, event, reason, message, a bounded detail and the IDs. */
    private static function line(array $row, int $detailChars): string
    {
        $parts = [$row['timestamp'], strtoupper(substr((string) $row['severity'], 0, 4)), $row['component'], $row['event']];
        if (($row['reason'] ?? '') !== '') {
            $parts[] = $row['reason'];
        }
        $line = implode(' ', $parts) . ' | ' . ($row['message'] ?? '');
        if (($row['detail'] ?? '') !== '') {
            $line .= ' | ' . str_replace("\n", ' / ', self::text((string) $row['detail'], $detailChars));
        }
        $ids = [];
        foreach (['request_id', 'chain_id', 'session_id', 'message_id', 'llm_log_id', 'suppressed_count'] as $key) {
            if (isset($row[$key])) {
                $ids[] = $key . '=' . $row[$key];
            }
        }

        return $ids === [] ? $line : $line . ' | ' . implode(' ', $ids);
    }

    /** Redacted text within a character bound. */
    private static function text(string $value, int $chars): string
    {
        $value = LogRedactor::redact(mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'UTF-8'));
        $value = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', ' ', $value) ?? '';

        return mb_strlen($value, 'UTF-8') > $chars ? mb_substr($value, 0, $chars, 'UTF-8') . '…' : $value;
    }

    private static function cap(string $text): string
    {
        return mb_strlen($text, 'UTF-8') > self::MAX_TOOL_CHARS ? mb_substr($text, 0, self::MAX_TOOL_CHARS, 'UTF-8') . "\n(cut short)" : $text;
    }

    private static function build(): string
    {
        try {
            return ServerBuild::version();
        } catch (Throwable) {
            return 'unknown';
        }
    }

    private static function failureText(Throwable $exception): string
    {
        return $exception instanceof ServerLogFailure ? $exception->reason() : 'error';
    }

    /** @param array<mixed> $args */
    private static function intArg(array $args, string $key, int $min, int $max, int $default): int
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            if ($default === 0 && $min > 0 && $key === 'id') {
                throw new InvalidArgumentException('id is required.');
            }
            return $default;
        }
        $value = $args[$key];
        if (is_string($value) && preg_match('/^[0-9]{1,10}$/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException("{$key} must be a whole number from {$min} to {$max}.");
        }

        return $value;
    }

    /** @param array<mixed> $args */
    private static function onlyKeys(array $args, array $allowed): void
    {
        foreach (array_keys($args) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                throw new InvalidArgumentException('Unknown argument.');
            }
        }
    }
}
