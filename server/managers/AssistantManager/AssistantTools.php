<?php

/**
 * The tools of the distro assistant: DwemerDistro state and logs, CHIM settings, connectors and database,
 * and the changes it makes directly.
 *
 * Every tool returns {summary, text}: a short line for the transcript and clipped data for the model. The
 * change tools (set_setting, sql_write, chim_api, service_operation, game_action, console, and the CHANGE_ACTIONS of
 * npc_plan, npc_script and npc_trigger) run at once, with no approval, and write one audit row each. In game, console hands the plugin Skyrim console commands of any verb to run. Settings, connectors and database rows reach the model as stored, API keys
 * included; only the distro and server logs are still redacted. chim_api calls any CHIM web API route as a page
 * would, and chim_source reads the server's own code so the model can find what a page sends. Writing files, shell
 * and DDL stay out of reach.
 */
declare(strict_types=1);

namespace Chim\Managers\AssistantManager;

use Chim\Core\Entities\System\AssistantStore;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\Location;
use Chim\Core\Entities\System\SttConnector;
use Chim\Core\Entities\System\TtsConnector;
use Chim\Lib\LogRedactor;
use Chim\Lib\Logger;
use Chim\Lib\ServerBuild;
use Chim\Lib\ServerLogTools;
use Chim\Managers\ActionsManager\NarratorActions;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\NpcPlanManager\NpcPlans;
use Chim\Managers\NpcPlanManager\NpcPlanValidator;
use Chim\Managers\NpcPlanManager\NpcScriptLibrary;
use Chim\Managers\NpcPlanManager\NpcScripts;
use Chim\Managers\NpcPlanManager\NpcScriptTriggers;
use Doctrine\DBAL\Exception as DbalException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class AssistantTools
{
    /** Tools that change something; only a turn that ran one may say it made a change. */
    public const CHANGE_TOOLS = ['set_setting', 'sql_write', 'chim_api', 'service_operation', 'game_action', 'console'];
    /** The tools that take an action argument, with their actions; each action runs the handler of the old tool <tool>_<action>. */
    public const ACTIONS = [
        'npc_plan' => ['create', 'status', 'cancel'],
        'npc_script' => ['run', 'status', 'cancel', 'help', 'save', 'list', 'show', 'delete'],
        'npc_trigger' => ['add', 'list', 'edit', 'remove'],
    ];
    /** The actions that change something. */
    public const CHANGE_ACTIONS = ['npc_plan' => ['create', 'cancel'], 'npc_script' => ['run', 'cancel', 'save', 'delete'], 'npc_trigger' => ['add', 'edit', 'remove']];
    /**
     * DwemerDistro Core's limits on a web client's tool manifest (ddistro_agent CLIENT_TOOLS, CLIENT_DESCRIPTION,
     * CLIENT_TOOL_SPEC_BYTES and CLIENT_INSTRUCTIONS). Core refuses a larger manifest with invalid_manifest and every
     * turn fails, so registration checks them first (manifestProblem). Add actions to an existing tool before a new tool.
     */
    public const MAX_CORE_TOOLS = 32;
    public const MAX_CORE_DESCRIPTION = 4096;
    public const MAX_CORE_SCHEMA_BYTES = 16384;
    public const MAX_CORE_INSTRUCTIONS = 16384;
    /** The most console commands one answer may run. */
    public const MAX_CONSOLE_COMMANDS = 20;
    /** The most characters one console command may have. */
    public const MAX_CONSOLE_LENGTH = 200;
    private const LOG_TOOLS = ['overview', 'read_log', 'trace_id', 'recent_llm_requests', 'llm_request'];
    private const VERBS = ['restart', 'start', 'stop'];
    // The CHIM server's own stack: stopping or restarting it from a CHIM turn would kill that turn mid-way.
    // chim4 is the id an older Core still uses for CHIM.
    private const OWN_STACK = ['apache', 'apache2', 'postgresql', 'postgres', 'chim', 'chim4'];
    private const WRITE_KEYWORDS = ['insert', 'update', 'delete', 'with', 'merge'];
    private const MAX_SQL_CHARS = 8000;
    private const MAX_QUERY_ROWS = 100;
    private const MAX_TEXT_CHARS = 12000;
    private const QUERY_TIMEOUT_SECONDS = 20;
    private const API_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    private const API_TIMEOUT_SECONDS = 60;
    // Where chim_api reaches this server when the request it runs in does not say (both assistant routes are HTTP).
    private const API_FALLBACK_BASE = 'http://127.0.0.1:8100/chim/api/v1';
    // chim_source reads only the server's code: never its config (secrets), dependencies, logs, cache or data.
    private const SOURCE_DIRS = ['api', 'bin', 'core', 'drivers', 'lib', 'managers', 'plugins', 'resources', 'tools', 'ui', 'workers'];
    private const SOURCE_EXTENSIONS = ['php', 'twig', 'js', 'css', 'md', 'sql', 'json', 'txt'];
    private const SOURCE_MAX_MATCHES = 60;
    private const SOURCE_READ_LINES = 200;
    // A service operation inside a turn waits at most this long for Core's outcome.
    private const OPERATION_WAIT_SECONDS = 90;
    // The model's names of the game actions, mapped to the narrator actions the plugin runs.
    private const GAME_ACTIONS = [
        'give_item' => NarratorActions::SPAWN_ITEM,
        'give_gold' => NarratorActions::GIVE_GOLD,
        'teleport' => NarratorActions::TELEPORT,
    ];

    /**
     * Describes the tools of one turn for the system prompt; game_action only for a game that can run it.
     *
     * @param array{surface: string, game_actions?: bool, console?: bool} $context
     * @return array<string, array{description: string, args: array<string, string>}>
     */
    public static function definitions(array $context): array
    {
        $tools = [
            'distro_status' => ['description' => 'DwemerDistro summary: installed servers, branches, services and their state.', 'args' => ['product' => 'optional: herika, stobe, dialectic, lorkhan or reign (CHIM itself: chim_server)']],
            'distro_health' => ['description' => 'Health checks of the distro or one server (ports, processes, database).', 'args' => ['product' => 'optional server id']],
            'distro_inventory' => ['description' => 'Installed components (TTS, STT, LLM helpers, MCP) with versions and ports.', 'args' => []],
            'service_list' => ['description' => 'Services the distro can report on, with their verbs.', 'args' => []],
            'service_status' => ['description' => 'Live state of one service (process, ports).', 'args' => ['service' => 'service id from service_list']],
            'distro_logs' => ['description' => 'Recent lines of a server, apache or postgres log, optionally filtered.', 'args' => ['source' => 'server id, apache or postgres', 'lines' => '1-200, default 60', 'query' => 'optional plain text filter']],
            'operation_targets' => ['description' => 'Services and components service_operation can restart, start or stop.', 'args' => []],
            'chim_settings' => ['description' => 'Every CHIM setting with its key, type and current value.', 'args' => ['query' => 'optional text the key must contain, such as "tts" or "llm.background"; also adds descriptions']],
            'chim_connectors' => ['description' => 'Saved connectors of one kind with id, label, driver, model, endpoint and API badge id (the keys are in core_api_badge).', 'args' => ['kind' => 'llm, tts or stt']],
            'chim_server' => ['description' => 'CHIM server version and protocol.', 'args' => []],
            'server_logs' => ['description' => 'CHIM server log tools: overview, read_log {log, lines, query}, trace_id {id}, recent_llm_requests, llm_request {id}.', 'args' => ['tool' => 'one of overview, read_log, trace_id, recent_llm_requests, llm_request', 'args' => 'object of that tool\'s arguments']],
            'chim_pages' => ['description' => 'Where things are in the CHIM web UI and how to act on any page.', 'args' => []],
            'chim_source' => [
                'description' => 'Reads the CHIM server\'s own code (api, ui, managers, core and the other code folders; never config, logs or data).'
                    . ' search finds a text in every file, such as a route ("edit/narrators"), a page script ("narrators-roster"), "X-Chim-Request" or a default value;'
                    . ' path reads ' . self::SOURCE_READ_LINES . ' lines of one file from line start. Use it to learn what a page shows and sends: its API route, method,'
                    . ' JSON body and X-Chim-Request marker (ui/assets/<page>.js, api/routes.php, api/v1/...), and where a value is stored or defaulted.',
                'args' => ['search' => 'text to find (case-insensitive)', 'path' => 'or a file path relative to the server folder, such as ui/assets/narrators-roster.js', 'start' => 'optional first line for path, default 1'],
            ],
            'chim_api' => [
                'description' => 'CHANGE (except GET): calls any CHIM web API route exactly as a CHIM web page does, so you can do anything the pages can:'
                    . ' read a page\'s data with GET, then save, create, delete, test, generate or import with the method and body the page uses.'
                    . ' Read current state with GET before changes. For prompts use GET prompt-templates (search with query, follow next_offset), then GET prompt-templates/<id>.'
                    . ' For other pages find the route, method, body and marker with chim_source first.',
                'args' => [
                    'method' => 'GET, POST, PUT, PATCH or DELETE (GET when left out without a body)',
                    'path' => 'route after /api/v1/, with any query string, such as edit/narrators?playthrough=<id>',
                    'body' => 'optional JSON object, exactly as the page sends it',
                    'query' => 'optional search text for GET prompt-templates (id, name, feature or purpose)',
                    'offset' => 'continue a prompt list or long detail at next_offset with the same path and query',
                    'if_match' => 'exact quoted etag from the matching prompt slot for PUT or DELETE',
                    'marker' => 'the X-Chim-Request value the page sends for this route, when it sends one',
                ],
            ],
            'db_schema' => ['description' => 'The CHIM database: every table with its column count, or the columns of one table.', 'args' => ['table' => 'optional table name, to list its columns (name, type, nullable, default)']],
            'sql_read' => ['description' => 'Runs one read-only query (SELECT) on the CHIM PostgreSQL database and returns up to ' . self::MAX_QUERY_ROWS . ' rows. Check column names with db_schema first.', 'args' => ['sql' => 'one SELECT statement']],
            'export_csv' => [
                'description' => 'On the web, attach a requested CSV report to this chat. Use db_schema first and select only the requested columns and rows. Up to 50,000 rows and 16 MiB. Returns a count, not the data.',
                'args' => ['sql' => 'one read-only SELECT statement with descriptive column aliases'],
            ],
            'set_setting' => ['description' => 'CHANGE: sets any CHIM setting, at once.', 'args' => ['key' => 'setting key from chim_settings', 'value' => 'new value of the setting\'s type; null removes the stored value']],
            'sql_write' => ['description' => 'CHANGE: runs one INSERT, UPDATE or DELETE on the CHIM database, at once, and returns the affected row count. Never CREATE, ALTER, DROP or TRUNCATE.', 'args' => ['sql' => 'one INSERT, UPDATE or DELETE statement']],
            'service_operation' => ['description' => 'CHANGE: restarts, starts or stops a distro service or component through DwemerDistro, at once (use operation_targets first).', 'args' => ['target' => 'target id from operation_targets', 'verb' => 'restart, start or stop']],
            'npc_plan' => [
                'description' => 'NPC errands; "npc_plan create" means action create. create (CHANGE) gives one NPC an errand of 1-' . NpcPlanValidator::MAX_STEPS . ' steps that it carries out in the game, one after another,'
                    . ' while the player keeps playing. The NPC must be loaded for most steps; spawned NPCs and player followers cannot run plans.'
                    . ' Compose lively, believable errands: walk somewhere, say something there, linger, deliver a note, come back to the player.'
                    . ' Step types: travel {place}; stay {place, minutes} (walks there, then lingers); wait {minutes} (the NPC goes about its day);'
                    . ' say {text, mode} (mode "line" speaks text exactly; mode "improvise" lets the NPC voice its own line about text);'
                    . ' approach {actor_name} (walks up to an actor near the NPC, or "player"; an actor other than the player must be within about'
                    . ' 1000 units, so put a travel step to their place first; an NPC inside a building cannot walk to an actor outside it or in another'
                    . ' building, so put a travel step to the place of the target first too); give {actor_name, note {title, body}} hands over a written note,'
                    . ' or give {actor_name, item, count} an item the NPC carries (it walks up to the recipient first); follow_player (the NPC then follows the player).'
                    . ' A place is a name from the location catalogue, such as "The Bannered Mare" or "Dragonsreach"; an unclear name is refused with the matches.'
                    . ' Minutes are game minutes, 1-' . NpcPlanValidator::MAX_MINUTES . '. Optional on every step: on_fail skip, abort or retry; retries 0-' . NpcPlanValidator::MAX_RETRIES
                    . '; timeout_minutes for steps that move (defaults: travel and stay 360, approach and give 60). Tell the player the plan in a sentence or two.'
                    . ' status: how a plan is going, its status and each step\'s state and reason. cancel (CHANGE): stops a plan at once; the NPC goes back to its own routine.',
                'args' => [
                    'action' => 'create, status or cancel',
                    'npc' => 'name of the NPC (or its character id); for status or cancel it picks the NPC\'s newest or active plan',
                    'steps' => 'create: list of step objects, for example [{"type":"travel","place":"The Bannered Mare"},{"type":"say","text":"Drinks are on me tonight!"},{"type":"stay","place":"The Bannered Mare","minutes":60}]',
                    'replace' => 'create: optional true to cancel the NPC\'s current plan and start this one',
                    'plan_id' => 'status or cancel: plan id from create',
                ],
            ],
            'npc_script' => [
                'description' => 'NPC scripts: any Papyrus calls, console lines and NPC plan steps, with variables, if/else, loops, waiting for a condition and'
                    . ' NPCs acting in parallel (brawls, summoned NPCs, dances, timed scenes). "npc_script run" means action run. Read help first.'
                    . ' run (CHANGE): runs a program, or a saved script by use and args. status: a script\'s status, threads, variables and log; with no'
                    . ' script_id or name, lists the scripts. cancel (CHANGE): stops a script at once and lets its NPCs go. help {topic}: the language.'
                    . ' save (CHANGE): saves a named script with parameters to run again in any save (help topic saved first). list: the saved scripts.'
                    . ' show {name}: one saved script. delete (CHANGE) {name}: deletes a saved script and every trigger that runs it.',
                'args' => [
                    'action' => 'run, status, cancel, help, save, list, show or delete',
                    'program' => 'run or save: list of script nodes (see help); in save, {param: "name"} stands for an argument',
                    'use' => 'run: or the name of a saved script to run',
                    'args' => 'run with use: parameter name => value',
                    'name' => 'run: optional short name to find it again; status or cancel: or the script\'s name; save, show or delete: the saved script\'s name',
                    'script_id' => 'status or cancel: id from run',
                    'actors' => 'run: optional list of more NPC names whose daily schedule waits while it runs',
                    'cleanup' => 'run: optional true: references it placed are disabled and deleted when it ends',
                    'replace' => 'run: optional true to cancel a running script of the same name; save: optional true to overwrite one of that name',
                    'topic' => 'help: language (default; nodes, values, conditions, limits), powers (decisions, model answers, memories, events, narration, actor states), papyrus (common signatures), examples, saved, triggers or share (making them a plugin)',
                    'description' => 'save: what it does',
                    'params' => 'save: list of {name, type, default, description?}; type string, int, float, bool, actor, form or place',
                ],
            ],
            'npc_trigger' => [
                'description' => 'Script triggers of this save; "npc_trigger add" means action add. add (CHANGE): runs a saved NPC script when something happens'
                    . ' (read npc_script help topic triggers first). list: the triggers with what each last did, ' . NpcScriptTriggers::LIST_PAGE . ' a page. edit (CHANGE): changes a trigger in place,'
                    . ' keeping its id, runs and history. remove (CHANGE): removes a trigger;'
                    . ' a plugin\'s trigger is switched off in this save and its plugin keeps it.',
                'args' => [
                    'action' => 'add, list, edit or remove',
                    'event' => 'add: enter, time, combat_start, combat_end, sees, dialogue, event (any context event type), memory, diary or script_finished',
                    'filter' => 'add: the event\'s filter, such as {place}, {hour} or {type, where}; edit: optional new filter for the same event',
                    'script' => 'add: saved script name', 'args' => 'add, edit: parameter name => value; "{{field}}" puts in a value of the event', 'once' => 'add, edit: optional true: fires one time only',
                    'cooldown_minutes' => 'add, edit: optional game minutes between firings',
                    'trigger_id' => 'edit, remove: id from list',
                    'offset' => 'list: optional, skip this many (the next page when more is true)',
                    'plugin' => 'list: optional plugin id, or "none" for triggers no plugin owns',
                ],
            ],
            'papyrus_describe' => ['description' => 'Live Papyrus signatures from the running game: one function, or every function a script declares (mods included).', 'args' => ['script' => 'Papyrus script name such as Actor', 'function' => 'optional function name']],
        ];
        if ($context['surface'] === 'game' && ($context['game_actions'] ?? false) === true) {
            $tools['game_action'] = [
                'description' => 'CHANGE: does one thing for the player in the game as your answer is shown: give an item, give gold or move the player to a discovered place. At most one per answer.',
                'args' => [
                    'action' => 'give_item, give_gold or teleport',
                    'item' => 'for give_item, one of: ' . implode(', ', array_column(NarratorActions::ITEM_CATALOG, 'name')),
                    'count' => 'for give_item, 1-' . NarratorActions::MAX_COUNT,
                    'amount' => 'for give_gold, 1-' . NarratorActions::MAX_AMOUNT,
                    'place' => 'for teleport, the name of a discovered place; when it is not known, use the console tool with coc instead',
                ],
            ];
        }
        if ($context['surface'] === 'game' && ($context['console'] ?? false) === true) {
            $tools['console'] = [
                'description' => 'CHANGE: runs Skyrim console commands, any command at all, in order as your answer is shown, exactly as if typed in the'
                    . ' game console with nothing selected. Name the reference explicitly (player.additem, player.placeatme). Calls add up to '
                    . self::MAX_CONSOLE_COMMANDS . ' commands per answer. Form IDs: look items up first; for items of the loaded game,'
                    . ' core_item_description and core_item_description_custom have (plugin, baseid, name) and core_game_files'
                    . ' has (canonical_name, is_light, formid_prefix), so the console ID is formid_prefix || right(baseid, 6), or'
                    . ' formid_prefix || right(baseid, 3) when is_light (sql_read, join on plugin = canonical_name, formid_prefix not empty);'
                    . ' core_npc_actor has known NPCs (plugin, refid, base_plugin, base_formid) in the same local form (an empty plugin'
                    . ' means refid is already the full ID).',
                'args' => ['commands' => 'list of 1-' . self::MAX_CONSOLE_COMMANDS . ' console commands, one line of at most ' . self::MAX_CONSOLE_LENGTH . ' characters each'],
            ];
        }

        return $tools;
    }

    /**
     * Runs one tool call of a turn within the per-answer limits and records its step in the transcript.
     *
     * One answer collects at most one game action and MAX_CONSOLE_COMMANDS console commands. DwemerDistro's tool
     * callbacks (AssistantRelay) keep $collected per turn.
     *
     * @param array<mixed> $args
     * @param array{surface: string, game_actions?: bool, console?: bool} $context
     * @param array{game_action: ?array<string, mixed>, console: list<string>, changed: bool} $collected
     * @param (\Closure(string, array<mixed>, array<string, mixed>): array{summary: string, text: string, ok?: bool, game_action?: array<string, mixed>, console?: list<string>})|null $call Replaces call() in tests.
     * @return array{ok: bool, text: string, collected: array{game_action: ?array<string, mixed>, console: list<string>, changed: bool}}
     */
    public static function step(string $conversationId, string $turnId, string $tool, array $args, array $context, array $collected, ?\Closure $call = null): array
    {
        $definitions = self::definitions($context);
        if (!array_key_exists($tool, $definitions) && in_array($tool, ['game_action', 'console'], true)) {
            return ['ok' => false, 'text' => "Refused: {$tool} works only when the player talks from inside Skyrim, with a game that can run it.", 'collected' => $collected];
        }
        if (!array_key_exists($tool, $definitions)) {
            AssistantStore::addMessage($conversationId, $turnId, 'tool', 'Asked for an unknown tool');

            return ['ok' => false, 'text' => 'Unknown tool. Use one of: ' . implode(', ', array_keys($definitions)) . '.', 'collected' => $collected];
        }
        if ($tool === 'game_action' && $collected['game_action'] !== null) {
            return ['ok' => false, 'text' => 'Refused: one game action per answer, and this answer already has one.', 'collected' => $collected];
        }
        if ($tool === 'console' && is_array($args['commands'] ?? null)
            && count($collected['console']) + count($args['commands']) > self::MAX_CONSOLE_COMMANDS) {
            return ['ok' => false, 'text' => 'Refused: at most ' . self::MAX_CONSOLE_COMMANDS . ' console commands per answer; ' . count($collected['console']) . ' are already sent.', 'collected' => $collected];
        }
        try {
            $result = $call !== null ? $call($tool, $args, $context) : self::call($tool, $args, $context, $conversationId);
        } catch (InvalidArgumentException $exception) {
            AssistantStore::addMessage($conversationId, $turnId, 'tool', 'Refused: ' . mb_substr($exception->getMessage(), 0, 200, 'UTF-8'));

            return ['ok' => false, 'text' => 'Refused: ' . $exception->getMessage(), 'collected' => $collected];
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'AssistantTools', 'tool_failed (' . $tool . ', ' . $exception::class . ')');
            AssistantStore::addMessage($conversationId, $turnId, 'tool', 'Could not read ' . $tool);

            return ['ok' => false, 'text' => 'The tool could not be read right now.', 'collected' => $collected];
        }
        if (($result['ok'] ?? true) === false) {
            AssistantStore::addMessage($conversationId, $turnId, 'tool', 'Failed: ' . mb_substr($result['summary'], 0, 200, 'UTF-8'), ['tool' => $tool]);

            return ['ok' => false, 'text' => $result['text'], 'collected' => $collected];
        }
        // A GET through chim_api only reads (a method left out without a body is a GET).
        $apiMethod = strtoupper(trim((string) ($args['method'] ?? '')));
        $change = (in_array($tool, self::CHANGE_TOOLS, true) || in_array($args['action'] ?? null, self::CHANGE_ACTIONS[$tool] ?? [], true))
            && !($tool === 'chim_api' && ($apiMethod === 'GET' || ($apiMethod === '' && !isset($args['body']))));
        $collected['changed'] = $collected['changed'] || $change;
        if (isset($result['game_action'])) {
            $collected['game_action'] = $result['game_action'];
        }
        if (isset($result['console'])) {
            $collected['console'] = [...$collected['console'], ...$result['console']];
        }
        $data = ['tool' => $tool];
        if (isset($result['csv'])) {
            $data['csv'] = $result['csv'];
        }
        $prefix = isset($data['csv']) ? '' : ($change ? 'Did: ' : 'Checked: ');
        AssistantStore::addMessage($conversationId, $turnId, 'tool', $prefix . mb_substr($result['summary'], 0, 200, 'UTF-8'), $data);

        return ['ok' => true, 'text' => $result['text'], 'collected' => $collected];
    }

    /**
     * Describes every tool as a JSON object schema for DwemerDistro's tool manifest. game_action and console are
     * declared too; they refuse outside a game turn that can run them.
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>}>
     */
    public static function schemas(): array
    {
        $types = [
            'lines' => ['type' => 'integer'], 'count' => ['type' => 'integer'], 'amount' => ['type' => 'integer'],
            'commands' => ['type' => 'array', 'items' => ['type' => 'string']], 'args' => ['type' => 'object'],
            'steps' => ['type' => 'array', 'minItems' => 1, 'maxItems' => NpcPlanValidator::MAX_STEPS, 'items' => ['type' => 'object', 'required' => ['type'], 'properties' => [
                'type' => ['type' => 'string', 'enum' => NpcPlanValidator::TYPES], 'place' => ['type' => 'string'], 'minutes' => ['type' => 'integer'],
                'text' => ['type' => 'string'], 'mode' => ['type' => 'string', 'enum' => ['line', 'improvise']], 'actor_name' => ['type' => 'string'],
                'item' => ['type' => 'string'], 'count' => ['type' => 'integer'],
                'note' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string'], 'body' => ['type' => 'string']]],
                'on_fail' => ['type' => 'string', 'enum' => ['skip', 'abort', 'retry']], 'retries' => ['type' => 'integer'], 'timeout_minutes' => ['type' => 'integer'],
            ]]],
            'replace' => ['type' => 'boolean'],
            // npc_script run: the nodes are checked by NpcScriptValidator, which names the path of a bad one.
            'program' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'object', 'required' => ['type'], 'properties' => ['type' => ['type' => 'string']]]],
            'actors' => ['type' => 'array', 'items' => ['type' => 'string']], 'cleanup' => ['type' => 'boolean'],
            'body' => ['type' => 'object'], 'start' => ['type' => 'integer'],
            // npc_script save and npc_trigger add: checked by NpcScriptLibrary and NpcScriptTriggers.
            'params' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['name', 'type', 'default'], 'properties' => [
                'name' => ['type' => 'string'], 'type' => ['type' => 'string', 'enum' => NpcScriptLibrary::TYPES], 'default' => ['description' => 'a value of the parameter type'], 'description' => ['type' => 'string'],
            ]]],
            'event' => ['type' => 'string', 'enum' => NpcScriptTriggers::EVENTS], 'filter' => ['type' => 'object'], 'once' => ['type' => 'boolean'],
            'cooldown_minutes' => ['type' => 'integer'], 'offset' => ['type' => 'integer'],
            // A setting's value has the setting's own type, or null.
            'value' => [],
        ];
        $schemas = [];
        foreach (self::definitions(['surface' => 'game', 'game_actions' => true, 'console' => true]) as $tool => $definition) {
            $properties = [];
            foreach ($definition['args'] as $arg => $description) {
                $properties[$arg] = ($arg === 'action' && isset(self::ACTIONS[$tool]) ? ['type' => 'string', 'enum' => self::ACTIONS[$tool]] : ($types[$arg] ?? ['type' => 'string']))
                    + ['description' => $description];
            }
            $schema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties];
            if ($tool === 'export_csv') {
                $schema['required'] = ['sql'];
            } elseif (isset(self::ACTIONS[$tool])) {
                $schema['required'] = ['action'];
            }
            $schemas[] = [
                'name' => $tool,
                'description' => $definition['description'] . (in_array($tool, ['game_action', 'console'], true) ? ' Only when the player talks from inside Skyrim.' : ''),
                'inputSchema' => $schema,
            ];
        }

        return $schemas;
    }

    /**
     * Says why DwemerDistro Core would refuse this tool manifest (too many tools, a description or schema too long,
     * instructions too long), or null when it fits Core's limits.
     *
     * @param list<array{name: string, description: string, inputSchema: array<string, mixed>}> $tools
     */
    public static function manifestProblem(array $tools, string $instructions): ?string
    {
        if (count($tools) > self::MAX_CORE_TOOLS) {
            return 'CHIM has ' . count($tools) . ' assistant tools and DwemerDistro takes at most ' . self::MAX_CORE_TOOLS . '.';
        }
        foreach ($tools as $tool) {
            if (strlen($tool['description']) > self::MAX_CORE_DESCRIPTION) {
                return "The description of the assistant tool {$tool['name']} is longer than DwemerDistro takes (" . self::MAX_CORE_DESCRIPTION . ' characters).';
            }
            if (strlen((string) json_encode($tool['inputSchema'])) > self::MAX_CORE_SCHEMA_BYTES) {
                return "The arguments of the assistant tool {$tool['name']} are larger than DwemerDistro takes (" . self::MAX_CORE_SCHEMA_BYTES . ' bytes).';
            }
        }

        return strlen($instructions) > self::MAX_CORE_INSTRUCTIONS
            ? 'The assistant instructions are longer than DwemerDistro takes (' . self::MAX_CORE_INSTRUCTIONS . ' characters).' : null;
    }

    /**
     * Runs one tool and returns its transcript summary and model text; a game action also returns its result, and console its commands.
     *
     * @param array<mixed> $args
     * @param array{surface: string, game_actions?: bool, console?: bool} $context
     * @return array{summary: string, text: string, ok?: bool, csv?: array, game_action?: array<string, mixed>, console?: list<string>}
     * @throws InvalidArgumentException For an unknown tool or bad arguments.
     */
    public static function call(string $tool, array $args, array $context, ?string $conversationId = null): array
    {
        // An action tool runs the handler of its action, with the same arguments.
        if (isset(self::ACTIONS[$tool])) {
            $action = $args['action'] ?? null;
            if (!in_array($action, self::ACTIONS[$tool], true)) {
                throw new InvalidArgumentException("{$tool} needs action: one of " . implode(', ', self::ACTIONS[$tool]) . '.');
            }
            $tool .= '_' . $action;
        }

        return match ($tool) {
            'distro_status' => self::distro('status', self::optionalProduct($args), 'distro status'),
            'distro_health' => self::distro('health', self::optionalProduct($args), 'distro health'),
            'distro_inventory' => self::distro('inventory', [], 'distro inventory'),
            'service_list' => self::distro('service', ['list'], 'service list'),
            'service_status' => self::distro('service', ['status', self::serviceId($args['service'] ?? null)], 'service ' . self::serviceId($args['service'] ?? null)),
            'distro_logs' => self::logs($args),
            'operation_targets' => self::targets(),
            'chim_settings' => self::settings($args['query'] ?? null),
            'chim_connectors' => self::connectors($args['kind'] ?? null),
            'chim_server' => ['summary' => 'CHIM server version', 'text' => json_encode(ServerBuild::healthFields()['server'] ?? [], JSON_UNESCAPED_SLASHES) ?: '{}'],
            'server_logs' => self::serverLogs($args),
            'chim_pages' => ['summary' => 'Page map', 'text' => self::pages()],
            'chim_source' => self::source($args),
            'chim_api' => self::api($args, $context['surface']),
            'db_schema' => self::schema($args['table'] ?? null),
            'sql_read' => self::sqlRead($args['sql'] ?? null),
            'export_csv' => self::exportCsv($args['sql'] ?? null, $context['surface'], $conversationId),
            'set_setting' => self::setSetting($args, $context['surface']),
            'sql_write' => self::sqlWrite($args['sql'] ?? null, $context['surface']),
            'service_operation' => self::serviceOperation($args, $context['surface']),
            'game_action' => self::gameAction($args, $context),
            'console' => self::console($args['commands'] ?? null, $context),
            'npc_plan_create' => self::npcPlanCreate($args, $context['surface']),
            'npc_plan_status' => self::npcPlanStatus($args),
            'npc_plan_cancel' => self::npcPlanCancel($args, $context['surface']),
            'npc_script_run' => self::npcScriptRun($args, $context['surface']),
            'npc_script_status' => self::npcScriptStatus($args),
            'npc_script_cancel' => self::npcScriptCancel($args, $context['surface']),
            'npc_script_help' => ['summary' => 'NPC script help', 'text' => NpcScripts::help($args['topic'] ?? null)],
            'npc_script_save' => self::npcScriptSave($args, $context['surface']),
            'npc_script_list' => ['summary' => 'Saved NPC scripts', 'text' => self::forModel(['scripts' => NpcScriptLibrary::create()->list()])],
            'npc_script_show' => ['summary' => 'Saved NPC script', 'text' => self::forModel(array_diff_key(NpcScriptLibrary::create()->show($args['name'] ?? null), ['def_id' => true]))],
            'npc_script_delete' => self::npcScriptDelete($args, $context['surface']),
            'npc_trigger_add' => self::npcTriggerAdd($args, $context['surface']),
            'npc_trigger_list' => self::npcTriggerList($args),
            'npc_trigger_edit' => self::npcTriggerEdit($args, $context['surface']),
            'npc_trigger_remove' => self::npcTriggerRemove($args, $context['surface']),
            'papyrus_describe' => self::papyrusDescribe($args),
            default => throw new InvalidArgumentException('Unknown tool.'),
        };
    }

    /**
     * Runs a ddistro read.
     *
     * @param list<string> $rest
     * @return array{summary: string, text: string, ok?: bool}
     */
    private static function distro(string $command, array $rest, string $summary): array
    {
        if (!DistroCli::available()) {
            return ['ok' => false, 'summary' => ucfirst($summary) . ' (DwemerDistro tools not found)', 'text' => 'DwemerDistro Core tools are not installed here, so distro state cannot be read. Answer from the CHIM tools or tell the user to update DwemerDistro.'];
        }
        try {
            $data = DistroCli::read([$command, ...$rest]);
        } catch (RuntimeException $exception) {
            return ['ok' => false, 'summary' => ucfirst($summary) . ' (failed)', 'text' => 'The distro read failed: ' . $exception->getMessage()];
        }

        return ['summary' => ucfirst($summary), 'text' => DistroCli::forModel($data)];
    }

    /**
     * Reads recent log lines of a server or shared log.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string, ok?: bool}
     */
    private static function logs(array $args): array
    {
        $source = $args['source'] ?? null;
        if (!is_string($source) || !in_array($source, [...DistroCli::PRODUCTS, 'apache', 'postgres'], true)) {
            throw new InvalidArgumentException('source must be a server id, apache or postgres.');
        }
        $lines = $args['lines'] ?? 60;
        if (!is_int($lines) || $lines < 1 || $lines > 200) {
            $lines = 60;
        }
        $rest = [$source, '--lines', (string) $lines];
        $query = $args['query'] ?? null;
        if (is_string($query) && trim($query) !== '') {
            $query = trim(preg_replace('/[^A-Za-z0-9_.:\- ]/', ' ', $query) ?? '');
            if ($query !== '') {
                $rest[] = '--query';
                $rest[] = mb_substr($query, 0, 120);
            }
        }

        return self::distro('logs', $rest, "{$source} log, last {$lines} lines");
    }

    /**
     * Lists change targets from Core's typed operations, or explains why service changes are unavailable.
     *
     * @return array{summary: string, text: string, ok?: bool}
     */
    private static function targets(): array
    {
        if (CoreOperations::available()) {
            try {
                return ['summary' => 'Changeable targets', 'text' => DistroCli::forModel(CoreOperations::targets())];
            } catch (RuntimeException $exception) {
                return ['ok' => false, 'summary' => 'Changeable targets (failed)', 'text' => 'Could not list targets: ' . $exception->getMessage()];
            }
        }

        return [
            'ok' => false, 'summary' => 'Changeable targets (distro changes unavailable)',
            'text' => 'This DwemerDistro does not offer the typed operations endpoint for CHIM yet (' . (CoreOperations::unavailableReason() ?? 'unknown')
                . '). Settings and database rows can still be changed. For services, tell the user to update DwemerDistro or use the DwemerDistro launcher.',
        ];
    }

    /**
     * Lists every published CHIM setting with its current value, or only the keys containing $query.
     *
     * Values are shown as stored, secrets included. A query also adds each setting's description.
     *
     * @return array{summary: string, text: string}
     */
    private static function settings(mixed $query): array
    {
        $config = new ConfigManager();
        $query = is_string($query) ? strtolower(trim($query)) : '';
        $definitions = array_values(array_filter(
            $config->definitions(),
            static fn (array $definition): bool => $query === '' || str_contains($definition['key'], $query)
        ));
        $values = $definitions === [] ? [] : $config->getMany(...array_column($definitions, 'key'));
        $rows = array_map(static fn (array $definition): array => [
            'key' => $definition['key'],
            'type' => $definition['type'],
            'value' => $values[$definition['key']] ?? null,
        ] + ($query === '' ? [] : ['description' => $definition['description']]), $definitions);

        return ['summary' => 'CHIM settings' . ($query === '' ? '' : " matching {$query}"), 'text' => self::forModel([
            'settings' => $rows,
            'note' => 'Connector values are connector ids (chim_connectors). Narrow with query when the list is clipped.',
        ])];
    }

    /**
     * Lists saved connectors of one kind with their endpoint and API badge id.
     *
     * @return array{summary: string, text: string}
     */
    private static function connectors(mixed $kind): array
    {
        $rows = match ($kind) {
            'llm' => array_map(static fn (LlmConnector $c): array => [
                'id' => $c->getId(), 'label' => $c->getLabel(), 'driver' => $c->getDriver(), 'model' => $c->getModel(),
                'url' => $c->getUrl(), 'api_badge_id' => $c->getApiBadgeId(),
            ], LlmConnector::listAll()),
            'tts' => array_map(static fn (TtsConnector $c): array => [
                'id' => $c->getId(), 'label' => $c->getLabel(), 'driver' => $c->getDriver(), 'url' => $c->getUrl(), 'api_badge_id' => $c->getApiBadgeId(),
            ], TtsConnector::listAll()),
            'stt' => self::sttConnectors(),
            default => throw new InvalidArgumentException('kind must be llm, tts or stt.'),
        };

        return ['summary' => strtoupper((string) $kind) . ' connectors', 'text' => self::forModel(['connectors' => array_slice($rows, 0, 60)])];
    }

    /**
     * Lists the STT connectors by probing small ids (there is no list call for them).
     *
     * @return list<array<string, mixed>>
     */
    private static function sttConnectors(): array
    {
        $rows = [];
        for ($id = 1; $id <= 40; $id++) {
            $connector = SttConnector::findById($id);
            if ($connector !== null) {
                $rows[] = ['id' => $id, 'driver' => $connector->getDriver(), 'url' => $connector->getUrl(), 'api_badge_id' => $connector->getApiBadgeId()];
            }
        }

        return $rows;
    }

    /**
     * Runs one of the CHIM server log tools.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function serverLogs(array $args): array
    {
        $tool = $args['tool'] ?? null;
        if (!is_string($tool) || !in_array($tool, self::LOG_TOOLS, true)) {
            throw new InvalidArgumentException('tool must be one of ' . implode(', ', self::LOG_TOOLS) . '.');
        }
        $inner = is_array($args['args'] ?? null) ? $args['args'] : [];
        $result = ServerLogTools::call($tool, $inner);

        return ['summary' => 'Server logs: ' . $result['summary'], 'text' => LogRedactor::redact($result['text'])];
    }

    /**
     * Lists the database tables, or the columns of one table, from information_schema.
     *
     * @return array{summary: string, text: string, ok?: bool}
     */
    private static function schema(mixed $table): array
    {
        if ($table === null || $table === '') {
            return ['summary' => 'Database tables', 'text' => self::forModel(['tables' => AssistantStore::schemaTables()])];
        }
        if (!is_string($table)) {
            throw new InvalidArgumentException('table must be a table name.');
        }
        $columns = AssistantStore::schemaColumns($table);
        if ($columns === []) {
            return ['ok' => false, 'summary' => "Table {$table} (not found)", 'text' => 'No table with that name. Call db_schema without a table to list them.'];
        }

        return ['summary' => "Table {$table}", 'text' => self::forModel(['table' => $table, 'columns' => $columns])];
    }

    /** Keep the download token in the widget's tool message, separate from the response sent to Core. */
    private static function exportCsv(mixed $sql, string $surface, ?string $conversationId): array
    {
        if ($surface !== 'web' || $conversationId === null) {
            throw new InvalidArgumentException('Request the CSV in the CHIM web Assistant to download it.');
        }
        try {
            $csv = AssistantCsv::create($conversationId, self::statement($sql), self::QUERY_TIMEOUT_SECONDS);
        } catch (DbalException $exception) {
            // Database error details can contain values from the report. Keep them out of chat and Core.
            $reason = str_contains($exception->getMessage(), 'SQLSTATE[57014]')
                ? 'CSV export timed out. Narrow the query.'
                : 'The database refused the CSV query. Check table and column names with db_schema and use one read-only SELECT.';
            throw new InvalidArgumentException($reason, 0, $exception);
        }
        $summary = 'CSV report · ' . $csv['rows'] . ($csv['rows'] === 1 ? ' row' : ' rows');

        return ['csv' => $csv, 'summary' => $summary, 'text' => $summary . '. Download CSV is available in this chat for 15 minutes.'];
    }

    /**
     * Runs the model's query read-only and returns its first rows; a database error goes back to the model.
     *
     * @return array{summary: string, text: string, ok?: bool}
     */
    private static function sqlRead(mixed $sql): array
    {
        $sql = self::statement($sql);
        try {
            $result = AssistantStore::readQuery($sql, self::MAX_QUERY_ROWS, self::QUERY_TIMEOUT_SECONDS);
        } catch (DbalException $exception) {
            return ['ok' => false, 'summary' => 'Query failed', 'text' => 'The database refused the query: ' . mb_substr($exception->getMessage(), 0, 600, 'UTF-8')];
        }
        $count = count($result['rows']) . ($result['more'] ? '+' : '');

        return ['summary' => "Query: {$count} rows", 'text' => self::forModel($result + [
            'note' => $result['more'] ? 'More rows exist; only the first ' . self::MAX_QUERY_ROWS . ' are shown. Use LIMIT, WHERE or count(*).' : null,
        ])];
    }

    /**
     * Runs the model's INSERT, UPDATE or DELETE at once and audits it; DDL and other statements are refused.
     *
     * @return array{summary: string, text: string, ok?: bool}
     */
    private static function sqlWrite(mixed $sql, string $surface): array
    {
        $sql = self::statement($sql);
        $keyword = preg_match('/^\s*([a-z]+)/i', $sql, $match) === 1 ? strtolower($match[1]) : '';
        if (!in_array($keyword, self::WRITE_KEYWORDS, true)) {
            throw new InvalidArgumentException('sql_write runs one INSERT, UPDATE or DELETE. Tables and columns are never created, altered, dropped or truncated; use sql_read to read.');
        }
        try {
            $affected = AssistantStore::writeQuery($sql, self::QUERY_TIMEOUT_SECONDS);
        } catch (DbalException $exception) {
            AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'sql_write', 'target' => $sql, 'outcome' => 'failed']);

            return ['ok' => false, 'summary' => 'Database change failed', 'text' => 'The database refused it; nothing changed: ' . mb_substr($exception->getMessage(), 0, 600, 'UTF-8')];
        }
        AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'sql_write', 'target' => $sql, 'outcome' => "{$affected} rows"]);

        return ['summary' => "Changed the database: {$affected} rows", 'text' => "Done. {$affected} rows affected."];
    }

    /**
     * Writes any CHIM setting at once (ConfigManager checks its type) and audits it.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function setSetting(array $args, string $surface): array
    {
        $key = $args['key'] ?? null;
        if (!is_string($key) || $key === '' || !array_key_exists('value', $args)) {
            throw new InvalidArgumentException('set_setting needs key and value.');
        }
        $config = new ConfigManager();
        $previous = $config->get($key);
        // A null value removes the stored value so the default applies again.
        $stored = $config->set($key, $args['value'], null, $args['value'] !== null);
        AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'set_setting', 'target' => $key, 'outcome' => 'saved']);

        return ['summary' => "Set {$key}", 'text' => self::forModel(['key' => $key, 'previous' => $previous, 'stored' => $stored, 'effective' => $config->get($key)])];
    }

    /**
     * Calls one CHIM web API route on this server, as a page of it would, and audits every call but a GET.
     *
     * A server-internal hop: it goes to this server's own loopback address with the page's Origin and marker, so the
     * route's own checks (SameOriginRequest) and save logic run unchanged. Assistant routes are refused, so a turn
     * cannot start or wait on another turn.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string, ok: bool}
     */
    private static function api(array $args, string $surface): array
    {
        $method = strtoupper(is_string($args['method'] ?? null) ? trim($args['method']) : '');
        // Models often leave the method out of a plain read; without a body that is a GET.
        if ($method === '' && !isset($args['body'])) {
            $method = 'GET';
        }
        $path = is_string($args['path'] ?? null) ? ltrim(trim($args['path']), '/') : '';
        $path = preg_replace('~^(?:.*?/)?api/v1/~', '', $path) ?? $path;
        // The refusal repeats what was sent, so the model can see and fix its mistake.
        $sent = mb_substr(json_encode(['method' => $args['method'] ?? null, 'path' => $args['path'] ?? null], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '', 0, 160, 'UTF-8');
        if (!in_array($method, self::API_METHODS, true)) {
            throw new InvalidArgumentException("chim_api needs method GET, POST, PUT, PATCH or DELETE; got {$sent}.");
        }
        if ($path === '' || preg_match('~^[A-Za-z0-9._/%:@,=+\~-]+(?:\?[^\s#]*)?$~', $path) !== 1 || str_contains($path, '..')) {
            throw new InvalidArgumentException("chim_api path must be a real route after /api/v1/ with ids filled in (no {placeholders} or spaces), such as edit/npc/7; got {$sent}.");
        }
        if (str_starts_with($path, 'assistant')) {
            throw new InvalidArgumentException('The assistant routes cannot be called from inside an assistant turn.');
        }
        $body = $args['body'] ?? null;
        if ($body !== null && !is_array($body)) {
            throw new InvalidArgumentException('body must be a JSON object.');
        }
        $marker = $args['marker'] ?? null;
        if ($marker !== null && $marker !== '' && (!is_string($marker) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $marker) !== 1)) {
            throw new InvalidArgumentException('marker must be the X-Chim-Request value the page sends, such as voice-preview.');
        }
        $base = self::apiBase();
        $origin = (string) preg_replace('~^(https?://[^/]+).*$~', '$1', $base);
        $headers = ['Accept: application/json', 'Content-Type: application/json', 'Origin: ' . $origin, 'Referer: ' . $origin . '/'];
        if (is_string($marker) && $marker !== '') {
            $headers[] = 'X-Chim-Request: ' . $marker;
        }
        $endpoint = explode('?', $path, 2)[0];
        $prompt = $endpoint === 'prompt-templates' || str_starts_with($endpoint, 'prompt-templates/');
        $offset = $args['offset'] ?? 0;
        $query = $args['query'] ?? '';
        if ($prompt && (!is_int($offset) || $offset < 0 || !is_string($query))) {
            throw new InvalidArgumentException('Use a text query and a nonnegative integer offset.');
        }
        // Forward only the single strong tag the editor read. The endpoint checks the slot, digest and revision.
        if (isset($args['if_match'])) {
            $etag = $args['if_match'];
            if (!$prompt || !in_array($method, ['PUT', 'DELETE'], true)
                || !is_string($etag) || preg_match('/^"pt[0-9]+-[a-z0-9_-]{1,128}"$/D', $etag) !== 1) {
                throw new InvalidArgumentException('if_match requires the quoted etag of the prompt slot being saved or reset.');
            }
            $headers[] = 'If-Match: ' . $etag;
        }
        $handle = curl_init($base . '/' . $path);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::API_TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($method !== 'GET' || $body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body ?? new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        }
        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        $route = $method . ' ' . strtok($path, '?');
        if (!is_string($response)) {
            if ($method !== 'GET') {
                AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'chim_api', 'target' => $route, 'outcome' => 'unreachable']);
            }

            return ['ok' => false, 'summary' => "{$route} (no answer)", 'text' => 'The CHIM server did not answer: ' . mb_substr($error, 0, 200, 'UTF-8')];
        }
        if ($method !== 'GET') {
            AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'chim_api', 'target' => $route, 'outcome' => (string) $status]);
        }
        $decoded = json_decode($response, true);
        $note = match (true) {
            $prompt && $status === 412 => 'The prompt changed. Stop and report the conflict. Never retry with a fresh tag automatically.',
            $prompt && $status === 428 => 'Read the template and send the matching slot etag in if_match.',
            $status === 403 => 'Forbidden: the route most likely needs the page\'s X-Chim-Request marker. Find it with chim_source (search the route or "X-Chim-Request" in the page script).',
            $status === 404 || $status === 405 => 'No such route or method. Check api/routes.php and the page script with chim_source.',
            $status >= 400 => 'The route refused the request; read its error and fix the body.',
            default => null,
        };

        if ($prompt && $status === 200 && is_array($decoded)) {
            $decoded = self::promptResponse($decoded, trim($query), $offset);
        }

        return ['ok' => $status >= 200 && $status < 300, 'summary' => "{$route}: {$status}",
            'text' => self::forModel(['status' => $status, 'response' => is_array($decoded) ? $decoded : mb_substr($response, 0, 2000, 'UTF-8'), 'note' => $note])];
    }

    /** Keep prompt results complete within the tool limit, without changing what the editor receives. */
    private static function promptResponse(array $catalog, string $query, int $offset): array
    {
        if (isset($catalog['written'])) {
            // Never suggest repeating a write to read the rest of its result.
            return ['written' => $catalog['written'], 'id' => $catalog['template']['id']];
        }
        if (isset($catalog['template'])) {
            // Keep the current wording and each slot's tag. Omit history and duplicate rendered text.
            foreach (['override', 'fixed', 'token_limit'] as $slot) {
                unset($catalog[$slot]['previous'], $catalog[$slot]['previous_wording_mode'], $catalog[$slot]['effective_block']);
            }
            $json = json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if ($offset === 0 && mb_strlen($json) <= self::MAX_TEXT_CHARS - 100) {
                return $catalog;
            }
            // A quote or backslash can double in size inside the outer JSON string.
            $chunk = mb_substr($json, $offset, intdiv(self::MAX_TEXT_CHARS - 200, 2));
            $next = $offset + mb_strlen($chunk);

            return ['detail_json' => $chunk, 'next_offset' => $next < mb_strlen($json) ? $next : null];
        }

        // Search the editor's catalog, including enabled plugin prompts.
        $matches = [];
        foreach ($catalog['templates'] as $entry) {
            $row = array_intersect_key($entry, array_flip(['id', 'label', 'feature', 'use', 'setting_key', 'owner_label']));
            if ($query !== '' && mb_stripos(implode(' ', $row), $query) === false) {
                continue;
            }
            $row['editable'] = $entry['editable'];
            $row['scope'] = isset($entry['setting_key']) ? 'global or profile' : ($entry['editable'] ? 'server' : 'read only');
            $row['override'] = $entry['override']['state'] ?? null;
            $row['fixed'] = $entry['fixed']['state'] ?? null;
            $matches[] = $row;
        }
        // Bound by encoded size as well as count so long descriptions cannot hide the continuation.
        $page = [];
        $remaining = self::MAX_TEXT_CHARS - 500;
        foreach (array_slice($matches, $offset, 20) as $row) {
            $remaining -= strlen(json_encode($row, JSON_THROW_ON_ERROR)) + 1;
            if ($remaining < 0) {
                if ($page === []) {
                    // Even an oversized plugin description must advance the cursor. Its detail has the full text.
                    $page[] = ['id' => $row['id']];
                }
                break;
            }
            $page[] = $row;
        }
        $next = $offset + count($page);

        return ['total' => count($matches), 'next_offset' => $next < count($matches) ? $next : null, 'templates' => $page];
    }

    /**
     * Returns this server's API base (scheme, loopback host, port and install folder) from the request the turn runs in.
     */
    private static function apiBase(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $port = (int) ($_SERVER['SERVER_PORT'] ?? 0);
        $at = strpos($uri, '/api/v1');
        if ($port < 1 || $at === false) {
            return self::API_FALLBACK_BASE;
        }
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
        $scheme = $https !== '' && $https !== 'off' ? 'https' : 'http';

        return $scheme . '://127.0.0.1:' . $port . substr($uri, 0, $at) . '/api/v1';
    }

    /**
     * Searches the server's code for a text, or reads lines of one file; config, logs, cache and data stay out.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function source(array $args): array
    {
        $root = dirname(__DIR__, 2);
        $path = $args['path'] ?? null;
        if (is_string($path) && trim($path) !== '') {
            $relative = ltrim(str_replace('\\', '/', trim($path)), '/');
            $relative = preg_replace('~^(?:.*?/)?server/~', '', $relative) ?? $relative;
            $file = realpath($root . '/' . $relative);
            $top = explode('/', $relative)[0];
            $shown = mb_substr($relative, 0, 120, 'UTF-8');
            // The server folder's own notes (AGENT.md, README.md) are readable too.
            $rootDoc = !str_contains($relative, '/') && strtolower(pathinfo($relative, PATHINFO_EXTENSION)) === 'md';
            if (!$rootDoc && !in_array($top, self::SOURCE_DIRS, true)) {
                throw new InvalidArgumentException("{$shown} is outside the readable folders (" . implode(', ', self::SOURCE_DIRS) . '); config, logs, cache and data stay closed.');
            }
            if ($file === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
                throw new InvalidArgumentException("{$shown} is not a file (paths are relative to the server folder, such as ui/assets/narration.js); use search to find it.");
            }
            if (!in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::SOURCE_EXTENSIONS, true)) {
                throw new InvalidArgumentException("{$shown} is not a code or text file.");
            }
            $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
            $start = max(1, is_int($args['start'] ?? null) ? $args['start'] : 1);
            $slice = array_slice($lines, $start - 1, self::SOURCE_READ_LINES, true);
            $numbered = implode("\n", array_map(static fn (int $i, string $line): string => ($i + 1) . ': ' . $line, array_keys($slice), $slice));
            $end = $start + count($slice) - 1;

            return ['summary' => "Read {$relative} ({$start}-{$end})", 'text' => mb_substr($relative . ' lines ' . $start . '-' . $end . ' of ' . count($lines) . "\n" . $numbered, 0, self::MAX_TEXT_CHARS, 'UTF-8')];
        }
        $search = $args['search'] ?? null;
        if (!is_string($search) || mb_strlen(trim($search), 'UTF-8') < 3 || mb_strlen($search, 'UTF-8') > 200) {
            throw new InvalidArgumentException('chim_source needs search (3-200 characters) or path.');
        }
        $needle = mb_strtolower(trim($search), 'UTF-8');
        $matches = [];
        $more = false;
        foreach (self::SOURCE_DIRS as $dir) {
            if (!is_dir($root . '/' . $dir)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $info) {
                if (!$info->isFile() || !in_array(strtolower($info->getExtension()), self::SOURCE_EXTENSIONS, true) || $info->getSize() > 2000000) {
                    continue;
                }
                $relative = substr(str_replace('\\', '/', $info->getPathname()), strlen($root) + 1);
                foreach (file($info->getPathname(), FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
                    if (!str_contains(mb_strtolower($line, 'UTF-8'), $needle)) {
                        continue;
                    }
                    if (count($matches) >= self::SOURCE_MAX_MATCHES) {
                        $more = true;
                        break 3;
                    }
                    $matches[] = $relative . ':' . ($index + 1) . ': ' . mb_substr(trim($line), 0, 220, 'UTF-8');
                }
            }
        }
        $text = $matches === [] ? 'No match.' : implode("\n", $matches) . ($more ? "\n…more matches; search for something narrower." : '');

        return ['summary' => 'Searched the code for ' . mb_substr(trim($search), 0, 60, 'UTF-8') . ': ' . count($matches) . ($more ? '+' : '') . ' hits', 'text' => mb_substr($text, 0, self::MAX_TEXT_CHARS, 'UTF-8')];
    }

    /**
     * Restarts, starts or stops a distro target through Core at once and waits a while for the outcome.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string, ok?: bool}
     */
    private static function serviceOperation(array $args, string $surface): array
    {
        $target = $args['target'] ?? null;
        $verb = $args['verb'] ?? null;
        if (!is_string($target) || preg_match('/^[a-z][a-z0-9-]{1,31}$/', $target) !== 1 || !is_string($verb) || !in_array($verb, self::VERBS, true)) {
            throw new InvalidArgumentException('service_operation needs a target id and a verb (restart, start or stop).');
        }
        if ($verb !== 'start' && in_array($target, self::OWN_STACK, true)) {
            throw new InvalidArgumentException('That would stop the CHIM server itself in the middle of this answer. Tell the user to use the DwemerDistro launcher for it.');
        }
        if (!CoreOperations::available()) {
            throw new InvalidArgumentException('This DwemerDistro cannot take service changes from CHIM yet (reason '
                . (CoreOperations::unavailableReason() ?? 'unavailable') . '). Tell the user to update DwemerDistro or use the DwemerDistro launcher.');
        }
        try {
            $preview = CoreOperations::preview($target, $verb);
            $outcome = CoreOperations::apply($preview['receipt'], $preview['plan_sha256']);
            // Core answers "executing" for a long run; asking again with the same receipt returns its outcome, never a second run.
            $deadline = time() + self::OPERATION_WAIT_SECONDS;
            while ($outcome['state'] === 'executing' && time() < $deadline) {
                sleep(5);
                $outcome = CoreOperations::apply($preview['receipt'], $preview['plan_sha256']);
            }
        } catch (RuntimeException $exception) {
            AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'service_operation', 'target' => "{$verb} {$target}", 'outcome' => mb_substr($exception->getMessage(), 0, 40)]);

            return ['ok' => false, 'summary' => ucfirst($verb) . " {$target} failed", 'text' => 'DwemerDistro refused or failed: ' . $exception->getMessage()];
        }
        AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'service_operation', 'target' => "{$verb} {$target}", 'outcome' => $outcome['state']]);

        return ['summary' => ucfirst($verb) . " {$target}: {$outcome['state']}", 'text' => self::forModel([
            'state' => $outcome['state'], 'verified' => $outcome['verified'], 'summary' => array_slice($outcome['summary'], 0, 8),
            'note' => $outcome['state'] === 'executing' ? 'Still running; check service_status shortly.' : null,
        ])];
    }

    /**
     * Builds one narrator action result for the plugin to run as the answer is shown, and audits it.
     *
     * The plugin checks the form, marker and combat again on the game thread and drops it when the turn is cancelled.
     *
     * @param array<mixed> $args
     * @param array{surface: string, game_actions?: bool, console?: bool} $context
     * @return array{summary: string, text: string, game_action: array<string, mixed>}
     */
    private static function gameAction(array $args, array $context): array
    {
        if ($context['surface'] !== 'game' || ($context['game_actions'] ?? false) !== true) {
            throw new InvalidArgumentException('Game actions run only in game.');
        }
        $action = self::GAME_ACTIONS[$args['action'] ?? ''] ?? throw new InvalidArgumentException('action must be give_item, give_gold or teleport.');
        $number = static fn (mixed $value): ?int => is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);
        [$fields, $label] = match ($action) {
            NarratorActions::SPAWN_ITEM => self::itemFields($args['item'] ?? null, $number($args['count'] ?? 1)),
            NarratorActions::GIVE_GOLD => self::goldFields($number($args['amount'] ?? null)),
            default => self::placeFields($args['place'] ?? null),
        };
        $result = ['kind' => NarratorActions::RESULT_KIND, 'action' => $action, 'owner_rid' => NarratorActions::PLAYER_RID, $action => $fields];
        if (!NarratorActions::published($result)) {
            throw new InvalidArgumentException('That game action could not be built.');
        }
        AssistantStore::audit($context['surface'], 'assistant', 'executed', ['kind' => 'game_action', 'target' => $label, 'outcome' => 'sent']);

        return ['summary' => 'Game action: ' . $label, 'text' => "Sent: the game will {$label} as your answer is shown.", 'game_action' => $result];
    }

    /**
     * Returns the console commands for the plugin to run as the answer is shown, and audits them.
     *
     * Any verb is allowed; each command only has to be one printable line the console takes.
     *
     * @param array{surface: string, game_actions?: bool, console?: bool} $context
     * @return array{summary: string, text: string, console: list<string>}
     */
    private static function console(mixed $commands, array $context): array
    {
        if ($context['surface'] !== 'game' || ($context['console'] ?? false) !== true) {
            throw new InvalidArgumentException('Console commands run only in game.');
        }
        if (!is_array($commands) || !array_is_list($commands) || $commands === [] || count($commands) > self::MAX_CONSOLE_COMMANDS) {
            throw new InvalidArgumentException('commands must be a list of 1 to ' . self::MAX_CONSOLE_COMMANDS . ' console commands.');
        }
        $lines = [];
        foreach ($commands as $index => $command) {
            $lines[] = self::consoleLine($command)
                ?? throw new InvalidArgumentException('Command ' . ($index + 1) . ' must be one line of 1 to ' . self::MAX_CONSOLE_LENGTH . ' characters.');
        }
        $label = implode(' ; ', $lines);
        AssistantStore::audit($context['surface'], 'assistant', 'executed', ['kind' => 'console', 'target' => $label, 'outcome' => 'sent']);

        return ['summary' => 'Console: ' . $label, 'text' => 'Sent: the game runs ' . count($lines) . ' console command(s) as your answer is shown.', 'console' => $lines];
    }

    /**
     * Returns the trimmed command when it is one line of 1 to MAX_CONSOLE_LENGTH characters, valid UTF-8 and free of
     * control characters, else null. Any verb passes: the assistant has full console access by owner decision.
     */
    public static function consoleLine(mixed $value): ?string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value) === 1) {
            return null;
        }
        $command = trim($value);
        $length = mb_strlen($command, 'UTF-8');

        return $length === 0 || $length > self::MAX_CONSOLE_LENGTH ? null : $command;
    }

    /**
     * The spawn fields of a catalog item named exactly (any case), with the count held to 1..MAX_COUNT.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    private static function itemFields(mixed $name, ?int $count): array
    {
        foreach (NarratorActions::ITEM_CATALOG as $item) {
            if (is_string($name) && strcasecmp(trim($name), $item['name']) === 0) {
                $count = max(1, min($count ?? 1, NarratorActions::MAX_COUNT));

                return [['base_plugin' => $item['plugin'], 'base_id' => $item['id'], 'name' => $item['name'], 'count' => $count], "give the player {$count} x {$item['name']}"];
            }
        }
        throw new InvalidArgumentException('item must be one of the listed item names.');
    }

    /**
     * The gold fields of an amount within 1..MAX_AMOUNT.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    private static function goldFields(?int $amount): array
    {
        if ($amount === null || $amount < 1 || $amount > NarratorActions::MAX_AMOUNT) {
            throw new InvalidArgumentException('amount must be 1 to ' . NarratorActions::MAX_AMOUNT . '.');
        }

        return [['amount' => $amount], "give the player {$amount} gold"];
    }

    /**
     * The teleport fields of the one destination named exactly, else the one whose name contains the text.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    private static function placeFields(mixed $place): array
    {
        if (!is_string($place) || trim($place) === '') {
            throw new InvalidArgumentException('place must name a place.');
        }
        $wanted = mb_strtolower(trim($place), 'UTF-8');
        $destinations = Location::teleportDestinations();
        $exact = array_values(array_filter($destinations, static fn (array $row): bool => mb_strtolower($row['name'], 'UTF-8') === $wanted));
        $matches = $exact !== [] ? $exact : array_values(array_filter($destinations, static fn (array $row): bool => str_contains(mb_strtolower($row['name'], 'UTF-8'), $wanted)));
        if (count($matches) !== 1) {
            $names = array_slice(array_unique(array_column($matches, 'name')), 0, 10);
            throw new InvalidArgumentException($matches === [] ? 'No known place has that name.' : 'Several places match: ' . implode(', ', $names) . '. Name one exactly.');
        }
        $row = $matches[0];

        return [[
            'name' => $row['name'], 'location_plugin' => $row['location_plugin'], 'location_id' => $row['location_id'],
            'marker_plugin' => $row['marker_plugin'], 'marker_id' => $row['marker_id'],
        ], "move the player to {$row['name']}"];
    }

    /**
     * Starts an NPC plan and audits it; the npc-plan worker carries it out in the game.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function npcPlanCreate(array $args, string $surface): array
    {
        $replace = $args['replace'] ?? false;
        if (!is_bool($replace)) {
            throw new InvalidArgumentException('replace must be true or false.');
        }
        $plan = NpcPlans::create()->start($args['npc'] ?? null, $args['steps'] ?? null, $replace, "assistant:{$surface}");
        AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'npc_plan', 'target' => "{$plan['npc']}: " . count($plan['steps']) . ' steps', 'outcome' => 'created']);

        return ['summary' => "NPC plan for {$plan['npc']}", 'text' => self::forModel($plan + [
            'note' => 'The plan starts within seconds while the game runs. Use npc_plan status to follow it.',
        ])];
    }

    /**
     * Reports an NPC plan, step by step.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function npcPlanStatus(array $args): array
    {
        $report = NpcPlans::create()->report($args['plan_id'] ?? null, $args['npc'] ?? null);

        return ['summary' => "NPC plan of {$report['npc']}: {$report['status']}", 'text' => self::forModel($report)];
    }

    /**
     * Cancels an NPC plan and audits it.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function npcPlanCancel(array $args, string $surface): array
    {
        $result = NpcPlans::create()->cancel($args['plan_id'] ?? null, $args['npc'] ?? null);
        AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'npc_plan', 'target' => $result['plan_id'], 'outcome' => 'cancelled']);

        return ['summary' => 'Cancelled NPC plan', 'text' => self::forModel($result)];
    }

    /**
     * Starts an NPC script and audits it; the npc-plan worker carries it out in the game.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function npcScriptRun(array $args, string $surface): array
    {
        foreach (['replace', 'cleanup'] as $flag) {
            if (!is_bool($args[$flag] ?? false)) {
                throw new InvalidArgumentException("{$flag} must be true or false.");
            }
        }
        $program = $args['program'] ?? null;
        $name = $args['name'] ?? null;
        if (isset($args['use'])) {
            if ($program !== null) {
                throw new InvalidArgumentException('Give program or use, not both.');
            }
            $saved = NpcScriptLibrary::create()->program($args['use'], $args['args'] ?? null);
            $program = $saved['program'];
            $name ??= $saved['name'];
        }
        $script = NpcScripts::create()->run($program, $args['actors'] ?? null, $name, $args['replace'] ?? false,
            $args['cleanup'] ?? false, "assistant:{$surface}");
        AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'npc_script', 'target' => ($script['name'] ?? $script['script_id']) . ": {$script['nodes']} nodes", 'outcome' => 'created']);

        return ['summary' => 'NPC script ' . ($script['name'] ?? $script['script_id']), 'text' => self::forModel($script + [
            'note' => 'The script starts within seconds while the game runs. Use npc_script status to follow it.',
        ])];
    }

    /**
     * Reports an NPC script, or lists the playthrough's scripts.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function npcScriptStatus(array $args): array
    {
        $report = NpcScripts::create()->report($args['script_id'] ?? null, $args['name'] ?? null);

        return ['summary' => isset($report['scripts']) ? 'NPC scripts' : "NPC script: {$report['status']}", 'text' => self::forModel($report)];
    }

    /**
     * Cancels an NPC script and audits it.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function npcScriptCancel(array $args, string $surface): array
    {
        $result = NpcScripts::create()->cancel($args['script_id'] ?? null, $args['name'] ?? null);
        AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'npc_script', 'target' => $result['script_id'], 'outcome' => 'cancelled']);

        return ['summary' => 'Cancelled NPC script', 'text' => self::forModel($result)];
    }

    /**
     * Saves a named NPC script with parameters and audits it.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function npcScriptSave(array $args, string $surface): array
    {
        if (!is_bool($args['replace'] ?? false)) {
            throw new InvalidArgumentException('replace must be true or false.');
        }
        $saved = NpcScriptLibrary::create()->save($args['name'] ?? null, $args['description'] ?? null, $args['params'] ?? null, $args['program'] ?? null,
            $args['replace'] ?? false);
        AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'npc_script_saved', 'target' => $saved['name'], 'outcome' => $saved['replaced'] ? 'replaced' : 'created']);

        return ['summary' => "Saved NPC script {$saved['name']}", 'text' => self::forModel($saved + ['note' => 'Run it with npc_script run use and args, or start it from npc_trigger add.'])];
    }

    /**
     * Deletes a saved NPC script with its triggers and audits it.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function npcScriptDelete(array $args, string $surface): array
    {
        $result = NpcScriptLibrary::create()->delete($args['name'] ?? null);
        AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'npc_script_saved', 'target' => $result['name'], 'outcome' => 'deleted']);

        return ['summary' => "Deleted NPC script {$result['name']}", 'text' => self::forModel($result)];
    }

    /**
     * Adds a script trigger to the active playthrough and audits it.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function npcTriggerAdd(array $args, string $surface): array
    {
        $trigger = NpcScriptTriggers::create()->add($args['event'] ?? null, $args['filter'] ?? null, $args['script'] ?? null, $args['args'] ?? null,
            $args['once'] ?? null, $args['cooldown_minutes'] ?? null);
        AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'npc_trigger', 'target' => "{$trigger['script']} {$trigger['when']}", 'outcome' => 'created']);

        return ['summary' => "Trigger: {$trigger['script']} {$trigger['when']}", 'text' => self::forModel($trigger)];
    }

    /**
     * One page of the save's script triggers; total and more tell the model when there are more than the page holds.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function npcTriggerList(array $args): array
    {
        $page = NpcScriptTriggers::create()->list($args['offset'] ?? 0, $args['plugin'] ?? null);
        $shown = count($page['triggers']);
        if ($page['more']) {
            $page['note'] = "Showing {$shown} of {$page['total']}; list again with offset " . ($page['offset'] + $shown) . ' for the next page, or filter by plugin.';
        }

        return ['summary' => "NPC script triggers ({$shown} of {$page['total']})", 'text' => self::forModel($page)];
    }

    /**
     * Changes a script trigger in place, as the Automations page's Edit does, and audits it; what is left out stays.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function npcTriggerEdit(array $args, string $surface): array
    {
        $result = NpcScriptTriggers::create()->edit($args['trigger_id'] ?? null, $args['args'] ?? null, $args['once'] ?? null, $args['cooldown_minutes'] ?? null,
            $args['filter'] ?? null);
        AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'npc_trigger', 'target' => $result['trigger_id'], 'outcome' => 'edited']);

        return ['summary' => 'Changed script trigger', 'text' => self::forModel($result)];
    }

    /**
     * Removes a script trigger and audits it.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function npcTriggerRemove(array $args, string $surface): array
    {
        $result = NpcScriptTriggers::create()->remove($args['trigger_id'] ?? null);
        AssistantStore::audit($surface, 'assistant', 'executed', ['kind' => 'npc_trigger', 'target' => $result['trigger_id'], 'outcome' => 'removed']);

        return ['summary' => 'Removed script trigger', 'text' => self::forModel($result)];
    }

    /**
     * Looks a Papyrus signature up in the running game.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string}
     */
    private static function papyrusDescribe(array $args): array
    {
        $answer = NpcScripts::create()->describe($args['script'] ?? null, $args['function'] ?? null);

        return ['summary' => "Papyrus {$answer['script']}", 'text' => self::forModel($answer)];
    }

    /**
     * Returns the model's one SQL statement, without a trailing semicolon, or refuses an empty or oversized one.
     */
    private static function statement(mixed $sql): string
    {
        if (!is_string($sql) || trim($sql) === '' || mb_strlen($sql, 'UTF-8') > self::MAX_SQL_CHARS) {
            throw new InvalidArgumentException('sql must be one statement of at most ' . self::MAX_SQL_CHARS . ' characters.');
        }

        return rtrim(trim($sql), "; \t\r\n");
    }

    /**
     * Encodes CHIM data for the model as stored (no redaction), clipped to MAX_TEXT_CHARS.
     *
     * @param array<string, mixed> $data
     */
    private static function forModel(array $data): string
    {
        $text = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';

        return mb_strlen($text, 'UTF-8') > self::MAX_TEXT_CHARS ? mb_substr($text, 0, self::MAX_TEXT_CHARS, 'UTF-8') . '…(clipped)' : $text;
    }

    /**
     * Returns an optional product argument as a list.
     *
     * @param array<mixed> $args
     * @return list<string>
     */
    private static function optionalProduct(array $args): array
    {
        $product = $args['product'] ?? null;
        if ($product === null || $product === '') {
            return [];
        }
        // chim is not a Core status product (its logs are); it reports through chim_server instead.
        if (!is_string($product) || $product === 'chim' || !in_array($product, DistroCli::PRODUCTS, true)) {
            throw new InvalidArgumentException('product must be one of ' . implode(', ', DistroCli::PRODUCTS) . '.');
        }

        return [$product];
    }

    /**
     * Validates a service id shape (Core checks it against its own list).
     */
    private static function serviceId(mixed $service): string
    {
        if (!is_string($service) || preg_match('/^[a-z][a-z0-9-]{1,31}$/', $service) !== 1) {
            throw new InvalidArgumentException('service must be a service id from service_list.');
        }

        return $service;
    }

    /**
     * Returns the CHIM web UI page map, read from the top bar's menus (ui/nav.php), and how to act on any page.
     */
    private static function pages(): string
    {
        $lines = [];
        $navigation = require dirname(__DIR__, 2) . '/ui/nav.php';
        foreach ($navigation['menus'] ?? [] as $menu) {
            foreach ($menu['sections'] ?? [] as $section) {
                $items = array_map(
                    static fn (array $item): string => $item['label'] . (isset($item['gap']) ? ' (not available yet)' : ' (/chim/ui' . ($item['href'] ?? '') . ')'),
                    $section['items'] ?? []
                );
                $lines[] = $menu['label'] . ' › ' . $section['label'] . ': ' . implode(', ', $items);
            }
        }
        $map = implode("\n", $lines);

        return <<<TEXT
{$map}
Server status and migrations: /chim/?status
DwemerDistro launcher (Windows): starts, stops and updates the distro and its services; LOGS > Generate Distro Debugging Logs for support.
The assistant button at the right end of the top bar opens this chat.

How to do anything a page can do:
1. Find the page above. Its tab key (tab=narration) names its template (ui/templates/<name>.twig) and script (ui/assets/<name>.js); chim_source search finds both.
2. Read the page's script with chim_source to see its API calls: the route after /api/v1/, the method, the JSON body and the X-Chim-Request marker.
3. chim_api GET the page's data to see the current state, including defaults that are shown but not stored yet.
4. chim_api the same call the page makes when the user saves, deletes, tests or generates. This runs the page's own checks and side effects, which a raw sql_write would skip.
Many things are records, not settings: narrators (name, persona, voice), NPC profiles and biographies, connectors, prompts, locations, items, factions, diaries and memories. Change those through their page's API.
A value that only exists as a built-in default (for example the narrator named "The Narrator" before anyone saves it) has no database row or setting; save it through its page's API, which creates the record.
Use sql_write only for rows no page edits, after db_schema and sql_read.
TEXT;
    }
}
