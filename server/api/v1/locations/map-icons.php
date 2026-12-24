<?php

/**
 * The game's own world-map icons (MapIcons), converted from the player's interface/map.swf.
 *
 * POST /api/v1/locations/map-icons, from the game after a load: {"type": "locations.map_icons", "sig": 16 hex,
 * "map_swf": base64?, "marker_art": base64?}. sig is the game's content signature of the two files. Sent
 * without files it asks whether the server already has those icons; sent with map_swf (and SkyUI's
 * skyui/mapmarkerart.swf as marker_art, when the load order has it) it stores them.
 *
 *   200  {"type": "locations.map_icons", "known": true, "sig", "icons": {"<marker type>": "<svg>"}}
 *   200  {"type": "locations.map_icons", "known": false}: send the files
 *   400  malformed request, or files that hold no map icons
 *   413  the body is too large
 *   503  server failure
 *
 * GET /api/v1/locations/map-icons, for the UI pages: the same icons, or {"known": false} before the game sent any.
 * They are game pictures, served to any browser that reaches the server.
 */
declare(strict_types=1);

use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\LocationManager\MapIcons;

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');
$answer = static fn (?array $stored): array => $stored === null
    ? ['type' => 'locations.map_icons', 'known' => false]
    : ['type' => 'locations.map_icons', 'known' => true, 'sig' => $stored['sha'], 'icons' => $stored['icons']];

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        if (!LocalAccess::allows($_SERVER)) {
            sendJsonResponse(403, ['error' => 'forbidden']);
            return;
        }
        sendJsonResponse(200, $answer(MapIcons::read()));
        return;
    }

    // Two files of at most MAX_BYTES each, in base64, and the JSON around them.
    $maxBody = intdiv(MapIcons::MAX_BYTES * 2 * 4, 3) + 4096;
    RequestBody::limit($maxBody);
    $body = RequestBody::read();
    if ($body === false || $body === '') {
        throw new InvalidArgumentException('The request body is missing.');
    }
    if (strlen($body) > $maxBody) {
        sendJsonResponse(413, ['error' => 'The request body is too large.']);
        return;
    }
    $input = json_decode($body, true, 3, JSON_THROW_ON_ERROR);
    $sig = is_array($input) ? ($input['sig'] ?? null) : null;
    if (!is_array($input) || ($input['type'] ?? null) !== 'locations.map_icons' || !is_string($sig) || preg_match('/^[0-9a-f]{16}$/D', $sig) !== 1) {
        throw new InvalidArgumentException('The request must be {"type": "locations.map_icons", "sig": 16 hex digits}.');
    }
    $stored = MapIcons::read();
    if (!isset($input['map_swf'])) {
        sendJsonResponse(200, $answer($stored !== null && $stored['sha'] === $sig ? $stored : null));
        return;
    }
    $decode = static function (mixed $value): ?string {
        $bytes = is_string($value) ? base64_decode($value, true) : false;
        if ($bytes === false) {
            throw new InvalidArgumentException('map_swf and marker_art must be base64.');
        }

        return $bytes;
    };
    $mapSwf = $decode($input['map_swf']);
    $markerArt = isset($input['marker_art']) ? $decode($input['marker_art']) : null;
    $stored = MapIcons::store($sig, $mapSwf, $markerArt);
    Logger::log(Logger::INFO, 'LocationApi', 'map_icons_stored sig=' . $sig . ' icons=' . count($stored['icons']) . ' skyui=' . ($markerArt === null ? 'no' : 'yes'));
    sendJsonResponse(200, $answer($stored));
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'LocationApi', 'map_icons_failed (' . $exception::class . ')');
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
