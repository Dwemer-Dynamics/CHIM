<?php

/**
 * Queues a Phantasm picture of an item the server asked for; the item-pictures worker describes it later.
 *
 * Included by describe.php for a checked JPEG ($image) with X-Chim-Vision-Mode: item. Headers: X-Chim-Item-Plugin and
 * X-Chim-Item-Baseid, the key a "wanted" answer of vision/item gave. The item must hold that fresh claim; spending it
 * comes before the picture is queued, so one claim is queued at most once (ItemVision::queue()). No provider is called
 * here, so the answer never waits for the model. The picture stays in cache/item-pictures only until the worker
 * described it, and is never logged.
 *
 *   200  {"type":"vision.item","outcome":"queued"}
 *   200  {"type":"vision.item","outcome":"skipped","reason","retry_after_seconds"}: reason disabled or no_claim
 *   400  malformed headers
 *   503  the picture could not be queued
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ItemDescription;
use Chim\Lib\Logger;
use Chim\Managers\VisionManager\ItemVision;

$key = ItemDescription::canonicalKey($_SERVER['HTTP_X_CHIM_ITEM_PLUGIN'] ?? null, $_SERVER['HTTP_X_CHIM_ITEM_BASEID'] ?? null);

Database::boot();
try {
    $answer = (new ItemVision())->queue($key, $image);
} catch (RuntimeException $error) {
    // A full disk or a folder the web server cannot write. The claim stays spent, as for a picture that gave no text.
    Logger::log(Logger::ERROR, 'ItemVision', sprintf('item=%s|%s picture not queued (%s).', $key['plugin'], $key['baseid'], $error->getMessage()));
    sendJsonResponse(503, ['error' => 'Item pictures are unavailable.']);
    return;
}
Logger::log(Logger::INFO, 'ItemVision', sprintf('item=%s|%s picture outcome=%s%s', $key['plugin'], $key['baseid'], $answer['outcome'],
    isset($answer['reason']) ? ' reason=' . $answer['reason'] : ''));
sendJsonResponse(200, $answer);
