<?php

/**
 * Serves as the single entry point for web and API requests.
 *
 * /api/v1 and /ui keep their own routers. The bare root checks the server and
 * either redirects to the UI or shows what is pending.
 */
declare(strict_types=1);

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$requestPath = is_string($requestPath) ? $requestPath : '/';

if (preg_match('#/api/v1(?:/|$)#', $requestPath) === 1) {
    require __DIR__ . '/api/index.php';
    exit;
}

if (preg_match('#/ui(?:/|$)#', $requestPath) === 1) {
    require __DIR__ . '/ui/public/index.php';
    exit;
}

// The application may live below a path such as /chim/, so the root is the folder of this script.
$basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/');
$isRootRequest = in_array($requestPath, [$basePath, $basePath . '/', $basePath . '/index.php'], true);

if (!$isRootRequest) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found.';
    exit;
}

// The root checks the server: when everything is ready it sends the browser to the UI,
// otherwise it lists what is pending. Add ?status to see the list even when all is well.
require __DIR__ . '/managers/ServerStatus/ServerStatus.php';

$uiUrl = $basePath . '/ui/';
$rootUrl = $basePath . '/';

// The status page's "Run migrations" button posts here; it answers JSON like the API.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_GET['run'] ?? '') === 'migrations') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    require_once __DIR__ . '/lib/SameOriginRequest.php';
    if (!\Chim\Lib\SameOriginRequest::check($_SERVER, 'migrate')) {
        http_response_code(403);
        echo json_encode(['error' => 'Open the CHIM status page and retry.']);
        exit;
    }
    try {
        $migrated = \Chim\Managers\ServerStatus\ServerStatus::runPendingMigrations();
        echo json_encode(['migrated' => $migrated], JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        error_log('Running the migrations from the status page failed: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'The migrations failed: ' . $exception->getMessage()], JSON_THROW_ON_ERROR);
    }
    exit;
}

$checks = (new \Chim\Managers\ServerStatus\ServerStatus())->run();
$allPassed = \Chim\Managers\ServerStatus\ServerStatus::allPassed($checks);

header('Cache-Control: no-store');
if ($allPassed && !isset($_GET['status'])) {
    header('Location: ' . $uiUrl, true, 302);
    exit;
}

http_response_code($allPassed ? 200 : 503);
header('Content-Type: text/html; charset=utf-8');
require __DIR__ . '/managers/ServerStatus/status-page.php';
