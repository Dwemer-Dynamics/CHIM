<?php

/**
 * Handles a background or manual frame sent to vision/describe: describes it and stores the look.
 *
 * Included by describe.php once the JPEG ($image) was checked and the request
 * carries the mode field ($mode). A background frame passes every limit of
 * BackgroundVision first; a manual frame, which the player asked for from the
 * chat window, passes only the checks of ManualVision. Refusals for malformed
 * input are raised as InvalidArgumentException and answered by describe.php.
 * The described text is stored and never sent back to the game.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\IttConnector;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\VisionDescription;
use Chim\Drivers\Itt\SceneDescription;
use Chim\Lib\Logger;
use Chim\Managers\CharacterManager\NpcVision;
use Chim\Managers\LocationManager\LocationManager;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\VisionManager\BackgroundFrame;
use Chim\Managers\VisionManager\BackgroundVision;
use Chim\Managers\VisionManager\Gallery;
use Chim\Managers\VisionManager\ManualVision;

if ($mode !== BackgroundFrame::MODE && $mode !== ManualVision::MODE) {
    throw new InvalidArgumentException('The vision mode is not known.');
}
$manual = $mode === ManualVision::MODE;
$frame = BackgroundFrame::fromFields([
    'playthrough' => $_SERVER['HTTP_X_CHIM_PLAYTHROUGH_ID'] ?? null,
    'session' => $_SERVER['HTTP_X_CHIM_SESSION_ID'] ?? null,
    'subject' => $_SERVER['HTTP_X_CHIM_SUBJECT'] ?? null,
    'subject_rid' => $_SERVER['HTTP_X_CHIM_SUBJECT_RID'] ?? null,
    'visible_rids' => $_SERVER['HTTP_X_CHIM_VISIBLE_RIDS'] ?? '',
    'gamets' => $_SERVER['HTTP_X_CHIM_GAMETS'] ?? null,
    // Absent from an older game; such a frame cannot be ordered against an equipment change.
    'frame_tm' => $_SERVER['HTTP_X_CHIM_FRAME_TM'] ?? null,
]);

Database::boot();
$vision = new BackgroundVision();
// Switched off, nothing is resolved and no lock is taken. The player's own request works without the switch.
if (!$manual && !$vision->policy()['enabled']) {
    sendJsonResponse(200, ['type' => BackgroundVision::SKIPPED, 'reason' => 'disabled', 'retry_after_seconds' => 600]);
    return;
}

// The server's own names and ids for what the game pointed at; the active-playthrough lock ends before any provider call.
$outcome = Playthrough::withActivePlaythrough($frame->playthroughId, static function () use ($frame): ?array {
    // The session the caps count by must be the load the game reported, never a value it made up for this frame.
    if (!BackgroundVision::isCurrentSession($frame)) {
        return ['stale_session' => true];
    }
    $resolver = RuntimeReferenceResolver::createDefault();
    $npcs = [];
    foreach (array_unique([...$frame->visibleRids, ...($frame->subjectKind === VisionDescription::KIND_NPC ? [$frame->subjectRid] : [])]) as $rid) {
        $resolution = $resolver->resolve('actor', $rid);
        $npc = $resolution->isResolved() && is_int($resolution->stableId) ? Npc::findByCharacterId($resolution->stableId) : null;
        if ($npc !== null) {
            $npcs[$rid] = ['id' => $resolution->stableId, 'name' => $npc->getCanonicalName(), 'profile' => $npc->getProfileId()];
        }
    }
    $names = [];
    foreach ($frame->visibleRids as $rid) {
        if (isset($npcs[$rid])) {
            $names[] = $npcs[$rid]['name'];
        }
    }
    if ($frame->subjectKind === VisionDescription::KIND_NPC) {
        // An NPC is only described from a frame the game says it is in.
        $subject = in_array($frame->subjectRid, $frame->visibleRids, true) ? ($npcs[$frame->subjectRid] ?? null) : null;
        if ($subject === null) {
            return null;
        }
        $connectorId = NpcVision::connectorFor($subject['profile'])['connector_id'];

        return ['id' => $subject['id'], 'name' => $subject['name'], 'names' => $names, 'connector' => $connectorId === null ? null : IttConnector::findById($connectorId)];
    }

    $locations = LocationManager::createDefault();
    $resolution = $locations->resolveRid($frame->subjectRid);
    $place = $resolution->isResolved() ? $locations->describe((int) $resolution->stableId) : null;
    if ($place === null) {
        return null;
    }
    // A place has no profile of its own, so the default vision connector describes it.
    $connectorId = NpcVision::connectorFor(null)['connector_id'];

    return ['id' => $place['location_id'], 'name' => $place['name'], 'names' => $names, 'connector' => $connectorId === null ? null : IttConnector::findById($connectorId)];
});
if ($outcome['outcome'] !== Playthrough::ACCEPTED) {
    sendJsonResponse(409, ['error' => 'inactive_playthrough']);
    return;
}
$subject = $outcome['result'];
if (($subject['stale_session'] ?? false) === true) {
    sendJsonResponse(409, ['error' => 'inactive_session']);
    return;
}
if ($subject === null) {
    sendJsonResponse(200, ['type' => BackgroundVision::SKIPPED, 'reason' => 'unknown_subject', 'retry_after_seconds' => 0]);
    return;
}

// One background description at a time; its own lock, so a key-press observation never finds vision busy because of it.
// A manual frame is a key-press request, so it shares the key-press lock and never runs beside Describe Scene.
$lockPath = __DIR__ . '/../../../cache/' . ($manual ? 'itt.lock' : 'itt-background.lock');
$lock = @fopen($lockPath, 'c');
if ($lock === false && is_file($lockPath)) {
    $lock = @fopen($lockPath, 'r');
}
if ($lock === false) {
    throw new RuntimeException('Vision lock unavailable.');
}
try {
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        sendJsonResponse(429, ['error' => $manual ? 'Soulgaze is busy.' : 'Background vision is busy.']);
        return;
    }
    $connector = $subject['connector'];
    $described = null;
    $describer = $connector === null ? null
        : static function (string $jpeg, string $instruction) use ($connector, &$described, $manual, $fullBody, $subject): string {
            if ($fullBody !== null) {
                // A rendered headshot describes the NPC, not the current scene or outfit.
                $instruction = NpcVision::appearanceInstruction($subject['name']) . ' If the subject is unclear, answer only UNSEEN.';
            }
            return $described = SceneDescription::describe($connector, $jpeg, $instruction, background: !$manual);
        };
    $answer = $manual
        ? (new ManualVision())->describe($frame, $subject['id'], $subject['name'], $subject['names'], $describer, $image)
        : $vision->describe($frame, $subject['id'], $subject['name'], $subject['names'], $describer, $image, $connector);
    // A stored manual capture keeps its frame in the Soulgaze gallery; an NPC capture also becomes that NPC's portrait,
    // as the original double tap did; it is kept cropped to its centred 3:4 area. Background frames are never kept.
    if ($manual && ($answer['type'] ?? null) === BackgroundVision::STORED) {
        $isNpc = $frame->subjectKind === VisionDescription::KIND_NPC;
        $meta = [
            'playthrough_id' => $frame->playthroughId, 'subject_kind' => $frame->subjectKind, 'subject_id' => (int) $subject['id'],
            'subject_name' => $subject['name'], 'location_name' => $isNpc ? null : $subject['name'],
            'gamets' => $frame->gamets, 'description' => $described,
        ];
        if (!$isNpc) {
            Gallery::keepFrame($image, 'capture', $meta);
        } else {
            try {
                // A pair contains only the rendered actor. Window captures still respect the gallery preference.
                if ($fullBody !== null || Gallery::keepsFrames()) {
                    $answer['portrait_image_id'] = Gallery::storePortrait($image, $fullBody, $meta);
                }
            } catch (Throwable $error) {
                Logger::log(Logger::WARN, 'SoulgazeGallery', 'The NPC portrait was not stored (' . $error::class . ').');
            }
        }
    }
    sendJsonResponse(200, $answer);
} finally {
    fclose($lock);
}
