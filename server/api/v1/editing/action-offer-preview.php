<?php

/**
 * Serves GET /api/v1/edit/action-offer-preview/{character_id}[/{request_id}].
 *
 * api/index.php routes the path here before any plugin hook. The answer
 * is local, read-only, and does not run a model, a plugin, a replay or
 * a dispatch. A body or a query is refused before the database is opened.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ActionsManager\ActionOfferPreview;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one action-offer preview. It never writes a capture.
 *
 * @param list<string> $key The path after /edit/action-offer-preview.
 */
function handleActionOfferPreview(string $method, array $key): void
{
    header('Cache-Control: no-store');
    header('Allow: GET');
    $refusal = ActionOfferPreview::refusal($_SERVER, $method, '', $_GET);
    if ($refusal !== null) {
        sendJsonResponse($refusal['status'], $refusal['body']);

        return;
    }
    RequestBody::limit(0);
    $body = RequestBody::read();
    if ($body !== '') {
        sendJsonResponse(400, ['error' => $body === false
            ? 'The request body could not be read.'
            : 'This route accepts no query and no body.']);

        return;
    }
    $path = ActionOfferPreview::path($key);
    if ($path === null) {
        sendJsonResponse(404, ['error' => 'Unknown action offer preview path.']);

        return;
    }

    try {
        Database::boot();
        $answer = ActionOfferPreview::forCharacter($path['character_id'], $path['request_id']);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'action_offer_preview_failed (' . $exception::class . ')');
        sendJsonResponse(503, ['error' => 'The action offer preview could not be read.']);

        return;
    }
    if ($answer === null) {
        sendJsonResponse(404, ['error' => 'Unknown NPC.']);

        return;
    }
    sendJsonResponse(200, $answer);
}
