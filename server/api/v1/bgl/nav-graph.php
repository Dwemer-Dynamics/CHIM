<?php

/**
 * Receives the navmesh graph of the player's load order, which gives Background Life travel its walking routes.
 *
 * POST /api/v1/bgl/nav-graph, from the game, in two forms:
 *
 * - {"type": "bgl.nav.graph.check", "signature"}: is this graph here? The
 *   game sends it once per connection; a known graph becomes the one routes use.
 * - {"type": "bgl.nav.graph", "signature", "plugins": [names in load order],
 *   "frames": [{"rid", "interior"}], "nodes": [frame, x, y, z, ...],
 *   "edges": [node, node, ...]}: the whole graph, sent when the check said no
 *   (BglRoutes::store(), at most BglRoutes::MAX_BODY_BYTES).
 *
 *   200  {"type": "bgl.nav.graph.status", "signature", "known": bool} for a check
 *   200  {"type": "bgl.nav.graph.stored", "signature", "known": true, "nodes": N, "edges": N} for a graph
 *   400  malformed request
 *   413  the body is too large
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\BglManager\BglRoutes;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    RequestBody::limit(BglRoutes::MAX_BODY_BYTES);
    $body = RequestBody::read();
    if ($body === false || $body === '') {
        throw new InvalidArgumentException('The request body is missing.');
    }
    if (strlen($body) > BglRoutes::MAX_BODY_BYTES) {
        sendJsonResponse(413, ['error' => 'The request body is too large.']);
        return;
    }
    $input = json_decode($body, true, 5, JSON_THROW_ON_ERROR);
    $type = is_array($input) ? ($input['type'] ?? null) : null;
    if (!in_array($type, ['bgl.nav.graph.check', 'bgl.nav.graph'], true) || !is_string($input['signature'] ?? null)) {
        throw new InvalidArgumentException('The request must be {"type": "bgl.nav.graph.check" or "bgl.nav.graph", "signature", ...}.');
    }

    Database::boot();
    $routes = new BglRoutes();
    if ($type === 'bgl.nav.graph.check') {
        sendJsonResponse(200, ['type' => 'bgl.nav.graph.status', 'signature' => $input['signature'], 'known' => $routes->known($input['signature'])]);
        return;
    }
    $counts = $routes->store($input);
    sendJsonResponse(200, ['type' => 'bgl.nav.graph.stored', 'signature' => $input['signature'], 'known' => true] + $counts);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
