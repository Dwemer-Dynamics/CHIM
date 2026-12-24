<?php

/**
 * The Automations page (Configuration → Settings): every NPC plan and script running now, every trigger and every
 * saved script of the active playthrough, with stop, switch and delete. Thin routes over the NPC plan managers.
 *
 *   GET  /api/v1/automations
 *        {"type": "automations", "playthrough_id": string|null, "running": [...], "triggers": [...], "scripts": [...]}
 *        running: active plans and scripts (kind, id, name, npcs, current step, started_at, origin, owner); a script
 *        also has now: the node each running thread is at, in its written shape ({node, waiting_on}), so the page can say it in words;
 *        triggers: NpcScriptTriggers::overview() with owner (its plugin, else added_by: "assistant" or "player"),
 *        script_owner and last_fired {date, time}; each history
 *        entry (the last firings, newest first) also has its game {date, time};
 *        scripts: NpcScriptLibrary::list(). Everything is empty before the first save or load.
 *   GET  /api/v1/automations/script?name=...
 *        {"type": "automations.script", "script": NpcScriptLibrary::show()} with its program.
 *   POST /api/v1/automations/stop     {"kind": "plan"|"script", "id": uuid}         NpcPlans/NpcScripts::cancel()
 *   POST /api/v1/automations/trigger  {"trigger_id": uuid, "action": "off"|"on"|"remove"}
 *        off and on: NpcScriptTriggers::switchTo(); remove: NpcScriptTriggers::remove(), which deletes an assistant
 *        trigger and switches a plugin's off.
 *   GET  /api/v1/automations/starters
 *        {"type": "automations.starters", "starters": NpcScriptStarters::list()}: the templates New automation offers.
 *   GET  /api/v1/automations/plugin-events
 *        {"type": "automations.plugin_events", "events": [{name, description, plugin_id}]}: the event types the enabled
 *        plugins declare (EventTypeRegistry), which a trigger of event "event" can wait for.
 *   POST /api/v1/automations/script/delete {"name": string}                         NpcScriptLibrary::delete()
 *   POST /api/v1/automations/script/run {"name": string, "args"?: object}
 *        Runs a saved script now, as npc_script run with use does: its arguments, the program and the caps (5 running,
 *        one run per name) are checked the same way. Needs a loaded game that answers: a closed game or the main menu
 *        is refused, a paused one is not (BglGameState::waitReason). The run's origin is "player:automations".
 *   POST /api/v1/automations/trigger/edit {"trigger_id": uuid, "args"?: object, "once"?: bool, "cooldown_minutes"?: int}
 *        NpcScriptTriggers::edit(): the player's own triggers only; a plugin's can only be switched.
 *   POST /api/v1/automations/starter {"id": string, "args"?: {field: value}}             NpcScriptStarters::add()
 *        Adds a template as filled in, without the assistant; every NPC and place field must be filled.
 *
 * Every POST needs a page of this server (SameOriginRequest, X-Chim-Request: automations). Like the edit API the
 * other configuration pages read, nothing needs a login, so the page works from any machine that reaches the server.
 *
 *   200  answer
 *   400  {"error"} malformed request, or the manager's refusal (already ended, a cap, a plugin's script, no game load
 *        for a run, an NPC CHIM does not know), without the field path the assistant gets ("filter: ", "program[0].actor: ")
 *   403  {"error": "invalid_origin"}
 *   404  unknown route
 *   409  {"error"} no playthrough is active (POST)
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\GameProfile;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\BglManager\BglGameState;
use Chim\Managers\ContextManager\EventTypeRegistry;
use Chim\Managers\NpcPlanManager\NpcPlans;
use Chim\Managers\NpcPlanManager\NpcPlanStore;
use Chim\Managers\NpcPlanManager\NpcPlanValidator;
use Chim\Managers\NpcPlanManager\NpcScriptLibrary;
use Chim\Managers\NpcPlanManager\NpcScripts;
use Chim\Managers\NpcPlanManager\NpcScriptStarters;
use Chim\Managers\NpcPlanManager\NpcScriptTriggers;
use Chim\Managers\WorldManager\WorldManager;

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');

$method = $method ?? ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$route = $route ?? '';

/**
 * Who started a run: "assistant", a plugin id, or for a trigger's run the trigger's owner. $triggers maps the first
 * eight characters of each trigger id to its owner.
 *
 * @param array<string, string> $triggers
 */
function automationsOwner(string $origin, array $triggers): string
{
    [$kind, $detail] = explode(':', $origin, 2) + [1 => ''];

    return match ($kind) {
        'assistant' => 'assistant',
        'trigger' => $triggers[$detail] ?? 'assistant',
        'plugin' => $detail,
        'player' => 'player',
        default => $origin,
    };
}

/**
 * The running now list: each active plan with its current step, each active script with what its threads do.
 *
 * @param array<string, string> $triggers
 * @return list<array<string, mixed>>
 */
function automationsRunning(string $playthroughId, array $triggers): array
{
    $connection = Database::getEntityManager()->getConnection();
    $plans = new NpcPlans($connection);
    $scripts = new NpcScripts($connection);
    $name = static fn (?int $characterId): string => $characterId === null ? '' : (Npc::findByCharacterId($characterId)?->getCanonicalName() ?? (string) $characterId);
    $running = [];
    foreach ((new NpcPlanStore($connection))->active($playthroughId) as $row) {
        $origin = (string) $row['origin'];
        $item = ['kind' => $row['kind'] ?? 'plan', 'id' => $row['plan_id'], 'started_at' => $row['created_at'], 'origin' => $origin,
            'owner' => automationsOwner($origin, $triggers), 'trigger' => str_starts_with($origin, 'trigger:') ? substr($origin, 8) : null];
        if ($item['kind'] === NpcPlanStore::SCRIPT) {
            $report = $scripts->report($row['plan_id'], null);
            $item += ['name' => $row['name'], 'npcs' => array_map($name, $row['actors']), 'steps' => null,
                'current' => implode('; ', array_map(static fn (array $thread): string => trim(($thread['at'] ?? $thread['state'])
                    . (isset($thread['waiting_on']) ? " (waiting on {$thread['waiting_on']})" : '')), $report['threads'])),
                'now' => automationsNow($row['program'], $row['threads'], $report['threads'])];
        } else {
            $summaries = NpcPlanValidator::describe($row['steps']);
            $item += ['name' => null, 'npcs' => [$name($row['character_id'])], 'steps' => count($row['steps']),
                'current' => 'Step ' . ($row['cursor'] + 1) . ': ' . ($summaries[$row['cursor']] ?? '')];
        }
        $running[] = $item;
    }

    return $running;
}

/**
 * The node each unfinished thread of a running script is at, read from its program by the thread's innermost frame,
 * with what it waits on from the report. Threads past their last node are left out.
 *
 * @param list<mixed> $program
 * @param list<array<string, mixed>> $threads
 * @param list<array<string, mixed>> $reported
 * @return list<array{node: array<string, mixed>, waiting_on: ?string}>
 */
function automationsNow(array $program, array $threads, array $reported): array
{
    $waiting = array_column($reported, 'waiting_on', 'thread');
    $now = [];
    foreach ($threads as $thread) {
        $frame = $thread['frames'] === [] ? null : $thread['frames'][count($thread['frames']) - 1];
        if ($frame === null || in_array($thread['state'], ['done', 'failed', 'cancelled'], true)) {
            continue;
        }
        $node = $program;
        foreach ([...$frame['list'], $frame['i']] as $key) {
            $node = is_array($node) && array_key_exists($key, $node) ? $node[$key] : null;
        }
        if (is_array($node) && isset($node['type'])) {
            $now[] = ['node' => automationsShownNode($node), 'waiting_on' => $waiting[$thread['id']] ?? null];
        }
    }

    return $now;
}

/**
 * A checked program node in the shape the page words, as the script was written: a timed wait is stored as sleep,
 * and a plan step (say, travel, wait in game minutes...) keeps its text, place or target under "step".
 *
 * @param array<string, mixed> $node
 * @return array<string, mixed>
 */
function automationsShownNode(array $node): array
{
    if ($node['type'] === 'sleep') {
        return ['type' => 'wait', 'path' => $node['path'] ?? null, 'seconds' => $node['seconds'] ?? null];
    }
    if (is_array($node['step'] ?? null)) {
        return ['type' => $node['type'], 'path' => $node['path'] ?? null, 'actor' => $node['actor'] ?? null]
            + array_diff_key($node['step'], array_flip(['state', 'reason', 'attempt', 'retries', 'completed_gamets']));
    }

    return $node;
}

/**
 * A refusal in plain words for the page: the field path the assistant needs ("filter: ", "program[0].actor: ") is
 * dropped and what is left starts with a capital.
 */
function automationsRefusal(string $message): string
{
    $plain = (string) preg_replace('/\A[a-z_]+(?:\[\d+\])*(?:\.[a-z_]+(?:\[\d+\])*)*: /', '', $message);
    // A path after an earlier part of the sentence, as in "With the defaults: program[0].actor: ...".
    $plain = (string) preg_replace('/(?<=: )[a-z_]+(?:\[\d+\]|\.[a-z_]+)+: /', '', $plain);

    return $plain === $message ? $message : mb_strtoupper(mb_substr($plain, 0, 1)) . mb_substr($plain, 1);
}

/**
 * Reads a small JSON object body; null when it is missing, too large or not an object.
 *
 * @return array<string, mixed>|null
 */
function automationsBody(): ?array
{
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 2048) {
        return null;
    }
    $input = json_decode($body, true, 4);

    return is_array($input) && !array_is_list($input) ? $input : null;
}

try {
    if ($method === 'GET' && $route === 'automations') {
        Database::boot();
        $playthroughId = Playthrough::findActiveId();
        if ($playthroughId === null) {
            sendJsonResponse(200, ['type' => 'automations', 'playthrough_id' => null, 'running' => [], 'triggers' => [], 'scripts' => (new NpcScriptLibrary(Database::getEntityManager()->getConnection()))->list()]);
            return;
        }
        $connection = Database::getEntityManager()->getConnection();
        $library = new NpcScriptLibrary($connection);
        $scripts = $library->list();
        $scriptOwners = array_column($scripts, 'plugin', 'name');
        // array_merge: history replaces overview()'s own with the game times added.
        $triggers = array_map(static fn (array $trigger): array => array_merge($trigger, [
            'owner' => $trigger['plugin'] ?? $trigger['added_by'],
            'script_owner' => $scriptOwners[$trigger['script']] ?? null,
            'last_fired' => $trigger['last_fired_gamets'] === null ? null : array_intersect_key(WorldManager::clock($trigger['last_fired_gamets']), ['date' => 1, 'time' => 1]),
            'history' => array_map(static fn (array $entry): array => $entry + array_intersect_key(WorldManager::clock((int) ($entry['gamets'] ?? 0)), ['date' => 1, 'time' => 1]),
                $trigger['history']),
        ]), (new NpcScriptTriggers($connection))->overview($playthroughId));
        $owners = [];
        foreach ($triggers as $trigger) {
            $owners[substr((string) $trigger['trigger_id'], 0, 8)] = $trigger['owner'];
        }
        sendJsonResponse(200, ['type' => 'automations', 'playthrough_id' => $playthroughId, 'running' => automationsRunning($playthroughId, $owners),
            'triggers' => $triggers, 'scripts' => $scripts]);
        return;
    }
    if ($method === 'GET' && $route === 'automations/script') {
        Database::boot();
        sendJsonResponse(200, ['type' => 'automations.script', 'script' => NpcScriptLibrary::create()->show($_GET['name'] ?? null)]);
        return;
    }
    if ($method === 'GET' && $route === 'automations/starters') {
        sendJsonResponse(200, ['type' => 'automations.starters', 'starters' => NpcScriptStarters::list()]);
        return;
    }
    if ($method === 'GET' && $route === 'automations/plugin-events') {
        Database::boot();
        $events = array_values(array_filter(EventTypeRegistry::createDefault()->toArray(), static fn (array $type): bool => $type['source'] === 'plugin'));
        sendJsonResponse(200, ['type' => 'automations.plugin_events', 'events' => array_map(static fn (array $type): array => [
            'name' => $type['name'], 'description' => $type['description'], 'plugin_id' => $type['plugin_id']], $events)]);
        return;
    }
    if (!in_array($route, ['automations', 'automations/script', 'automations/starters', 'automations/plugin-events', 'automations/stop', 'automations/trigger', 'automations/script/delete',
        'automations/script/run', 'automations/trigger/edit', 'automations/starter'], true)) {
        sendJsonResponse(404, ['error' => 'Route not found']);
        return;
    }
    if ($method !== 'POST' || in_array($route, ['automations', 'automations/script', 'automations/starters', 'automations/plugin-events'], true)) {
        sendJsonResponse(405, ['error' => 'Method not allowed']);
        return;
    }
    if (!SameOriginRequest::check($_SERVER, 'automations')) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    $input = automationsBody();
    if ($input === null) {
        throw new InvalidArgumentException('The request must be a small JSON object.');
    }
    Database::boot();
    if ($route !== 'automations/script/delete' && Playthrough::findActiveId() === null) {
        sendJsonResponse(409, ['error' => 'No playthrough is active. Load a save first.']);
        return;
    }
    $result = match ($route) {
        'automations/stop' => match ($input['kind'] ?? null) {
            'plan' => NpcPlans::create()->cancel($input['id'] ?? null, null),
            'script' => NpcScripts::create()->cancel($input['id'] ?? null, null),
            default => throw new InvalidArgumentException('kind must be plan or script.'),
        },
        'automations/trigger' => match ($input['action'] ?? null) {
            'off' => NpcScriptTriggers::create()->switchTo($input['trigger_id'] ?? null, false),
            'on' => NpcScriptTriggers::create()->switchTo($input['trigger_id'] ?? null, true),
            'remove' => NpcScriptTriggers::create()->remove($input['trigger_id'] ?? null),
            default => throw new InvalidArgumentException('action must be off, on or remove.'),
        },
        'automations/script/run' => (static function (array $input): array {
            // A closed game keeps its session, so ask the game itself; a paused one still takes the run.
            $wait = (new BglGameState())->waitReason();
            if ($wait !== null && !str_starts_with($wait, 'the game is paused')) {
                throw new InvalidArgumentException("Run now needs your game, but {$wait}. Load a save in "
                    . GameProfile::current()->name() . ', then try again.');
            }
            $saved = NpcScriptLibrary::create()->program($input['name'] ?? null, $input['args'] ?? null);

            return NpcScripts::create()->run($saved['program'], null, $saved['name'], false, false, 'player:automations');
        })($input),
        'automations/trigger/edit' => NpcScriptTriggers::create()->edit($input['trigger_id'] ?? null, $input['args'] ?? null, $input['once'] ?? null,
            $input['cooldown_minutes'] ?? null),
        'automations/starter' => (new NpcScriptStarters(Database::getEntityManager()->getConnection(), NpcScriptTriggers::create()))
            ->add($input['id'] ?? null, $input['args'] ?? null),
        default => NpcScriptLibrary::create()->delete($input['name'] ?? null),
    };
    sendJsonResponse(200, ['type' => 'automations.done'] + $result);
} catch (InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => automationsRefusal($exception->getMessage())]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'AutomationsApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
