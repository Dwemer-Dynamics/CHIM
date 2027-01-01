<?php

/**
 * Dispatches version one API requests to plugin routes and core routes.
 *
 * Some private routes (MCP, Prompts Manager, location editor, private NPC thoughts,
 * and the local game reads, including the one-NPC position refresh) are answered
 * before the plugin host is built. After request preflight: plugin routes under plugin/<id>/, then the
 * core route from routes.php. No plugin sees or changes another route's body or answer.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Drivers\Itt\SceneDescription;
use Chim\Drivers\Stt\SpeechWav;
use Chim\Lib\RequestBody;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PromptManager\PromptTemplateEndpoint;
use Chim\Managers\CharacterManager\PlayerGhostwrite;
use Chim\Managers\TtsStudio\TtsStudio;
use Chim\Managers\BglManager\BglMapTiles;
use Chim\Managers\BglManager\BglRoutes;
use Chim\Managers\DecisionManager\SpeechTarget;
use Chim\Managers\PluginManager\Api\Core\PlayerReader;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\CharacterManager\VoicePreview;
use Chim\Managers\CharacterManager\InventoryObservation;
use Chim\Managers\CharacterManager\EffectObservation;
use Chim\Managers\CharacterManager\FactionObservation;
use Chim\Managers\WorldManager\NearbyItemObservation;
use Chim\Managers\ContextManager\CombatBarkDialogue;
use Chim\Managers\ContextManager\NpcGreetingDialogue;
use Chim\Managers\ContextManager\DialogueRechatChoice;
use Chim\Managers\ContextManager\JournalObservation;
use Chim\Managers\ContextManager\NearbyActorFactions;
use Chim\Managers\ContextManager\NearbyEquippedItems;
use Chim\Managers\ContextManager\NearbyPublicProfiles;
use Chim\Managers\ContextManager\SceneObservation;
use Chim\Managers\ContextManager\DialogueTargetEquipment;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\NpcHistoryEvent;
use Chim\Managers\ContextManager\QuestObjectiveIngress;
use Chim\Managers\Diary\WaitIngress;
use Chim\Managers\QuestEngine\QuestDialogueOrigin;
use Chim\Managers\ActionsManager\ActionDefinitions;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\InteractManager\InteractRuns;
use Chim\Managers\InteractManager\InteractPlanner;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\CheckInventoryDetail;
use Chim\Managers\ActionsManager\InspectAction;
use Chim\Managers\ActionsManager\TakeHeldItemAction;
use Chim\Managers\ActionsManager\ToastAction;
use Chim\Managers\ActionsManager\RechatActions;
use Chim\Managers\VisionManager\NpcPerception;
use Chim\Managers\ActionsManager\EquipGearAction;
use Chim\Managers\ActionsManager\RemoveGearAction;
use Chim\Managers\ActionsManager\ForgiveCrimeAction;
use Chim\Managers\ActionsManager\AddBountyAction;
use Chim\Managers\ActionsManager\BountyFollowUp;
use Chim\Managers\ActionsManager\PayBountyAction;
use Chim\Managers\ActionsManager\ArrestPlayerAction;
use Chim\Managers\ActionsManager\ConsumeAction;
use Chim\Managers\ActionsManager\GiveGoldToAction;
use Chim\Managers\ActionsManager\GoThroughAction;
use Chim\Managers\ActionsManager\GiveItemToAction;
use Chim\Managers\ActionsManager\CombatAction;
use Chim\Managers\ActionsManager\VampireFeedAction;
use Chim\Managers\ActionsManager\CombatDecision;
use Chim\Managers\ActionsManager\FollowActorAction;
use Chim\Managers\ActionsManager\MoveToAction;
use Chim\Managers\ActionsManager\PickUpItemAction;
use Chim\Managers\ActionsManager\SetPaceAction;
use Chim\Managers\ActionsManager\TravelToAction;
use Chim\Managers\ActionsManager\CastKnownSpellAction;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\ConfirmedTrading;
use Chim\Managers\ActionsManager\TakeGoldFromPlayerAction;
use Chim\Managers\ActionsManager\RentRoomAction;
use Chim\Managers\ActionsManager\HireCarriageAction;
use Chim\Managers\ActionsManager\HireFerryAction;
use Chim\Managers\ActionsManager\MakeFollowerAction;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\CharacterManager\GuardBountyObservation;
use Chim\Managers\CharacterManager\SpellObservation;
use Chim\Managers\CharacterManager\SkillObservation;
use Chim\Managers\CharacterManager\ActorPowerObservation;
use Chim\Managers\CharacterManager\ActorVoiceState;

require_once __DIR__ . '/../vendor/autoload.php';

// An exception no endpoint caught is logged once (and a lost database is journaled) instead of a raw PHP fatal.
\Chim\Lib\UncaughtErrors::register('Api');

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$requestPath = is_string($requestPath) ? $requestPath : '/';
$apiPathPosition = strpos($requestPath, '/api/v1');
$route = $apiPathPosition === false
    ? ''
    : substr($requestPath, $apiPathPosition + strlen('/api/v1'));
$route = trim($route, '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$query = array_filter($_GET, 'is_string');
$privateSpeechTarget = $route === 'speech/target';
if ($privateSpeechTarget) {
    if ($method !== 'POST') {
        header('Allow: POST');
        sendJsonResponse(405, ['error' => 'Method not allowed']);
        return;
    }
    if (strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
        sendJsonResponse(415, ['error' => 'Voice targeting requires JSON.']);
        return;
    }
    RequestBody::limit(SpeechTarget::MAX_BODY_BYTES);
}
// The access hook may refuse a Director request, scene note, or scene plan without seeing or changing its text.
$privateDirector = in_array($route, ['dialogue/director', 'dialogue/director-note', 'dialogue/director-scene', 'dialogue/director-scene/line'], true) && $method === 'POST';
$privateActionReceipt = $route === 'dialogue/action-receipt' && $method === 'POST';
if ($privateActionReceipt) {
    RequestBody::limit(ActionReceipt::MAX_BODY_BYTES);
}
$privateInteract = (in_array($route, ['interact/compositions', 'interact/config'], true) && $method === 'GET')
    || (in_array($route, ['interact/runs', 'interact/receipt', 'interact/plan'], true) && $method === 'POST');
if ($privateInteract && $method === 'POST') {
    // The free-text plan carries the player's words and a scene snapshot, so it has its own larger bound.
    RequestBody::limit($route === 'interact/plan' ? InteractPlanner::MAX_BODY_BYTES : InteractRuns::MAX_BODY_BYTES);
}
if ($privateDirector) {
    RequestBody::limit(match ($route) {
        'dialogue/director' => 4096,
        'dialogue/director-scene' => 8192,
        'dialogue/director-scene/line' => 2048,
        default => 2048,
    });
}
// The distro assistant's push-to-talk shares the narrator transcription: private, never counted as open mic.
$privateNarrator = in_array($route, ['narrator/checkpoint', 'narrator/transcribe', 'assistant/transcribe'], true);

// TTS Studio refuses a request before any plugin sees it, and bounds the
// body of its uploads the same way; the route checks again (TtsStudio).
if ($route === 'tts/studio' || str_starts_with($route, 'tts/studio/')) {
    $studioRefusal = TtsStudio::refusal($_SERVER, $method);
    $studioMaxBytes = TtsStudio::maxBodyBytes($route, $method);
    $declaredLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
    $studioRefusal ??= match (true) {
        $studioMaxBytes === null => null,
        !ctype_digit($declaredLength) => 'length_required',
        (int) $declaredLength > $studioMaxBytes => 'too_large',
        default => null,
    };
    if ($studioRefusal !== null) {
        [$status, $error] = TtsStudio::ERRORS[$studioRefusal];
        sendJsonResponse($status, ['error' => $error, 'code' => $studioRefusal]);
        return;
    }
    if ($studioMaxBytes !== null) {
        RequestBody::limit($studioMaxBytes);
    }
}

// A speech recording is large binary data, so its size is settled before any
// plugin reads the body: a missing Content-Length or one larger than a
// recording may be is refused, and every later read of the body is bounded.
if (in_array($route, ['speech/transcribe', 'vision/describe', 'narrator/transcribe', 'assistant/transcribe'], true) && $method === 'POST') {
    $bodyLimit = $route === 'vision/describe' ? SceneDescription::MAX_IMAGE_BYTES : SpeechWav::MAX_BYTES;
    if ($route === 'vision/describe' && ($_SERVER['CONTENT_TYPE'] ?? '') === 'application/x-chim-portrait-pair') {
        // Each half still has to pass the ordinary JPEG size and dimension checks.
        $bodyLimit = 2 * SceneDescription::MAX_IMAGE_BYTES;
    }
    $declaredLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
    if (!ctype_digit($declaredLength)) {
        sendJsonResponse(411, ['error' => 'Content-Length is required.']);
        return;
    }
    if ((int) $declaredLength > $bodyLimit) {
        sendJsonResponse(413, ['error' => $route === 'vision/describe' ? 'The image is too large.' : 'The recording is too long.']);
        return;
    }
    RequestBody::limit($bodyLimit);
}

// A map tile upload carries pictures (up to BglMapTiles::UPLOAD_MAX_BYTES), so every read of its body is bounded
// before any plugin reads it; the route checks the size again.
if ($route === 'bgl/map-tiles' && $method === 'POST') {
    RequestBody::limit(BglMapTiles::UPLOAD_MAX_BYTES);
}

// The navmesh graph upload is about 1 MB; its body is bounded the same way before any plugin reads it.
if ($route === 'bgl/nav-graph' && $method === 'POST') {
    RequestBody::limit(BglRoutes::MAX_BODY_BYTES);
}

// The voice preview refuses a request the same way before any plugin sees
// it (VoicePreview::refusal()), and bounds a preview line's small body; the
// route checks again, and checks the size of a replaced body.
if ($route === 'tts/voice-preview') {
    $declaredLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
    $code = VoicePreview::refusal($_SERVER, $method) ?? match (true) {
        $method !== 'POST' => null,
        !ctype_digit($declaredLength) => 'length_required',
        (int) $declaredLength > VoicePreview::MAX_BODY_BYTES => 'too_large',
        default => null,
    };
    if ($code !== null) {
        [$status, $error] = VoicePreview::ERRORS[$code];
        sendJsonResponse($status, ['error' => $error, 'code' => $code]);
        return;
    }
    if ($method === 'POST') {
        RequestBody::limit(VoicePreview::MAX_BODY_BYTES);
    }
}

// Narrator samples bypass plugin request and response filters.
if ($route === 'tts/narrator-preview') {
    require __DIR__ . '/v1/tts/narrator-preview.php';
    return;
}

// Installing plugins from the game mod runs before any plugin filter, so a plugin cannot change its own install.
if ($route === 'plugins/sync' || $route === 'plugins/sync/problem' || str_starts_with($route, 'plugins/upload/')) {
    require __DIR__ . '/v1/plugins-sync.php';
    return;
}
// Automatic Data/CHIM/ CSV and JSON imports from the game run before plugin filters too.
if ($route === 'imports/sync' || $route === 'imports/upload') {
    require __DIR__ . '/v1/imports-sync.php';
    return;
}
// The game's reports of plugin actions, overrides and actor state, comment results and the routes an
// plugin's own plugin calls through CHIM run before any plugin filter too, so none can fake one.
if (in_array($route, ['plugins/action-result', 'plugins/override', 'plugins/actor-state', 'plugins/turn-result', 'plugins/route', 'plugins/ask'], true)) {
    require __DIR__ . '/v1/plugins-game.php';
    return;
}

// The connector test owns its validation and runs before plugin request/response filters.
if ($route === 'music/songs') {
    require __DIR__ . '/v1/music/songs.php';
    return;
}
// The chat's Perform mode, answered before the plugin host like the assistant: no plugin sees the topic or the song.
if ($route === 'music/perform') {
    require __DIR__ . '/v1/music/perform.php';
    return;
}
if ($route === 'music/connector-test') {
    require __DIR__ . '/v1/music/connector-test.php';
    return;
}
if ($route === 'tts/connector-test') {
    require __DIR__ . '/v1/tts/connector-test.php';
    return;
}

// Requested NPC diaries are answered before the plugin host is built too:
// no plugin sees the source lines, an entry or the answer, and the leaf
// runs its own origin and body checks (RequestedDiaries).
if ($route === 'diary' || str_starts_with($route, 'diary/')) {
    require __DIR__ . '/v1/diary/index.php';
    return;
}
if (str_starts_with($route, 'narrator-diary/')) {
    require __DIR__ . '/v1/diary/narrator.php';
    return;
}
// The Player diary is answered here for the same reasons, by its own leaf (PlayerDiaries).
if ($route === 'player-diary' || str_starts_with($route, 'player-diary/')) {
    require __DIR__ . '/v1/diary/player.php';
    return;
}

// The MCP endpoint is answered before the plugin host is built: no request
// or response filter ever sees an agent's calls or the playthrough data they
// return. The script refuses a switched-off endpoint and unwanted callers
// before it reads the body, and bounds that read (McpAccess).
if ($route === 'mcp') {
    require __DIR__ . '/v1/mcp.php';
    return;
}

// The global connector test is answered before the plugin host is built:
// no plugin sees the chosen route or a provider's outcome. The script runs
// its own access, origin and body checks (GlobalConnectorTest).
if ($route === 'connectors/test') {
    require __DIR__ . '/v1/connectors/test.php';
    return;
}

// The distro assistant is answered before the plugin host is built too: no plugin sees a
// question, an answer, a tool result or a proposal. The web routes run their own LocalAccess,
// same-origin and body checks; the plugin routes check the active playthrough and load session.
if (in_array($route, ['assistant/game', 'assistant/audio', 'assistant/cancel'], true)) {
    require __DIR__ . '/v1/assistant/game.php';
    return;
}
// DwemerDistro Core's tool callbacks for the distro assistant; Core's bearer token is checked there.
if ($route === 'assistant/tool') {
    require __DIR__ . '/v1/assistant/tool.php';
    return;
}
if (preg_match('~^assistant/(status|settings|conversations|turns|proposals|audit)(/|$)~', $route) === 1) {
    require __DIR__ . '/v1/assistant/web.php';
    return;
}

// The Prompts Manager endpoint is answered here too, so no plugin can
// replace a write body or see a saved addition; dispatch() bounds its own
// body read (PromptTemplateEndpoint).
if ($route === 'prompt-templates' || str_starts_with($route, 'prompt-templates/')) {
    PromptTemplateEndpoint::dispatch($_SERVER, $method, $route);
    return;
}

// The location editor is answered here as well, ahead of the generic edit
// route: no plugin sees a place name or replaces a change, and the leaf
// runs its own access, origin and body checks (LocationEditor).
if ($route === 'edit/locations' || str_starts_with($route, 'edit/locations/')) {
    $locationKey = $route === 'edit/locations'
        ? []
        : array_map('rawurldecode', explode('/', substr($route, strlen('edit/locations/'))));
    require __DIR__ . '/v1/editing/locations.php';
    handleLocationEdit($method, $locationKey);
    return;
}

// The faction catalog is answered here too: no plugin sees or replaces which
// memberships a prompt may name, and the leaf runs its own access checks.
if ($route === 'edit/factions' || str_starts_with($route, 'edit/factions/')) {
    $factionKey = $route === 'edit/factions'
        ? []
        : array_map('rawurldecode', explode('/', substr($route, strlen('edit/factions/'))));
    require __DIR__ . '/v1/editing/factions.php';
    handleFactionEdit($method, $factionKey);
    return;
}

// The private thought behind one recorded event is answered here as well, ahead
// of the generic edit route: no plugin, edit entity or MCP tool sees it, and
// the leaf runs its own access checks. An alias of the path (empty, dot or
// encoded segments, other case, a trailing slash) also lands here, to be refused.
// Only a route that names "thought" once decoded is split; other routes pay one decode and search.
$thoughtSegments = stripos(rawurldecode($route), 'thought') === false ? [] : array_values(array_filter(
    array_map(static fn (string $segment): string => strtolower(rawurldecode($segment)), explode('/', $route)),
    static fn (string $segment): bool => $segment !== '' && $segment !== '.'
));
if (count($thoughtSegments) === 4 && $thoughtSegments[0] === 'edit' && $thoughtSegments[1] === 'context-event'
    && $thoughtSegments[3] === 'private-thought'
) {
    $exactThought = preg_match('#^edit/context-event/([^/]+)/private-thought$#D', $route, $thoughtMatch) === 1
        && str_ends_with($requestPath, '/api/v1/' . $route);
    require __DIR__ . '/v1/editing/private-thought.php';
    handlePrivateThoughtRead($method, $exactThought ? $thoughtMatch[1] : null);
    return;
}
if (count($thoughtSegments) === 3 && $thoughtSegments[0] === 'edit' && $thoughtSegments[1] === 'context-event'
    && $thoughtSegments[2] === 'private-thoughts'
) {
    $exactThoughtBatch = $route === 'edit/context-event/private-thoughts'
        && str_ends_with($requestPath, '/api/v1/' . $route);
    require __DIR__ . '/v1/editing/private-thought.php';
    handlePrivateThoughtBatchRead($method, $exactThoughtBatch);
    return;
}

// The NPC schedule editor is answered here too, with its own access, origin
// and body checks (ScheduleEditor); no plugin sees or replaces a schedule.
if ($route === 'edit/npc-schedules' || str_starts_with($route, 'edit/npc-schedules/')) {
    require __DIR__ . '/v1/editing/npc-schedules.php';
    handleNpcScheduleEdit($method, array_map('rawurldecode', explode('/', (string) substr($route, strlen('edit/npc-schedules/')))));
    return;
}

// Offline narrator edits are answered here too, ahead of the plugin host and
// the generic edit route. The leaf checks local access, origin and the body.
if ($route === 'edit/narrators') {
    require __DIR__ . '/v1/editing/narrators.php';
    handleNarratorEdit($method);
    return;
}

// The live Skyrim quest list is answered here too: no plugin sees the
// player's tracked quests, and the leaf runs its own access checks.
if ($route === 'quests/active') {
    require __DIR__ . '/v1/quests/active.php';
    return;
}

// The live player summary is answered here too, on the same early path as the
// quest list: no plugin sees the player's inventory, condition or skills,
// and the leaf runs its own local-browser checks.
if ($route === 'player-summary') {
    require __DIR__ . '/v1/player-summary.php';
    return;
}

// Update Location asks the running game for one roster NPC. It is answered here
// with the other local game reads, so no plugin sees the actor, the sample
// or the answer. Only this exact path is taken. The leaf keeps Allow: POST on
// 405 and checks the query and body size before it reads the body.
if ($route === 'bgl/position-refresh') {
    require __DIR__ . '/v1/bgl/position-refresh.php';
    return;
}

// One NPC's live measurements are answered here too. No plugin sees the
// reading, and the leaf refuses a remote login, another site, and any actor
// reference the browser tries to name.
if ($route === 'npc-info') {
    require __DIR__ . '/v1/npc-info.php';
    return;
}

// Visit, Teleport and Return for one NPC, done by the game. Like npc-info, no
// plugin sees it and the browser names only the load, the character and the move.
if ($route === 'npc-travel') {
    require __DIR__ . '/v1/npc-travel.php';
    return;
}

// One fixed line an NPC speaks in game, from the same Actions tab.
if ($route === 'npc-say') {
    require __DIR__ . '/v1/npc-say.php';
    return;
}

// Journal stats are the player's own record. The leaf is answered here so no
// plugin sees a report or a stored snapshot, and a save or load cannot
// pass a stale session through the active-playthrough lock.
if ($route === 'skyrim/stats') {
    require __DIR__ . '/v1/skyrim/stats.php';
    handleSkyrimStats($method);
    return;
}

// The in-game Chat and History pages remove public lines of the current load.
// The leaf is answered here so no plugin sees or replaces the request, and
// a save or load cannot pass a stale session through the active-playthrough lock.
if ($route === 'context/history/delete') {
    require __DIR__ . '/v1/context/history-delete.php';
    handleContextHistoryDelete($method);
    return;
}

// The Context settings page previews an NPC's prompt with its unsaved drafts. The
// leaf is answered here so no plugin sees the drafts or the prompt; it writes nothing.
if ($route === 'context/prompt-preview') {
    require __DIR__ . '/v1/context/prompt-preview.php';
    handleContextPromptPreview($method);
    return;
}

// The game's Background Life dashboard enrols its targeted NPC and sets that
// NPC's rules. Answered here like journal stats: no plugin sees or changes
// the request, and only the active playthrough's current load may write.
if ($route === 'bgl/npc-rules') {
    require __DIR__ . '/v1/bgl/npc-rules.php';
    handleBglNpcRules($method);
    return;
}

// The game's Background Life page reads the roster of its current load. Answered
// here like the rules write: no plugin sees the roster, any browser may
// read it, and a save or load during the read refuses the answer.
if ($route === 'bgl/game-roster') {
    require __DIR__ . '/v1/bgl/game-roster.php';
    handleBglGameRoster($method);
    return;
}

// The same page queues a Run now and reads one NPC's History. Answered here like
// the roster read: no plugin sees them, any browser may call them, and
// the load is checked under the active-playthrough lock or before and after the read.
if ($route === 'bgl/game-run') {
    require __DIR__ . '/v1/bgl/game-run.php';
    handleBglGameRun($method);
    return;
}
if ($route === 'bgl/game-journal') {
    require __DIR__ . '/v1/bgl/game-journal.php';
    handleBglGameJournal($method);
    return;
}

// Quest drafts and activation are private administration operations.
if ($route === 'edit/quest-authoring' || str_starts_with($route, 'edit/quest-authoring/')) {
    require __DIR__ . '/v1/editing/quest-authoring.php';
    handleQuestAuthoring($method, substr($route, strlen('edit/quest-authoring/')));
    return;
}

// The game's stop of activated AI quests is answered here as well, like the
// stats report: no plugin sees the request, and a save or load cannot pass
// a stale session through the active-playthrough lock.
if ($route === 'quests/ai-stop') {
    require __DIR__ . '/v1/quests/ai-stop.php';
    handleAiQuestStop($method);
    return;
}

// The game's vanilla quest decision is answered the same way: no plugin
// sees the request, and the playthrough and load session are checked before
// and when the decision is stored.
if ($route === 'quests/vanilla-decide') {
    require __DIR__ . '/v1/quests/vanilla-decide.php';
    handleVanillaQuestDecide($method);
    return;
}
if ($route === 'quests/vanilla-ran') {
    require __DIR__ . '/v1/quests/vanilla-ran.php';
    handleVanillaQuestRan($method);
    return;
}

// The game's quest progress watch and reports are answered the same way: no
// plugin sees them, and a report is stored only for the active playthrough
// and its current load session.
if ($route === 'quests/watch') {
    require __DIR__ . '/v1/quests/watch.php';
    handleQuestWatch($method);
    return;
}
if ($route === 'quests/progress') {
    require __DIR__ . '/v1/quests/progress.php';
    handleQuestProgress($method);
    return;
}

// Server-stored NPC runtime copies are answered here, ahead of the generic editor.
// No plugin sees the stored payload, and there is no export or delete route.
// The leaf checks machine-local access and same-origin JSON on every method.
if ($route === 'edit/playthrough-copies' || str_starts_with($route, 'edit/playthrough-copies/')) {
    $playthroughCopyKey = $route === 'edit/playthrough-copies'
        ? []
        : array_map('rawurldecode', explode('/', substr($route, strlen('edit/playthrough-copies/'))));
    require __DIR__ . '/v1/editing/playthrough-copies.php';
    handlePlaythroughCopyEdit($method, $playthroughCopyKey);
    return;
}

// Database backups: manifests listed and manual backups made here, ahead of the generic editor.
// The leaf checks machine-local access and same-origin JSON on every method.
if ($route === 'edit/database-backups' || str_starts_with($route, 'edit/database-backups/')) {
    $databaseBackupKey = $route === 'edit/database-backups'
        ? []
        : array_map('rawurldecode', explode('/', substr($route, strlen('edit/database-backups/'))));
    require __DIR__ . '/v1/editing/database-backups.php';
    handleDatabaseBackupEdit($method, $databaseBackupKey);
    return;
}

// Rollbacks kept as timeline branches: listed and answered here, ahead of the generic editor.
// The leaf checks machine-local access and same-origin JSON on every method.
if ($route === 'edit/timelines' || str_starts_with($route, 'edit/timelines/')) {
    $timelineKey = $route === 'edit/timelines'
        ? []
        : array_map('rawurldecode', explode('/', substr($route, strlen('edit/timelines/'))));
    require __DIR__ . '/v1/editing/timelines.php';
    handleTimelineEdit($method, $timelineKey);
    return;
}

// Deleting an inactive save (playthrough) after a safety backup, ahead of the generic editor, where playthrough is
// read-only. The leaf checks machine-local access and same-origin JSON on every method.
if ($route === 'edit/save-delete' || str_starts_with($route, 'edit/save-delete/')) {
    $saveDeleteKey = $route === 'edit/save-delete'
        ? []
        : array_map('rawurldecode', explode('/', substr($route, strlen('edit/save-delete/'))));
    require __DIR__ . '/v1/editing/save-delete.php';
    handleSaveDeleteEdit($method, $saveDeleteKey);
    return;
}

// The player's own name for a save, ahead of the generic editor, where playthrough is read-only.
// The leaf checks machine-local access and same-origin JSON on every method.
if ($route === 'edit/save-name' || str_starts_with($route, 'edit/save-name/')) {
    $saveNameKey = $route === 'edit/save-name'
        ? []
        : array_map('rawurldecode', explode('/', substr($route, strlen('edit/save-name/'))));
    require __DIR__ . '/v1/editing/save-name.php';
    handleSaveNameEdit($method, $saveNameKey);
    return;
}

// Deleting events, Undo and the edit audit (ContextEventRemoval), ahead of the generic editor, where
// context-event is read-only. The leaf checks machine-local access and same-origin JSON on every method.
if (str_starts_with($route, 'edit/event-edits/')) {
    $eventEditKey = array_map('rawurldecode', explode('/', substr($route, strlen('edit/event-edits/'))));
    require __DIR__ . '/v1/editing/event-edits.php';
    handleEventEdit($method, $eventEditKey);
    return;
}

// Memories page edits (MemoryEditor): edit, forget, restore, clear an NPC, forget all, Undo and history, ahead of
// the generic editor, where memory is read-only. The leaf checks machine-local access and same-origin JSON.
if (str_starts_with($route, 'edit/memory-edits/')) {
    $memoryEditKey = array_map('rawurldecode', explode('/', substr($route, strlen('edit/memory-edits/'))));
    require __DIR__ . '/v1/editing/memory-edits.php';
    handleMemoryEdit($method, $memoryEditKey);
    return;
}

// NPC persistent tasks are answered here too: no plugin sees an author's
// task or replaces a change, and the leaf runs its own access, origin and body checks.
if ($route === 'edit/npc-tasks' || str_starts_with($route, 'edit/npc-tasks/')) {
    require __DIR__ . '/v1/editing/npc-tasks.php';
    handleNpcTaskEdit($method, $route === 'edit/npc-tasks' ? '' : substr($route, strlen('edit/npc-tasks/')));
    return;
}

// The audit route enforces its own local or authenticated read access.
if ($route === 'edit/oghma-audit') {
    require __DIR__ . '/v1/editing/oghma-audit.php';
    return;
}

// Dynamic Oghma appends and quest milestones: local reads, and same-page suppress or restore. No plugin sees them.
if ($route === 'edit/oghma-updates' || str_starts_with($route, 'edit/oghma-updates/')) {
    require __DIR__ . '/v1/editing/oghma-updates.php';
    handleOghmaUpdatesEdit($method, $route === 'edit/oghma-updates' ? '' : substr($route, strlen('edit/oghma-updates/')));
    return;
}

// Action metadata is answered here too: no plugin sees or replaces an override.
// The leaf runs its own access, origin and body checks, and only then publishes
// declarations from the accepted registry. It does not run dialogue hooks to find them.
if ($route === 'edit/action-metadata' || str_starts_with($route, 'edit/action-metadata/')) {
    require __DIR__ . '/v1/editing/action-metadata.php';
    $actionMetadataKey = $route === 'edit/action-metadata'
        ? []
        : array_map('rawurldecode', explode('/', substr($route, strlen('edit/action-metadata/'))));
    handleActionMetadataEdit($method, $actionMetadataKey);
    return;
}

// Action offer policies (per-NPC, faction and role eligibility, cooldowns) are answered here too.
// They share core_action_custom rows with the overrides above. The leaf runs its own checks.
if ($route === 'edit/action-policy' || str_starts_with($route, 'edit/action-policy/')) {
    require __DIR__ . '/v1/editing/action-policy.php';
    $actionPolicyKey = $route === 'edit/action-policy'
        ? []
        : array_map('rawurldecode', explode('/', substr($route, strlen('edit/action-policy/'))));
    handleActionPolicyEdit($method, $actionPolicyKey);
    return;
}

// Stock Interact recipes are answered here too. No plugin sees or replaces an
// override, and this route does not write a run that was already admitted.
// The leaf runs its own access, origin and body checks. The id is one segment.
if ($route === 'edit/interact-compositions' || str_starts_with($route, 'edit/interact-compositions/')) {
    require __DIR__ . '/v1/editing/interact-compositions.php';
    $interactCompositionKey = $route === 'edit/interact-compositions'
        ? []
        : array_map('rawurldecode', explode('/', substr($route, strlen('edit/interact-compositions/'))));
    handleInteractCompositionEdit($method, $interactCompositionKey);
    return;
}

// The selected-NPC offer preview is answered here too. It does not run a model,
// a plugin, a replay or a dispatch, and a read does not write a capture.
if ($route === 'edit/action-offer-preview' || str_starts_with($route, 'edit/action-offer-preview/')) {
    require __DIR__ . '/v1/editing/action-offer-preview.php';
    $actionOfferPreviewKey = $route === 'edit/action-offer-preview'
        ? []
        : array_map('rawurldecode', explode('/', substr($route, strlen('edit/action-offer-preview/'))));
    handleActionOfferPreview($method, $actionOfferPreviewKey);
    return;
}

// Recent events for one saved NPC, and notes addressed to named NPCs, are
// answered here, ahead of the generic npc-history snapshot entity. Only a
// lowercase playthrough UUID takes this leaf; a numeric first segment remains
// a snapshot key. No plugin sees a line or a note. The events tail is
// exact: {owner}/events or {owner}/events/{event_id}.
if (preg_match(
    '#^edit/npc-history/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(/.*)?$#D',
    $route,
    $npcHistoryMatch
) === 1) {
    $npcHistoryTail = isset($npcHistoryMatch[2]) ? substr($npcHistoryMatch[2], 1) : null;
    $npcHistoryExactPath = str_ends_with($requestPath, '/api/v1/' . $route);
    $npcHistoryEvent = is_string($npcHistoryTail) && $npcHistoryExactPath
        ? NpcHistoryEvent::parseTail($npcHistoryTail)
        : null;
    if ($npcHistoryEvent !== null) {
        require __DIR__ . '/v1/editing/npc-history-event.php';
        handleNpcHistoryEvent($method, $npcHistoryMatch[1], $npcHistoryEvent['owner_id'], $npcHistoryEvent['event_id']);
        return;
    }
    $npcHistoryExact = is_string($npcHistoryTail)
        && !str_contains($npcHistoryTail, '/')
        && $npcHistoryExactPath;
    require __DIR__ . '/v1/editing/npc-recent-history.php';
    handleNpcRecentHistory($method, $npcHistoryMatch[1], $npcHistoryExact ? $npcHistoryTail : null);
    return;
}

// Hold private observations outside the request body before the general API filter runs.
$effectBinding = $effectObservation = null;
$guardBountyBinding = $guardBountyObservation = null;
$spellBinding = $spellObservation = null;
$skillBinding = $skillObservation = null;
$actorPowerBinding = $actorPowerObservation = null;
$nearbyEquipment = null;
$nearbyFactions = null;
$targetEquipment = null;
$nearbyPublicBinding = null;
$actorVoiceBinding = $actorVoiceState = null;
$factionBinding = $nearbyItemBinding = null;
$groupOffer = null;
$companionOrderBinding = null;
$seatOrdersOffered = false;
$seatOutcomesOffered = false;
$sleepOrdersOffered = false;
$confirmedTradingBinding = null;
$confirmedTradingTwoStepBinding = null;
$dialogueActionsBinding = null;
$takeGoldBinding = null;
$rentRoomBinding = null;
$hireCarriageBinding = null;
$hireCarriageDestinations = [];
$hireCarriageDriver = null;
$hireFerryBinding = null;
$hireFerryDestinations = [];
$hireFerryDriver = null;
$makeFollowerBinding = null;
$returnBackHomeBinding = null;
$actionReceiptBinding = null;
$lineActionBindings = [];
$checkInventoryDetail = null;
$equipGearBinding = null;
$removeGearBinding = null;
$equipGearInventory = null;
$removeGearInventory = null;
$toastBinding = null;
$takeHeldItemBinding = null;
$takeHeldItemSnapshot = null;
$consumeBinding = null;
$consumeInventory = null;
$giveGoldBinding = null;
$giveGoldInventory = null;
$giveGoldRecipientSnapshot = [];
$giveItemBinding = null;
$giveItemRecipientSnapshot = [];
$giveItemStackSnapshot = [];
$followActorBinding = null;
$followActorTargetSnapshot = [];
$combatBinding = null;
$combatOfferSnapshot = null;
$vampireFeedBinding = null;
$vampireFeedOfferSnapshot = null;
$combatFirstBinding = null;
$travelToBinding = null;
$travelToSnapshot = [];
$moveToBinding = null;
$moveToTargetSnapshot = [];
$pickUpItemBinding = null;
$pickUpItemSnapshot = [];
$goThroughBinding = null;
$goThroughSnapshot = [];
$setPaceBinding = null;
$setPaceSnapshot = [];
$castSpellBinding = null;
$castSpellOfferSnapshot = null;
$castSpellExecutorFlag = null;
$questBinding = null;
// True once an Auto Chat line was written for this request (PlayerGhostwrite); request.php then skips respeech.
$autoChatWritten = false;
$bardRole = null;
$diaryWitness = null;
$privateRechat = false;
$privateCompanionComment = false;
$privateCombatBark = false;
// The game's scene_observation is taken out of a dialogue body before anything below measures, binds or logs it, and
// before any plugin sees it. The dialogue script checks it for the NPC that may speak.
$sceneObservationWire = null;
if (in_array($route, ['dialogue/request', 'dialogue/observe'], true) && $method === 'POST') {
    RequestBody::limit(EffectObservation::REQUEST_BYTES);
    $sceneBody = RequestBody::read();
    if (is_string($sceneBody) && strlen($sceneBody) <= EffectObservation::REQUEST_BYTES) {
        $takenScene = SceneObservation::takeFromBody($sceneBody);
        if ($takenScene !== null) {
            $sceneObservationWire = $takenScene['scene'];
            RequestBody::replace($takenScene['body']);
            // Only the checked player part reaches plugins, through core()->player()->summary().
            PlayerReader::observe(SceneObservation::canonical($sceneObservationWire, [])['player'] ?? null);
        }
    }
    unset($sceneBody, $takenScene);
}
if ($route === 'dialogue/request' && $method === 'POST') {
    RequestBody::limit(EffectObservation::REQUEST_BYTES);
    $body = RequestBody::read();
    if ($body === false || strlen($body) > EffectObservation::REQUEST_BYTES) {
        sendJsonResponse($body === false ? 400 : 413, ['error' => 'The request body is missing or too large.']);
        return;
    }
    try {
        $decoded = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
        if (!$decoded instanceof stdClass) {
            throw new InvalidArgumentException('The request body must be a JSON object.');
        }
        // Keep the live role private and bind it to the original dialogue action offer below.
        if (($decoded->type ?? null) === 'dialogue.request' && !isset($decoded->plugin_turn)) {
            $bardRole = is_string($decoded->bard_performer ?? null) ? $decoded->bard_performer : null;
            unset($decoded->bard_performer);
        }
        // The listener's point-of-view scan is stored for that NPC (NpcPerception) and taken out of the body before
        // anything below, a plugin or the request log sees it. A scan that does not fit is only dropped.
        if (property_exists($decoded, NpcPerception::FIELD)) {
            $perceptionScan = json_decode(json_encode($decoded->{NpcPerception::FIELD}, JSON_THROW_ON_ERROR), true, 16, JSON_THROW_ON_ERROR);
            unset($decoded->{NpcPerception::FIELD});
            $body = json_encode($decoded, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            NpcPerception::storeFromDialogue(json_decode($body, true, 32, JSON_THROW_ON_ERROR), $perceptionScan);
            unset($perceptionScan);
        }
        // An Auto Chat line has its player line written now, before anything below binds or stores the line's text,
        // so the NPC answers it and history keeps it (PlayerGhostwrite). Only the flag, dialogue.text and the kept
        // instruction change. The shape and the active playthrough are checked before the model is asked; a line for
        // another playthrough, or that no line could be written for, is refused, never spoken as typed.
        // Spectator mode: the player is not there, so a line the player types or speaks, Auto Chat included, is refused
        // before anything stores it. A Cheat Mode line directs the NPC instead of being said, so it still passes.
        $spokenLine = ($decoded->type ?? null) === 'dialogue.request' && ($decoded->dialogue ?? null) instanceof stdClass
            && in_array($decoded->dialogue->input_mode ?? null, ['standard', 'voice'], true)
            && ($decoded->dialogue->compliance ?? null) === null
            && (($decoded->dialogue->speaker_rid ?? null) === RuntimeId::PLAYER
                || (($decoded->dialogue->speaker ?? null) instanceof stdClass && ($decoded->dialogue->speaker->rid ?? null) === RuntimeId::PLAYER));
        if ($spokenLine) {
            Database::boot();
            if ((new ConfigManager())->get(ConfigManager::PLAYER_SPECTATOR) === true) {
                sendJsonResponse(409, ['error' => 'spectator']);
                return;
            }
        }
        if (($decoded->dialogue ?? null) instanceof stdClass && property_exists($decoded->dialogue, PlayerGhostwrite::INSTRUCTION_FIELD)) {
            throw new InvalidArgumentException('dialogue.auto_chat_instruction is written only by the server.');
        }
        if (($decoded->dialogue ?? null) instanceof stdClass && property_exists($decoded->dialogue, PlayerGhostwrite::FIELD)) {
            // Switched off on the Player page: refused with the reason, so the game can say so. Never spoken as typed.
            if ((new ConfigManager())->get(ConfigManager::PLAYER_AUTO_CHAT) !== true) {
                sendJsonResponse(409, ['error' => PlayerGhostwrite::UNAVAILABLE_ERROR, 'reason' => 'off']);
                return;
            }
            $autoChat = PlayerGhostwrite::rewriteRequest(json_decode($body, true, 32, JSON_THROW_ON_ERROR));
            if ($autoChat['outcome'] === PlayerGhostwrite::OUTCOME_INACTIVE) {
                sendJsonResponse(409, ['error' => 'inactive_playthrough']);
                return;
            }
            if ($autoChat['outcome'] !== PlayerGhostwrite::OUTCOME_WRITTEN) {
                sendJsonResponse(409, ['error' => PlayerGhostwrite::UNAVAILABLE_ERROR]);
                return;
            }
            unset($decoded->dialogue->{PlayerGhostwrite::FIELD});
            $decoded->dialogue->text = $autoChat['input']['dialogue']['text'];
            $decoded->dialogue->{PlayerGhostwrite::INSTRUCTION_FIELD} = $autoChat['input']['dialogue'][PlayerGhostwrite::INSTRUCTION_FIELD];
            $autoChatWritten = true;
            $body = json_encode(
                $decoded,
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );
            if (strlen($body) > EffectObservation::REQUEST_BYTES) {
                throw new InvalidArgumentException('The Auto Chat request body is too large.');
            }
            unset($autoChat);
        }
        $background = ($decoded->type ?? null) === 'dialogue.background';
        $privateRechat = $background || ($decoded->type ?? null) === 'dialogue.rechat';
        // An idle NPC's bored line has the companion comment's fixed fields and stays private in the same way, as does a
        // quest comment, which also names the objective and up to 16 nearby NPCs.
        $privateCompanionComment = in_array($decoded->type ?? null, ['dialogue.companion_comment', 'dialogue.npc_bored', 'dialogue.event_comment', 'dialogue.quest_comment', 'dialogue.plugin_turn_request', 'dialogue.plugin_turn', NpcGreetingDialogue::TYPE], true);
        if ($privateCompanionComment && strlen($body) > (in_array($decoded->type ?? null, ['dialogue.quest_comment', 'dialogue.plugin_turn_request', 'dialogue.plugin_turn'], true) ? 4096 : 2048)) {
            throw new InvalidArgumentException('The companion comment request is too large.');
        }
        if (($decoded->type ?? null) === NpcGreetingDialogue::TYPE) {
            $decoded = (object) array_intersect_key((array) $decoded, array_flip([
                'type', 'playthrough_id', 'session_id', 'chain_id', 'gamets', 'gametm',
                'speaker_rid', 'speaker_character_id', 'load_generation', 'client_load_id',
            ]));
            $body = json_encode($decoded, JSON_THROW_ON_ERROR);
        }
        $privateCombatBark = ($decoded->type ?? null) === CombatBarkDialogue::TYPE;
        if ($privateCombatBark) {
            if (strlen($body) > CombatBarkDialogue::MAX_BODY_BYTES) {
                throw new InvalidArgumentException('The combat bark request is too large.');
            }
            // A bark keeps only its own fields, and the retired load fields so they are still refused:
            // no observation, order, trade, action or quest binding is ever read from it.
            $decoded = (object) array_intersect_key((array) $decoded, array_flip([
                'type', 'playthrough_id', 'session_id', 'chain_id', 'gamets', 'gametm',
                'speaker_rid', 'speaker_character_id', 'load_generation', 'client_load_id',
                'multichat', 'conversation_id', 'generations', 'partner_chain',
            ]));
            $body = json_encode($decoded, JSON_THROW_ON_ERROR);
        }
        if ($background) {
            if (strlen($body) > 2048 || array_diff(array_keys((array) $decoded), [
                'type', 'playthrough_id', 'session_id', 'chain_id', 'conversation_id', 'gamets', 'gametm', 'members', 'opener',
            ])) {
                throw new InvalidArgumentException('Invalid nearby conversation.');
            }
        } elseif ($privateRechat) {
            // Preserve ordinary API access checks while keeping child input out of request filters.
            $decoded = (object) array_intersect_key((array) $decoded, array_flip([
                'type', 'playthrough_id', 'session_id', 'chain_id', 'parent_request_id', 'members',
                'responder_rid', 'responder_character_id', 'gamets', 'gametm', 'load_generation', 'client_load_id',
                ActorVoiceState::RESPONDER_FIELD,
                CompanionOrders::SLEEP_CAPABILITY, ToastAction::CAPABILITY, ActionReceipt::CAPABILITY,
                ...array_values(RechatActions::FLAGS), ...RechatActions::LISTS,
            ]));
            $body = json_encode($decoded, JSON_THROW_ON_ERROR);
            // The direct-line bindings below remove these flags; the continuation keeps them for acceptRechat.
            $rechatFlags = array_intersect_key((array) $decoded, array_flip([...array_values(RechatActions::FLAGS), ...RechatActions::LISTS]));
        }
        // A quest step may count only on the game's own original player line, bound before any plugin sees the body.
        // So may a diary reading: it needs the same original line's routing, whether or not any observation came with it.
        if (!$privateRechat && !$privateCompanionComment && !$privateCombatBark) {
            $plainBody = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            $questBinding = QuestDialogueOrigin::origin($plainBody);
            $diaryWitness = nativeDialogueWitness($plainBody);
            // So are the present actors whose authored public texts the answering NPC may read (NearbyPublicProfiles).
            $nearbyPublicBinding = is_array($plainBody) ? NearbyPublicProfiles::binding($plainBody) : null;
            unset($plainBody);
        }
        $hasEffects = property_exists($decoded, EffectObservation::FIELD);
        $hasBounty = property_exists($decoded, GuardBountyObservation::FIELD);
        $hasSpells = property_exists($decoded, 'listener_spells');
        $hasSkills = property_exists($decoded, SkillObservation::FIELD);
        $hasPower = property_exists($decoded, ActorPowerObservation::FIELD);
        $hasEquipment = property_exists($decoded, NearbyEquippedItems::FIELD);
        $hasNearbyFactions = property_exists($decoded, NearbyActorFactions::FIELD);
        $hasTargetEquipment = property_exists($decoded, DialogueTargetEquipment::FIELD);
        // A Rechat follow-up keeps its responder's state in its private body; a direct line holds its listener's here.
        $hasVoiceState = !$privateRechat && (property_exists($decoded, ActorVoiceState::LISTENER_FIELD)
            || property_exists($decoded, ActorVoiceState::RESPONDER_FIELD));
        $hasNearbyItems = property_exists($decoded, NearbyItemObservation::CAPABILITY)
            || property_exists($decoded, NearbyItemObservation::FIELD);
        $hasJournal = property_exists($decoded, JournalObservation::CAPABILITY) || property_exists($decoded, JournalObservation::FIELD);
        $hasFaction = property_exists($decoded, FactionObservation::CAPABILITY) || property_exists($decoded, 'listener_factions');
        $hasOrders = property_exists($decoded, CompanionOrders::CAPABILITY);
        $hasSeats = property_exists($decoded, CompanionOrders::SEAT_CAPABILITY);
        $hasSleep = property_exists($decoded, CompanionOrders::SLEEP_CAPABILITY);
        $hasTrade = property_exists($decoded, ConfirmedTrading::CAPABILITY);
        $hasTwoStepTrade = property_exists($decoded, ConfirmedTrading::TWO_STEP_CAPABILITY);
        $hasActions = property_exists($decoded, DialogueActions::CAPABILITY);
        $hasActionReceipts = property_exists($decoded, ActionReceipt::CAPABILITY);
        $hasLineBoundAction = ActionDefinitions::requestNamesLineFlag($decoded);
        $hasEquipGear = property_exists($decoded, EquipGearAction::CAPABILITY);
        $hasRemoveGear = property_exists($decoded, RemoveGearAction::CAPABILITY);
        $hasToast = property_exists($decoded, ToastAction::CAPABILITY);
        $hasTakeHeldItem = property_exists($decoded, TakeHeldItemAction::CAPABILITY)
            || property_exists($decoded, TakeHeldItemAction::FIELD);
        $hasConsume = property_exists($decoded, ConsumeAction::CAPABILITY);
        $hasGiveGold = property_exists($decoded, GiveGoldToAction::CAPABILITY)
            || property_exists($decoded, GiveGoldToAction::RECIPIENTS);
        $hasGiveItem = property_exists($decoded, GiveItemToAction::CAPABILITY)
            || property_exists($decoded, GiveItemToAction::RECIPIENTS)
            || property_exists($decoded, GiveItemToAction::STACKS);
        $hasFollowActor = property_exists($decoded, FollowActorAction::CAPABILITY)
            || property_exists($decoded, FollowActorAction::TARGETS);
        $hasCombat = CombatAction::present($decoded);
        $hasVampireFeed = VampireFeedAction::present($decoded);
        $hasTravelTo = property_exists($decoded, TravelToAction::CAPABILITY)
            || property_exists($decoded, TravelToAction::DESTINATIONS);
        $hasMoveTo = property_exists($decoded, MoveToAction::CAPABILITY)
            || property_exists($decoded, MoveToAction::TARGETS);
        $hasPickUpItem = property_exists($decoded, PickUpItemAction::CAPABILITY)
            || property_exists($decoded, PickUpItemAction::TARGETS);
        $hasGoThrough = property_exists($decoded, GoThroughAction::CAPABILITY)
            || property_exists($decoded, GoThroughAction::TARGETS);
        $hasSetPace = property_exists($decoded, SetPaceAction::CAPABILITY)
            || property_exists($decoded, SetPaceAction::OPTIONS);
        $hasCastSpell = property_exists($decoded, CastKnownSpellAction::CAPABILITY)
            || property_exists($decoded, CastKnownSpellAction::FIELD)
            || property_exists($decoded, CastKnownSpellAction::EXECUTOR);
        $hasTakeGold = property_exists($decoded, TakeGoldFromPlayerAction::CAPABILITY);
        $hasRentRoom = property_exists($decoded, RentRoomAction::CAPABILITY);
        $hasHireCarriage = property_exists($decoded, HireCarriageAction::CAPABILITY)
            || property_exists($decoded, HireCarriageAction::DESTINATIONS_FIELD);
        $hasHireFerry = property_exists($decoded, HireFerryAction::CAPABILITY)
            || property_exists($decoded, HireFerryAction::DESTINATIONS_FIELD);
        $hasMakeFollower = property_exists($decoded, MakeFollowerAction::CAPABILITY);
        $hasReturnBackHome = property_exists($decoded, 'return_back_home');
        if ($hasLineBoundAction || $hasEffects || $hasBounty || $hasSpells || $hasSkills || $hasFaction || $hasNearbyItems || $hasJournal || $hasOrders || $hasTrade
            || $hasTwoStepTrade || $hasActions || $hasActionReceipts || $hasEquipGear || $hasRemoveGear || $hasToast || $hasTakeHeldItem || $hasConsume || $hasGiveGold || $hasGiveItem || $hasFollowActor || $hasCombat || $hasVampireFeed || $hasTravelTo || $hasMoveTo || $hasPickUpItem || $hasGoThrough || $hasSetPace || $hasCastSpell || $hasTakeGold || $hasRentRoom || $hasHireCarriage || $hasHireFerry || $hasMakeFollower || $hasSeats || $hasSleep || $hasVoiceState || $hasPower || $hasEquipment || $hasNearbyFactions || $hasTargetEquipment) {
            $original = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        }
        if ($hasReturnBackHome) {
            $returnHomeOriginal = $original ?? json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            if (($returnHomeOriginal['return_back_home'] ?? null) === 1 && ($returnHomeOriginal[DialogueActions::CAPABILITY] ?? null) === 1) {
                $directOrigin = ConfirmedTrading::origin($returnHomeOriginal);
                if ($directOrigin !== null && DialogueActions::origin($returnHomeOriginal) === $directOrigin) {
                    $returnBackHomeBinding = $directOrigin;
                }
            }
            unset($decoded->return_back_home);
        }
        // Capture the roster before any request hook. A rewritten player line loses its offer.
        if (isset($decoded->group_orders)) {
            if ($hasActions && $hasActionReceipts && is_array($original['group_orders'] ?? null)) {
                $groupOffer = $original['group_orders'];
            }
            unset($decoded->group_orders);
        }
        // Only the game's original direct line may offer companion orders; plugins never see the flag.
        if ($hasOrders) {
            if (($original[CompanionOrders::CAPABILITY] ?? null) === 1) {
                $companionOrderBinding = CompanionOrders::origin($original);
            }
            unset($decoded->{CompanionOrders::CAPABILITY});
        }
        // Sit rides on the same offer: it counts only next to the game's own companion_orders flag.
        if ($hasSeats) {
            $seatOrdersOffered = $companionOrderBinding !== null && ($original[CompanionOrders::SEAT_CAPABILITY] ?? null) === 1;
            unset($decoded->{CompanionOrders::SEAT_CAPABILITY});
        }
        if (property_exists($decoded, CompanionOrders::SEAT_OUTCOME_CAPABILITY)) {
            $seatOutcomesOffered = $seatOrdersOffered && ($original[CompanionOrders::SEAT_OUTCOME_CAPABILITY] ?? null) === 1
                && ($original[DialogueActions::CAPABILITY] ?? null) === 1 && ($original[ActionReceipt::CAPABILITY] ?? null) === 1
                && DialogueActions::origin($original) === $companionOrderBinding && ActionReceipt::origin($original) === $companionOrderBinding;
            unset($decoded->{CompanionOrders::SEAT_OUTCOME_CAPABILITY});
        }
        // A direct sale follows the same rule: only the game's original line may offer one.
        if ($hasTrade) {
            if (($original[ConfirmedTrading::CAPABILITY] ?? null) === 1) {
                $confirmedTradingBinding = ConfirmedTrading::origin($original);
            }
            unset($decoded->{ConfirmedTrading::CAPABILITY});
        }
        // A two-step sale is separate. A game that drops trade offers on dialogue.action never sends it.
        if ($hasTwoStepTrade) {
            if (($original[ConfirmedTrading::TWO_STEP_CAPABILITY] ?? null) === 1) {
                $confirmedTradingTwoStepBinding = ConfirmedTrading::origin($original);
            }
            unset($decoded->{ConfirmedTrading::TWO_STEP_CAPABILITY});
        }
        // A game that reads dialogue.action says so on the original direct line; plugins never see the flag.
        if ($hasActions) {
            if (($original[DialogueActions::CAPABILITY] ?? null) === 1) {
                $dialogueActionsBinding = DialogueActions::origin($original) ?? BountyFollowUp::capabilityOrigin($original);
            }
            unset($decoded->{DialogueActions::CAPABILITY});
        }
        // Taking gold from the player is negotiated on its own integer. Only 1 binds, and only on a direct
        // player line that also offers dialogue actions. The flag is removed before any plugin or stored body.
        // The NPC's own stock is not part of this offer.
        if ($hasTakeGold) {
            if (($original[TakeGoldFromPlayerAction::CAPABILITY] ?? null) === 1) {
                $directPlayerOrigin = ConfirmedTrading::origin($original);
                if ($directPlayerOrigin !== null
                    && DialogueActions::origin($original) === $directPlayerOrigin
                    && TakeGoldFromPlayerAction::origin($original) === $directPlayerOrigin) {
                    $takeGoldBinding = $directPlayerOrigin;
                }
            }
            unset($decoded->{TakeGoldFromPlayerAction::CAPABILITY});
        }
        // Renting a room is negotiated on its own integer. Only 1 binds, and only on a direct player
        // line that also offers dialogue actions. That 1 is the native attestation that this listener
        // is the live innkeeper, one local bed is here, and the connection can carry the rental.
        // The flag is removed before any plugin or stored body. No inventory is read for it.
        if ($hasRentRoom) {
            if (RentRoomAction::acceptsCapability($original[RentRoomAction::CAPABILITY] ?? null)) {
                $directPlayerOrigin = ConfirmedTrading::origin($original);
                if ($directPlayerOrigin !== null
                    && DialogueActions::origin($original) === $directPlayerOrigin
                    && RentRoomAction::origin($original) === $directPlayerOrigin
                    && RentRoomAction::currentRequest($original, $directPlayerOrigin)) {
                    $rentRoomBinding = $directPlayerOrigin;
                }
            }
            unset($decoded->{RentRoomAction::CAPABILITY});
        }
        // A ride binds only to the original direct line and its exact managed listener.
        // Remove both capability fields before filters or persistence see the request.
        if ($hasHireCarriage || $hasHireFerry) {
            $directPlayerOrigin = ConfirmedTrading::origin($original);
            $owner = $directPlayerOrigin === null ? null : RuntimeId::tryParse($directPlayerOrigin['owner_rid']);
            $managedListener = false;
            if ($owner !== null && !$owner->isPlayer()) {
                foreach (is_array($original['actors']['present'] ?? null) ? $original['actors']['present'] : [] as $actor) {
                    if (!is_array($actor)) {
                        continue;
                    }
                    $actorRid = RuntimeId::tryParse(is_string($actor['rid'] ?? null) ? $actor['rid'] : null);
                    if ($actorRid !== null && $actorRid->value === $owner->value && ($actor['managed'] ?? null) === true) {
                        $managedListener = true;
                        break;
                    }
                }
            }
            $driver = $original['routing']['listener_name'] ?? null;
            foreach ([HireCarriageAction::class => $hasHireCarriage, HireFerryAction::class => $hasHireFerry] as $ride => $present) {
                if (!$present) {
                    continue;
                }
                unset($decoded->{$ride::CAPABILITY}, $decoded->{$ride::DESTINATIONS_FIELD});
                $destinations = $ride::destinationsFromRequest($original[$ride::DESTINATIONS_FIELD] ?? null);
                if (!$managedListener || $directPlayerOrigin === null || $destinations === []
                    || !is_string($driver) || trim($driver) === ''
                    || ($original[$ride::CAPABILITY] ?? null) !== 1
                    || ($original[DialogueActions::CAPABILITY] ?? null) !== 1
                    || DialogueActions::origin($original) !== $directPlayerOrigin
                    || $ride::origin($original) !== $directPlayerOrigin
                    || !$ride::currentRequest($original, $directPlayerOrigin)) {
                    continue;
                }
                if ($ride === HireFerryAction::class) {
                    $hireFerryBinding = $directPlayerOrigin;
                    $hireFerryDestinations = $destinations;
                    $hireFerryDriver = $driver;
                } else {
                    $hireCarriageBinding = $directPlayerOrigin;
                    $hireCarriageDestinations = $destinations;
                    $hireCarriageDriver = $driver;
                }
            }
        }
        // Joining the party is negotiated on its own integer. Only 1 binds, and only beside dialogue_actions 1,
        // on the original direct line, for the exact managed listener. The flag is removed before plugins.
        // A line aimed at the player, and a temporary Follow order, do not create this binding.
        if ($hasMakeFollower) {
            if (MakeFollowerAction::acceptsCapability($original[MakeFollowerAction::CAPABILITY] ?? null)
                && ($original[DialogueActions::CAPABILITY] ?? null) === 1) {
                $directPlayerOrigin = ConfirmedTrading::origin($original);
                $owner = $directPlayerOrigin === null ? null : RuntimeId::tryParse($directPlayerOrigin['owner_rid']);
                $managedListener = false;
                if ($owner !== null && !$owner->isPlayer()) {
                    foreach (is_array($original['actors']['present'] ?? null) ? $original['actors']['present'] : [] as $actor) {
                        if (!is_array($actor)) {
                            continue;
                        }
                        $actorRid = RuntimeId::tryParse(is_string($actor['rid'] ?? null) ? $actor['rid'] : null);
                        if ($actorRid !== null && $actorRid->value === $owner->value && ($actor['managed'] ?? null) === true) {
                            $managedListener = true;
                            break;
                        }
                    }
                }
                if ($managedListener && $directPlayerOrigin !== null
                    && DialogueActions::origin($original) === $directPlayerOrigin
                    && MakeFollowerAction::origin($original) === $directPlayerOrigin) {
                    $makeFollowerBinding = $directPlayerOrigin;
                }
            }
            unset($decoded->{MakeFollowerAction::CAPABILITY});
        }
        // A game that reports dialogue.action outcomes says so on that same original line, and only as the integer 1.
        // A Rechat continuation keeps its own integer on the private body. acceptRechat copies it only after
        // the parent, ordinal, responder and load checks, and only when it is the integer 1.
        if ($hasActionReceipts && !$privateRechat) {
            if (($original[ActionReceipt::CAPABILITY] ?? null) === 1) {
                $actionReceiptBinding = ActionReceipt::origin($original) ?? BountyFollowUp::capabilityOrigin($original);
            }
            unset($decoded->{ActionReceipt::CAPABILITY});
        }
        // Sleep rides on the same direct line. Only integer 1 binds, and only with dialogue actions
        // and action receipts for that same actor, line and load. Any other value is not an offer.
        // The flag is removed before a plugin or the stored body can see it.
        // A Rechat continuation is not this direct line. Its flags stay on the private body for acceptRechat.
        if ($hasSleep && !$privateRechat) {
            $sleepOrdersOffered = $companionOrderBinding !== null
                && ($original[CompanionOrders::SLEEP_CAPABILITY] ?? null) === 1
                && ($original[DialogueActions::CAPABILITY] ?? null) === 1
                && ($original[ActionReceipt::CAPABILITY] ?? null) === 1
                && DialogueActions::origin($original) === $companionOrderBinding
                && ActionReceipt::origin($original) === $companionOrderBinding;
            unset($decoded->{CompanionOrders::SLEEP_CAPABILITY});
        }
        // Every plain action flag (ActionDefinitions::lineBound) binds the same way: integer 1 on the original direct line,
        // a bounty follow-up line where the definition allows it. Each flag is removed before plugins see the body.
        $lineActionBindings = ActionDefinitions::bindLineFlags($decoded, $privateRechat ? null : ($original ?? null));
        // Equipping one carried form is the same kind of offer. Only the integer 1 binds.
        // The model names a base FormID later. The native peer equips it and does not create an item.
        if ($hasEquipGear) {
            if (($original[EquipGearAction::CAPABILITY] ?? null) === 1) {
                $equipGearBinding = EquipGearAction::origin($original);
                if ($equipGearBinding !== null && is_array($original['listener_inventory'] ?? null)) {
                    $equipGearInventory = EquipGearAction::freezeInventory(
                        InventoryObservation::canonical($original['listener_inventory'], 'listener_inventory')
                    );
                }
            }
            unset($decoded->{EquipGearAction::CAPABILITY});
        }
        if ($hasRemoveGear) {
            if (($original[RemoveGearAction::CAPABILITY] ?? null) === 1) {
                $removeGearBinding = RemoveGearAction::origin($original);
                if ($removeGearBinding !== null && !CombatDecision::inCombat($original, $removeGearBinding['owner_rid'])
                    && is_array($original['listener_inventory'] ?? null)) {
                    $removeGearInventory = RemoveGearAction::freezeInventory(
                        InventoryObservation::canonical($original['listener_inventory'], 'listener_inventory'), true
                    );
                }
            }
            unset($decoded->{RemoveGearAction::CAPABILITY});
        }
        // A toast is the same kind of offer. The donor target stays blank and is not a request field.
        // Only the integer 1 binds. The native peer owns the standing and awake checks.
        // Publishing the action does not report that the idle finished.
        // A Rechat continuation is not this direct line. Its toast flag stays on the private body
        // for acceptRechat, which copies it only after the parent and responder checks.
        if ($hasToast && !$privateRechat) {
            if (($original[ToastAction::CAPABILITY] ?? null) === 1) {
                $toastBinding = ToastAction::origin($original);
            }
            unset($decoded->{ToastAction::CAPABILITY});
        }
        // The item the player holds in their hands is the same kind of offer. Only the integer 1 with an exact
        // held_item binds; a continuation never carries it. The native peer moves the captured reference.
        if ($hasTakeHeldItem) {
            if (!$privateRechat && ($original[TakeHeldItemAction::CAPABILITY] ?? null) === 1) {
                $takeHeldItemBinding = TakeHeldItemAction::origin($original);
                $takeHeldItemSnapshot = $takeHeldItemBinding !== null ? TakeHeldItemAction::heldItem($original) : null;
                if ($takeHeldItemSnapshot === null) {
                    $takeHeldItemBinding = null;
                }
            }
            unset($decoded->{TakeHeldItemAction::CAPABILITY}, $decoded->{TakeHeldItemAction::FIELD});
        }
        // Consuming one carried food, drink, or potion is the same kind of offer. Only the integer 1 binds.
        // The model names a base FormID later. The native peer resolves the stack and calls DrinkPotion once.
        if ($hasConsume) {
            if (($original[ConsumeAction::CAPABILITY] ?? null) === 1) {
                $consumeBinding = ConsumeAction::origin($original);
                if ($consumeBinding !== null && is_array($original['listener_inventory'] ?? null)) {
                    $consumeInventory = ConsumeAction::freezeInventory(
                        InventoryObservation::canonical($original['listener_inventory'], 'listener_inventory')
                    );
                }
            }
            unset($decoded->{ConsumeAction::CAPABILITY});
        }
        // Giving gold is a separate offer. Only the integer 1 binds. The model later names one exposed
        // recipient and a positive amount. The native peer transfers the clamped amount on the game thread.
        if ($hasGiveGold) {
            if (($original[GiveGoldToAction::CAPABILITY] ?? null) === 1) {
                $giveGoldBinding = GiveGoldToAction::origin($original);
                if ($giveGoldBinding !== null && is_array($original['listener_inventory'] ?? null)) {
                    $giveGoldInventory = InventoryObservation::canonical($original['listener_inventory'], 'listener_inventory');
                    $giveGoldRecipientSnapshot = GiveGoldToAction::candidates($original, $giveGoldBinding['owner_rid']);
                }
            }
            unset($decoded->{GiveGoldToAction::CAPABILITY}, $decoded->{GiveGoldToAction::RECIPIENTS});
        }
        // Giving an item is a separate offer. Only the integer 1 binds. The model later names one
        // exposed recipient and one frozen stack. The native peer transfers the clamped count.
        if ($hasGiveItem) {
            if (($original[GiveItemToAction::CAPABILITY] ?? null) === 1) {
                $giveItemBinding = GiveItemToAction::origin($original);
                if ($giveItemBinding !== null) {
                    $giveItemRecipientSnapshot = GiveItemToAction::candidates($original, $giveItemBinding['owner_rid']);
                    $giveItemStackSnapshot = GiveItemToAction::stacks($original);
                }
            }
            unset($decoded->{GiveItemToAction::CAPABILITY}, $decoded->{GiveItemToAction::RECIPIENTS}, $decoded->{GiveItemToAction::STACKS});
        }
        // Following another actor is a separate offer. Only the integer 1 binds. The model later names
        // one exposed actor. Selecting the captured player publishes 00000014 and uses the native
        // Follow Player route.
        if ($hasFollowActor) {
            if (($original[FollowActorAction::CAPABILITY] ?? null) === 1) {
                $followActorBinding = FollowActorAction::origin($original);
                if ($followActorBinding !== null) {
                    $followActorTargetSnapshot = FollowActorAction::candidates($original, $followActorBinding['owner_rid']);
                }
            }
            unset($decoded->{FollowActorAction::CAPABILITY}, $decoded->{FollowActorAction::TARGETS});
        }
        // Attack, brawl and surrender are separate offers. Only integer 1 binds each one. Attack also needs at least
        // one eligible combat_targets row. The model later names one exposed target for attack. All four keys are
        // stripped here, so a plugin can neither add an offer nor a target.
        if ($hasCombat) {
            $combatBinding = CombatAction::origin($original);
            if ($combatBinding !== null) {
                $combatOfferSnapshot = CombatAction::offer($original, $combatBinding['owner_rid']);
                if ($combatOfferSnapshot === null) {
                    $combatBinding = null;
                }
            }
            // Deciding those actions before the reply is its own integer opt-in on the same line (CombatDecision).
            $combatFirstBinding = ($original[CombatDecision::CAPABILITY] ?? null) === 1 ? CombatAction::origin($original) : null;
            foreach ([...CombatAction::ACTIONS, CombatAction::TARGETS, CombatDecision::CAPABILITY] as $combatKey) {
                unset($decoded->{$combatKey});
            }
        }
        // Vampire feed is a separate offer. Only integer 1 binds, with at least one eligible victim row. The model
        // later names one exposed victim. Both keys are stripped here, so a plugin can add neither the offer nor a victim.
        if ($hasVampireFeed) {
            $vampireFeedBinding = VampireFeedAction::origin($original);
            // The server decides who is a vampire from the flag each npc.add stored; the client only sends the offer.
            if ($vampireFeedBinding !== null && !VampireFeedAction::ownerIsVampire($vampireFeedBinding['owner_rid'])) {
                $vampireFeedBinding = null;
            }
            if ($vampireFeedBinding !== null) {
                $vampireFeedOfferSnapshot = VampireFeedAction::offer($original, $vampireFeedBinding['owner_rid']);
                if ($vampireFeedOfferSnapshot === null) {
                    $vampireFeedBinding = null;
                }
            }
            unset($decoded->{VampireFeedAction::CAPABILITY}, $decoded->{VampireFeedAction::TARGETS});
        }
        // Travel to, move to and set pace are closed choices: only the integer 1 binds, and the places, people or paces
        // the game attested on this line are frozen here. The model can later choose only one of them.
        if ($hasTravelTo) {
            if (($original[TravelToAction::CAPABILITY] ?? null) === 1) {
                $travelToBinding = TravelToAction::origin($original);
                if ($travelToBinding !== null) {
                    $travelToSnapshot = TravelToAction::candidates($original);
                }
            }
            unset($decoded->{TravelToAction::CAPABILITY}, $decoded->{TravelToAction::DESTINATIONS});
        }
        if ($hasMoveTo) {
            if (($original[MoveToAction::CAPABILITY] ?? null) === 1) {
                $moveToBinding = MoveToAction::origin($original);
                if ($moveToBinding !== null) {
                    $moveToTargetSnapshot = MoveToAction::candidates($original, $moveToBinding['owner_rid']);
                }
            }
            unset($decoded->{MoveToAction::CAPABILITY}, $decoded->{MoveToAction::TARGETS});
        }
        // Pick up item is a closed choice too: the loose objects the game saw near the NPC on this line are frozen here.
        if ($hasPickUpItem) {
            if (($original[PickUpItemAction::CAPABILITY] ?? null) === 1) {
                $pickUpItemBinding = PickUpItemAction::origin($original);
                if ($pickUpItemBinding !== null) {
                    $pickUpItemSnapshot = PickUpItemAction::candidates($original, $pickUpItemBinding['owner_rid']);
                }
            }
            unset($decoded->{PickUpItemAction::CAPABILITY}, $decoded->{PickUpItemAction::TARGETS});
        }
        // Go through is a closed choice too: the doors, trapdoors and cave mouths near the NPC are frozen here.
        if ($hasGoThrough) {
            if (($original[GoThroughAction::CAPABILITY] ?? null) === 1) {
                $goThroughBinding = GoThroughAction::origin($original);
                if ($goThroughBinding !== null) {
                    $goThroughSnapshot = GoThroughAction::candidates($original, $goThroughBinding['owner_rid']);
                }
            }
            unset($decoded->{GoThroughAction::CAPABILITY}, $decoded->{GoThroughAction::TARGETS});
        }
        if ($hasSetPace) {
            if (($original[SetPaceAction::CAPABILITY] ?? null) === 1) {
                $setPaceBinding = SetPaceAction::origin($original);
                if ($setPaceBinding !== null) {
                    $setPaceSnapshot = SetPaceAction::candidates($original);
                }
            }
            unset($decoded->{SetPaceAction::CAPABILITY}, $decoded->{SetPaceAction::OPTIONS});
        }
        // A known spell is a separate offer. Only integer cast_spell 1 binds. The actor is the
        // listener on this line, not an owner copied out of the offer. The model later names one
        // frozen spell and, when the spell needs one, one frozen person. Integer cast_spell_executor 1
        // is kept only for that same line when action receipts bind to it. The prompt stays off without it.
        if ($hasCastSpell) {
            if (($original[CastKnownSpellAction::CAPABILITY] ?? null) === 1) {
                $castSpellBinding = CastKnownSpellAction::origin($original);
                if ($castSpellBinding !== null) {
                    $castSpellOfferSnapshot = CastKnownSpellAction::capture($original, $castSpellBinding['owner_rid']);
                }
            }
            if ($castSpellBinding !== null
                && ($original[ActionReceipt::CAPABILITY] ?? null) === 1
                && ActionReceipt::origin($original) === $castSpellBinding) {
                $castSpellExecutorFlag = $original[CastKnownSpellAction::EXECUTOR] ?? null;
            }
            unset(
                $decoded->{CastKnownSpellAction::CAPABILITY},
                $decoded->{CastKnownSpellAction::FIELD},
                $decoded->{CastKnownSpellAction::EXECUTOR}
            );
        }
        if ($hasNearbyItems) {
            if (($original[NearbyItemObservation::CAPABILITY] ?? null) === 1) {
                $nearbyItemBinding = NearbyItemObservation::origin($original);
            }
            unset($decoded->{NearbyItemObservation::CAPABILITY}, $decoded->{NearbyItemObservation::FIELD});
        }
        if ($hasJournal) {
            if ($route === 'dialogue/request' && ($original[JournalObservation::CAPABILITY] ?? null) === 1) {
                $journalBinding = JournalObservation::origin($original);
            }
            unset($decoded->{JournalObservation::CAPABILITY}, $decoded->{JournalObservation::FIELD});
        }
        if ($hasFaction) {
            if (($original[FactionObservation::CAPABILITY] ?? null) === 1) {
                $factionBinding = FactionObservation::origin($original);
            }
            unset($decoded->{FactionObservation::CAPABILITY}, $decoded->listener_factions);
        }
        if ($hasBounty) {
            if (!$decoded->{GuardBountyObservation::FIELD} instanceof stdClass) {
                throw new InvalidArgumentException('Invalid guard bounty observation shape.');
            }
            $guardBountyBinding = GuardBountyObservation::binding($original) ?? BountyFollowUp::guardBinding($original);
            $guardBountyObservation = GuardBountyObservation::validate($original[GuardBountyObservation::FIELD], $guardBountyBinding);
            unset($decoded->{GuardBountyObservation::FIELD});
        }
        if ($hasEffects) {
            $snapshot = $decoded->{EffectObservation::FIELD};
            if (!$snapshot instanceof stdClass || !is_array($snapshot->effects ?? null)) {
                throw new InvalidArgumentException('Invalid listener_effects shape.');
            }
            $effectBinding = EffectObservation::binding($original);
            $effectObservation = EffectObservation::validate($original[EffectObservation::FIELD], $effectBinding);
            unset($decoded->{EffectObservation::FIELD});
        }
        if ($hasSkills) {
            $skillBinding = SkillObservation::binding($original);
            $skillObservation = SkillObservation::validate($decoded->{SkillObservation::FIELD}, $skillBinding);
            unset($decoded->{SkillObservation::FIELD});
        }
        // Actor levels are only ever dropped, never a request error: the line goes on without them.
        if ($hasPower) {
            $actorPowerBinding = ActorPowerObservation::binding($original);
            $actorPowerObservation = ActorPowerObservation::validate($decoded->{ActorPowerObservation::FIELD}, $actorPowerBinding);
            unset($decoded->{ActorPowerObservation::FIELD});
        }
        // Equipped items are only ever dropped too. The sample is the field decoded as objects, so a JSON object keyed
        // "0", "1", ... is never taken for a list, and an explicit null stays null.
        if ($hasEquipment) {
            $nearbyEquipment = NearbyEquippedItems::validate($original, $decoded->{NearbyEquippedItems::FIELD});
            unset($decoded->{NearbyEquippedItems::FIELD});
        }
        // Nearby faction memberships use the same turn binding and stay out of the forwarded body.
        if ($hasNearbyFactions) {
            $nearbyFactions = NearbyActorFactions::validate($original, $decoded->{NearbyActorFactions::FIELD});
            unset($decoded->{NearbyActorFactions::FIELD});
        }
        // The addressed NPC's own equipped items, by the same rules; no request filter sees them either.
        if ($hasTargetEquipment) {
            $targetEquipment = DialogueTargetEquipment::validate($original, $decoded->{DialogueTargetEquipment::FIELD});
            unset($decoded->{DialogueTargetEquipment::FIELD});
        }
        // An unusable voice state is only ignored: the reply keeps the NPC's saved voice filter.
        if ($hasVoiceState) {
            $actorVoiceBinding = ActorVoiceState::listenerBinding($original);
            $actorVoiceState = ActorVoiceState::validate($original[ActorVoiceState::LISTENER_FIELD] ?? null, $actorVoiceBinding);
            unset($decoded->{ActorVoiceState::LISTENER_FIELD}, $decoded->{ActorVoiceState::RESPONDER_FIELD});
        }
        if ($hasSpells) {
            if (!$decoded->listener_spells instanceof stdClass || !is_array($decoded->listener_spells->spells ?? null)) {
                throw new InvalidArgumentException('Invalid listener_spells shape.');
            }
            $spellBinding = SpellObservation::binding($original);
            $spellObservation = SpellObservation::validate($original['listener_spells'], $spellBinding);
            unset($decoded->listener_spells);
        }
        // A Rechat continuation is not a direct line: the flags and frozen lists RechatActions negotiates, which the
        // direct-line bindings above removed, go back on its private body for acceptRechat, which copies them only
        // after the parent and responder checks.
        $restoreRechat = $privateRechat ? ($rechatFlags ?? []) : [];
        foreach ($restoreRechat as $flag => $value) {
            $decoded->{$flag} = $value;
        }
        if ($restoreRechat !== [] || $hasLineBoundAction || $hasEffects || $hasBounty || $hasSpells || $hasSkills || $hasFaction || $hasNearbyItems || $hasJournal || $hasOrders
            || $hasTwoStepTrade || $hasActionReceipts || $hasEquipGear || $hasRemoveGear || $hasToast || $hasTakeHeldItem || $hasConsume || $hasGiveItem || $hasFollowActor || $hasCombat || $hasVampireFeed || $hasTravelTo || $hasMoveTo || $hasPickUpItem || $hasGoThrough || $hasSetPace || $hasCastSpell || $hasTakeGold || $hasRentRoom || $hasHireCarriage || $hasHireFerry || $hasMakeFollower || $hasSleep || $hasVoiceState || $hasPower || $hasEquipment || $hasNearbyFactions || $hasTargetEquipment) {
            $body = json_encode(
                $decoded,
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );
            if (strlen($body) > EffectObservation::REQUEST_BYTES) {
                throw new InvalidArgumentException('The sanitized request body is too large.');
            }
            unset($original, $snapshot);
        }
        RequestBody::replace($body);
        unset($body, $decoded);
    } catch (JsonException|InvalidArgumentException) {
        sendJsonResponse(400, ['error' => 'Invalid dialogue request body.']);
        return;
    }
}

// The block above is dialogue/request only. An add comment arrives on dialogue/observe, so its fresh
// dialogue_actions, action_receipts, forgive_crime, add_bounty, pay_bounty, arrest_player, and
// guard_bounty would otherwise stay in the body and never bind. Only a receipt-bound add is read.
// Pay and every other observe keep the body they sent. No other direct-line offer is bound here.
if ($route === 'dialogue/observe' && $method === 'POST') {
    $observeBody = RequestBody::read();
    if (is_string($observeBody) && strlen($observeBody) <= EffectObservation::REQUEST_BYTES) {
        try {
            $observeDecoded = json_decode($observeBody, false, 32, JSON_THROW_ON_ERROR);
            $observeOriginal = json_decode($observeBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $observeDecoded = null;
            $observeOriginal = null;
        }
        if ($observeDecoded instanceof stdClass && is_array($observeOriginal)) {
            try {
                $fenced = null;
                if (BountyFollowUp::capabilityOrigin($observeOriginal) !== null) {
                    Database::boot();
                    $fenced = BountyFollowUp::fenceAddComment(
                        $observeOriginal,
                        new DateTimeImmutable('now', new DateTimeZone('UTC'))
                    );
                }
                if ($fenced !== null) {
                    foreach ([
                        DialogueActions::CAPABILITY, ActionReceipt::CAPABILITY, ForgiveCrimeAction::CAPABILITY,
                        AddBountyAction::CAPABILITY, PayBountyAction::CAPABILITY, ArrestPlayerAction::CAPABILITY,
                        GuardBountyObservation::FIELD,
                    ] as $fencedField) {
                        unset($observeDecoded->{$fencedField});
                    }
                    $encoded = json_encode(
                        $observeDecoded,
                        JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    );
                    if (!is_string($encoded) || strlen($encoded) > EffectObservation::REQUEST_BYTES) {
                        throw new InvalidArgumentException('The sanitized request body is too large.');
                    }
                    $dialogueActionsBinding = $fenced['dialogue_actions'];
                    $actionReceiptBinding = $fenced['action_receipts'];
                    // The guard actions of a fenced follow-up line, in the same map the direct line uses.
                    foreach ([ForgiveCrimeAction::ACTION, AddBountyAction::ACTION, PayBountyAction::ACTION, ArrestPlayerAction::ACTION] as $guardAction) {
                        $lineActionBindings[$guardAction] = $fenced[$guardAction];
                    }
                    $guardBountyBinding = $fenced['guard_binding'];
                    $guardBountyObservation = $fenced['guard_bounty'];
                    RequestBody::replace($encoded);
                }
            } catch (JsonException|InvalidArgumentException) {
                sendJsonResponse(400, ['error' => 'Invalid dialogue request body.']);
                return;
            } catch (Throwable $exception) {
                Logger::log(Logger::ERROR, 'DialogueApi', $exception->getMessage());
                sendJsonResponse(503, ['error' => 'Service unavailable']);
                return;
            }
        }
        unset($observeBody, $observeDecoded, $observeOriginal, $fenced, $encoded, $fencedField, $guardAction);
    }
}

// A structured inventory result is only the game's original action_result. Hooks never see it, and a
// dialogue line that is not that observation cannot carry it.
if (in_array($route, ['dialogue/request', 'dialogue/observe'], true) && $method === 'POST') {
    $detailBody = RequestBody::read();
    if (is_string($detailBody) && strlen($detailBody) <= EffectObservation::REQUEST_BYTES) {
        try {
            $detailDecoded = json_decode($detailBody, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $detailDecoded = null;
        }
        $detailDialogue = $detailDecoded instanceof stdClass ? ($detailDecoded->dialogue ?? null) : null;
        if ($detailDialogue instanceof stdClass && property_exists($detailDialogue, CheckInventoryDetail::FIELD)) {
            try {
                $detailOriginal = json_decode($detailBody, true, 32, JSON_THROW_ON_ERROR);
                $detailMode = is_array($detailOriginal['dialogue'] ?? null) ? ($detailOriginal['dialogue']['input_mode'] ?? null) : null;
                if ($route !== 'dialogue/observe' || $detailMode !== InspectAction::INPUT_MODE) {
                    throw new InvalidArgumentException('dialogue.inventory_observation belongs only to a check inventory action result.');
                }
                // The object decoding is the raw JSON. Only a JSON array is a PHP array, so an empty
                // object and one keyed "0", "1", ... are refused before associative canonicalization
                // can turn them into a list.
                $rawDetail = $detailDialogue->{CheckInventoryDetail::FIELD};
                if ($rawDetail instanceof stdClass
                    && !(property_exists($rawDetail, 'items') && is_array($rawDetail->items))) {
                    throw new InvalidArgumentException(
                        'The dialogue.' . CheckInventoryDetail::FIELD . '.items field must be a list of at most '
                        . CheckInventoryDetail::MAX_ITEMS . ' items.'
                    );
                }
                $checkInventoryDetail = CheckInventoryDetail::canonical($detailOriginal['dialogue'][CheckInventoryDetail::FIELD] ?? null);
                unset($detailDialogue->{CheckInventoryDetail::FIELD});
                $detailBody = json_encode(
                    $detailDecoded,
                    JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );
                if (!is_string($detailBody) || strlen($detailBody) > EffectObservation::REQUEST_BYTES) {
                    throw new InvalidArgumentException('The sanitized request body is too large.');
                }
                RequestBody::replace($detailBody);
            } catch (JsonException|InvalidArgumentException $exception) {
                sendJsonResponse(400, ['error' => $exception instanceof InvalidArgumentException
                    ? $exception->getMessage()
                    : 'Invalid dialogue request body.']);
                return;
            }
        }
        unset($detailDecoded, $detailDialogue, $detailOriginal, $detailMode, $detailBody);
    }
}

// An NPC line may move a quest only on the game's own playback report: its identity is bound before any plugin sees the body.
$questReceiptBinding = null;
// A finished-playback report stays private like a follow-up; no filter sees or answers it.
// The optional request offer is stripped from plugin input and is not stored on a new exchange.
$privateRechatCompletion = false;
if ($route === 'dialogue/spoken' && $method === 'POST') {
    RequestBody::limit(16384);
    $spokenBody = RequestBody::read();
    $spokenInput = is_string($spokenBody) && strlen($spokenBody) <= 16384 ? json_decode($spokenBody, true, 8) : null;
    $questReceiptBinding = is_array($spokenInput) ? QuestDialogueOrigin::receipt($spokenInput) : null;
    $privateRechatCompletion = is_array($spokenInput) && array_key_exists(DialogueRechatChoice::FIELD, $spokenInput);
    unset($spokenBody, $spokenInput);
}

// A quest objective is the player's own record: no request or response filter sees it, and none may turn another event into one.
// The read is bounded first, and a body the endpoint cannot decode is kept from the filters too, since it might be an objective.
// So is a time skip the game identified by its load (WaitIngress): it carries the load's session.
$privateQuestObjective = false;
if ($route === 'context/event' && $method === 'POST') {
    RequestBody::limit(ContextEventInput::MAX_REQUEST_BYTES);
    $privateQuestObjective = QuestObjectiveIngress::isPrivateRequestBody(RequestBody::read()) || WaitIngress::isRequestBody(RequestBody::read());
}

// A letter request is answered before the plugin host is built. No plugin
// sees the character id. The script checks the query, method, same-origin
// marker and its small JSON body before it opens the database.
if ($route === 'bgl/letter') {
    require __DIR__ . '/v1/bgl/letter.php';
    return;
}

// A letter the player writes is answered before the plugin host is built too:
// no plugin sees its text. The script checks the query, method, same-origin
// marker and the body size before it opens the database.
if ($route === 'bgl/letter/write') {
    require __DIR__ . '/v1/bgl/letter-write.php';
    return;
}

// The saved-connector STT test is answered before the plugin host is built.
// No plugin sees the connector id or the transcript. The script checks
// access, origin and its small JSON body before it opens the database.
if ($route === 'speech/test') {
    require __DIR__ . '/v1/speech/test.php';
    return;
}

// The client reads conversation policy from the server.
if ($route === 'dialogue/settings') {
    if ($method !== 'GET') {
        header('Allow: GET');
        sendJsonResponse(405, ['error' => 'Method not allowed']);
        return;
    }
    try {
        Database::boot();
        $settings = (new ConfigManager())->conversationSettings();
        sendJsonResponse(200, ['type' => 'dialogue.settings'] + $settings);
    } catch (InvalidArgumentException | JsonException $error) {
        sendJsonResponse(400, ['error' => 'Invalid conversation settings.']);
    } catch (Throwable $error) {
        error_log('Conversation settings unavailable: ' . get_class($error));
        sendJsonResponse(503, ['error' => 'Conversation settings unavailable.']);
    }
    return;
}

// The open mic settings the game reads; answered before the plugin host is built, like the STT test.
if ($route === 'speech/open-mic') {
    require __DIR__ . '/v1/speech/open-mic.php';
    return;
}

$plugins = PluginHost::shared();
if (preg_match('#^plugin/([a-z][a-z0-9-]*)(?:/(.*))?$#', $route, $pluginRoute) === 1) {
    $answer = $plugins->handleRoute($pluginRoute[1], $method, $pluginRoute[2] ?? '', (string) RequestBody::read(), $query);
    $answer === null
        ? sendJsonResponse(404, ['error' => 'Route not found'])
        : sendJsonResponse($answer->status, $answer->body);
    return;
}

if ($privateSpeechTarget) {
    require __DIR__ . '/v1/speech/target.php';
    return;
}

if ($privateNarrator) {
    if ($route === 'narrator/transcribe' || $route === 'assistant/transcribe') {
        if ($method !== 'POST') {
            header('Allow: POST');
            sendJsonResponse(405, ['error' => 'Method not allowed']);
            return;
        }
        header('Cache-Control: no-store');
        require __DIR__ . '/v1/speech/transcribe.php';
    } else {
        require __DIR__ . '/v1/narrator/checkpoint.php';
    }
    return;
}

require __DIR__ . '/routes.php';
return;

/**
 * Returns the routing of the game's ordinary direct line from the player to an NPC, or null for any other line.
 *
 * Holds the type, the canonical listener, the input mode (standard or voice), playthrough_id, session_id, chain_id,
 * gamets and gametm; the speaker is always the player and target_mode always direct. A Rechat root, an observation or
 * a malformed field has none, and it never throws: dialogue validation still judges the request.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>|null
 */
function nativeDialogueWitness(array $input): ?array
{
    $dialogue = $input['dialogue'] ?? null;
    if (($input['type'] ?? null) !== 'dialogue.request' || array_key_exists('rechat_mode', $input)
        || !is_array($dialogue) || array_key_exists('observation', $dialogue)) {
        return null;
    }
    try {
        $origin = FactionObservation::origin($input);
    } catch (InvalidArgumentException) {
        return null;
    }

    return $origin === null ? null : ['type' => 'dialogue.request'] + $origin;
}

/**
 * Sends a complete answer with its exact length and releases the client, so work done after it never holds the client.
 */
function releaseResponse(string $output): void
{
    header('Content-Length: ' . strlen($output));
    header('Connection: close');
    ignore_user_abort(true);
    echo $output;
    // Stop at a buffer that cannot be removed, or one that fails to flush, rather than retrying it forever.
    while (ob_get_level() > 0 && ((ob_get_status()['flags'] ?? 0) & PHP_OUTPUT_HANDLER_REMOVABLE) !== 0) {
        if (!@ob_end_flush()) {
            break;
        }
    }
    flush();
}

/**
 * Sends a JSON response with the requested HTTP status.
 *
 * @param array<string, mixed> $body
 */
function sendJsonResponse(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_THROW_ON_ERROR);
}
