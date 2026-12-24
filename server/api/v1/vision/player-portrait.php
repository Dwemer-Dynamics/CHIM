<?php

/** Accept a Phantasm headshot for one loaded character. Never ask a provider to describe it automatically. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\DbManager\Dao\SoulgazeImageDAO;
use Chim\Managers\VisionManager\Gallery;

$id = $_SERVER['HTTP_X_CHIM_PLAYTHROUGH_ID'] ?? '';
$session = $_SERVER['HTTP_X_CHIM_SESSION_ID'] ?? '';
$signature = $_SERVER['HTTP_X_CHIM_PLAYER_SIGNATURE'] ?? '';
if (!preg_match('/\A[0-9]{1,10}(?:-[0-9]{1,10}){8}\z/', $signature) || !$session || !$id) {
    throw new InvalidArgumentException('Missing player or invalid appearance signature.');
}
Database::boot();
$active = PlaythroughDAO::findActiveSession();
if (($active['playthrough_id'] ?? null) !== $id || ($active['session_id'] ?? null) !== $session) {
    sendJsonResponse(409, ['error' => 'inactive_load']);
    return;
}
$profile = SoulgazeImageDAO::playerPortrait($id);
$picture = Gallery::store(Gallery::portraitFrame($image), 'player', [
    'playthrough_id' => $id, 'subject_name' => $profile['character_name'] ?? 'Player',
]);
try {
    $old = SoulgazeImageDAO::publishPlayerPortrait($id, $session, $picture, $signature);
} finally {
    if (!isset($old)) {
        Gallery::delete($picture, true);
    }
}
if (!$old) {
    sendJsonResponse(409, ['error' => 'inactive_load']);
    return;
}
if ($old['player_portrait_image_id']) {
    Gallery::delete($old['player_portrait_image_id'], true);
}
sendJsonResponse(200, ['type' => 'player.portrait', 'outcome' => 'stored', 'portrait_image_id' => $picture]);
