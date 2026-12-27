<?php

/** Accepts a game image or an NPC portrait pair. Only one picture can be described per request. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\IttConnector;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Drivers\Itt\SceneDescription;
use Chim\Lib\DiagnosticEvents;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ActionsManager\UseSoulGazeAction;
use Chim\Managers\CharacterManager\NpcVision;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\VisionManager\Gallery;
use Chim\Managers\VisionManager\ItemVision;

try {
    $mime = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    $mode = $_SERVER['HTTP_X_CHIM_VISION_MODE'] ?? null;
    $pair = $mime === 'application/x-chim-portrait-pair';
    if ($pair && $mode !== 'portrait' && !($mode === 'manual' && ($_SERVER['HTTP_X_CHIM_SUBJECT'] ?? '') === 'npc')) {
        throw new InvalidArgumentException('Only NPC portraits accept a pair of pictures.');
    }
    if (!$pair && $mime !== 'image/jpeg') {
        sendJsonResponse(415, ['error' => 'The image must be sent as image/jpeg.']);
        return;
    }
    $image = RequestBody::read();
    if (!is_string($image)) {
        throw new InvalidArgumentException('The image could not be read.');
    }
    $fullBody = null;
    if ($pair) {
        // Only the first JPEG is ever passed to a vision connector.
        $length = (string) ($_SERVER['HTTP_X_CHIM_HEADSHOT_BYTES'] ?? '');
        if (!ctype_digit($length) || (int) $length < 1 || (int) $length > SceneDescription::MAX_IMAGE_BYTES) {
            throw new InvalidArgumentException('A valid headshot length is required.');
        }
        $fullBody = substr($image, (int) $length);
        $image = substr($image, 0, (int) $length);
        SceneDescription::validateImage($fullBody);
    }
    SceneDescription::validateImage($image);
    if ($mode === UseSoulGazeAction::VISION_MODE) {
        require __DIR__ . '/soulgaze-action.php';
        return;
    }
    // A picture of what an NPC sees, for its perception row (NpcPerception::describeView()).
    if ($mode === 'perception') {
        require __DIR__ . '/perception-view.php';
        return;
    }
    // Headshots use dedicated storage. A player render never triggers an NPC description.
    if ($mode === 'player-portrait') {
        require __DIR__ . '/player-portrait.php';
        return;
    }
    if ($mode === 'portrait') {
        require __DIR__ . '/portrait.php';
        return;
    }
    // A Phantasm picture of an item the server asked for (item.php): described once into the item description store.
    if ($mode === ItemVision::MODE) {
        require __DIR__ . '/item-picture.php';
        return;
    }
    if ($mode !== null) {
        require __DIR__ . '/background.php';
        return;
    }
    $listener = RuntimeId::tryParse($_SERVER['HTTP_X_CHIM_LISTENER_RID'] ?? null);
    $playthrough = $_SERVER['HTTP_X_CHIM_PLAYTHROUGH_ID'] ?? '';
    if ($listener === null || $listener->isPlayer() || !is_string($playthrough) ||
        preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $playthrough) !== 1) {
        throw new InvalidArgumentException('A listener and playthrough are required.');
    }

    // The active-playthrough lock ends before contacting any provider.
    Database::boot();
    $listenerNpc = null;
    $outcome = Playthrough::withActivePlaythrough($playthrough, static function () use ($listener, &$listenerNpc): ?IttConnector {
        $resolution = RuntimeReferenceResolver::createDefault()->resolve('actor', $listener->value);
        if (!$resolution->isResolved() || !is_int($resolution->stableId)) {
            return null;
        }
        $npc = Npc::findByCharacterId($resolution->stableId);
        if ($npc === null) {
            return null;
        }
        $listenerNpc = ['id' => (int) $resolution->stableId, 'name' => $npc->getCanonicalName()];
        $id = NpcVision::connectorFor($npc->getProfileId())['connector_id'];

        return $id === null ? null : IttConnector::findById($id);
    });
    if ($outcome['outcome'] !== Playthrough::ACCEPTED) {
        sendJsonResponse(409, ['error' => 'inactive_playthrough']);
        return;
    }
    $connector = $outcome['result'];
    if ($connector === null) {
        DiagnosticEvents::failure(DiagnosticEvents::ITT_CONFIG);
        sendJsonResponse(503, ['error' => 'Soulgaze is unavailable for this listener.']);
        return;
    }
    // Never queue behind a slow provider or hold a database transaction during I/O.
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
        $description = SceneDescription::describe($connector, $image);
    } catch (InvalidArgumentException) {
        DiagnosticEvents::failure(DiagnosticEvents::ITT_CONFIG);
        sendJsonResponse(503, ['error' => 'The selected vision connector is incomplete.']);
        return;
    } catch (RuntimeException|JsonException) {
        DiagnosticEvents::failure(DiagnosticEvents::ITT_PROVIDER);
        sendJsonResponse(502, ['error' => 'The selected vision provider could not describe the image.']);
        return;
    } finally {
        fclose($lock);
    }
    DiagnosticEvents::recover(DiagnosticEvents::ITT_RECOVERED);
    // The key-press frame goes to the Soulgaze gallery when frames are kept; a failure there never refuses the scene.
    Gallery::keepFrame($image, 'scene', ['playthrough_id' => $playthrough, 'subject_kind' => 'npc', 'subject_id' => $listenerNpc['id'] ?? null,
        'subject_name' => $listenerNpc['name'] ?? null, 'description' => $description]);
    sendJsonResponse(200, ['type' => 'vision.description', 'text' => $description]);
} catch (InvalidArgumentException $error) {
    sendJsonResponse(400, ['error' => $error->getMessage()]);
} catch (Throwable $error) {
    Logger::log(Logger::ERROR, 'VisionDescribeApi', 'Vision service failure (' . $error::class . ').');
    DiagnosticEvents::failure(DiagnosticEvents::ITT_PROVIDER);
    sendJsonResponse(503, ['error' => 'Vision service unavailable.']);
}
