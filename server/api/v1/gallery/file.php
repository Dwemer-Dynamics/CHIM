<?php

/**
 * Serves one Soulgaze gallery picture or video: GET /api/v1/gallery/file/<image_id>[?download=1].
 *
 * Gallery files are frames of the player's own game, and are served to any browser that reaches the server
 * (LocalAccess). The type is the one stored for the row, read from the bytes when the file was kept, and is never
 * sniffed. A single byte range is honoured so videos can be seeked.
 *
 *   200 / 206  the file
 *   403  {"error": "forbidden"}
 *   404  {"error": "not_found"}
 *   416  unsatisfiable range
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\SoulgazeImageDAO;
use Chim\Core\DbManager\Database;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Lib\LocalAccess;
use Chim\Managers\VisionManager\Gallery;

require_once __DIR__ . '/../../../vendor/autoload.php';

if (!LocalAccess::allows($_SERVER)) {
    sendJsonResponse(403, ['error' => 'forbidden']);
    return;
}
$imageId = rawurldecode((string) substr($route, strlen('gallery/file/')));
if (!Gallery::isId($imageId)) {
    sendJsonResponse(404, ['error' => 'not_found']);
    return;
}
Database::boot();
if (($_GET['npc_portrait'] ?? '') === '1') {
    // Resolve the display choice afresh. The underlying gallery files keep their immutable URLs.
    header('Cache-Control: no-store');
    // An Auto NPC Portrait is drawn from the headshot and shown while the NPC still shows that headshot.
    $styled = SoulgazeImageDAO::styledFor($imageId);
    if ($styled !== null && Gallery::file($styled) !== null) {
        $imageId = $styled;
    } elseif ((new ConfigManager())->get(ConfigManager::VISION_NPC_PORTRAIT_STYLE) === 'full_body') {
        $body = SoulgazeImageDAO::fullBodyFor($imageId);
        if ($body !== null && Gallery::file($body) !== null) {
            $imageId = $body;
        }
    }
    header('Location: ' . rawurlencode($imageId), true, 302);
    return;
}
$file = Gallery::file($imageId);
if ($file === null) {
    sendJsonResponse(404, ['error' => 'not_found']);
    return;
}
$size = (int) filesize($file['path']);
$start = 0;
$end = $size - 1;
$range = $_SERVER['HTTP_RANGE'] ?? null;
if (is_string($range) && preg_match('/\Abytes=(\d*)-(\d*)\z/', $range, $match) === 1 && ($match[1] !== '' || $match[2] !== '')) {
    if ($match[1] === '') {
        $start = max(0, $size - (int) $match[2]);
    } else {
        $start = (int) $match[1];
        $end = $match[2] === '' ? $end : min($end, (int) $match[2]);
    }
    if ($start > $end || $start >= $size) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        return;
    }
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}
$extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'video/mp4' => 'mp4'][$file['mime']];
header('Content-Type: ' . $file['mime']);
header('Content-Length: ' . (string) ($end - $start + 1));
header('Accept-Ranges: bytes');
// An image id is never reused for other content.
header('Cache-Control: private, max-age=604800, immutable');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: ' . (isset($_GET['download']) ? 'attachment' : 'inline') . '; filename="soulgaze-' . substr($imageId, 0, 8) . '.' . $extension . '"');
if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
    return;
}
$handle = fopen($file['path'], 'rb');
if ($handle === false) {
    return;
}
fseek($handle, $start);
$left = $end - $start + 1;
while ($left > 0 && !feof($handle)) {
    $chunk = fread($handle, min(1048576, $left));
    if ($chunk === false) {
        break;
    }
    echo $chunk;
    $left -= strlen($chunk);
}
fclose($handle);
