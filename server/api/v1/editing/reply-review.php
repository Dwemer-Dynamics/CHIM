<?php

/**
 * Serves the reply rating and comparison routes of /api/v1/edit; included by index.php.
 *
 * All live under /edit/playthrough/{playthrough_id}/responses:
 * - GET|PUT|DELETE .../{log_id}/rating    reads, saves or removes the player's rating of one reply.
 * - GET            .../{log_id}/replays   reads a recorded request with its replays, side by side.
 * - POST           .../{log_id}/replays   sends it again to {"connector_id": N}; one provider call.
 * - POST           .../{log_id}/explanation asks a question about the recorded prompt and response; one provider call.
 * - POST /edit/llm-request-log/roleplay/{log_id}/explanation explains a row from the global request-log view.
 * - GET            .../rating-summary     counts and averages per connector, model and purpose (?days=1|7|30|90).
 * - GET|POST       .../rating-insight     reads, or writes with one provider call, a short text about the ratings.
 *
 * Every change must come from a page of this server (SameOriginRequest with
 * X-Chim-Request: reply-review), so another web site cannot spend provider
 * calls or alter ratings. Replays are never delivered to the game. See
 * managers/ReplyReview/README.md.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Editor\EditError;
use Chim\Lib\Logger;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\ReplyReview\ReplyReview;

/**
 * Answers one reply review request.
 *
 * Refusals keep their status (400, 403, 404, 405, 409). Any other failure is
 * a 500 that logs only a fixed marker and the exception class, because
 * database messages can hold the player's private notes.
 *
 * @param list<string> $key The path after /edit: playthrough, its ID, "responses", then the rest.
 */
function handleReplyReview(string $method, array $key): void
{
    header('Cache-Control: no-store');
    $path = implode('/', array_slice($key, count($key) === 4 ? 3 : 2));
    $allowed = match (count($key) . ':' . $path) {
        '3:rating-summary' => ['GET'],
        '3:rating-insight' => ['GET', 'POST'],
        '4:rating' => ['GET', 'PUT', 'DELETE'],
        '4:replays' => ['GET', 'POST'],
        '4:explanation' => ['POST'],
        default => throw EditError::notFound('Unknown response path.'),
    };
    requireEditMethod($method, $allowed);
    if ($_GET !== [] && ($method !== 'GET' || $path !== 'rating-summary')) {
        throw EditError::invalid('This route accepts no query options.');
    }
    if ($method !== 'GET' && !SameOriginRequest::check($_SERVER, ReplyReview::MARKER)) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }

    $review = new ReplyReview();
    $playthroughId = $key[0];
    $logId = $key[2];
    try {
        if ($path === 'rating-summary') {
            sendJsonResponse(200, $review->summary($playthroughId, $_GET));
        } elseif ($path === 'rating-insight') {
            $method === 'GET'
                ? sendJsonResponse(200, $review->insight($playthroughId))
                : sendJsonResponse(201, $review->writeInsight($playthroughId, readEditBody()));
        } elseif ($path === 'replays') {
            $method === 'GET'
                ? sendJsonResponse(200, $review->comparison($playthroughId, $logId))
                : sendJsonResponse(201, $review->replay($playthroughId, $logId, readEditBody()));
        } elseif ($path === 'explanation') {
            sendJsonResponse(200, $review->explain($playthroughId, $logId, readEditBody()));
        } elseif ($method === 'GET') {
            sendJsonResponse(200, $review->rating($playthroughId, $logId));
        } elseif ($method === 'PUT') {
            sendJsonResponse(200, $review->rate($playthroughId, $logId, readEditBody()));
        } else {
            sendJsonResponse(200, $review->removeRating($playthroughId, $logId));
        }
    } catch (EditError|JsonException|InvalidArgumentException $exception) {
        throw $exception;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'reply_review_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The reply review could not be completed.']);
    }
}

/**
 * Explains one log entry from Roleplay's global request-log view.
 *
 * @param string $logId The exact request-log ID from the global list.
 */
function handleGlobalReplyExplanation(string $method, string $logId): void
{
    header('Cache-Control: no-store');
    requireEditMethod($method, ['POST']);
    if ($_GET !== []) {
        throw EditError::invalid('This route accepts no query options.');
    }
    if (!SameOriginRequest::check($_SERVER, ReplyReview::MARKER)) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }

    try {
        sendJsonResponse(200, (new ReplyReview())->explainRequestLog($logId, readEditBody()));
    } catch (EditError|JsonException|InvalidArgumentException $exception) {
        throw $exception;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'reply_review_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The reply review could not be completed.']);
    }
}
