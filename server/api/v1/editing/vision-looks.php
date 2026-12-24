<?php

/**
 * Serves /api/v1/edit/playthrough/{playthrough_id}/looks: the stored looks Soulgaze and background vision keep.
 *
 * - GET    /edit/playthrough/{playthrough_id}/looks
 *          {"playthrough_id", "items":[{"kind":"npc"|"location","subject_id","name","description","authored",
 *          "locked","gamets","described_at","updated_at"}]}. The playthrough's NPC looks and every location look,
 *          newest change first, at most 500. Rows that only recorded an attempt are left out.
 * - PUT    /edit/playthrough/{playthrough_id}/looks/{kind}/{subject_id}
 *          {"authored": string|null, "locked": bool, "expected": updated_at|null} writes the authored text and the
 *          lock together. A blank text is stored as none. 409 changed when the row changed since "expected".
 * - DELETE /edit/playthrough/{playthrough_id}/looks/{kind}/{subject_id}
 *          forgets the described text of an unlocked row so the next frame describes it again; the authored text
 *          and the lock stay. {"changed": bool}.
 *
 * Every route needs LocalAccess (403); PUT and DELETE also need same-origin JSON with X-Chim-Request:
 * vision-looks (403 invalid_origin). No provider is
 * called and no image is read or stored; a location look is shared by every playthrough.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\Entities\System\VisionDescription;
use Chim\Lib\LocalAccess;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\VisionManager\NpcPerception;

require_once __DIR__ . '/../../../vendor/autoload.php';

const VISION_LOOKS_MARKER = 'vision-looks';

/**
 * Answers one looks request. Path, body and conflict errors are thrown as EditError for the editor's handler.
 *
 * @param list<string> $key The path after /edit/playthrough: {playthrough_id}, "looks"[, kind, subject_id].
 */
function handleVisionLooks(string $method, array $key): void
{
    header('Cache-Control: no-store');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    // A read changes nothing and another site cannot read its answer, so only writes need the marker and origin.
    if ($method !== 'GET' && !SameOriginRequest::check($_SERVER, VISION_LOOKS_MARKER)) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    $playthroughId = $key[0];
    if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $playthroughId) !== 1) {
        throw EditError::notFound('Playthrough not found.');
    }

    if (count($key) === 2) {
        requireEditMethod($method, ['GET']);
        sendJsonResponse(200, ['playthrough_id' => $playthroughId, 'items' => VisionDescription::listForPlaythrough($playthroughId)]);
        return;
    }
    if (count($key) !== 4 || !in_array($key[2], VisionDescription::KINDS, true) || preg_match('/\A[1-9][0-9]{0,9}\z/', $key[3]) !== 1) {
        throw EditError::notFound('Unknown look path.');
    }
    $kind = $key[2];
    $subjectId = (int) $key[3];
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    requireEditMethod($method, ['PUT', 'DELETE']);

    if ($method === 'DELETE') {
        sendJsonResponse(200, ['changed' => VisionDescription::forgetDescription($kind, $subjectId, $playthroughId, $now)]);
        return;
    }

    $body = readEditBody(16384);
    $authored = $body['authored'] ?? null;
    $locked = $body['locked'] ?? null;
    $expected = $body['expected'] ?? null;
    if (($authored !== null && !is_string($authored)) || !is_bool($locked) || ($expected !== null && !is_string($expected))
        || array_diff(array_keys($body), ['authored', 'locked', 'expected']) !== []) {
        throw EditError::invalid('The body must be {"authored": string|null, "locked": bool, "expected": string|null}.');
    }
    try {
        $saved = VisionDescription::editLook($kind, $subjectId, $playthroughId, $expected, $authored, $locked, $now);
    } catch (InvalidArgumentException $error) {
        throw EditError::invalid($error->getMessage());
    }
    if (!$saved) {
        throw EditError::conflict('This look changed since the page read it. Reload and try again.');
    }
    sendJsonResponse(200, ['outcome' => 'accepted']);
}

/**
 * GET /edit/playthrough/{playthrough_id}/perception: each NPC's newest point-of-view scan, newest first, with its
 * prompt lines. Read-only; LocalAccess only.
 *
 * @param list<string> $key
 */
function handleNpcPerceptionList(string $method, array $key): void
{
    header('Cache-Control: no-store');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    if (count($key) !== 2 || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $key[0]) !== 1) {
        throw EditError::notFound('Playthrough not found.');
    }
    requireEditMethod($method, ['GET']);
    sendJsonResponse(200, ['playthrough_id' => $key[0], 'enabled' => NpcPerception::enabled(),
        'items' => NpcPerception::listForPlaythrough($key[0])]);
}
