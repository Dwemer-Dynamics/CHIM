<?php

/**
 * Describes one JPEG for a delivered use_soulgaze action without starting dialogue.
 *
 * Included by describe.php once the body is a checked JPEG and the mode is
 * soulgaze_action. The provider runs only after that delivered queue message
 * is claimed once. Origin, the active load and the action switch are checked
 * before the call. The captured load is checked again after it. A stale answer
 * is not returned. The key-press and background paths are separate files.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\IttConnector;
use Chim\Core\Entities\System\Playthrough;
use Chim\Drivers\Itt\SceneDescription;
use Chim\Lib\DiagnosticEvents;
use Chim\Lib\Logger;
use Chim\Managers\ActionsManager\UseSoulGazeAction;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\VisionManager\Gallery;

$uuid = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
$messageId = $_SERVER['HTTP_X_CHIM_ACTION_MESSAGE_ID'] ?? null;
$sessionId = $_SERVER['HTTP_X_CHIM_SESSION_ID'] ?? null;
$chainId = $_SERVER['HTTP_X_CHIM_CHAIN_ID'] ?? null;
$playthroughId = $_SERVER['HTTP_X_CHIM_PLAYTHROUGH_ID'] ?? null;
$listener = RuntimeId::tryParse($_SERVER['HTTP_X_CHIM_LISTENER_RID'] ?? null);
if (!is_string($messageId) || preg_match('/\A[1-9][0-9]{0,17}\z/', $messageId) !== 1
    || !is_string($sessionId) || preg_match($uuid, $sessionId) !== 1
    || !is_string($chainId) || preg_match($uuid, $chainId) !== 1
    || !is_string($playthroughId) || preg_match($uuid, $playthroughId) !== 1
    || $listener === null || $listener->isPlayer()) {
    sendJsonResponse(400, ['error' => 'A delivered Soul Gaze action, listener and playthrough are required.']);
    return;
}

Database::boot();
$lockPath = __DIR__ . '/../../../cache/itt.lock';
$lock = @fopen($lockPath, 'c');
if ($lock === false && is_file($lockPath)) {
    $lock = @fopen($lockPath, 'r');
}
if ($lock === false) {
    throw new RuntimeException('Vision lock unavailable.');
}
try {
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        sendJsonResponse(429, ['error' => 'Soulgaze is busy.']);
        return;
    }
    $prepared = UseSoulGazeAction::prepareVision((int) $messageId, $playthroughId, $sessionId, $chainId, $listener->value);
    if ($prepared['ok'] !== true) {
        $error = $prepared['error'] ?? UseSoulGazeAction::ERROR_MISMATCH;
        $status = match ($error) {
            UseSoulGazeAction::ERROR_UNAUTHORIZED => 403,
            UseSoulGazeAction::ERROR_NO_CONNECTOR => 503,
            default => 409,
        };
        sendJsonResponse($status, ['error' => $error]);
        return;
    }
    $capture = Playthrough::captureWorkerControl(static fn (array $control): bool =>
        ($control['playthrough_id'] ?? null) === $playthroughId
        && Playthrough::companionCommentSessionMatches($playthroughId, $sessionId));
    if (($capture['input'] ?? null) !== true) {
        sendJsonResponse(409, ['error' => UseSoulGazeAction::ERROR_INACTIVE_SESSION]);
        return;
    }
    $connector = IttConnector::findById($prepared['connector_id']);
    if ($connector === null) {
        sendJsonResponse(503, ['error' => UseSoulGazeAction::ERROR_NO_CONNECTOR]);
        return;
    }
    try {
        $description = SceneDescription::describe($connector, $image);
    } catch (InvalidArgumentException) {
        DiagnosticEvents::failure(DiagnosticEvents::ITT_CONFIG);
        sendJsonResponse(503, ['error' => 'The selected vision connector is incomplete.']);
        return;
    } catch (RuntimeException|JsonException) {
        DiagnosticEvents::failure(DiagnosticEvents::ITT_PROVIDER);
        sendJsonResponse(502, ['error' => 'The selected vision provider could not describe the image.']);
        return;
    }
} finally {
    fclose($lock);
}

if (!UseSoulGazeAction::fresh($capture, (int) $messageId, $playthroughId, $sessionId, $chainId, $description)) {
    sendJsonResponse(409, ['error' => 'stale_load']);
    return;
}
DiagnosticEvents::recover(DiagnosticEvents::ITT_RECOVERED);
// The frame the NPC asked for goes to the Soulgaze gallery when frames are kept; a failure there never refuses the action.
Gallery::keepFrame($image, 'action', ['playthrough_id' => $playthroughId, 'description' => $description]);
sendJsonResponse(200, ['type' => 'vision.description', 'text' => $description]);
