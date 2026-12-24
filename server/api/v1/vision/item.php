<?php

/**
 * Answers the game's question about one item the player looks at, carries or sees an NPC carry or wear: does the
 * server still need a description of it?
 *
 * Body: {type: "vision.item", base_rid, base_plugin, name, game_text?, picture?}. base_rid is the item's base form as
 * the game runs it and base_plugin the plugin the game says owns it; the key is decoded with the active load order
 * exactly as for the crosshair item (CrosshairDescription::baseKey). game_text is the game's own description of the
 * item, sent when it has one. picture is true when the game can draw the item. No provider is called here
 * (ItemVision::check()).
 *
 *   200  {"type":"vision.item","outcome":"known"}: the item already has a description
 *   200  {"type":"vision.item","outcome":"stored","source":"game_text"}: the game's text was kept
 *   200  {"type":"vision.item","outcome":"wanted","plugin","baseid","source"?}: send one picture of it to
 *        vision/describe (X-Chim-Vision-Mode: item) with that key, within two minutes; source "game_text" when the
 *        game's text was kept first
 *   200  {"type":"vision.item","outcome":"skipped","reason","retry_after_seconds"}: reason disabled, no_connector,
 *        hourly_cap, tried or unknown_item
 *   400  malformed body
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ItemDescription;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\VisionManager\ItemVision;
use Chim\Managers\WorldManager\CrosshairDescription;

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 32768) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $item = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
    if (!is_array($item) || ($item['type'] ?? null) !== ItemVision::TYPE || !is_string($item['base_rid'] ?? null)
        || !is_string($item['base_plugin'] ?? null) || !is_string($item['name'] ?? null)) {
        throw new InvalidArgumentException('A vision.item body needs base_rid, base_plugin and name.');
    }
    $name = trim($item['name']);
    $gameText = $item['game_text'] ?? null;
    $picture = $item['picture'] ?? false;
    if ($name === '' || mb_strlen($name) > 128 || ($gameText !== null && !is_string($gameText)) || !is_bool($picture)) {
        throw new InvalidArgumentException('The item needs a name of at most 128 characters, game_text must be text and picture true or false.');
    }
    $gameText = is_string($gameText) && preg_match('/\S/u', $gameText) === 1
        ? mb_substr(trim($gameText), 0, ItemDescription::MAX_DESCRIPTION_LENGTH)
        : null;

    Database::boot();
    $key = (new CrosshairDescription(RuntimeReferenceResolver::createDefault()))->baseKey($item);
    if ($key === null) {
        // A form made while the game runs, or one whose plugin the server's load order does not list, has no key.
        sendJsonResponse(200, ['type' => ItemVision::TYPE, 'outcome' => 'skipped', 'reason' => 'unknown_item', 'retry_after_seconds' => 86400]);
        return;
    }
    $answer = (new ItemVision())->check($key, $name, $gameText, $picture);
    if ($answer['outcome'] === 'stored' || $answer['outcome'] === 'wanted') {
        Logger::log(Logger::INFO, 'ItemVision', sprintf('item=%s|%s outcome=%s', $key['plugin'], $key['baseid'], $answer['outcome']));
    }
    sendJsonResponse(200, $answer);
} catch (JsonException|InvalidArgumentException $error) {
    sendJsonResponse(400, ['error' => $error->getMessage()]);
} catch (Throwable $error) {
    Logger::log(Logger::ERROR, 'ItemVision', 'An item check failed (' . $error::class . ': ' . $error->getMessage() . ').');
    sendJsonResponse(503, ['error' => 'Item descriptions are unavailable.']);
}
