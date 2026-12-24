<?php

/**
 * Lists the code-owned Interact compositions the game may offer.
 *
 * GET /api/v1/interact/compositions
 *
 * The list is one validated projection of the shipped chim recipes and any
 * stored overrides. Narration is omitted. A client plan is not accepted.
 * The response is not cached. Before the override table exists, the shipped
 * recipes are listed. If a later read of that table fails, nothing is listed.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\InteractManager\InteractCompositions;

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');

try {
    Database::boot();
    sendJsonResponse(200, InteractCompositions::catalog());
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'InteractComposition', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Interact compositions are unavailable.']);
}
