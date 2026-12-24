<?php

/**
 * Triggers: a saved NPC script (NpcScriptLibrary) that starts, with its arguments, when something happens in one
 * playthrough (npc_trigger add, edit, list and remove), and the npc-plan worker's pass that watches for
 * it (check).
 *
 * Events and where they are seen:
 * - enter {place} or {place_type}: a location event of the player (core_context_event) at that catalogue place, or of
 *   its name; or at any place whose type tags (the Locations page's types: the game's LocType keywords or the user's
 *   own, such as Inn) hold that type;
 * - dialogue {text}: a line the player said or typed (a dialogue event the player speaks) containing the text;
 * - time {hour, minute?}: the game clock passed that time of day, read once per worker run;
 * - combat_start, combat_end: the player's combat call of the game's profile (Skyrim: Actor.IsInCombat) changes,
 *   checked in game by a condition watch;
 * - sees {npc}: the profile's sees call (Skyrim: Actor.HasLOS(player)) of that NPC turns true, checked in game the
 *   same way;
 * - event {type, where?, actor?}: a context event of that type (a core type or a plugin's plugin.<id>.<name>, as
 *   EventTypeRegistry lists them), with each where field of its payload equal to the value and, with actor, that
 *   character among its characters;
 * - memory {npc?}, diary {npc?, source?}, script_finished {script?, status?}: core
 *   happenings CoreEvents publishes (a memory stored, a diary entry written,
 *   a script that ended). While a trigger of the kind is active, a marker file under cache/npc-triggers says so
 *   (countActive keeps it), and CoreEvents queues each happening in core_npc_trigger_happening (happened()); with no
 *   such trigger it costs a file check and no query. The pass deletes queued rows older than an hour.
 * enter, dialogue and event keep a cursor on core_context_event ids, the happenings one on core_npc_trigger_happening. A watch checks every second; it first waits for the
 * condition not to hold, so a fight already running when the trigger is added does not count as a start. After a load
 * the watch starts again from that arming step. Triggers waiting for the same condition share one game watch (its id is
 * made from the condition), and triggers together hold at most TRIGGER_WATCHES watches; when more conditions are
 * wanted, the others queue and, one per pass, a watch running WATCH_TURN_SECONDS gives way, so every trigger gets its turn.
 *
 * Triggers fire only while a game is loaded: the pass runs after the game answered the clock, which a closed game and
 * the main menu do not. Nothing missed meanwhile is replayed: on the first pass of each load the cursor triggers start
 * at the newest row, a time trigger only takes the clock reading (game time that passes while the game runs), and a
 * watch arms again.
 *
 * Firing starts the script through NpcScripts::run as a normal script row, named after the saved script and the
 * trigger. An argument may hold {{field}} placeholders filled from the event's values (the third item filter()
 * returns); one that is a single placeholder takes the value with its type. An event trigger also gives the event's
 * characters as {{actor.<role>}} (witnesses are role present): the first NPC with that role, or the player when only the
 * player has it. Alone in an actor argument it is that NPC by character id, so two NPCs of one name stay apart; in
 * text it is the name. A script_finished trigger never watches
 * its own script, and without a script filter it does not hear its own script end; a memory trigger does not hear
 * memories its own script stored. A firing the caps refuse (5 active scripts, or the same trigger's script still running), a cooldown that has
 * not passed, or arguments the program no longer accepts is skipped and logged (npc_trigger_skipped) and kept as the
 * trigger's last_result; nothing is queued. A trigger with once becomes spent after its first firing that started.
 *
 * A plugin ships triggers in its "content.triggers" file (PluginScripts), or adds them at run time through
 * core()->automations() (plugin_key starting "rt:"), and they are added to each playthrough with the plugin as owner
 * (plugin_id, plugin_key). They fire like any other. The player, the assistant and each plugin may have any number of
 * triggers. While the plugin is disabled they are hidden (plugin_hidden): left out of the list and the pass. Removing
 * a shipped one switches it off (status 'off') instead of deleting it, so the plugin does
 * not add it again.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcPlanManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\GameProfile;
use Chim\Lib\Logger;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\EventTypeRegistry;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\LocationManager\LocationManager;
use Chim\Managers\PluginManager\Api\Payload\DiaryPublishedEvent;
use Chim\Managers\PluginManager\PluginScripts;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Workers\NpcPlan\NpcPlanWorker;
use Chim\Workers\Supervisor\WorkerWake;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Throwable;

final class NpcScriptTriggers
{
    public const EVENTS = ['enter', 'time', 'combat_start', 'combat_end', 'sees', 'dialogue', 'event', 'memory', 'diary', 'script_finished'];
    // Core happenings CoreEvents queues for the pass while a trigger of their kind is active.
    public const HAPPENINGS = ['memory', 'diary', 'script_finished'];
    // Game condition watches the combat_start, combat_end and sees triggers hold at once, shared by every trigger
    // waiting for the same condition. The game has 16, which scripts share, so triggers leave most of them free.
    private const TRIGGER_WATCHES = 6;
    // While other conditions wait for a watch, how long one runs before it gives way, in seconds.
    private const WATCH_TURN_SECONDS = 60;
    private const WATCH_EVENTS = ['combat_start', 'combat_end', 'sees'];
    // Context event ids are taken at insert but seen at commit; the cursor stays this many ids back and remembers the
    // ids it already matched, so a row that commits late is still read.
    private const CURSOR_MARGIN = 50;
    private const WATCH_POLL_MS = 1000;
    private const WATCH_SECONDS = 3600;
    // How long a watch that failed (an NPC not loaded, a refused call) waits before it is sent again, in seconds.
    private const WATCH_RETRY_SECONDS = 30;
    private const TIMEOUT_MS = 2000;
    // Queued happenings the pass reads at once, how long they are kept, and the longest text one keeps.
    private const HAPPENING_BATCH = 50;
    private const HAPPENING_KEEP_SECONDS = 3600;
    private const HAPPENING_TEXT = 500;
    // One empty file per happening with an active trigger (countActive keeps them).
    private const MARKERS = __DIR__ . '/../../cache/npc-triggers';
    private const PLACEHOLDER = '/\{\{\s*([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)?)\s*\}\}/';
    // An event's character placeholders: {{actor.<role>}}; witnesses have the role present.
    private const ACTOR_PREFIX = 'actor.';
    private const WITNESS_ROLE = 'present';
    // Firings each trigger keeps in its history, newest first (the Automations page shows them).
    public const HISTORY_KEEP = 10;
    // Triggers one list() page holds (npc_trigger list), so a long list stays inside the assistant's context.
    public const LIST_PAGE = 50;

    /** @var array<string, array{state: string|null, since: int, reason?: string}> One pass's trigger watches by id (watchState()). */
    private array $watches = [];
    // In one pass: a trigger waits for a watch, so watches that ran their turn give way.
    private bool $waiting = false;
    // Whether a watch already gave way in this pass: one at a time, so the others keep watching.
    private bool $turned = false;
    // The trigger a pass cut short by the time limit stopped at; the next pass in this process starts there.
    private static ?string $resumeAt = null;

    /** Uses the application connection; the game client is needed by the worker pass and to let a watch go. */
    public function __construct(private readonly Connection $connection, private readonly ?GameRpcClient $game = null)
    {
    }

    /** Builds the trigger service on the application database. */
    public static function create(): self
    {
        Database::boot();
        $config = require __DIR__ . '/../../config/config.inc.php';

        return new self(Database::getEntityManager()->getConnection(), GameRpcClient::fromConfig($config));
    }

    /**
     * Checks and stores a trigger of the active playthrough. The saved script must take the arguments now. $byPlayer
     * marks one the player added on the Automations page (a starter) rather than the assistant.
     *
     * @return array{trigger_id: string, event: string, when: string, script: string, once: bool, cooldown_minutes: int}
     */
    public function add(mixed $event, mixed $filter, mixed $script, mixed $args, mixed $once, mixed $cooldown, bool $byPlayer = false): array
    {
        $playthrough = Playthrough::findActiveId() ?? throw new InvalidArgumentException('No playthrough is active; triggers belong to a loaded game.');

        return $this->addTo($playthrough, $event, $filter, $script, $args, $once, $cooldown, null, $byPlayer);
    }

    /**
     * add() for one playthrough. $plugin {id, key} marks a trigger a plugin ships (PluginScripts::install).
     *
     * @param array{id: string, key: string}|null $plugin
     * @return array{trigger_id: string, event: string, when: string, script: string, once: bool, cooldown_minutes: int}
     */
    public function addTo(string $playthrough, mixed $event, mixed $filter, mixed $script, mixed $args, mixed $once, mixed $cooldown, ?array $plugin = null,
        bool $byPlayer = false): array
    {
        if (!is_string($event) || !in_array($event, self::EVENTS, true)) {
            throw new InvalidArgumentException('event must be one of ' . implode(', ', self::EVENTS) . '.');
        }
        $filter ??= [];
        if (!is_array($filter) || ($filter !== [] && array_is_list($filter))) {
            throw new InvalidArgumentException('filter must be an object.');
        }
        [$once, $cooldown] = self::rules($once ?? false, $cooldown ?? 0);
        $library = new NpcScriptLibrary($this->connection);
        $saved = $library->show($script);
        [$checked, $when, $fields] = self::filter($event, $filter, $this->connection, $playthrough, $saved['name']);
        $bound = $library->program($saved['name'], self::checkedArgs($saved['params'], $args, $fields));
        (new NpcScriptValidator($this->connection, $playthrough))->normalize($bound['program']);
        $state = [];
        if (in_array($event, ['enter', 'dialogue', 'event', ...self::HAPPENINGS], true)) {
            $table = in_array($event, self::HAPPENINGS, true) ? 'core_npc_trigger_happening' : 'core_context_event';
            $newest = (int) $this->connection->fetchOne("SELECT COALESCE(max(id), 0) FROM {$table}");
            // floor: events before the trigger existed never fire it, even inside the cursor margin.
            $state = ['cursor' => $newest, 'floor' => $newest, 'seen' => [], 'session_id' => self::loadOf($playthrough)];
        }
        $triggerId = (string) $this->connection->fetchOne(
            'INSERT INTO core_npc_script_trigger (trigger_id, playthrough_id, def_id, event, filter, args, once, cooldown_minutes, state, plugin_id, plugin_key, added_by) '
            . 'VALUES (gen_random_uuid(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING trigger_id',
            [$playthrough, $saved['def_id'], $event, self::json((object) $checked), self::json((object) ($args ?? [])), $once ? 'true' : 'false', $cooldown,
                self::json((object) $state), $plugin['id'] ?? null, $plugin['key'] ?? null, $byPlayer ? 'player' : 'assistant']
        );
        if (in_array($event, self::HAPPENINGS, true)) {
            self::mark([$event => 1]);
        }
        (new WorkerWake())->signal(NpcPlanWorker::NAME);
        Logger::log(Logger::INFO, 'NpcScript', "npc_trigger_added trigger={$triggerId} event={$event} script={$saved['name']}" . ($plugin === null ? '' : " plugin={$plugin['id']}"));

        return ['trigger_id' => $triggerId, 'event' => $event, 'when' => $when, 'script' => $saved['name'], 'once' => $once, 'cooldown_minutes' => $cooldown];
    }

    /**
     * once and cooldown_minutes, checked as add() and edit() take them.
     *
     * @return array{0: bool, 1: int}
     */
    private static function rules(mixed $once, mixed $cooldown): array
    {
        if (!is_bool($once)) {
            throw new InvalidArgumentException('once must be true or false.');
        }
        if (!is_int($cooldown) || $cooldown < 0 || $cooldown > 10080) {
            throw new InvalidArgumentException('cooldown_minutes must be a whole number of game minutes from 0 to 10080.');
        }

        return [$once, $cooldown];
    }

    /**
     * Changes the arguments, once, cooldown_minutes and filter of one of the player's own triggers in the active
     * playthrough (the Automations page and npc_trigger edit); what is left null stays, and so do its id, fired count,
     * history and status. The filter and arguments are checked as add() checks them: the filter for the trigger's
     * event, the arguments against the saved script's parameters, the event's {{field}} values and the program. The
     * event itself cannot change. A plugin's trigger is refused: it can only be switched on or off. With $asPlugin only
     * that plugin's own run-time triggers (core()->automations()) can be edited.
     *
     * @return array{trigger_id: string, args: array<string, mixed>, once: bool, cooldown_minutes: int, when?: string}
     */
    public function edit(mixed $triggerId, mixed $args, mixed $once, mixed $cooldown, mixed $filter = null, ?string $asPlugin = null): array
    {
        $playthrough = Playthrough::findActiveId() ?? throw new InvalidArgumentException('No playthrough is active.');
        if (!is_string($triggerId) || preg_match('/\A[0-9a-f-]{36}\z/i', trim($triggerId)) !== 1) {
            throw new InvalidArgumentException('trigger_id must be an id from npc_trigger list.');
        }
        $id = strtolower(trim($triggerId));
        $row = $this->connection->fetchAssociative('SELECT t.event, t.filter, t.args, t.once, t.cooldown_minutes, t.state, t.plugin_id, t.plugin_key, d.name FROM core_npc_script_trigger t '
            . 'JOIN core_npc_script_def d USING (def_id) WHERE t.trigger_id = ? AND t.playthrough_id = ? AND NOT t.plugin_hidden', [$id, $playthrough]);
        if ($row === false) {
            throw new InvalidArgumentException('This playthrough has no trigger with that id.');
        }
        if ($asPlugin !== null && ($row['plugin_id'] !== $asPlugin || !str_starts_with((string) $row['plugin_key'], PluginScripts::RUNTIME_KEY))) {
            throw new InvalidArgumentException('A plugin can only edit the triggers it added with core()->automations().');
        }
        if ($asPlugin === null && $row['plugin_id'] !== null) {
            throw new InvalidArgumentException("This trigger comes with the plugin {$row['plugin_id']}; it can only be switched on or off.");
        }
        [$once, $cooldown] = self::rules($once ?? (bool) $row['once'], $cooldown ?? (int) $row['cooldown_minutes']);
        if ($filter !== null && (!is_array($filter) || ($filter !== [] && array_is_list($filter)))) {
            throw new InvalidArgumentException('filter must be an object.');
        }
        $checked = json_decode((string) $row['filter'], true) ?? [];
        $when = null;
        if ($args !== null || $filter !== null) {
            $library = new NpcScriptLibrary($this->connection);
            $saved = $library->show($row['name']);
            // Without a new filter, the one it was given: the keys filter() resolved are dropped, so it resolves them again.
            $given = $filter ?? array_diff_key($checked, ['condition' => true, 'location_id' => true, 'character_id' => true]);
            [$resolved, $when, $fields] = self::filter((string) $row['event'], $given, $this->connection, $playthrough, $saved['name']);
            $checked = $filter === null ? $checked : $resolved;
            $args ??= json_decode((string) $row['args'], true) ?: [];
            $bound = $library->program($saved['name'], self::checkedArgs($saved['params'], $args, $fields));
            (new NpcScriptValidator($this->connection, $playthrough))->normalize($bound['program']);
        }
        $args ??= json_decode((string) $row['args'], true) ?: [];
        $this->connection->executeStatement('UPDATE core_npc_script_trigger SET args = ?, once = ?, cooldown_minutes = ?, filter = ?, updated_at = now() WHERE trigger_id = ?',
            [self::json((object) $args), $once ? 'true' : 'false', $cooldown, self::json((object) $checked), $id]);
        if ($filter !== null && in_array($row['event'], self::WATCH_EVENTS, true)) {
            // Its game watch holds the old condition: let it go, and the next pass arms one for the new filter.
            $this->connection->executeStatement("UPDATE core_npc_script_trigger SET state = '{}' WHERE trigger_id = ?", [$id]);
            $this->releaseWatch((json_decode((string) $row['state'], true) ?: []) + ['playthrough_id' => $playthrough]);
        }
        Logger::log(Logger::INFO, 'NpcScript', "npc_trigger_edited trigger={$id} once=" . ($once ? 'yes' : 'no') . " cooldown={$cooldown}" . ($filter === null ? '' : ' filter=changed'));

        return ['trigger_id' => $id, 'args' => $args, 'once' => $once, 'cooldown_minutes' => $cooldown] + ($when === null ? [] : ['when' => $when]);
    }

    /**
     * The active playthrough's triggers, active ones first; a plugin's names its plugin. A disabled plugin's are left out.
     * $plugin keeps one plugin's (or, with "none", those no plugin owns). One page holds at most $limit from $offset
     * (null: all); total counts every match, and more says a later page has some.
     *
     * @return array{triggers: list<array<string, mixed>>, total: int, offset: int, more: bool}
     */
    public function list(mixed $offset = 0, mixed $plugin = null, ?int $limit = self::LIST_PAGE): array
    {
        $playthrough = Playthrough::findActiveId() ?? throw new InvalidArgumentException('No playthrough is active.');
        if (!is_int($offset) || $offset < 0) {
            throw new InvalidArgumentException('offset must be a whole number from 0.');
        }
        if ($plugin !== null && (!is_string($plugin) || trim($plugin) === '')) {
            throw new InvalidArgumentException('plugin must be a plugin id, or "none" for triggers no plugin owns.');
        }
        $where = 't.playthrough_id = ? AND NOT t.plugin_hidden';
        $params = [$playthrough];
        if ($plugin !== null && trim($plugin) === 'none') {
            $where .= ' AND t.plugin_id IS NULL';
        } elseif ($plugin !== null) {
            $where .= ' AND t.plugin_id = ?';
            $params[] = trim($plugin);
        }
        $total = (int) $this->connection->fetchOne("SELECT count(*) FROM core_npc_script_trigger t WHERE {$where}", $params);
        $rows = $this->connection->fetchAllAssociative(
            "SELECT t.*, d.name FROM core_npc_script_trigger t JOIN core_npc_script_def d USING (def_id) WHERE {$where} "
            . "ORDER BY t.status = 'active' DESC, t.created_at, t.trigger_id" . ($limit === null ? '' : " LIMIT {$limit}") . " OFFSET {$offset}",
            $params
        );

        return ['triggers' => array_map(static fn (array $row): array => [
            'trigger_id' => $row['trigger_id'], 'event' => $row['event'], 'filter' => array_diff_key(json_decode((string) $row['filter'], true), ['condition' => true]),
            'script' => $row['name'], 'args' => json_decode((string) $row['args'], true), 'once' => (bool) $row['once'],
            'cooldown_minutes' => (int) $row['cooldown_minutes'], 'status' => $row['status'], 'fired' => (int) $row['fired'], 'last_result' => $row['last_result'],
            'plugin' => $row['plugin_id'],
        ], $rows), 'total' => $total, 'offset' => $offset, 'more' => $offset + count($rows) < $total];
    }

    /**
     * Removes a trigger of the active playthrough and lets its condition watch go when the game answers. A plugin's
     * trigger is switched off instead (status 'off'), so the plugin does not add it again; its saved script stays.
     *
     * @return array{trigger_id: string, removed: bool, switched_off?: bool}
     */
    public function remove(mixed $triggerId): array
    {
        $playthrough = Playthrough::findActiveId() ?? throw new InvalidArgumentException('No playthrough is active.');
        if (!is_string($triggerId) || preg_match('/\A[0-9a-f-]{36}\z/i', trim($triggerId)) !== 1) {
            throw new InvalidArgumentException('trigger_id must be an id from npc_trigger list.');
        }
        $id = strtolower(trim($triggerId));
        $state = $this->connection->fetchOne("UPDATE core_npc_script_trigger SET status = 'off', last_result = 'switched off by the player', updated_at = now() "
            . 'WHERE trigger_id = ? AND playthrough_id = ? AND plugin_id IS NOT NULL AND NOT plugin_hidden RETURNING state', [$id, $playthrough]);
        $switchedOff = $state !== false;
        if (!$switchedOff) {
            $state = $this->connection->fetchOne('DELETE FROM core_npc_script_trigger WHERE trigger_id = ? AND playthrough_id = ? AND plugin_id IS NULL RETURNING state',
                [$id, $playthrough]);
        }
        if ($state === false) {
            throw new InvalidArgumentException('This playthrough has no trigger with that id.');
        }
        $this->releaseWatch(json_decode((string) $state, true) + ['playthrough_id' => $playthrough]);
        Logger::log(Logger::INFO, 'NpcScript', "npc_trigger_removed trigger={$triggerId}" . ($switchedOff ? ' switched_off=yes' : ''));

        return ['trigger_id' => $id, 'removed' => true] + ($switchedOff ? ['switched_off' => true] : []);
    }

    /**
     * Active triggers of a playthrough; the worker keeps running while there are any. It also brings the happening
     * markers (listening()) in line with them.
     */
    public function countActive(string $playthroughId): int
    {
        $counts = $this->connection->fetchAllKeyValue(
            "SELECT event, count(*) FROM core_npc_script_trigger WHERE playthrough_id = ? AND status = 'active' AND NOT plugin_hidden GROUP BY event",
            [$playthroughId]
        );
        self::mark($counts + array_fill_keys(self::HAPPENINGS, 0));

        return (int) array_sum($counts);
    }

    /** Tells, without the database, whether a trigger of this core happening is active, so CoreEvents can skip queueing it. */
    public static function listening(string $happening): bool
    {
        return in_array($happening, self::HAPPENINGS, true) && is_file(self::MARKERS . "/{$happening}");
    }

    /**
     * Queues core happenings of one kind for the trigger pass and wakes the worker. CoreEvents calls it after the
     * happening is committed, only while listening(); it never runs a script and never fails the caller.
     *
     * @param list<array<string, mixed>> $payloads
     */
    public static function happened(string $playthroughId, string $happening, array $payloads): void
    {
        if ($payloads === []) {
            return;
        }
        try {
            $params = [];
            foreach ($payloads as $payload) {
                if (is_string($payload['text'] ?? null)) {
                    $payload['text'] = mb_substr($payload['text'], 0, self::HAPPENING_TEXT);
                }
                array_push($params, $playthroughId, $happening, self::json((object) $payload));
            }
            Database::getEntityManager()->getConnection()->executeStatement(
                'INSERT INTO core_npc_trigger_happening (playthrough_id, event, payload) VALUES ' . implode(', ', array_fill(0, count($payloads), '(?, ?, ?)')),
                $params
            );
            (new WorkerWake())->signal(NpcPlanWorker::NAME);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'NpcScript', "Could not queue the {$happening} happening for triggers: " . $exception->getMessage());
        }
    }

    /**
     * Creates or removes the marker of each happening in $counts (happening => active triggers). A marker left behind
     * only queues happenings nobody reads until the worker's next run; one missing waits for that run.
     *
     * @param array<string, int|string> $counts
     */
    private static function mark(array $counts): void
    {
        foreach (self::HAPPENINGS as $happening) {
            if (!array_key_exists($happening, $counts)) {
                continue;
            }
            $path = self::MARKERS . "/{$happening}";
            $wanted = (int) $counts[$happening] > 0;
            if ($wanted === is_file($path)) {
                continue;
            }
            if (!$wanted) {
                @unlink($path);
            } elseif (is_dir(self::MARKERS) || @mkdir(self::MARKERS, 0775, true) || is_dir(self::MARKERS)) {
                @touch($path);
            }
        }
    }

    /**
     * The worker's pass over the playthrough's active triggers against one clock reading: each looks for its event and
     * fires when it happened. $outOfTime tells when the worker needs the rest of its run for the plans: the pass stops
     * there and the next one starts with the triggers this one did not reach.
     *
     * @param array{playthrough_id: string, session_id: string, gamets: int} $scope
     * @param (callable(): bool)|null $outOfTime
     * @return int Triggers that started a script.
     */
    public function check(array $scope, ?callable $outOfTime = null): int
    {
        $started = 0;
        // Every active trigger, however many: the partial index on active triggers finds them, and each costs a
        // bounded read of what happened since its cursor.
        $rows = array_map(static function (array $row): array {
            // The state as loaded: the write-back only replaces this exact state (edit() may reset it meanwhile).
            $row['loaded_state'] = (string) $row['state'];
            foreach (['filter', 'state', 'history'] as $column) {
                $row[$column] = json_decode((string) $row[$column], true, 32, JSON_THROW_ON_ERROR);
            }

            return $row;
        }, $this->connection->fetchAllAssociative(
            'SELECT t.*, d.name FROM core_npc_script_trigger t JOIN core_npc_script_def d USING (def_id) '
            . "WHERE t.playthrough_id = ? AND t.status = 'active' AND NOT t.plugin_hidden ORDER BY t.created_at",
            [$scope['playthrough_id']]
        ));
        // The game watches triggers hold in this load, and whether a trigger waits for one (watched()).
        $this->watches = [];
        $this->turned = false;
        $queued = false;
        foreach ($rows as $row) {
            if (in_array($row['event'], self::WATCH_EVENTS, true) && ($row['state']['session_id'] ?? null) === $scope['session_id']) {
                if (isset($row['state']['watch_id'])) {
                    $this->watches[$row['state']['watch_id']] ??= ['state' => null, 'since' => (int) ($row['state']['watch_since'] ?? 0)];
                }
                $queued = $queued || isset($row['state']['queued_at']);
            }
        }
        // Watches give way in turn only while every trigger slot is taken; with one free, the waiting trigger takes it.
        $this->waiting = $queued && count($this->watches) >= self::TRIGGER_WATCHES;
        // A pass the time limit cut short: the next one starts with the triggers it did not reach.
        $resume = array_search(self::$resumeAt, array_column($rows, 'trigger_id'), true);
        if ($resume !== false) {
            $rows = [...array_slice($rows, $resume), ...array_slice($rows, 0, $resume)];
        }
        self::$resumeAt = null;
        // Triggers waiting for a watch come after those holding one, the longest waiting first; equal ones keep their order.
        usort($rows, static fn (array $a, array $b): int => ($a['state']['queued_at'] ?? 0) <=> ($b['state']['queued_at'] ?? 0));
        $happenings = null;
        $happeningsMark = '';
        $events = null;
        $eventsMark = '';
        foreach ($rows as $index => $row) {
            if ($outOfTime !== null && $index > 0 && $outOfTime()) {
                self::$resumeAt = $row['trigger_id'];
                Logger::log(Logger::INFO, 'NpcScript', "npc_trigger_pass_cut checked={$index} of=" . count($rows) . ' reason=time_limit (the next pass starts here)');
                break;
            }
            $before = $row;
            if ($happenings === null && in_array($row['event'], self::HAPPENINGS, true)) {
                // Once per pass with a happening trigger: old queued rows go, and the newest id bounds every read.
                $this->connection->executeStatement('DELETE FROM core_npc_trigger_happening WHERE created_at < now() - make_interval(secs => ?)',
                    [self::HAPPENING_KEEP_SECONDS]);
                [$happenings, $happeningsMark] = $this->newest('core_npc_trigger_happening');
            }
            if ($events === null && in_array($row['event'], ['enter', 'dialogue', 'event'], true)) {
                // Once per pass, however many cursor triggers there are: the newest context event bounds every read.
                [$events, $eventsMark] = $this->newest('core_context_event');
            }
            if (in_array($row['event'], ['enter', 'dialogue', 'event', ...self::HAPPENINGS], true) && ($row['state']['session_id'] ?? null) !== $scope['session_id']) {
                // The first pass of a load: what was recorded before it (while the game was closed, in the main menu
                // or loading) is not replayed. The cursor and its margin start at the newest row.
                $newest = in_array($row['event'], self::HAPPENINGS, true) ? (int) $happenings : (int) $events;
                $row['state'] = ['cursor' => $newest, 'floor' => $newest, 'seen' => [], 'session_id' => $scope['session_id']];
            }
            try {
                $found = match ($row['event']) {
                    'enter', 'dialogue', 'event' => self::unchanged($row, $eventsMark) ? null : $this->scanEvents($row, (int) $events, $eventsMark),
                    'memory', 'diary', 'script_finished' => self::unchanged($row, $happeningsMark) ? null
                        : $this->scanHappenings($row, (int) $happenings, $happeningsMark),
                    'time' => $this->clockPassed($row, $scope),
                    default => $this->watched($row, $scope),
                };
            } catch (GameRpcException) {
                // The game did not answer about a watch; the next run asks again.
                $found = null;
            }
            [$what, $values] = is_array($found) ? $found : [$found, []];
            if ($what !== null && $this->fire($row, $scope, $what, $values)) {
                $started++;
            }
            if ($row !== $before) {
                $updated = $this->connection->executeStatement(
                    'UPDATE core_npc_script_trigger SET state = ?, status = ?, fired = ?, last_fired_gamets = ?, last_result = ?, history = ?, updated_at = now() '
                    . "WHERE trigger_id = ? AND status <> 'off' AND NOT plugin_hidden AND state = CAST(? AS jsonb)",
                    [self::json((object) $row['state']), $row['status'], $row['fired'], $row['last_fired_gamets'], $row['last_result'], self::json($row['history']),
                        $row['trigger_id'], $row['loaded_state']]
                );
                if ((int) $updated === 0) {
                    $this->changedElsewhere($row, $before, $scope);
                }
            }
        }
        // Watches that ended or gave way in this pass go once every trigger sharing them has read them. In a pass the
        // time limit cut, one a trigger not reached still holds waits for it to read it next pass.
        $unread = self::$resumeAt === null ? [] : array_column(array_column(array_slice($rows, (int) array_search(self::$resumeAt, array_column($rows, 'trigger_id'), true)),
            'state'), 'watch_id');
        foreach ($this->watches as $watchId => $watch) {
            if (in_array($watch['state'], ['met', 'failed', 'turn'], true) && !in_array((string) $watchId, $unread, true)) {
                $this->letGo($scope['playthrough_id'], $scope['session_id'], (string) $watchId);
            }
        }

        return $started;
    }

    /**
     * The event's filter, checked and resolved, a sentence saying when it fires, and the names its {{field}}
     * placeholders may use (null: not known yet, any name passes). Without a connection a place, NPC, script or plugin
     * event type is checked only as a name (a plugin's "content.triggers", checked when its manifest is read); the
     * full check runs when the trigger is added to a playthrough. $script is the trigger's own saved script, which a
     * script_finished trigger may not watch.
     *
     * @param array<string, mixed> $filter
     * @return array{0: array<string, mixed>, 1: string, 2: list<string>|null}
     */
    public static function filter(string $event, array $filter, ?Connection $connection, string $playthrough, ?string $script = null): array
    {
        $player = ['form' => NpcScriptValidator::player(), 'label' => 'player'];
        $game = GameProfile::current();
        switch ($event) {
            case 'enter':
                if (array_key_exists('place_type', $filter)) {
                    self::onlyKeys($filter, ['place_type']);
                    $type = self::placeType($filter['place_type'], $connection);

                    return [['place_type' => $type], 'when the player enters any place of type ' . $type, ['place', 'place_type']];
                }
                try {
                    $place = (new NpcPlanValidator($connection))->normalize([['type' => 'travel', 'place' => $filter['place'] ?? null]], $playthrough)[0]['place'];
                } catch (InvalidArgumentException $error) {
                    throw new InvalidArgumentException(preg_replace('/^Step 1:/', 'filter:', $error->getMessage()) ?? $error->getMessage());
                }

                return [['place' => $place['name'], 'location_id' => $place['location_id']], "when the player enters {$place['name']}", ['place']];
            case 'dialogue':
                $text = $filter['text'] ?? null;
                if (!is_string($text) || trim($text) === '' || mb_strlen($text) > 200) {
                    throw new InvalidArgumentException('filter.text must be the words to find in the player\'s line (1 to 200 characters).');
                }

                return [['text' => trim($text)], 'when the player says something containing "' . trim($text) . '"', ['text']];
            case 'time':
                $hour = $filter['hour'] ?? null;
                $minute = $filter['minute'] ?? 0;
                if (!is_int($hour) || $hour < 0 || $hour > 23 || !is_int($minute) || $minute < 0 || $minute > 59) {
                    throw new InvalidArgumentException('filter must be {hour: 0-23, minute?: 0-59} of game time.');
                }

                return [['hour' => $hour, 'minute' => $minute], sprintf('every day when the game clock passes %02d:%02d', $hour, $minute), []];
            case 'sees':
                $sees = $game->seesCall();
                $node = ['type' => 'papyrus', 'script' => $sees['script'], 'function' => $sees['function'], 'self' => ['actor' => $filter['npc'] ?? null],
                    'args' => [['ref' => 'player']]];
                try {
                    $self = (new NpcScriptValidator($connection, $playthrough))->normalize([$node])['program'][0]['self'];
                } catch (InvalidArgumentException $error) {
                    throw new InvalidArgumentException(preg_replace('/^program\[0\]\.self\.actor:/', 'filter.npc:', $error->getMessage()) ?? $error->getMessage());
                }

                return [['npc' => $self['label'], 'condition' => self::call($sees, $self['form'], [$player['form']])], "when {$self['label']} sees the player", []];
            case 'event':
                return self::eventFilter($filter, $connection);
            case 'memory':
                self::onlyKeys($filter, ['npc']);
                $checked = isset($filter['npc']) ? self::npcOf($filter['npc'], $connection) : [];

                return [$checked, 'when ' . ($checked['npc'] ?? 'an NPC') . ' stores a new memory', ['npc', 'type', 'text', 'source']];
            case 'diary':
                self::onlyKeys($filter, ['npc', 'source']);
                $playerDiary = is_string($filter['npc'] ?? null) && strcasecmp(trim($filter['npc']), 'player') === 0;
                $checked = !isset($filter['npc']) ? [] : ($playerDiary ? ['npc' => 'player', 'character_id' => 0] : self::npcOf($filter['npc'], $connection));
                $sources = [DiaryPublishedEvent::PLAYER, DiaryPublishedEvent::REQUESTED, DiaryPublishedEvent::WAIT];
                if (isset($filter['source'])) {
                    if (!in_array($filter['source'], $sources, true)) {
                        throw new InvalidArgumentException('filter.source must be one of ' . implode(', ', $sources) . '.');
                    }
                    $checked['source'] = $filter['source'];
                }
                $who = match (true) {
                    !isset($checked['npc']) => 'a diary entry is written',
                    $playerDiary => 'the player\'s diary gets an entry',
                    default => "{$checked['npc']} writes a diary entry",
                };

                return [$checked, "when {$who}" . (isset($checked['source']) ? " ({$checked['source']})" : ''), ['npc', 'source', 'text']];
            case 'script_finished':
                self::onlyKeys($filter, ['script', 'status']);
                $checked = [];
                if (isset($filter['script'])) {
                    $checked['script'] = $connection === null ? self::scriptName($filter['script']) : (new NpcScriptLibrary($connection))->show($filter['script'])['name'];
                    if ($script !== null && strcasecmp($checked['script'], $script) === 0) {
                        throw new InvalidArgumentException('filter.script: a script_finished trigger cannot watch its own script; it would start itself again and again.');
                    }
                }
                if (isset($filter['status'])) {
                    if (!in_array($filter['status'], NpcPlanStore::FINAL_STATES, true)) {
                        throw new InvalidArgumentException('filter.status must be one of ' . implode(', ', NpcPlanStore::FINAL_STATES) . '.');
                    }
                    $checked['status'] = $filter['status'];
                }
                $ends = match ($checked['status'] ?? null) {
                    null => 'ends', 'completed' => 'completes', default => "ends {$checked['status']}",
                };

                return [$checked, 'when ' . (isset($checked['script']) ? "the script {$checked['script']}" : 'a script') . " {$ends}", ['script', 'status', 'reason']];
            default:
                $condition = self::call($game->combatCall(), $player['form'], []);

                return [['condition' => $condition], $event === 'combat_start' ? 'when the player gets into a fight' : 'when the player\'s fight ends', []];
        }
    }

    /**
     * event: the type must be one EventTypeRegistry knows, each where field one its payload declares with a value of
     * the field's type, and the actor an NPC. Without a connection only core types are known, and a plugin type
     * passes on its name alone.
     *
     * @param array<string, mixed> $filter
     * @return array{0: array<string, mixed>, 1: string, 2: list<string>|null}
     */
    private static function eventFilter(array $filter, ?Connection $connection): array
    {
        self::onlyKeys($filter, ['type', 'where', 'actor']);
        $registry = $connection === null ? new EventTypeRegistry(ContextManager::defaultNormalizers()) : EventTypeRegistry::createDefault();
        $type = is_string($filter['type'] ?? null) ? trim($filter['type']) : '';
        $definition = $registry->find($type);
        if ($definition === null && ($connection !== null || !EventTypeRegistry::isPluginTypeName($type))) {
            throw new InvalidArgumentException('filter.type must name a context event type: ' . implode(', ', array_keys($registry->all()))
                . ($connection === null ? ', or a plugin type plugin.<id>.<name>' : '') . '.');
        }
        $where = $filter['where'] ?? [];
        if (!is_array($where) || ($where !== [] && array_is_list($where)) || count($where) > 5) {
            throw new InvalidArgumentException('filter.where must be an object of up to 5 payload field => value.');
        }
        $fields = $definition === null ? null : array_column(array_filter($definition->fields, static fn (array $field): bool => $field['type'] !== 'list'), null, 'name');
        foreach ($where as $name => $value) {
            $field = $fields === null ? ['type' => 'any'] : ($fields[$name] ?? null);
            if ($field === null || preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', (string) $name) !== 1) {
                throw new InvalidArgumentException("filter.where.{$name}: " . ($fields === null ? 'not a field name.'
                    : "{$type} has no such field; its fields are " . implode(', ', array_keys($fields)) . '.'));
            }
            $ok = match ($field['type']) {
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'enum' => in_array($value, $field['options'] ?? [], true),
                'any' => is_scalar($value),
                default => is_string($value) && mb_strlen($value) <= 200,
            };
            if (!$ok) {
                throw new InvalidArgumentException("filter.where.{$name} must be " . match ($field['type']) {
                    'integer' => 'a whole number', 'number' => 'a number', 'boolean' => 'true or false', 'any' => 'text, a number or true or false',
                    'enum' => 'one of ' . implode(', ', $field['options'] ?? []), default => 'text of up to 200 characters',
                } . '.');
            }
        }
        $checked = ['type' => $type] + ($where === [] ? [] : ['where' => $where]);
        $when = "when a {$type} event happens";
        if ($where !== []) {
            $when .= ' with ' . implode(' and ', array_map(static fn (string|int $name): string => "{$name} = " . json_encode($where[$name], JSON_UNESCAPED_UNICODE), array_keys($where)));
        }
        if (isset($filter['actor'])) {
            $actor = self::npcOf($filter['actor'], $connection);
            $checked['actor'] = $actor['npc'];
            if (isset($actor['character_id'])) {
                $checked['character_id'] = $actor['character_id'];
            }
            $when .= " involving {$actor['npc']}";
        }

        $actors = $definition === null ? [] : array_map(static fn (string $role): string => self::ACTOR_PREFIX . $role,
            array_values(array_unique([...array_filter($definition->roles, 'is_string'), self::WITNESS_ROLE])));

        return [$checked, $when, $fields === null ? null : ['type', ...array_keys($fields), ...$actors]];
    }

    /**
     * enter's place_type: a type tag a location can carry (LocationManager::allowedTags, the game's LocType keywords and
     * the custom types), in its own spelling. Without a connection only its form is checked.
     */
    private static function placeType(mixed $type, ?Connection $connection): string
    {
        if (!is_string($type) || trim($type) === '' || mb_strlen($type) > 60) {
            throw new InvalidArgumentException('filter.place_type must name a type of place, such as Inn, City or Farm.');
        }
        if ($connection === null) {
            return trim($type);
        }
        $known = LocationManager::allowedTags();
        foreach ($known as $tag) {
            if (mb_strtolower($tag) === mb_strtolower(trim($type))) {
                return $tag;
            }
        }
        throw new InvalidArgumentException('filter.place_type must be a type the Locations page knows: ' . implode(', ', $known) . '.');
    }

    /**
     * Refuses filter keys an event does not take, naming the ones it does.
     *
     * @param array<string, mixed> $filter
     * @param list<string> $keys
     */
    private static function onlyKeys(array $filter, array $keys): void
    {
        $unknown = array_diff(array_keys($filter), $keys);
        if ($unknown !== []) {
            throw new InvalidArgumentException('filter has unknown fields: ' . implode(', ', $unknown) . '; this event takes ' . implode(', ', $keys) . '.');
        }
    }

    /**
     * An NPC a filter names: its canonical name and character id, or only the name without a connection.
     *
     * @return array{npc: string, character_id?: int}
     */
    private static function npcOf(mixed $name, ?Connection $connection): array
    {
        if (!is_int($name) && (!is_string($name) || trim($name) === '' || mb_strlen($name) > 120)) {
            throw new InvalidArgumentException('filter: the NPC must be named (or given by character id).');
        }
        if ($connection === null) {
            return ['npc' => trim((string) $name)];
        }
        try {
            [$characterId, $canonical] = NpcPlans::npc($name);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException("filter: {$error->getMessage()}");
        }

        return ['npc' => $canonical, 'character_id' => $characterId];
    }

    /** A saved script's name as a filter gives it, checked for form only. */
    private static function scriptName(mixed $name): string
    {
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 80) {
            throw new InvalidArgumentException('filter.script must name a saved script.');
        }

        return trim($name);
    }

    /**
     * The arguments to check a trigger's program with when it is added: an argument holding {{field}} placeholders is
     * left out, so the parameter's default stands in, once each placeholder is one of $fields (null: any).
     *
     * @param list<array{name: string}> $params
     * @param list<string>|null $fields
     */
    public static function checkedArgs(array $params, mixed $args, ?array $fields): mixed
    {
        if (!is_array($args)) {
            return $args;
        }
        $known = array_column($params, 'name');
        foreach ($args as $name => $value) {
            if (!is_string($value) || preg_match_all(self::PLACEHOLDER, $value, $matches) === 0) {
                continue;
            }
            foreach ($matches[1] as $field) {
                if ($fields !== null && !in_array($field, $fields, true)) {
                    throw new InvalidArgumentException("args.{$name}: {{{$field}}} is not a value of this event; it gives "
                        . ($fields === [] ? 'none' : implode(', ', array_map(static fn (string $item): string => "{{{$item}}}", $fields))) . '.');
                }
            }
            if (in_array(strtolower((string) $name), $known, true)) {
                unset($args[$name]);
            }
        }

        return $args;
    }

    /**
     * A trigger's arguments with each {{field}} put in from the event's values; an argument that is one placeholder
     * takes the value as it is, and is left out (its default) when the event has no value for it. A character value
     * ({id, name}) is its character id as text for an actor parameter ($types), so the script names that exact NPC,
     * and its name anywhere else.
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $values
     * @param array<string, string> $types Parameter name => type.
     * @return array<string, mixed>
     */
    private static function filledArgs(array $args, array $values, array $types = []): array
    {
        foreach ($args as $name => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (preg_match(self::PLACEHOLDER, $value, $match) === 1 && $match[0] === trim($value)) {
                $found = $values[$match[1]] ?? null;
                if ($found === null) {
                    unset($args[$name]);
                } elseif (is_array($found)) {
                    $args[$name] = ($types[strtolower((string) $name)] ?? null) === 'actor' ? $found['id'] : $found['name'];
                } else {
                    $args[$name] = $found;
                }
                continue;
            }
            $args[$name] = preg_replace_callback(self::PLACEHOLDER, static fn (array $found): string => match (true) {
                is_bool($values[$found[1]] ?? null) => $values[$found[1]] ? 'true' : 'false',
                is_scalar($values[$found[1]] ?? null) => (string) $values[$found[1]],
                is_array($values[$found[1]] ?? null) => $values[$found[1]]['name'],
                default => '',
            }, $value);
        }

        return $args;
    }

    /**
     * An event's characters as {{actor.<role>}} values: per role the first NPC with it ({id: character id as text,
     * name}), or the player ({id: "player", name: "player"}) when only the player has it. An NPC CHIM has no record
     * of is left out.
     *
     * @param mixed $characters core_context_event.characters_present, decoded.
     * @return array<string, array{id: string, name: string}>
     */
    private static function actorValues(mixed $characters): array
    {
        $values = [];
        foreach (is_array($characters) ? $characters : [] as $character) {
            $key = is_array($character) && is_string($character['role'] ?? null) ? self::ACTOR_PREFIX . $character['role'] : null;
            if ($key === null || (isset($values[$key]) && $values[$key]['id'] !== 'player')) {
                continue;
            }
            if (($character['player'] ?? false) === true) {
                $values[$key] ??= ['id' => 'player', 'name' => 'player'];
                continue;
            }
            $npc = is_int($character['character_id'] ?? null) ? Npc::findByCharacterId($character['character_id']) : null;
            if ($npc !== null) {
                $values[$key] = ['id' => (string) $npc->getCharacterId(), 'name' => $npc->getCanonicalName()];
            }
        }

        return $values;
    }

    /**
     * enter, dialogue and event: the first matching event not matched before, read from CURSOR_MARGIN ids behind the
     * cursor (never before the trigger existed) up to $newest. The cursor moves to it, or to the newest event read.
     *
     * @param array<string, mixed> $row
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    private function scanEvents(array &$row, int $newest, string $mark): ?array
    {
        [$from, $skip] = self::range($row, $newest);
        if ($row['event'] === 'enter' && isset($row['filter']['place_type'])) {
            // A place's types are the user's own when set on the Locations page, else the game's.
            $match = $this->connection->fetchAssociative(
                "SELECT id, payload->>'name' AS what FROM core_context_event WHERE id > ? AND id <= ? AND id <> ALL(?::bigint[]) AND playthrough_id = ? "
                . "AND event_type = 'location' AND location_id IN (SELECT l.location_id FROM core_location l "
                . 'LEFT JOIN core_location_custom c ON c.location_id = l.location_id CROSS JOIN LATERAL jsonb_array_elements_text(COALESCE(c.tags, l.tags)) AS t(tag) '
                . 'WHERE lower(t.tag) = lower(?)) ORDER BY id LIMIT 1',
                [$from, $newest, $skip, $row['playthrough_id'], $row['filter']['place_type']]
            );
        } elseif ($row['event'] === 'enter') {
            $match = $this->connection->fetchAssociative(
                "SELECT id, payload->>'name' AS what FROM core_context_event WHERE id > ? AND id <= ? AND id <> ALL(?::bigint[]) AND playthrough_id = ? "
                . "AND event_type = 'location' AND (location_id = ? OR lower(payload->>'name') = lower(?)) ORDER BY id LIMIT 1",
                [$from, $newest, $skip, $row['playthrough_id'], $row['filter']['location_id'], $row['filter']['place']]
            );
        } elseif ($row['event'] === 'dialogue') {
            $match = $this->connection->fetchAssociative(
                "SELECT id, payload->>'text' AS what FROM core_context_event WHERE id > ? AND id <= ? AND id <> ALL(?::bigint[]) AND playthrough_id = ? "
                . "AND event_type = 'dialogue' AND characters_present @> '[{\"player\": true, \"role\": \"speaker\"}]'::jsonb AND payload->>'text' ILIKE ? "
                . 'ORDER BY id LIMIT 1',
                [$from, $newest, $skip, $row['playthrough_id'], '%' . addcslashes($row['filter']['text'], '%_\\') . '%']
            );
        } else {
            // event: text values compare without case, others as JSON (so 3 and 3.0 are equal).
            $sql = 'SELECT id, payload, characters_present FROM core_context_event WHERE id > ? AND id <= ? AND id <> ALL(?::bigint[]) '
                . 'AND playthrough_id = ? AND event_type = ?';
            $params = [$from, $newest, $skip, $row['playthrough_id'], $row['filter']['type']];
            foreach ($row['filter']['where'] ?? [] as $field => $value) {
                $sql .= is_string($value) ? ' AND lower(payload->>CAST(? AS text)) = lower(?)' : ' AND payload->CAST(? AS text) = CAST(? AS jsonb)';
                array_push($params, (string) $field, is_string($value) ? $value : self::json($value));
            }
            if (isset($row['filter']['character_id'])) {
                $sql .= ' AND characters_present @> CAST(? AS jsonb)';
                $params[] = self::json([['character_id' => (int) $row['filter']['character_id']]]);
            }
            $match = $this->connection->fetchAssociative($sql . ' ORDER BY id LIMIT 1', $params);
        }
        if ($match === false) {
            $row['state']['cursor'] = max((int) $row['state']['cursor'], $newest);
            $row['state']['mark'] = $mark;

            return null;
        }
        unset($row['state']['mark']);
        self::matched($row, (int) $match['id']);
        if ($row['event'] === 'enter') {
            $place = $match['what'] ?? $row['filter']['place'] ?? $row['filter']['place_type'];

            return ["entered {$place}", ['place' => $place] + (isset($row['filter']['place_type']) ? ['place_type' => $row['filter']['place_type']] : [])];
        }
        if ($row['event'] === 'dialogue') {
            return ['the player said "' . mb_substr((string) $match['what'], 0, 80) . '"', ['text' => (string) $match['what']]];
        }
        $payload = json_decode((string) $match['payload'], true) ?: [];
        $values = ['type' => $row['filter']['type']] + array_filter($payload, 'is_scalar')
            + self::actorValues(json_decode((string) ($match['characters_present'] ?? '[]'), true));

        return ["a {$row['filter']['type']} event" . (is_string($payload['text'] ?? null) ? ': ' . mb_substr($payload['text'], 0, 80) : ''), $values];
    }

    /**
     * memory, diary and script_finished: the first queued happening of the kind that matches the
     * filter and was not matched before, read like scanEvents() from at most HAPPENING_BATCH rows up to $newest.
     *
     * @param array<string, mixed> $row
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    private function scanHappenings(array &$row, int $newest, string $mark): ?array
    {
        [$from, $skip] = self::range($row, $newest);
        $queued = $this->connection->fetchAllAssociative(
            'SELECT id, payload FROM core_npc_trigger_happening WHERE id > ? AND id <= ? AND id <> ALL(?::bigint[]) AND playthrough_id = ? AND event = ? '
            . 'ORDER BY id LIMIT ' . self::HAPPENING_BATCH,
            [$from, $newest, $skip, $row['playthrough_id'], $row['event']]
        );
        $filter = $row['filter'];
        foreach ($queued as $happening) {
            $payload = json_decode((string) $happening['payload'], true) ?: [];
            $characterId = $payload['character_id'] ?? null;
            $matches = match ($row['event']) {
                // A memory its own script's remember stored never fires it again.
                'memory' => (!isset($filter['character_id']) || $characterId === $filter['character_id']
                    || in_array($filter['character_id'], $payload['character_ids'] ?? [], true)) && !self::ranAs($row['name'], (string) ($payload['script'] ?? '')),
                'diary' => (!isset($filter['character_id']) || ($characterId ?? 0) === $filter['character_id'])
                    && (!isset($filter['source']) || ($payload['source'] ?? null) === $filter['source']),
                // Without a script filter, its own script's end never fires it again.
                default => (isset($filter['script']) ? self::ranAs($filter['script'], (string) ($payload['script'] ?? '')) : !self::ranAs($row['name'], (string) ($payload['script'] ?? '')))
                    && (!isset($filter['status']) || ($payload['status'] ?? null) === $filter['status']),
            };
            if ($matches) {
                unset($row['state']['mark']);
                self::matched($row, (int) $happening['id']);

                return $this->happeningValues($row['event'], $payload);
            }
        }
        // A full batch leaves the rest for the next pass; otherwise everything up to $newest was read.
        $full = count($queued) === self::HAPPENING_BATCH;
        $last = $full ? (int) $queued[self::HAPPENING_BATCH - 1]['id'] : $newest;
        $row['state']['cursor'] = max((int) $row['state']['cursor'], $last);
        if ($full) {
            unset($row['state']['mark']);
        } else {
            $row['state']['mark'] = $mark;
        }

        return null;
    }

    /**
     * The newest id of a cursor table and its mark: that id with the count of rows inside the cursor margin, so a row
     * that commits late below the newest id changes the mark too.
     *
     * @return array{0: int, 1: string}
     */
    private function newest(string $table): array
    {
        $found = $this->connection->fetchAssociative("SELECT m.top, (SELECT count(*) FROM {$table} WHERE id > m.top - ?) AS near "
            . "FROM (SELECT COALESCE(max(id), 0) AS top FROM {$table}) m", [self::CURSOR_MARGIN]);

        return [(int) $found['top'], "{$found['top']}:{$found['near']}"];
    }

    /**
     * Whether a cursor trigger already read everything up to this mark and matched nothing: then nothing new can match
     * and its scan is skipped.
     *
     * @param array<string, mixed> $row
     */
    private static function unchanged(array $row, string $mark): bool
    {
        return $mark !== '' && ($row['state']['mark'] ?? null) === $mark;
    }

    /**
     * The pass's write-back found the trigger changed meanwhile (edited, switched off, removed or hidden): the state
     * written elsewhere stays. A firing this pass made is still recorded while the trigger is on. A watch the pass gave
     * it is let go only when no other trigger holds it (releaseWatch), and then later triggers in this pass do not join it.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $before
     */
    private function changedElsewhere(array $row, array $before, array $scope): void
    {
        $kept = 0;
        if ($row['history'] !== $before['history']) {
            $kept = (int) $this->connection->executeStatement(
                "UPDATE core_npc_script_trigger SET status = CASE WHEN ? = 'spent' THEN 'spent' ELSE status END, fired = ?, last_fired_gamets = ?, last_result = ?, "
                . "history = ?, updated_at = now() WHERE trigger_id = ? AND status <> 'off' AND NOT plugin_hidden",
                [$row['status'], $row['fired'], $row['last_fired_gamets'], $row['last_result'], self::json($row['history']), $row['trigger_id']]
            );
        }
        Logger::log(Logger::INFO, 'NpcScript', "npc_trigger_changed_elsewhere trigger={$row['trigger_id']} reason=edited_or_removed_during_pass"
            . ($kept > 0 ? ' firing=recorded' : ''));
        $watchId = $row['state']['watch_id'] ?? null;
        if (is_string($watchId) && $this->releaseWatch($row['state'] + ['playthrough_id' => $scope['playthrough_id']]) && isset($this->watches[$watchId])) {
            $this->watches[$watchId]['state'] = 'failed';
        }
    }

    /**
     * What a matched happening says and the values its placeholders take; character ids become names here, off the
     * publishing path.
     *
     * @param array<string, mixed> $payload
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function happeningValues(string $event, array $payload): array
    {
        $name = static fn (mixed $id): ?string => is_int($id) ? Npc::findByCharacterId($id)?->getCanonicalName() : null;
        $text = is_string($payload['text'] ?? null) ? ': ' . mb_substr($payload['text'], 0, 80) : '';
        switch ($event) {
            case 'memory':
                $npc = $name($payload['character_id'] ?? null);

                return [($npc ?? 'an NPC') . " stored a memory{$text}", ['npc' => $npc, 'type' => $payload['type'] ?? null, 'text' => $payload['text'] ?? null,
                    'source' => $payload['source'] ?? null]];
            case 'diary':
                $npc = ($payload['character_id'] ?? null) === null ? 'player' : $name($payload['character_id']);

                return [($npc === 'player' ? 'the player\'s diary' : ($npc ?? 'an NPC')) . " got an entry{$text}", ['npc' => $npc, 'source' => $payload['source'] ?? null,
                    'text' => $payload['text'] ?? null]];
            default:
                return ['the script ' . ($payload['script'] ?? '?') . ' ended ' . ($payload['status'] ?? ''), ['script' => $payload['script'] ?? null,
                    'status' => $payload['status'] ?? null, 'reason' => $payload['reason'] ?? null]];
        }
    }

    /**
     * Whether a running script's name is a run of the saved script: its run name (NpcScriptLibrary::program), or the
     * name a trigger gives it (the first 40 characters and " t" with the trigger's 8-character label).
     */
    private static function ranAs(string $saved, string $run): bool
    {
        $base = str_replace('.', ' ', $saved);

        return $run !== '' && (mb_strtolower($run) === mb_strtolower($base)
            || preg_match('/\A' . preg_quote(mb_substr($base, 0, 40), '/') . ' t[0-9a-f]{8}\z/iu', $run) === 1);
    }

    /**
     * Where a cursor read starts (CURSOR_MARGIN ids back, never before the trigger existed) and the ids it already
     * matched, as a PostgreSQL array. A row without a cursor starts at $newest.
     *
     * @param array<string, mixed> $row
     * @return array{0: int, 1: string}
     */
    private static function range(array &$row, int $newest): array
    {
        $row['state']['cursor'] = (int) ($row['state']['cursor'] ?? $newest);
        $floor = (int) ($row['state']['floor'] ?? $row['state']['cursor']);

        return [max($floor, $row['state']['cursor'] - self::CURSOR_MARGIN), '{' . implode(',', array_map('intval', $row['state']['seen'] ?? [])) . '}'];
    }

    /**
     * Moves the cursor to a matched id and remembers it.
     *
     * @param array<string, mixed> $row
     */
    private static function matched(array &$row, int $id): void
    {
        $row['state']['cursor'] = max((int) $row['state']['cursor'], $id);
        $cursor = $row['state']['cursor'];
        // Only ids inside the margin can be read again, so the newest few matches are enough to remember.
        $row['state']['seen'] = array_slice([...array_filter(array_map('intval', $row['state']['seen'] ?? []),
            static fn (int $seen): bool => $seen > $cursor - self::CURSOR_MARGIN), $id], -20);
    }

    /**
     * time: true when the game clock passed the time of day since the last reading in the same load. The first
     * reading, a new load (session) and a clock that went back only remember the time.
     *
     * @param array<string, mixed> $row
     */
    private function clockPassed(array &$row, array $scope): ?string
    {
        $perDay = 1440;
        $now = $scope['gamets'] * $perDay / WorldManager::GAMETS_PER_DAY;
        $last = ($row['state']['session_id'] ?? null) === $scope['session_id'] ? ($row['state']['minutes'] ?? null) : null;
        if ($last === null || $now < $last) {
            $row['state']['minutes'] = $now;
            $row['state']['session_id'] = $scope['session_id'];

            return null;
        }
        // The reading is kept until the clock passes the time: a pass where it did not writes nothing.
        $at = $row['filter']['hour'] * 60 + $row['filter']['minute'];
        if (floor(($now - $at) / $perDay) <= floor(($last - $at) / $perDay)) {
            return null;
        }
        $row['state']['minutes'] = $now;

        return sprintf('the clock passed %02d:%02d', $row['filter']['hour'], $row['filter']['minute']);
    }

    /**
     * combat_start, combat_end and sees: a condition watch in the game, first waiting for the opposite of the firing
     * state (arm), then for the firing state (fire). A met fire watch is the event. Triggers waiting for the same
     * condition share its watch (the id is made from the condition), and all of them hold at most TRIGGER_WATCHES; a
     * trigger that finds none free waits in turn (queued_at).
     *
     * @param array<string, mixed> $row
     */
    private function watched(array &$row, array $scope): ?string
    {
        if ($this->game === null) {
            return null;
        }
        $state = &$row['state'];
        if (($state['session_id'] ?? null) !== $scope['session_id']) {
            // A new load: its watches are gone, so arming starts again.
            $state = ['session_id' => $scope['session_id'], 'phase' => 'arm'];
        }
        $ids = ['playthrough_id' => $scope['playthrough_id'], 'session_id' => $scope['session_id']];
        if (isset($state['watch_id'])) {
            $watch = $this->watchState((string) $state['watch_id'], $ids);
            if ($watch['state'] === 'running') {
                return null;
            }
            unset($state['watch_id'], $state['watch_since']);
            if ($watch['state'] === 'turn') {
                // Gave way to a waiting trigger: back of the queue, same phase.
                $state['queued_at'] = time();

                return null;
            }
            if ($watch['state'] === 'met') {
                if ($state['phase'] === 'fire') {
                    $state['phase'] = 'arm';

                    return match ($row['event']) {
                        'sees' => "{$row['filter']['npc']} saw the player",
                        'combat_start' => 'the player got into a fight',
                        default => 'the player\'s fight ended',
                    };
                }
                $state['phase'] = 'fire';
            } elseif (($watch['reason'] ?? null) !== 'timeout') {
                $state['retry_at'] = time() + self::WATCH_RETRY_SECONDS;
                Logger::log(Logger::DEBUG, 'NpcScript', "npc_trigger_watch_failed trigger={$row['trigger_id']} reason=" . ($watch['reason'] ?? '-'));
            }
        }
        if (time() < ($state['retry_at'] ?? 0)) {
            return null;
        }
        // combat_end fires when the fight condition stops holding; the others when theirs starts to hold.
        $fireWhenTrue = $row['event'] !== 'combat_end';
        $wantTrue = $state['phase'] === 'fire' ? $fireWhenTrue : !$fireWhenTrue;
        $condition = $wantTrue ? $row['filter']['condition'] : ['not' => $row['filter']['condition']];
        $watchId = 'trigger:' . substr(sha1(self::json($condition)), 0, 20);
        if (isset($this->watches[$watchId])) {
            // Another trigger holds this condition's watch: share it. One that ended in this pass starts again next pass.
            $watch = $this->watchState($watchId, $ids);
            if ($watch['state'] === 'running') {
                $state['watch_id'] = $watchId;
                $state['watch_since'] = $watch['since'];
                unset($state['queued_at']);
            }

            return null;
        }
        $held = count(array_filter($this->watches, static fn (array $watch): bool => in_array($watch['state'], [null, 'running'], true)));
        if ($held >= self::TRIGGER_WATCHES) {
            if (!isset($state['queued_at'])) {
                Logger::log(Logger::DEBUG, 'NpcScript', "npc_trigger_watch_queued trigger={$row['trigger_id']} reason=all_" . self::TRIGGER_WATCHES . '_trigger_watches_held');
            }
            $state['queued_at'] ??= time();
            $this->waiting = true;

            return null;
        }
        unset($state['retry_at']);
        // No trigger holds this id, but the game may still (a release that never arrived), and it would answer a start
        // with that old, maybe met, watch. Let it go first, so the new watch never fires for a moment that is over; when
        // the game does not answer the release, the start waits too.
        if (!$this->letGo($ids['playthrough_id'], $ids['session_id'], $watchId)) {
            $state['retry_at'] = time() + self::WATCH_RETRY_SECONDS;
            Logger::log(Logger::INFO, 'NpcScript', "npc_trigger_watch_deferred trigger={$row['trigger_id']} reason=release_unanswered (start waits "
                . self::WATCH_RETRY_SECONDS . 's)');

            return null;
        }
        try {
            $this->game->call('script.watch.start', $ids + [
                'watch_id' => $watchId, 'condition' => $condition, 'poll_ms' => self::WATCH_POLL_MS, 'timeout_s' => self::WATCH_SECONDS,
            ], self::TIMEOUT_MS);
        } catch (GameCallFailedException $error) {
            // busy (every game watch taken, by scripts too) or a refused condition: sent again later.
            $state['retry_at'] = time() + ($error->errorCode === 'busy' ? 2 : self::WATCH_RETRY_SECONDS);
            if ($error->errorCode === 'busy') {
                $state['queued_at'] ??= time();
            }
            Logger::log(Logger::DEBUG, 'NpcScript', "npc_trigger_watch_refused trigger={$row['trigger_id']} reason={$error->errorCode}");

            return null;
        }
        $this->watches[$watchId] = ['state' => 'running', 'since' => time()];
        $state['watch_id'] = $watchId;
        $state['watch_since'] = time();
        unset($state['queued_at']);

        return null;
    }

    /**
     * A trigger watch's state in this pass, asked from the game once and shared by every trigger holding it: running,
     * met, failed (with its reason) or turn (running for WATCH_TURN_SECONDS while a trigger waits: it gives way).
     *
     * @param array{playthrough_id: string, session_id: string} $ids
     * @return array{state: string, since: int, reason?: string}
     */
    private function watchState(string $watchId, array $ids): array
    {
        $watch = $this->watches[$watchId] ?? ['state' => null, 'since' => 0];
        if ($watch['state'] === null) {
            try {
                $result = $this->game?->call('script.watch.status', $ids + ['watch_id' => $watchId], self::TIMEOUT_MS) ?? [];
            } catch (GameCallFailedException) {
                $result = ['state' => 'failed', 'reason' => 'not_held'];
            } catch (GameRpcException) {
                // The game did not answer: the holders keep it and the next pass asks again.
                $watch['state'] = 'running';
                $this->watches[$watchId] = $watch;

                return $watch;
            }
            $watch['state'] = in_array($result['state'] ?? null, ['running', 'met'], true) ? $result['state'] : 'failed';
            $watch['reason'] = (string) ($result['reason'] ?? $result['state'] ?? '-');
            if ($watch['state'] === 'running' && $this->waiting && !$this->turned && time() - $watch['since'] >= self::WATCH_TURN_SECONDS) {
                $watch['state'] = 'turn';
                $this->turned = true;
            }
            $this->watches[$watchId] = $watch;
        }

        return $watch;
    }

    /**
     * Starts the trigger's saved script as a normal script, unless the cooldown has not passed or the script cannot
     * start now (the caps, its last run still going, arguments the program no longer takes): then the firing is skipped.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $values The event's values for {{field}} placeholders in the arguments.
     */
    private function fire(array &$row, array $scope, string $what, array $values = []): bool
    {
        $label = substr($row['trigger_id'], 0, 8);
        $last = $row['last_fired_gamets'] === null ? null : (int) $row['last_fired_gamets'];
        if ($last !== null && $row['cooldown_minutes'] > 0 && $scope['gamets'] >= $last
            && $scope['gamets'] < $last + NpcPlanValidator::gametsOf((int) $row['cooldown_minutes'])) {
            return $this->skipped($row, $scope, $what, 'cooldown');
        }
        try {
            $library = new NpcScriptLibrary($this->connection);
            $types = array_column($library->show($row['name'])['params'], 'type', 'name');
            $bound = $library->program($row['name'], self::filledArgs(json_decode((string) $row['args'], true) ?: [], $values, $types));
            $script = (new NpcScripts($this->connection))->run($bound['program'], null, mb_substr($bound['name'], 0, 40) . " t{$label}", false, false, "trigger:{$label}");
        } catch (InvalidArgumentException $error) {
            return $this->skipped($row, $scope, $what, $error->getMessage());
        }
        $row['fired'] = (int) $row['fired'] + 1;
        $row['last_fired_gamets'] = $scope['gamets'];
        $row['last_result'] = "started script {$script['script_id']}: {$what}";
        self::remember($row, $scope, ['started' => true, 'what' => $what, 'script_id' => $script['script_id']]);
        if ($row['once']) {
            $row['status'] = 'spent';
            $this->releaseWatch($row['state'] + ['playthrough_id' => $scope['playthrough_id']]);
        }
        Logger::log(Logger::INFO, 'NpcScript', "npc_trigger_fired trigger={$row['trigger_id']} script={$script['script_id']} event={$row['event']}");

        return true;
    }

    /** The load (session) the playthrough is played in now, or null when it is not the active one. */
    private static function loadOf(string $playthrough): ?string
    {
        $session = Playthrough::findActiveSession();

        return $session !== null && $session['playthrough_id'] === $playthrough ? $session['session_id'] : null;
    }

    /**
     * Records a firing that started nothing.
     *
     * @param array<string, mixed> $row
     */
    private function skipped(array &$row, array $scope, string $what, string $reason): bool
    {
        $row['last_result'] = "skipped ({$what}): {$reason}";
        self::remember($row, $scope, ['started' => false, 'what' => $what, 'reason' => mb_substr($reason, 0, 300)]);
        Logger::log(Logger::INFO, 'NpcScript', "npc_trigger_skipped trigger={$row['trigger_id']} event={$row['event']} reason=" . mb_substr($reason, 0, 200));

        return false;
    }

    /**
     * Puts a firing at the head of the trigger's history, with the game time and real time, keeping HISTORY_KEEP.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $entry
     */
    private static function remember(array &$row, array $scope, array $entry): void
    {
        $entry = ['gamets' => $scope['gamets'], 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'what' => mb_substr($entry['what'], 0, 200)] + $entry;
        $row['history'] = array_slice([$entry, ...(is_array($row['history'] ?? null) ? $row['history'] : [])], 0, self::HISTORY_KEEP);
    }

    /**
     * Lets a trigger's condition watch go, when it has one and no other active trigger shares it; a game that does not
     * answer drops it with its load. Call it once the trigger is no longer active with that state. NpcScriptLibrary::delete
     * uses it for the triggers a deleted script takes with it.
     *
     * @param array<string, mixed> $state The trigger's state, with playthrough_id.
     * @return bool Whether the watch was let go.
     */
    public function releaseWatch(array $state): bool
    {
        if (!isset($state['watch_id'], $state['session_id'], $state['playthrough_id']) || $this->game === null) {
            return false;
        }
        if ($this->connection->fetchOne("SELECT 1 FROM core_npc_script_trigger WHERE playthrough_id = ? AND status = 'active' AND NOT plugin_hidden "
            . "AND state->>'watch_id' = ? LIMIT 1", [$state['playthrough_id'], $state['watch_id']]) !== false) {
            return false;
        }
        $this->letGo((string) $state['playthrough_id'], (string) $state['session_id'], (string) $state['watch_id']);

        return true;
    }

    /**
     * Asks the game to let one watch go. False when the game did not take the release (no answer, or a refusal); the
     * watch is then gone with the load, or let go when it times out.
     */
    private function letGo(string $playthroughId, string $sessionId, string $watchId): bool
    {
        try {
            $this->game?->call('script.watch.release', ['playthrough_id' => $playthroughId, 'session_id' => $sessionId, 'watch_id' => $watchId], self::TIMEOUT_MS);
        } catch (GameRpcException $error) {
            Logger::log(Logger::DEBUG, 'NpcScript', "npc_trigger_watch_release_failed watch={$watchId} reason=" . mb_substr($error->getMessage(), 0, 120));

            return false;
        }

        return true;
    }

    /**
     * Every trigger of a playthrough for the Automations page, active ones first: the list() fields plus the owner's
     * entry key, the game time it last fired, when it was made and its recent firings (history, newest first). A
     * started firing also says how its script ended (outcome {status, reason}; null while it runs or once it is gone).
     * A disabled plugin's are left out.
     *
     * @return list<array<string, mixed>>
     */
    public function overview(string $playthroughId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT t.*, d.name FROM core_npc_script_trigger t JOIN core_npc_script_def d USING (def_id) WHERE t.playthrough_id = ? AND NOT t.plugin_hidden '
            . "ORDER BY t.status = 'active' DESC, t.created_at",
            [$playthroughId]
        );
        $histories = [];
        foreach ($rows as $row) {
            $histories[$row['trigger_id']] = json_decode((string) $row['history'], true) ?: [];
        }
        $scriptIds = array_unique(array_filter(array_column(array_merge(...array_values($histories)), 'script_id'), 'is_string'));
        $outcomes = $scriptIds === [] ? [] : array_column($this->connection->fetchAllAssociative(
            'SELECT plan_id::text AS plan_id, status, reason FROM core_npc_plan WHERE plan_id = ANY(?::uuid[])', ['{' . implode(',', $scriptIds) . '}']
        ), null, 'plan_id');
        foreach ($histories as &$history) {
            foreach ($history as &$entry) {
                if (isset($entry['script_id'])) {
                    $found = $outcomes[$entry['script_id']] ?? null;
                    $entry['outcome'] = $found === null || $found['status'] === 'active' ? null : ['status' => $found['status'], 'reason' => $found['reason']];
                }
            }
        }
        unset($history, $entry);

        return array_map(static fn (array $row): array => [
            'trigger_id' => $row['trigger_id'], 'event' => $row['event'], 'filter' => array_diff_key(json_decode((string) $row['filter'], true) ?? [], ['condition' => true]),
            'script' => $row['name'], 'args' => json_decode((string) $row['args'], true), 'once' => (bool) $row['once'],
            'cooldown_minutes' => (int) $row['cooldown_minutes'], 'status' => $row['status'], 'fired' => (int) $row['fired'],
            'last_fired_gamets' => $row['last_fired_gamets'] === null ? null : (int) $row['last_fired_gamets'], 'last_result' => $row['last_result'],
            'plugin' => $row['plugin_id'], 'plugin_key' => $row['plugin_key'], 'added_by' => $row['added_by'] ?? 'assistant', 'created_at' => $row['created_at'],
            'history' => $histories[$row['trigger_id']],
        ], $rows);
    }

    /**
     * Switches a trigger of the active playthrough off or on (the Automations page). Off keeps the row, of the
     * assistant or a plugin, and lets its watch go. On starts it again from now: an event cursor
     * moves to the newest event and any other state is dropped, so nothing that happened while it was off fires it.
     *
     * @return array{trigger_id: string, status: string}
     */
    public function switchTo(mixed $triggerId, bool $on): array
    {
        $playthrough = Playthrough::findActiveId() ?? throw new InvalidArgumentException('No playthrough is active.');
        if (!is_string($triggerId) || preg_match('/\A[0-9a-f-]{36}\z/i', trim($triggerId)) !== 1) {
            throw new InvalidArgumentException('trigger_id must be an id from npc_trigger list.');
        }
        $id = strtolower(trim($triggerId));
        if (!$on) {
            $state = $this->connection->fetchOne("UPDATE core_npc_script_trigger SET status = 'off', last_result = 'switched off by the player', updated_at = now() "
                . "WHERE trigger_id = ? AND playthrough_id = ? AND status <> 'off' AND NOT plugin_hidden RETURNING state", [$id, $playthrough]);
            if ($state !== false) {
                $this->releaseWatch(json_decode((string) $state, true) + ['playthrough_id' => $playthrough]);
            }
        } else {
            $this->connection->transactional(function () use ($id, $playthrough): void {
                $row = $this->connection->fetchAssociative("SELECT event, state FROM core_npc_script_trigger WHERE trigger_id = ? AND playthrough_id = ? "
                    . "AND status <> 'active' AND NOT plugin_hidden", [$id, $playthrough]);
                if ($row === false) {
                    return;
                }
                $table = in_array($row['event'], self::HAPPENINGS, true) ? 'core_npc_trigger_happening' : 'core_context_event';
                $newest = (int) $this->connection->fetchOne("SELECT COALESCE(max(id), 0) FROM {$table}");
                if (in_array($row['event'], self::HAPPENINGS, true)) {
                    self::mark([$row['event'] => 1]);
                }
                $state = isset(json_decode((string) $row['state'], true)['cursor']) ? ['cursor' => $newest, 'floor' => $newest, 'seen' => [], 'session_id' => self::loadOf($playthrough)] : [];
                $this->connection->executeStatement("UPDATE core_npc_script_trigger SET status = 'active', state = ?, last_result = 'switched on by the player', "
                    . 'updated_at = now() WHERE trigger_id = ?', [self::json((object) $state), $id]);
            });
            (new WorkerWake())->signal(NpcPlanWorker::NAME);
        }
        $status = $this->connection->fetchOne('SELECT status FROM core_npc_script_trigger WHERE trigger_id = ? AND playthrough_id = ? AND NOT plugin_hidden', [$id, $playthrough]);
        if ($status === false) {
            throw new InvalidArgumentException('This playthrough has no trigger with that id.');
        }
        Logger::log(Logger::INFO, 'NpcScript', "npc_trigger_switched trigger={$id} status={$status}");

        return ['trigger_id' => $id, 'status' => (string) $status];
    }

    /**
     * A one-call condition as the game evaluates it: $call {script, function} on $self with $args.
     *
     * @param array{script: string, function: string} $call
     * @param array<string, string> $self
     * @param list<mixed> $args
     * @return array<string, mixed>
     */
    private static function call(array $call, array $self, array $args): array
    {
        return ['left' => ['call' => ['script' => $call['script'], 'function' => $call['function'], 'self' => $self, 'args' => $args]]];
    }

    /** JSON for a jsonb column; objects stay objects. */
    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
