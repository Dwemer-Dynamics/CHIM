<?php

/**
 * Serves the routes chim.dll uses to report what happened to plugin work in game.
 *
 * - POST /plugins/action-result   the result of a plugin action that ran in game (CHIM_API.CompleteRequest,
 *                                    a cancelled confirmation, or the 15-second expiry). Runs the owner's
 *                                    plugin.action.completed filter, and its followUp() turn. A later
 *                                    result of the same request, within 600 seconds, is taken too.
 * - POST /plugins/override        an override the game began or ended (CHIM_API.BeginOverride, EndOverride,
 *                                    SetMouthBusy), or "clear" after a cell change. Core's speaker choice reads them.
 * - POST /plugins/actor-state     a short public fact about an actor (CHIM_API.SetActorState), or its removal
 *                                    with empty text (ClearActorState). Nearby NPCs' prompts show it (ActorStates).
 *                                    The actor may be the player (rid "00000014" or "player").
 *                                    With "all": true and no actor, the key is removed from every actor of the
 *                                    playthrough (ClearActorStateForAll).
 * - POST /plugins/turn-result     a plugin turn the game ended itself: a RequestTurn it refused before asking
 *                                    (skipped, with its event and NPC), a plugin.turn it dropped, or a line that never
 *                                    played (failed). Ends the turn once; the owner hears plugin.turn.completed.
 * - POST /plugins/route           a call of a plugin's own SKSE plugin to that plugin's route
 *                                    (ChimApiV1::callRoute), answered with the route's status and body.
 *                                    CHIM_API.CallRoute sends it from Papyrus too.
 * - POST /plugins/ask             one "content.asks" question of a plugin (CHIM_API.Ask): {plugin_id, ask,
 *                                    args}, answered like a route call with PluginAsks::answer()'s status and body.
 *                                    It waits for the model, so the game sends it outside its ordered queue.
 *
 * index.php sends these here before any plugin filter runs, so no plugin can change or fake a result.
 * Both name the load they belong to; anything for another load answers 409 {"error": "stale_session"}.
 * Errors answer {"error": code} with 400, 404, 405 or 409.
 */
declare(strict_types=1);

use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\PluginManager\ActorOverrides;
use Chim\Managers\PluginManager\ActorStates;
use Chim\Managers\PluginManager\PluginAsks;
use Chim\Core\DbManager\Dao\PluginGameDAO;
use Chim\Managers\PluginManager\Api\Payload\ActionCompletedPayload;
use Chim\Managers\PluginManager\Api\Payload\TurnCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\TurnRequestedPayload;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\PluginManager\GameBridge;

require_once __DIR__ . '/../../vendor/autoload.php';

// The largest body a report accepts, and a forwarded route call. An ask's args are at most 2 KiB.
const PLUGIN_GAME_MAX_BYTES = 4096;
const PLUGIN_ROUTE_MAX_BYTES = 65536;
// The methods a forwarded route call may use, and the longest path after /api/v1/plugin/<id>/.
const PLUGIN_ROUTE_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
const PLUGIN_ROUTE_MAX_PATH = 512;
// The longest detail a game script may answer with, in bytes.
const PLUGIN_ACTION_DETAIL_BYTES = 200;

/** @var string $route */
/** @var string $method */
try {
    if ($method !== 'POST') {
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    $limit = $route === 'plugins/route' ? PLUGIN_ROUTE_MAX_BYTES : PLUGIN_GAME_MAX_BYTES;
    RequestBody::limit($limit);
    $body = RequestBody::read();
    $report = is_string($body) && strlen($body) <= $limit ? json_decode($body, true, $route === 'plugins/route' ? 64 : 8) : null;
    if (!is_array($report) || !pluginGameUuid($report['playthrough_id'] ?? null) || !pluginGameUuid($report['session_id'] ?? null)) {
        sendJsonResponse(400, ['error' => 'bad_request']);
        return;
    }
    $session = GameBridge::session();
    if ($session === null || $session['playthrough_id'] !== $report['playthrough_id'] || $session['session_id'] !== $report['session_id']) {
        sendJsonResponse(409, ['error' => 'stale_session']);
        return;
    }

    if ($route === 'plugins/action-result') {
        $status = $report['status'] ?? null;
        $detail = $report['detail'] ?? '';
        if (!pluginGameUuid($report['request_id'] ?? null) || !in_array($status, ActionCompletedPayload::STATUSES, true)
            || !is_string($detail) || strlen($detail) > PLUGIN_ACTION_DETAIL_BYTES || !mb_check_encoding($detail, 'UTF-8')) {
            sendJsonResponse(400, ['error' => 'bad_request']);
            return;
        }
        $result = (new GameBridge())->completeAction(
            $report['request_id'], $report['playthrough_id'], $report['session_id'], $status, $detail, PluginHost::shared()
        );
        if ($result === null) {
            sendJsonResponse(409, ['error' => 'unknown_request']);
            return;
        }
        Logger::log(Logger::INFO, 'Plugins', "Action {$report['request_id']} " . ($result['first'] ? 'finished' : 'reported again') . ": {$status}.");
        sendJsonResponse(200, [
            'type' => 'plugins.action_result',
            'status' => 'recorded',
            'follow_up_request_id' => $result['follow_up'],
            'first_result' => $result['first'],
        ]);
        return;
    }

    if ($route === 'plugins/override') {
        $op = $report['op'] ?? null;
        $scope = $report['scope_id'] ?? null;
        if ($op === 'clear') {
            $ended = ActorOverrides::clear($report['session_id']);
        } elseif (!is_string($scope) || preg_match(ActorOverrides::SCOPE_PATTERN, $scope) !== 1) {
            sendJsonResponse(400, ['error' => 'bad_request']);
            return;
        } elseif ($op === 'end') {
            $ended = ActorOverrides::end($report['session_id'], $scope);
        } elseif ($op === 'begin') {
            $characterId = $report['character_id'] ?? null;
            $key = $report['key'] ?? null;
            $value = $report['value'] ?? null;
            if (!is_int($characterId) || $characterId <= 0 || !is_string($key) || !is_string($value)) {
                sendJsonResponse(400, ['error' => 'bad_request']);
                return;
            }
            try {
                ActorOverrides::begin($report['playthrough_id'], $report['session_id'], $scope, $characterId, $key, $value, 'game');
            } catch (InvalidArgumentException) {
                sendJsonResponse(400, ['error' => 'bad_override']);
                return;
            }
            $ended = 0;
        } else {
            sendJsonResponse(400, ['error' => 'bad_request']);
            return;
        }
        sendJsonResponse(200, ['type' => 'plugins.override', 'status' => 'recorded', 'ended' => $ended]);
        return;
    }

    if ($route === 'plugins/actor-state') {
        if (($report['all'] ?? false) === true) {
            // One key off every actor: only a removal, and never together with an actor.
            $key = $report['key'] ?? null;
            if (!is_string($key) || ($report['text'] ?? '') !== '' || array_key_exists('rid', $report) || array_key_exists('actor', $report)) {
                sendJsonResponse(400, ['error' => 'bad_request']);
                return;
            }
            try {
                $cleared = ActorStates::clearForAll($report['playthrough_id'], $report['session_id'], $key);
            } catch (InvalidArgumentException) {
                sendJsonResponse(400, ['error' => 'bad_actor_state']);
                return;
            }
            sendJsonResponse(200, ['type' => 'plugins.actor_state', 'status' => 'recorded', 'cleared' => $cleared]);
            return;
        }
        // The actor is a rid, as the game sends it, or {plugin, refid} as GameRpc calls name actors.
        $rid = ActorStates::ridOf($report['rid'] ?? null, $report['actor'] ?? null);
        $key = $report['key'] ?? null;
        $text = $report['text'] ?? null;
        $ttl = $report['ttl_seconds'] ?? 0;
        if ($rid === null || !is_string($key) || !is_string($text) || !is_int($ttl)) {
            sendJsonResponse(400, ['error' => 'bad_request']);
            return;
        }
        try {
            ActorStates::set($report['playthrough_id'], $report['session_id'], $rid, $key, $text, $ttl);
        } catch (InvalidArgumentException) {
            sendJsonResponse(400, ['error' => 'bad_actor_state']);
            return;
        }
        sendJsonResponse(200, ['type' => 'plugins.actor_state', 'status' => 'recorded']);
        return;
    }

    if ($route === 'plugins/turn-result') {
        $turnId = $report['turn_id'] ?? null;
        $status = $report['status'] ?? null;
        $reason = $report['reason'] ?? null;
        $event = $report['event'] ?? null;
        $speaker = $report['speaker_character_id'] ?? null;
        if (!pluginGameUuid($turnId) || !in_array($status, [TurnCompletedEvent::SKIPPED, TurnCompletedEvent::FAILED], true)
            || ($reason !== null && (!is_string($reason) || preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $reason) !== 1))
            || ($event !== null && (!is_string($event) || preg_match(TurnRequestedPayload::EVENT_PATTERN, $event, $match) !== 1))
            || ($speaker !== null && (!is_int($speaker) || $speaker <= 0))) {
            sendJsonResponse(400, ['error' => 'bad_request']);
            return;
        }
        $row = PluginGameDAO::findRequest($turnId);
        if ($row !== null) {
            // A stored turn of this load ends once; a report for another load or a turn that already ended changes nothing.
            $ended = $row['kind'] === 'turn' && $row['session_id'] === $report['session_id']
                && GameBridge::completeTurn($turnId, $status, $reason);
        } elseif ($event !== null && $speaker !== null && $status === TurnCompletedEvent::SKIPPED) {
            // A RequestTurn the game refused before asking chim has no row; it is stored as skipped, so only the owner
            // of its event type hears it, and a repeated report is ignored.
            $ended = GameBridge::skipRequestedTurn($match[1], $turnId, $report, $speaker, $event, $reason);
        } else {
            $ended = false;
        }
        Logger::log(Logger::INFO, 'Plugins', "Turn {$turnId} reported by the game: {$status}" . ($reason === null ? '' : " ({$reason})")
            . ($ended ? '.' : '; nothing to end.'));
        sendJsonResponse(200, ['type' => 'plugins.turn_result', 'status' => $ended ? 'recorded' : 'ignored']);
        return;
    }

    if ($route === 'plugins/route') {
        $pluginId = $report['plugin_id'] ?? null;
        $routeMethod = $report['method'] ?? null;
        $path = $report['path'] ?? null;
        $query = $report['query'] ?? [];
        if (!is_string($pluginId) || preg_match('/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/', $pluginId) !== 1
            || !in_array($routeMethod, PLUGIN_ROUTE_METHODS, true) || !is_string($path) || strlen($path) > PLUGIN_ROUTE_MAX_PATH
            || str_contains($path, '?') || !mb_check_encoding($path, 'UTF-8') || !is_array($query) || ($query !== [] && array_is_list($query))
            || array_filter($query, static fn (mixed $value): bool => !is_string($value)) !== []) {
            sendJsonResponse(400, ['error' => 'bad_request']);
            return;
        }
        // A JSON string is the body as written; any other value reaches the route encoded as JSON, and none as ''.
        $routeBody = $report['body'] ?? null;
        $routeBody = match (true) {
            $routeBody === null => '',
            is_string($routeBody) => $routeBody,
            default => json_encode($routeBody, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
        $answer = PluginHost::shared()->handleRoute($pluginId, $routeMethod, $path, $routeBody, $query,
            ['playthrough_id' => $report['playthrough_id'], 'session_id' => $report['session_id']]);
        if ($answer === null) {
            sendJsonResponse(404, ['error' => 'not_found']);
            return;
        }
        sendJsonResponse(200, ['type' => 'plugins.route', 'status' => $answer->status, 'body' => $answer->body]);
        return;
    }

    if ($route === 'plugins/ask') {
        $pluginId = $report['plugin_id'] ?? null;
        $ask = $report['ask'] ?? null;
        $args = $report['args'] ?? [];
        if (!is_string($pluginId) || preg_match('/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/', $pluginId) !== 1
            || !is_string($ask) || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $ask) !== 1 || !is_array($args)
            || ($args !== [] && array_is_list($args)) || count($args) > PluginAsks::MAX_ARGS
            || strlen(json_encode($args, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > PluginAsks::MAX_ARGS_BYTES) {
            sendJsonResponse(400, ['error' => 'bad_request']);
            return;
        }
        $answer = PluginHost::shared()->answerAsk($pluginId, $ask, $args);
        if ($answer === null) {
            sendJsonResponse(404, ['error' => 'not_found']);
            return;
        }
        sendJsonResponse(200, ['type' => 'plugins.ask', 'status' => $answer->status, 'body' => $answer->body]);
        return;
    }

    sendJsonResponse(404, ['error' => 'not_found']);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'Plugins', "Route {$route} failed: " . $exception::class . ': ' . $exception->getMessage());
    sendJsonResponse(500, ['error' => 'internal_error']);
}

/**
 * Tells whether a value is a lowercase UUID, as the game writes load and request ids.
 */
function pluginGameUuid(mixed $value): bool
{
    return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value) === 1;
}
