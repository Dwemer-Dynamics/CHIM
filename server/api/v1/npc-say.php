<?php

/**
 * Answers POST /api/v1/npc-say: one fixed line spoken in game by an NPC, for the NPC editor's Actions tab.
 *
 * Answered before the plugin host is built, so no request or response
 * filter sees it. Any browser that reaches the server may use it. The body is JSON from a page of this server
 * (SameOriginRequest, X-Chim-Request: npc-say) and names exactly character_id and text (1 to 500 characters).
 * The line is voiced with the NPC's own voice and sent as plugin.say through HostGameService, as NPC plans do;
 * a line whose voice fails goes as text only. A line the game took is written to the event log as the NPC's spoken
 * dialogue to the player, at the playthrough's newest game time, so the NPC remembers saying it.
 *
 *   200  {"state":"sent"}         the game took the line
 *   200  {"state":"not_sent"}     no game is loaded, the NPC has no actor, the rate was reached or the game did not take it
 *   400  {"error":"bad_request"}
 *   403  {"error":"forbidden"|"invalid_origin"}
 *   405  {"error":"method_not_allowed"}
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\PlayerName;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\SpeechConfirmation;
use Chim\Managers\PluginManager\Api\Core\CoreService;
use Chim\Managers\PluginManager\HostGameService;
use Chim\Managers\PluginManager\HostTtsService;
use Chim\Managers\ReferenceResolver\RuntimeId;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    return;
}

require_once __DIR__ . '/../../vendor/autoload.php';

// The plugin id the editor's lines are stored and rated under, as NPC plans use their own.
$npcSayPluginId = 'chim-npc-editor';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!LocalAccess::allows($_SERVER)) {
    sendJsonResponse(403, ['error' => 'forbidden']);
    return;
}
if ($method !== 'POST') {
    header('Allow: POST');
    sendJsonResponse(405, ['error' => 'method_not_allowed']);
    return;
}
if (!SameOriginRequest::check($_SERVER, 'npc-say')) {
    sendJsonResponse(403, ['error' => 'invalid_origin']);
    return;
}
RequestBody::limit(4096);
$body = RequestBody::read();
try {
    $values = is_string($body) && $_GET === [] ? json_decode($body, true, 2, JSON_THROW_ON_ERROR) : null;
} catch (JsonException) {
    $values = null;
}
$keys = is_array($values) ? array_keys($values) : [];
sort($keys);
if ($keys !== ['character_id', 'text'] || !is_int($values['character_id']) || $values['character_id'] < 1
    || $values['character_id'] > 2147483647 || !is_string($values['text'])
) {
    sendJsonResponse(400, ['error' => 'bad_request']);
    return;
}

try {
    $text = HostTtsService::checkedText($values['text']);
    Database::boot();
    $sent = (new HostGameService($npcSayPluginId))->say($values['character_id'], $text);
} catch (InvalidArgumentException) {
    sendJsonResponse(400, ['error' => 'bad_request']);
    return;
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'NpcSay', get_class($exception));
    $sent = false;
}
if ($sent) {
    try {
        $playthrough = (new CoreService($npcSayPluginId))->playthrough();
        if ($playthrough !== null) {
            $npc = Npc::findByCharacterId($values['character_id']);
            $context = ContextManager::createDefault();
            $event = $context->record(ContextEventInput::fromArray([
                'playthrough_id' => $playthrough['id'],
                'event_type' => ContextEventType::Dialogue->value,
                'gamets' => $playthrough['gamets'],
                'gametm' => $playthrough['gametm'],
                'characters_present' => [
                    ['character_id' => $values['character_id'], 'role' => 'speaker'],
                    ['rid' => RuntimeId::PLAYER, 'role' => 'listener'],
                ],
                'payload' => array_filter([
                    'text' => $text,
                    'speaker_name' => $npc?->getCanonicalName(),
                    'listener_name' => PlayerName::forDisplay(),
                ], static fn (mixed $value): bool => is_string($value) && trim($value) !== ''),
                'chain_id' => 'npc-say-' . bin2hex(random_bytes(8)),
            ]));
            // The game took the line and plugin.say sends no playback report, so it counts as said now.
            $context->markDialogueSpoken((int) $event->getId(), SpeechConfirmation::Assumed, 'npc_editor_say');
        }
    } catch (Throwable $exception) {
        Logger::log(Logger::WARN, 'NpcSay', 'npc_say_event_not_recorded (' . get_class($exception) . ')');
    }
}
sendJsonResponse(200, ['state' => $sent ? 'sent' : 'not_sent']);
