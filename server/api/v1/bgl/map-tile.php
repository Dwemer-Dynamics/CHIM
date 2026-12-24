<?php

/**
 * Serves one terrain tile of a Background Life map: a picture built from the player's own game, kept on this server.
 *
 * GET /api/v1/bgl/map-tile/<map id>/<level>.<x>.<y>.<sig16>.jpg; the older form without a map id serves Skyrim's.
 * The tiles arrive from the game (POST /bgl/map-tiles) or bin/bgl-map-import.php (BglMapTiles); GET /bgl/map lists
 * them. They are game pictures, served to any browser that reaches the server, never
 * to anyone else who can reach the server.
 *
 *   200  image/jpeg
 *   403  {"error": "forbidden"}
 *   404  {"error": "not_found"}: not a map id or tile name, or no such tile
 */
declare(strict_types=1);

use Chim\Lib\LocalAccess;
use Chim\Managers\BglManager\BglMapTiles;

require_once __DIR__ . '/../../../vendor/autoload.php';

if (!LocalAccess::allows($_SERVER)) {
    sendJsonResponse(403, ['error' => 'forbidden']);
    return;
}
$parts = explode('/', rawurldecode((string) substr($route, strlen('bgl/map-tile/'))));
$path = match (count($parts)) {
    1 => BglMapTiles::path(BglMapTiles::SKYRIM, $parts[0]),
    2 => BglMapTiles::path($parts[0], $parts[1]),
    default => null,
};
if ($path === null) {
    sendJsonResponse(404, ['error' => 'not_found']);
    return;
}
header('Content-Type: image/jpeg');
header('Content-Length: ' . (string) filesize($path));
// A tile's name carries its content signature, so a stored name never changes content.
header('Cache-Control: private, max-age=604800, immutable');
header('X-Content-Type-Options: nosniff');
readfile($path);
