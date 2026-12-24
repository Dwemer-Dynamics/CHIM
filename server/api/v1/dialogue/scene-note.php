<?php

/**
 * Reads, saves or clears the playthrough's standing scene note for the in-game chat.
 *
 * POST /api/v1/dialogue/scene-note with {"type", "playthrough_id", "session_id", "text"?}:
 *   "scene.note.read"   the note, or null;
 *   "scene.note.save"   replaces the note with "text" (one line of at most 500 bytes);
 *   "scene.note.clear"  removes the note.
 * Every answer is {"type": "scene.note", "text": string|null, "director": bool}; director says whether Director
 * Mode is on, without which NPCs do not read scene notes. The note is public scene text every answering NPC of
 * the playthrough reads until it is cleared; it is kept across saves and loads. Saving and clearing need the
 * playthrough's current load, under the same serialized dialogue lock as a Director scene note.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\DirectorSceneNote;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ConfigManager\ConfigManager;

require_once __DIR__ . '/../../../vendor/autoload.php';
header('Cache-Control: no-store');
try {
    RequestBody::limit(2048);
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 2048) {
        throw new InvalidArgumentException();
    }
    $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    $type = is_array($input) ? ($input['type'] ?? null) : null;
    if (!in_array($type, ['scene.note.read', 'scene.note.save', 'scene.note.clear'], true)) {
        throw new InvalidArgumentException();
    }
    $uuid = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    $playthrough = $input['playthrough_id'] ?? null;
    $session = $input['session_id'] ?? null;
    if (!is_string($playthrough) || !is_string($session) || preg_match($uuid, $playthrough) !== 1 || preg_match($uuid, $session) !== 1) {
        throw new InvalidArgumentException();
    }
    $text = null;
    if ($type === 'scene.note.save') {
        $text = DirectorSceneNote::normalizedText($input['text'] ?? null);
        if ($text === null) {
            throw new InvalidArgumentException();
        }
    }
    Database::boot();
    if ($type !== 'scene.note.read') {
        $admission = Playthrough::withActivePlaythrough($playthrough, static function () use ($playthrough, $session, $text): bool {
            if (!Playthrough::companionCommentSessionMatches($playthrough, $session)) {
                return false;
            }
            DirectorSceneNote::setStanding($playthrough, $text);

            return true;
        }, serializeDialogue: true);
        if (($admission['result'] ?? false) !== true) {
            throw new DomainException();
        }
    }
    sendJsonResponse(200, ['type' => 'scene.note', 'text' => DirectorSceneNote::standing($playthrough),
        'director' => true]);
} catch (InvalidArgumentException | JsonException) {
    sendJsonResponse(400, ['error' => 'Invalid scene note request.']);
} catch (DomainException) {
    sendJsonResponse(409, ['error' => 'The loaded game is no longer active.']);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'SceneNoteApi', 'The scene note failed (' . $exception::class . ')');
    sendJsonResponse(503, ['error' => 'Scene notes are unavailable.']);
}
