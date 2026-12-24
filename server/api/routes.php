<?php

/**
 * Picks the script of a version one API route; included by api/index.php after the plugin hooks.
 *
 * Expects $route (the path after /api/v1/), $requestPath (the raw request path) and $method from api/index.php.
 */
declare(strict_types=1);

if ($route === 'health' && $method === 'GET') {
    require __DIR__ . '/v1/health.php';
    return;
}

if ($route === 'health/db' && $method === 'GET') {
    require __DIR__ . '/v1/health.php';
    return;
}

if ($route === 'health/internal' && $method === 'GET') {
    require __DIR__ . '/v1/health.php';
    return;
}

if ($route === 'health/api-keys-configured' && $method === 'GET') {
    require __DIR__ . '/v1/health.php';
    return;
}

if ($route === 'health/npcs-available' && $method === 'GET') {
    require __DIR__ . '/v1/health.php';
    return;
}

if ($route === 'health/llm' && $method === 'POST') {
    require __DIR__ . '/v1/reply-models.php';
    return;
}

if ($route === 'health/llm' && $method === 'GET') {
    require __DIR__ . '/v1/health.php';
    return;
}

if (in_array($route, ['dialogue/request', 'dialogue/observe', 'dialogue/director', 'dialogue/director-note', 'dialogue/director-scene', 'dialogue/director-scene/line', 'dialogue/director-moment'], true) && $method === 'POST') {
    require __DIR__ . '/v1/dialogue/request.php';
    return;
}

if ($route === 'dialogue/suggestions' && $method === 'POST') {
    require __DIR__ . '/v1/dialogue/suggestions.php';
    return;
}

if ($route === 'dialogue/scene-note' && $method === 'POST') {
    require __DIR__ . '/v1/dialogue/scene-note.php';
    return;
}

if ($route === 'dialogue/spoken' && $method === 'POST') {
    require __DIR__ . '/v1/dialogue/spoken.php';
    return;
}

if ($route === 'dialogue/action-receipt' && $method === 'POST') {
    require __DIR__ . '/v1/dialogue/action-receipt.php';
    return;
}

if ($route === 'interact/compositions' && $method === 'GET') {
    require __DIR__ . '/v1/interact/compositions.php';
    return;
}

if ($route === 'interact/runs' && $method === 'POST') {
    require __DIR__ . '/v1/interact/runs.php';
    return;
}

if ($route === 'interact/receipt' && $method === 'POST') {
    require __DIR__ . '/v1/interact/receipt.php';
    return;
}

if ($route === 'interact/plan' && $method === 'POST') {
    require __DIR__ . '/v1/interact/plan.php';
    return;
}

if ($route === 'interact/config' && $method === 'GET') {
    require __DIR__ . '/v1/interact/config.php';
    return;
}

if ($route === 'dialogue/cancel' && $method === 'POST') {
    require __DIR__ . '/v1/dialogue/cancel.php';
    return;
}

if ($route === 'save/created' && $method === 'POST') {
    require __DIR__ . '/v1/save/created.php';
    return;
}

if ($route === 'save/loaded' && $method === 'POST') {
    require __DIR__ . '/v1/save/loaded.php';
    return;
}

if ($route === 'save/rollback-decision' && $method === 'POST') {
    require __DIR__ . '/v1/save/rollback-decision.php';
    return;
}

if ($route === 'bgl/roster' && $method === 'POST') {
    require __DIR__ . '/v1/bgl/roster.php';
    return;
}

if ($route === 'bgl/positions' && $method === 'POST') {
    require __DIR__ . '/v1/bgl/positions.php';
    return;
}

// The Automations page: reads answer GET, changes POST with the same-origin marker (the script answers 405 otherwise).
if (in_array($route, ['automations', 'automations/script', 'automations/stop', 'automations/trigger', 'automations/script/delete',
    'automations/starters', 'automations/plugin-events', 'automations/script/run', 'automations/trigger/edit', 'automations/starter'], true)) {
    require __DIR__ . '/v1/automations/index.php';
    return;
}

// Run now and the journal belong to the UI; each script checks LocalAccess (and the same-origin marker for POST).
if ($route === 'bgl/run' && $method === 'POST') {
    require __DIR__ . '/v1/bgl/run.php';
    return;
}

if ($route === 'bgl/drive' && $method === 'POST') {
    require __DIR__ . '/v1/bgl/drive.php';
    return;
}

if ($route === 'bgl/refresh' && $method === 'POST') {
    require __DIR__ . '/v1/bgl/refresh.php';
    return;
}

if ($route === 'bgl/inception' && $method === 'POST') {
    require __DIR__ . '/v1/bgl/inception.php';
    return;
}

if ($route === 'bgl/journal' && $method === 'GET') {
    require __DIR__ . '/v1/bgl/journal.php';
    return;
}

if ($route === 'bgl/trips' && $method === 'GET') {
    require __DIR__ . '/v1/bgl/trips.php';
    return;
}

if ($route === 'bgl/map' && $method === 'GET') {
    require __DIR__ . '/v1/bgl/map.php';
    return;
}

if ($route === 'bgl/maps' && $method === 'GET') {
    require __DIR__ . '/v1/bgl/maps.php';
    return;
}

if ($route === 'bgl/map-tiles' && $method === 'POST') {
    require __DIR__ . '/v1/bgl/map-tiles.php';
    return;
}

if ($route === 'bgl/nav-graph' && $method === 'POST') {
    require __DIR__ . '/v1/bgl/nav-graph.php';
    return;
}

if (str_starts_with($route, 'bgl/map-tile/') && $method === 'GET') {
    require __DIR__ . '/v1/bgl/map-tile.php';
    return;
}

if (str_starts_with($route, 'gallery/file/') && in_array($method, ['GET', 'HEAD'], true)) {
    require __DIR__ . '/v1/gallery/file.php';
    return;
}

if ($route === 'npc/view' && $method === 'POST') {
    require __DIR__ . '/v1/npc/view.php';
    return;
}

if ($route === 'npc/add' && $method === 'POST') {
    require __DIR__ . '/v1/npc/add.php';
    return;
}

if ($route === 'npc/hypnosis' && $method === 'POST') {
    require __DIR__ . '/v1/npc/hypnosis.php';
    return;
}

if ($route === 'context/history' && $method === 'POST') {
    require __DIR__ . '/v1/context/history.php';
    return;
}

if ($route === 'context/diaries' && $method === 'POST') {
    require __DIR__ . '/v1/context/diaries.php';
    return;
}

if ($route === 'context/event' && $method === 'POST') {
    require __DIR__ . '/v1/context/event.php';
    return;
}

if ($route === 'context/pickup-policy' && $method === 'GET') {
    require __DIR__ . '/v1/context/pickup-policy.php';
    return;
}

if ($route === 'context/detail-events' && $method === 'GET') {
    require __DIR__ . '/v1/context/detail-events.php';
    return;
}

if ($route === 'books/read' && $method === 'POST') {
    require __DIR__ . '/v1/books/read.php';
    return;
}

if ($route === 'books/letter-page' && $method === 'POST') {
    require __DIR__ . '/v1/books/letter-page.php';
    return;
}

if (in_array($route, ['locations/batch', 'locations/upsert'], true) && $method === 'POST') {
    require __DIR__ . '/v1/locations/save.php';
    return;
}

// The game's map icons: the game POSTs, the UI pages GET (map-icons.php checks LocalAccess for GET).
if ($route === 'locations/map-icons' && in_array($method, ['GET', 'POST'], true)) {
    require __DIR__ . '/v1/locations/map-icons.php';
    return;
}

if ($route === 'locations/visited' && $method === 'POST') {
    require __DIR__ . '/v1/locations/visited.php';
    return;
}

if ($route === 'locations/sync-status' && $method === 'GET') {
    require __DIR__ . '/v1/locations/sync-status.php';
    return;
}

if ($route === 'factions/batch' && $method === 'POST') {
    require __DIR__ . '/v1/factions/batch.php';
    return;
}

if ($route === 'factions/sync-status' && $method === 'GET') {
    require __DIR__ . '/v1/factions/sync-status.php';
    return;
}

if ($route === 'init-status' && $method === 'GET') {
    require __DIR__ . '/v1/init-status.php';
    return;
}

if ($route === 'locations/place' && $method === 'POST') {
    require __DIR__ . '/v1/locations/place.php';
    return;
}

if ($route === 'config' && $method === 'GET') {
    require __DIR__ . '/v1/config/index.php';
    return;
}

if ($route === 'config/player-tts' && in_array($method, ['GET', 'PUT'], true)) {
    require __DIR__ . '/v1/config/player-tts.php';
    return;
}

if ($route === 'vision/describe' && $method === 'POST') {
    require __DIR__ . '/v1/vision/describe.php';
    return;
}

if ($route === 'vision/policy' && $method === 'GET') {
    require __DIR__ . '/v1/vision/policy.php';
    return;
}

if ($route === 'vision/status' && $method === 'GET') {
    require __DIR__ . '/v1/vision/status.php';
    return;
}

if ($route === 'vision/equipment' && $method === 'POST') {
    require __DIR__ . '/v1/vision/equipment.php';
    return;
}

if ($route === 'vision/item' && $method === 'POST') {
    require __DIR__ . '/v1/vision/item.php';
    return;
}

if (($route === 'speech/transcribe' && $method === 'POST')
    || ($route === 'speech/stream' && in_array($method, ['GET', 'PUT'], true))) {
    // The script lives in v1/speech, not a directory named like the route (see the edit route below).
    require __DIR__ . '/v1/speech/transcribe.php';
    return;
}

if ($route === 'user/input' && $method === 'POST') {
    require __DIR__ . '/v1/user/input.php';
    return;
}

// The dialogue-menu player voice (PlayerMenuVoice): one script, three POST routes.
if (in_array($route, ['player-voice/menu-prefetch', 'player-voice/menu-line', 'player-voice/menu-cancel'], true) && $method === 'POST') {
    $menuAction = substr($route, strlen('player-voice/menu-'));
    require __DIR__ . '/v1/player-voice/menu.php';
    return;
}

// Silent game line voice (SilentLineVoice): one script, three POST routes.
if (in_array($route, ['npc-voice/silent-prefetch', 'npc-voice/silent-line', 'npc-voice/silent-cancel'], true) && $method === 'POST') {
    $silentAction = substr($route, strlen('npc-voice/silent-'));
    require __DIR__ . '/v1/npc-voice/silent.php';
    return;
}

if ($route === 'tts/voice-sample' && $method === 'POST') {
    require __DIR__ . '/v1/tts/voice-sample.php';
    return;
}

if ($route === 'tts/voice-samples' && $method === 'GET') {
    require __DIR__ . '/v1/tts/voice-samples.php';
    return;
}

if ($route === 'tts/voice-types' && $method === 'POST') {
    require __DIR__ . '/v1/tts/voice-types.php';
    return;
}

if ($route === 'tts/voice-preview' && in_array($method, ['GET', 'POST'], true)) {
    require __DIR__ . '/v1/tts/voice-preview.php';
    return;
}

if ($route === 'load-order' && $method === 'POST') {
    require __DIR__ . '/v1/load-order.php';
    return;
}

if ($route === 'edit' || str_starts_with($route, 'edit/')) {
    $editPath = $route === 'edit' ? [] : array_map('rawurldecode', explode('/', substr($route, strlen('edit/'))));
    // A runtime (FF) actor has no plugin, so its key /npc-actor/{refid}/ ends in an empty segment that the
    // route trim removed. Only that exact shape, with one trailing slash, gets it back; /npc-actor/{refid} stays refused.
    if (preg_match('#^edit/npc-actor/FF[0-9A-F]{6}$#', $route) === 1 && str_ends_with($requestPath, '/api/v1/' . $route . '/')) {
        $editPath[] = '';
    }
    // The script lives in v1/editing: a directory named like the route makes Apache redirect /edit to /edit/.
    require __DIR__ . '/v1/editing/index.php';
    return;
}

if ($route === 'plugins' || str_starts_with($route, 'plugins/')) {
    $pluginPath = $route === 'plugins' ? [] : array_map('rawurldecode', explode('/', substr($route, strlen('plugins/'))));
    require __DIR__ . '/v1/plugins.php';
    return;
}

if (preg_match('#^messages/([^/]+)$#', $route, $routeMatch) === 1) {
    if ($method !== 'GET') {
        sendJsonResponse(405, ['error' => 'Method not allowed']);
        return;
    }

    $messageIdText = $routeMatch[1];
    require __DIR__ . '/v1/messages.php';
    return;
}

// The Studio script answers its own unknown routes and methods, after checking who asks.
if ($route === 'tts/studio' || str_starts_with($route, 'tts/studio/')) {
    require __DIR__ . '/v1/tts/studio.php';
    return;
}

if (in_array(
    $route,
    [
        'health',
        'health/db',
        'health/internal',
        'health/api-keys-configured',
        'health/npcs-available',
        'health/llm',
        'dialogue/request',
        'dialogue/observe',
        'dialogue/director',
        'dialogue/director-note',
        'dialogue/director-moment',
        'dialogue/spoken',
        'dialogue/action-receipt',
        'interact/compositions',
        'interact/runs',
        'interact/receipt',
        'interact/plan',
        'interact/config',
        'dialogue/cancel',
        'context/event',
        'context/pickup-policy',
        'context/detail-events',
        'books/read',
        'books/letter-page',
        'locations/batch',
        'locations/upsert',
        'locations/place',
        'locations/sync-status',
        'locations/visited',
        'factions/batch',
        'factions/sync-status',
        'config',
        'config/player-tts',
        'user/input',
        'player-voice/menu-prefetch',
        'player-voice/menu-line',
        'player-voice/menu-cancel',
        'npc-voice/silent-prefetch',
        'npc-voice/silent-line',
        'npc-voice/silent-cancel',
        'speech/transcribe',
        'speech/stream',
        'vision/describe',
        'vision/policy',
        'vision/equipment',
        'vision/item',
        'vision/status',
        'load-order',
        'tts/voice-sample',
        'tts/voice-samples',
        'tts/voice-preview',
        'npc/add',
        'npc/hypnosis',
        'save/created',
        'save/loaded',
        'save/rollback-decision',
        'bgl/roster',
        'bgl/positions',
        'bgl/run',
        'bgl/drive',
        'bgl/inception',
        'bgl/journal',
        'bgl/trips',
    ],
    true
)) {
    sendJsonResponse(405, ['error' => 'Method not allowed']);
    return;
}

sendJsonResponse(404, ['error' => 'Route not found']);
return;
