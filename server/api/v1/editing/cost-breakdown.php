<?php

/** Serves the Control Panel's read-only totals for one UTC day or week. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;

/** Checks access and the requested calendar window before opening the database. */
function handleCostBreakdownRead(string $method, array $key): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'denied']);
        return;
    }
    if ($key !== []) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }

    $utc = new DateTimeZone('UTC');
    $period = $_GET['period'] ?? 'day';
    $date = $_GET['date'] ?? (new DateTimeImmutable('today', $utc))->format('Y-m-d');
    $start = false;
    if (is_string($date) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date) === 1 && !str_starts_with($date, '0000')) {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $utc);
    }
    if (array_diff_key($_GET, ['date' => true, 'period' => true]) !== []
        || !in_array($period, ['day', 'week'], true)
        || $start === false || $start->format('Y-m-d') !== $date
    ) {
        sendJsonResponse(400, ['error' => 'invalid_period_or_date']);
        return;
    }
    if ($period === 'week') {
        $start = $start->modify('monday this week');
    }
    $end = $start->modify($period === 'week' ? '+7 days' : '+1 day');
    if (strlen($end->format('Y-m-d')) !== 10) {
        sendJsonResponse(400, ['error' => 'invalid_period_or_date']);
        return;
    }

    try {
        Database::boot();
        $summary = LlmRequestLog::costBreakdown($start, $end);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'cost_breakdown_read_failed (' . $exception::class . ')');
        sendJsonResponse(503, ['error' => 'cost_breakdown_unavailable']);
        return;
    }
    sendJsonResponse(200, [
        'period' => $period,
        'start' => $start->format('Y-m-d'),
        'end_exclusive' => $end->format('Y-m-d'),
        'timezone' => 'UTC',
        ...$summary,
    ]);
}
