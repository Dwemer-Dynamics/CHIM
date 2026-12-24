<?php

/** Serves the bounded read-only Oghma Audit for the local Control Panel. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\OghmaAudit;
use Chim\Lib\LocalAccess;

header('Cache-Control: no-store');
if (!LocalAccess::allows($_SERVER)) {
    sendJsonResponse(403, ['error' => 'forbidden']);
    return;
}
if ($method !== 'GET') {
    header('Allow: GET');
    sendJsonResponse(405, ['error' => 'Method not allowed.']);
    return;
}

$limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
$offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => OghmaAudit::RETAINED]]);
$filters = $_GET['filter'] ?? [];
$routing = $filters['outcome'] ?? null;
$requestId = $filters['request_id'] ?? null;
if ($limit === false || $offset === false || !is_array($filters)
    || array_diff(array_keys($filters), ['outcome', 'request_id']) !== []
    || array_diff(array_keys($_GET), ['limit', 'offset', 'filter']) !== []
    || ($routing !== null && !in_array($routing, OghmaAudit::ROUTING, true))
    || ($requestId !== null && (!is_string($requestId) || !OghmaAudit::validRequestId($requestId)))) {
    sendJsonResponse(400, ['error' => 'Use a supported routing outcome and a valid request ID.']);
    return;
}

try {
    Database::boot();
    sendJsonResponse(200, OghmaAudit::page($limit, $offset, $routing, $requestId));
} catch (Throwable $exception) {
    \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'OghmaAuditApi', 'Reading the Oghma audit failed (' . $exception::class . ')');
    sendJsonResponse(503, ['error' => 'The Oghma audit is temporarily unavailable.']);
}
