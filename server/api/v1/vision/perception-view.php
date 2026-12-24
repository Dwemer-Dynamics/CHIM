<?php

/**
 * Describes a picture of what an NPC sees and stores the text on its perception row (NpcPerception::describeView()).
 *
 * Included by describe.php for a checked JPEG ($image) with X-Chim-Vision-Mode: perception. Headers:
 * X-Chim-Playthrough-Id and X-Chim-Session-Id (UUIDs), X-Chim-Subject-Rid (the NPC), X-Chim-Gamets, and optionally
 * X-Chim-Perception-Marks: a JSON list of at most 24 {name, x, y} (x, y from 0 to 1, from the top left) naming the
 * scan's tags at their places in the picture. The text is stored and never sent back. Background vision's lock is
 * used, so a Soulgaze key press never finds vision busy because of it.
 *
 *   200  {"type":"npc.perception.view","outcome":"stored"|"disabled"|"hourly_cap"|"fresh"|"no_scan"|"unknown_npc"|"inactive"|"unseen"|"stale_load"|"no_connector"}
 *   400  malformed headers
 *   429  busy
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\IttConnector;
use Chim\Drivers\Itt\SceneDescription;
use Chim\Managers\CharacterManager\NpcVision;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\VisionManager\NpcPerception;

$uuid = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
$playthroughId = $_SERVER['HTTP_X_CHIM_PLAYTHROUGH_ID'] ?? null;
$sessionId = $_SERVER['HTTP_X_CHIM_SESSION_ID'] ?? null;
$owner = RuntimeId::tryParse($_SERVER['HTTP_X_CHIM_SUBJECT_RID'] ?? null);
$gamets = $_SERVER['HTTP_X_CHIM_GAMETS'] ?? null;
if (!is_string($playthroughId) || preg_match($uuid, $playthroughId) !== 1 || !is_string($sessionId) || preg_match($uuid, $sessionId) !== 1
    || $owner === null || $owner->isPlayer() || !is_string($gamets) || preg_match('/\A[0-9]{1,18}\z/', $gamets) !== 1) {
    throw new InvalidArgumentException('A playthrough, session, NPC and game time are required.');
}
$marks = [];
$rawMarks = $_SERVER['HTTP_X_CHIM_PERCEPTION_MARKS'] ?? '';
if (is_string($rawMarks) && $rawMarks !== '') {
    if (strlen($rawMarks) > 4096) {
        throw new InvalidArgumentException('The perception marks are too long.');
    }
    $decoded = json_decode($rawMarks, true, 4);
    if (!is_array($decoded) || !array_is_list($decoded)) {
        throw new InvalidArgumentException('The perception marks must be a JSON list.');
    }
    foreach (array_slice($decoded, 0, NpcPerception::MAX_TAGS) as $mark) {
        $name = is_array($mark) && is_string($mark['name'] ?? null) ? trim((string) preg_replace(['/[\p{Cc}\p{Cf}<>{}\[\]`]+/u', '/\s+/u'], ['', ' '], $mark['name'])) : '';
        $x = $mark['x'] ?? null;
        $y = $mark['y'] ?? null;
        if ($name !== '' && mb_check_encoding($name, 'UTF-8') && (is_int($x) || is_float($x)) && (is_int($y) || is_float($y))
            && $x >= 0 && $x <= 1 && $y >= 0 && $y <= 1) {
            $marks[] = ['name' => mb_substr($name, 0, NpcPerception::MAX_NAME_CHARS), 'x' => (float) $x, 'y' => (float) $y];
        }
    }
}

Database::boot();
$lockPath = __DIR__ . '/../../../cache/itt-background.lock';
$lock = @fopen($lockPath, 'c');
if ($lock === false && is_file($lockPath)) {
    $lock = @fopen($lockPath, 'r');
}
if ($lock === false) {
    throw new RuntimeException('Vision lock unavailable.');
}
try {
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        sendJsonResponse(429, ['error' => 'Vision is busy.']);
        return;
    }
    $noConnector = false;
    $describer = static function (string $jpeg, string $instruction, ?int $profileId) use (&$noConnector): string {
        $connectorId = NpcVision::connectorFor($profileId)['connector_id'];
        $connector = $connectorId === null ? null : IttConnector::findById($connectorId);
        if ($connector === null) {
            $noConnector = true;
            return '';
        }

        return SceneDescription::describe($connector, $jpeg, $instruction);
    };
    try {
        $answer = NpcPerception::describeView($playthroughId, $sessionId, $owner->value, (int) $gamets, $marks, $image, $describer);
    } catch (InvalidArgumentException) {
        $answer = ['type' => 'npc.perception.view', 'outcome' => 'no_connector'];
    } catch (RuntimeException|JsonException) {
        $answer = ['type' => 'npc.perception.view', 'outcome' => 'provider_failed'];
    }
    if ($noConnector) {
        $answer = ['type' => 'npc.perception.view', 'outcome' => 'no_connector'];
    }
    sendJsonResponse(200, $answer);
} finally {
    fclose($lock);
}
