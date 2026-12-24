<?php

/**
 * Sends plugin pushes to the running game and keeps their rows: the server half of the plugin API's game().
 *
 * Every push is one GameRpc call (notify-server /rpc, then chim.dll) with an
 * plugin.* method, stamped with the active playthrough and its current load
 * session; the game drops a push for a load it no longer plays. Each push is
 * stored in core_plugin_request first, so rates, cooldowns, delayed pushes,
 * turns and action results can be checked from any PHP process.
 *
 * Turns are two steps, because the server never starts speech by itself:
 * plugin.turn tells the game that a turn is waiting, with its turn id and length,
 * and the game asks for it when nobody else is speaking: a short turn with a
 * dialogue.plugin_turn request (or a narrator generate with the "plugin"
 * trigger), a full turn with an ordinary player-shaped dialogue.request that
 * names the turn, so it runs the player-turn pipeline (actions, hooks, Rechat).
 * takeTurn() hands the stored instruction to that request once. A turn the game
 * asked for itself (CHIM_API.RequestTurn) is stored under the turn id the game
 * made. Every turn ends once: completeTurn() records spoken, skipped or failed
 * and queues plugin.turn.completed for its owner, and deliverDue() ends the
 * turns nobody asked for or finished in time.
 *
 * A Director scene is stored as a director moment of source
 * "plugin"; plugin.director tells the game, which starts it through the
 * Director scene route with that moment id.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Dao\PluginGameDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcActor;
use Chim\Core\Entities\System\DirectorMoment;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\Playthrough;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Logging\DatabaseLlmRequestRecorder;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\Api\GameNotConnectedException;
use Chim\Managers\PluginManager\Api\GameService;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ActionCompletedPayload;
use Chim\Managers\PluginManager\Api\Payload\TurnCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\TurnRequestedPayload;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Throwable;

final class GameBridge
{
    // The RPC method of each push kind, as listed in notify-server's RPC_METHODS and chim.dll's call table.
    public const METHODS = [
        'notify' => 'plugin.notify',
        'turn' => 'plugin.turn',
        'action' => 'plugin.action',
        'mod_event' => 'plugin.mod_event',
        'override' => 'plugin.override',
        // A fixed line spoken without the LLM, and a speech stop.
        'say' => 'plugin.say',
        'interrupt' => 'plugin.interrupt',
        // A readable letter for the player, placed like a Background Life letter.
        'letter' => 'plugin.letter',
        // A Director scene a plugin started.
        'director' => 'plugin.director',
        // One of core's own happenings, for the plugins that listed it in "game_events".
        'core_event' => 'plugin.core_event',
    ];
    // The plugin id core_event rows are stored and sent under, as NPC plans use NpcPlanRunner::PLUGIN_ID.
    public const CORE_PLUGIN_ID = 'chim-core';
    // core_event pushes allowed in CORE_EVENT_WINDOW_SECONDS; more are dropped, so a burst of memories never floods the game.
    private const CORE_EVENT_RATE = 8;
    private const CORE_EVENT_WINDOW_SECONDS = 10;
    // How long the game has to acknowledge a push. The push only queues work in game, so it answers at once.
    private const GAME_TIMEOUT_MS = 2000;
    // How long a waiting turn may be asked for; the game waits for the floor before it asks.
    public const TURN_LIFETIME_SECONDS = 120;
    // The dialogue.text a full turn without an as_player line is asked for with. It is never shown, recorded or quoted.
    public const SILENT_TURN_LINE = '...';
    // The director moment source of a scene a plugin started.
    public const DIRECTOR_SOURCE = 'plugin';
    // How long the game script has to answer an action; the game reports "expired" after it.
    public const ACTION_TIMEOUT_SECONDS = 15;
    // How long after an action was sent a later result of it is still taken.
    public const LATER_RESULT_SECONDS = 600;
    // Only these results may start a follow-up line; a cancelled, unanswered, unknown or expired action never does.
    private const FOLLOW_UP_STATUSES = ['succeeded', 'failed'];
    // The stored status of a turn row that ended, by TurnCompletedEvent status.
    private const TURN_ROW_STATUSES = [
        TurnCompletedEvent::SPOKEN => 'succeeded',
        TurnCompletedEvent::SKIPPED => 'skipped',
        TurnCompletedEvent::FAILED => 'failed',
        TurnCompletedEvent::EXPIRED => 'expired',
    ];
    // How many unfinished turns one deliverDue() run ends.
    private const UNFINISHED_TURNS_PER_RUN = 50;
    // Finished push rows are kept this long for rates, cooldowns and the log, then removed.
    private const KEEP_DAYS = 2;
    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';

    // Set once director() has warned that no Director model is chosen.
    private static bool $noDirectorModelLogged = false;

    /**
     * @param \Closure(string, array<string, mixed>): void|null $send Delivers one call to the game; null uses GameRpcClient.
     */
    public function __construct(private readonly ?\Closure $send = null)
    {
    }

    /**
     * Returns the active playthrough and its current load session, or null when no game has loaded.
     *
     * @return array{playthrough_id: string, session_id: string}|null
     */
    public static function session(): ?array
    {
        Database::boot();

        return Playthrough::findActiveSession();
    }

    /**
     * Returns the game's reference to an NPC ({plugin, refid}, as GameRpc calls name actors), or null when it has none.
     *
     * @return array{plugin: string, refid: string}|null
     */
    public static function actorReference(int $characterId): ?array
    {
        Database::boot();
        $actor = NpcActor::findByCharacterId($characterId)[0] ?? null;

        return $actor === null ? null : ['plugin' => $actor->getPlugin(), 'refid' => $actor->getRefId()];
    }

    /**
     * Stores one push and sends it now, or keeps it for the plugin-events worker when it has a delay.
     *
     * Returns the request id, or null when no game has loaded or the game did not take the push (the row is then dropped).
     *
     * @param array<string, mixed> $wire The call's own parameters; the session fields are added here.
     * @param array<string, mixed> $server What only the server keeps with the row, never sent.
     */
    public function push(
        string $pluginId,
        string $kind,
        array $wire,
        ?int $characterId = null,
        ?string $action = null,
        int $delaySeconds = 0,
        array $server = [],
        ?string $requestId = null,
    ): ?string {
        $session = self::session();
        if ($session === null) {
            return null;
        }
        $now = self::now();
        $requestId ??= self::uuid();
        $wire = ['playthrough_id' => $session['playthrough_id'], 'session_id' => $session['session_id'],
            'plugin_id' => $pluginId, 'request_id' => $requestId] + $wire;
        PluginGameDAO::insertRequest([
            'request_id' => $requestId,
            'plugin_id' => $pluginId,
            'kind' => $kind,
            'playthrough_id' => $session['playthrough_id'],
            'session_id' => $session['session_id'],
            'character_id' => $characterId,
            'action' => $action,
            'params' => ['wire' => $wire, 'server' => (object) $server],
            'status' => $delaySeconds > 0 ? 'scheduled' : 'sent',
            'created_at' => $now,
            'due_at' => $now->modify('+' . max(0, $delaySeconds) . ' seconds'),
        ]);
        if ($delaySeconds > 0) {
            return $requestId;
        }
        if (!$this->deliver(self::METHODS[$kind], $wire)) {
            PluginGameDAO::moveRequest($requestId, ['sent'], 'dropped', 'not_delivered', self::now());
            return null;
        }

        return $requestId;
    }

    /**
     * Announces one core happening to the game with plugin.core_event; false when it was not sent.
     *
     * The game sends the mod event $event once for Papyrus and hands it to the C++ listeners of $pluginIds. Nothing is
     * sent for another playthrough than the loaded one, or over CORE_EVENT_RATE.
     *
     * @param string $event A CoreEvents::GAME_EVENTS mod event name, such as CHIM_MemoryAdded.
     * @param string $json The mod event's strArg, a JSON object of at most 4 KiB.
     * @param int|null $characterId The NPC sent as the event's sender, when it is one the game knows.
     * @param list<string> $pluginIds The plugins that listed this happening in "game_events".
     * @param int $delaySeconds Above 0, the plugin-events worker sends it, so a caller the game waits on never holds the socket.
     */
    public function coreEvent(string $event, string $playthroughId, string $json, float $num, ?int $characterId, array $pluginIds, int $delaySeconds = 0): bool
    {
        $session = self::session();
        if ($session === null || $session['playthrough_id'] !== $playthroughId) {
            return false;
        }
        $since = self::now()->modify('-' . self::CORE_EVENT_WINDOW_SECONDS . ' seconds');
        if (PluginGameDAO::countSince(self::CORE_PLUGIN_ID, 'core_event', $since) >= self::CORE_EVENT_RATE) {
            Logger::log(Logger::INFO, 'Plugins', "Core event {$event} was dropped: over the core event rate.");

            return false;
        }
        $sender = $characterId === null ? null : self::actorReference($characterId);
        $wire = ['event' => $event, 'str_arg' => $json, 'num_arg' => $num, 'plugin_ids' => $pluginIds]
            + ($sender === null ? [] : ['sender' => $sender]);

        return $this->push(self::CORE_PLUGIN_ID, 'core_event', $wire, $characterId, delaySeconds: $delaySeconds) !== null;
    }

    /**
     * Stores a waiting turn and tells the game with plugin.turn; returns its turn id, which the game asks for it with.
     *
     * The wire names the turn (turn_id) and its length ("short" or "full"). A full NPC turn adds "rechat" and
     * "line", the dialogue.text the game sends in its player-shaped request for it: the as_player line, or
     * SILENT_TURN_LINE. $rechat false keeps that turn from opening a Rechat exchange. The narrator's turn is never
     * full. $turnId is the id the game made for a turn it asked for (source "request"); others get a new one.
     *
     * @param int|string $speaker A character id or GameService::NARRATOR.
     * @param string|null $eventType The event type of a turn the game asked for; null for the others.
     * @throws GameNotConnectedException When no game has loaded or the game did not take the push.
     * @throws InvalidArgumentException When the NPC is unknown to the game.
     */
    public function startTurn(
        string $pluginId,
        int|string $speaker,
        string $instruction,
        ?string $asPlayer,
        int $maxWords,
        string $source,
        bool $full = false,
        bool $rechat = true,
        ?string $turnId = null,
        ?string $eventType = null,
    ): string {
        $narrator = $speaker === GameService::NARRATOR;
        $full = $full && !$narrator;
        $length = $full ? TurnRequestedPayload::FULL : TurnRequestedPayload::SHORT;
        $characterId = $narrator ? null : (int) $speaker;
        $reference = $characterId === null ? null : self::actorReference($characterId);
        if (!$narrator && ($reference === null || Npc::findByCharacterId($characterId) === null)) {
            throw new InvalidArgumentException("Character {$speaker} is not an NPC the game knows.");
        }
        $turnId ??= self::uuid();
        $wire = [
            'turn_id' => $turnId,
            'length' => $length,
            'speaker' => $narrator ? ['narrator' => true] : ['actor' => $reference, 'character_id' => $characterId],
            'as_player' => $asPlayer,
        ];
        $server = [
            'instruction' => $instruction, 'as_player' => $asPlayer, 'max_words' => $maxWords, 'source' => $source,
            'length' => $length, 'event' => $eventType,
        ];
        if ($full) {
            $fullFields = ['line' => $asPlayer ?? self::SILENT_TURN_LINE, 'rechat' => $rechat];
            $wire += $fullFields;
            $server += $fullFields + ['full' => true];
        }
        $requestId = $this->push($pluginId, 'turn', $wire, $characterId, server: $server, requestId: $turnId);
        if ($requestId === null) {
            throw new GameNotConnectedException('No game is connected, so the turn cannot start.');
        }
        Logger::log(Logger::INFO, 'Plugins', "Plugin '{$pluginId}' started {$length} turn {$requestId} ({$source}) for "
            . ($narrator ? 'the narrator' : "character {$characterId}") . '.');

        return $requestId;
    }

    /**
     * Stores a short turn the game asked for (CHIM_API.RequestTurn) as taken, under the turn id the game made.
     *
     * Its completion is recorded like any other turn's. Returns false when a turn with that id is already stored, so a
     * retry of the same request never takes it twice.
     *
     * @param array{playthrough_id: string, session_id: string} $session
     */
    public static function takeRequestedTurn(string $pluginId, string $turnId, array $session, int $characterId, string $eventType): bool
    {
        Database::boot();
        if (PluginGameDAO::findRequest($turnId) !== null) {
            return false;
        }
        $now = self::now();
        PluginGameDAO::insertRequest([
            'request_id' => $turnId,
            'plugin_id' => $pluginId,
            'kind' => 'turn',
            'playthrough_id' => $session['playthrough_id'],
            'session_id' => $session['session_id'],
            'character_id' => $characterId,
            'action' => null,
            'params' => ['wire' => (object) [], 'server' => [
                'source' => 'request', 'length' => TurnRequestedPayload::SHORT, 'event' => $eventType,
            ]],
            'status' => 'used',
            'created_at' => $now,
            'due_at' => $now,
        ]);

        return true;
    }

    /**
     * Ends a turn the game asked for (CHIM_API.RequestTurn) as skipped before it was spoken; returns whether this call ended it.
     *
     * The turn is stored under the game's turn id first, so a retry of the same request answers "stale" and the owner
     * hears plugin.turn.completed once. A row already stored keeps its ending: a full turn whose plugin.turn the game
     * never took (dropped) ends here as skipped, any other row through completeTurn() as usual.
     *
     * @param array{playthrough_id: string, session_id: string} $session
     */
    public static function skipRequestedTurn(
        string $pluginId,
        string $turnId,
        array $session,
        ?int $characterId,
        string $eventType,
        ?string $reason,
        ?PluginHost $host = null,
    ): bool {
        Database::boot();
        $row = PluginGameDAO::findRequest($turnId);
        if ($row === null) {
            $now = self::now();
            try {
                PluginGameDAO::insertRequest([
                    'request_id' => $turnId,
                    'plugin_id' => $pluginId,
                    'kind' => 'turn',
                    'playthrough_id' => $session['playthrough_id'],
                    'session_id' => $session['session_id'],
                    'character_id' => $characterId,
                    'action' => null,
                    'params' => ['wire' => (object) [], 'server' => [
                        'source' => 'request', 'length' => TurnRequestedPayload::SHORT, 'event' => $eventType,
                    ]],
                    'status' => 'used',
                    'created_at' => $now,
                    'due_at' => $now,
                ]);
            } catch (UniqueConstraintViolationException) {
                // A concurrent report stored it first; completeTurn() below ends it only once.
            }
        } elseif ($row['kind'] === 'turn' && $row['status'] === 'dropped') {
            PluginGameDAO::moveRequest($turnId, ['dropped'], 'used', null, self::now());
        }

        return self::completeTurn($turnId, TurnCompletedEvent::SKIPPED, $reason, $host);
    }

    /**
     * Ends one stored turn and queues plugin.turn.completed for its owner; returns whether this call ended it.
     *
     * A turn ends once: a second report of the same turn changes nothing and returns false, so the owner hears of
     * each turn exactly once.
     *
     * @param string $status One of TurnCompletedEvent::STATUSES.
     * @param string|null $reason A short reason code, such as busy, cancelled or no_reply.
     */
    public static function completeTurn(string $turnId, string $status, ?string $reason = null, ?PluginHost $host = null): bool
    {
        Database::boot();
        $row = PluginGameDAO::findRequest($turnId);
        if ($row === null || $row['kind'] !== 'turn' || !isset(self::TURN_ROW_STATUSES[$status])
            || !PluginGameDAO::moveRequest($turnId, ['sent', 'used'], self::TURN_ROW_STATUSES[$status], $reason, self::now())) {
            return false;
        }
        $server = is_array($row['params']['server'] ?? null) ? $row['params']['server'] : [];
        $source = is_string($server['source'] ?? null) && in_array($server['source'], TurnCompletedEvent::SOURCES, true)
            ? $server['source'] : 'start_turn';
        $length = ($server['length'] ?? null) === TurnRequestedPayload::FULL || ($server['full'] ?? false) === true
            ? TurnRequestedPayload::FULL : TurnRequestedPayload::SHORT;
        ($host ?? PluginHost::shared())->defer(Hooks::PLUGIN_TURN_COMPLETED, new TurnCompletedEvent(
            (string) $row['playthrough_id'], $turnId, $source, $length, $row['character_id'],
            is_string($server['event'] ?? null) ? $server['event'] : null, $status, $reason, self::now()->format(DATE_ATOM)
        ), (string) $row['plugin_id']);
        Logger::log(Logger::INFO, 'Plugins', "Turn {$turnId} of '{$row['plugin_id']}' ended: {$status}"
            . ($reason === null ? '.' : " ({$reason})."));

        return true;
    }

    /**
     * Stores a Director scene as an offered moment of source "plugin" and tells the game; returns its moment id.
     *
     * Null when Director Mode is off or no Director model is set, since the scene route would refuse it. The moment
     * lives TURN_LIFETIME_SECONDS, because the game waits for the floor before it starts the scene.
     *
     * @param list<int> $characterIds The cast in speaking order.
     * @throws GameNotConnectedException When no game has loaded or the game did not take the push.
     * @throws InvalidArgumentException When an NPC is unknown to the game.
     */
    public function director(string $pluginId, string $instruction, array $characterIds): ?string
    {
        $config = new ConfigManager();
        // No Director model chosen is a setup gap, not an error: warn once per process instead of letting the
        // connector check log an ERROR on every call.
        $connectorId = $config->directorConnectorId();
        if (!is_int($connectorId) || $connectorId <= 0 || LlmConnector::findById($connectorId) === null) {
            if (!self::$noDirectorModelLogged) {
                self::$noDirectorModelLogged = true;
                Logger::log(Logger::WARN, 'Plugins', 'Director scenes from plugins are dropped: Director Mode has no Director model.');
            }
            return null;
        }
        try {
            LLMWrapper::forDialogue($connectorId, new DatabaseLlmRequestRecorder());
        } catch (DriverConfigurationException) {
            Logger::log(Logger::INFO, 'Plugins', "Director scene of '{$pluginId}' dropped: the Director model is not usable.");
            return null;
        }
        $roster = [];
        foreach ($characterIds as $characterId) {
            $reference = self::actorReference($characterId);
            if ($reference === null || Npc::findByCharacterId($characterId) === null) {
                throw new InvalidArgumentException("Character {$characterId} is not an NPC the game knows.");
            }
            $roster[] = ['actor' => $reference, 'character_id' => $characterId];
        }
        $session = self::session();
        if ($session === null) {
            throw new GameNotConnectedException('No game is connected, so the scene cannot start.');
        }
        $momentId = self::uuid();
        DirectorMoment::store(
            $momentId, $session['playthrough_id'], $session['session_id'], self::DIRECTOR_SOURCE, false, DirectorMoment::OFFERED,
            array_map(static fn (int $characterId): array => ['character_id' => $characterId], $characterIds),
            $instruction, 'plugin ' . $pluginId, self::TURN_LIFETIME_SECONDS
        );
        $pushed = $this->push($pluginId, 'director', [
            'moment_id' => $momentId,
            'roster' => $roster,
            'expires_in_seconds' => self::TURN_LIFETIME_SECONDS,
        ], $characterIds[0], requestId: $momentId);
        if ($pushed === null) {
            throw new GameNotConnectedException('The game did not take the Director scene.');
        }
        Logger::log(Logger::INFO, 'Plugins', "Plugin '{$pluginId}' offered Director scene {$momentId} for "
            . count($characterIds) . ' NPCs.');

        return $momentId;
    }

    /**
     * Sends one of a plugin's actions to its game script; returns the request id its result comes back with.
     *
     * @param array{cooldown_seconds: int, cooldown_scope?: string, available_to: list<string>, confirmation: string, script: ?string} $declaration
     * @param array<string, bool|int|float|string> $arguments
     * @throws GameNotConnectedException When no game has loaded or the game did not take the push.
     * @throws InvalidArgumentException When the action has no game script or an NPC is unknown to the game.
     */
    public function runAction(
        string $pluginId,
        string $action,
        array $declaration,
        int $actorCharacterId,
        ?int $targetCharacterId,
        float $value,
        array $arguments,
        string $source,
        ?string $requestId = null,
    ): string {
        if (($declaration['script'] ?? null) === null) {
            throw new InvalidArgumentException("Action '{$action}' has no \"game.script\" in plugin.json.");
        }
        $actor = self::actorReference($actorCharacterId);
        $target = $targetCharacterId === null ? null : self::actorReference($targetCharacterId);
        if ($actor === null || ($targetCharacterId !== null && $target === null)) {
            throw new InvalidArgumentException('The acting NPC and the target must be NPCs the game knows.');
        }
        $pushed = $this->push($pluginId, 'action', [
            'action' => $action,
            'script' => $declaration['script'],
            'actor' => $actor,
            'actor_character_id' => $actorCharacterId,
            'target' => $target,
            'value' => $value,
            'args_json' => json_encode((object) $arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            // "ask": the game shows Allow and Cancel before the script runs.
            'confirmation' => $declaration['confirmation'] === 'none' ? 'none' : 'ask',
            'timeout_seconds' => self::ACTION_TIMEOUT_SECONDS,
        ], $actorCharacterId, $action, server: ['source' => $source], requestId: $requestId);
        if ($pushed === null) {
            throw new GameNotConnectedException('No game is connected, so the action cannot run.');
        }

        return $pushed;
    }

    /**
     * Hands a waiting turn to the game's request for it, once; returns what the turn says, or null.
     *
     * The turn must be for this load session and speaker (a character id, or null for the narrator),
     * still sent and not older than TURN_LIFETIME_SECONDS. With $fullLine it must also be a full turn whose
     * line is exactly that text; this is checked before the turn is marked used, so a mismatched request
     * leaves the turn for the game's correct one.
     *
     * @return array{plugin_id: string, instruction: string, as_player: ?string, max_words: int, full: bool, line: ?string, rechat: bool, source: string}|null
     */
    public static function takeTurn(string $requestId, string $playthroughId, string $sessionId, ?int $characterId, ?string $fullLine = null): ?array
    {
        Database::boot();
        $row = PluginGameDAO::findRequest($requestId);
        $now = self::now();
        $server = is_array($row['params']['server'] ?? null) ? $row['params']['server'] : [];
        if ($row === null || $row['kind'] !== 'turn' || $row['status'] !== 'sent' || $row['playthrough_id'] !== $playthroughId
            || $row['session_id'] !== $sessionId || $row['character_id'] !== $characterId
            || new DateTimeImmutable((string) $row['created_at']) < $now->modify('-' . self::TURN_LIFETIME_SECONDS . ' seconds')
            || ($fullLine !== null && (($server['full'] ?? false) !== true || ($server['line'] ?? null) !== $fullLine))
            || !PluginGameDAO::moveRequest($requestId, ['sent'], 'used', null, $now)) {
            return null;
        }

        return [
            'plugin_id' => (string) $row['plugin_id'],
            'instruction' => (string) ($server['instruction'] ?? ''),
            'as_player' => is_string($server['as_player'] ?? null) ? $server['as_player'] : null,
            'max_words' => (int) ($server['max_words'] ?? 40),
            'full' => ($server['full'] ?? false) === true,
            'line' => is_string($server['line'] ?? null) ? $server['line'] : null,
            'rechat' => ($server['rechat'] ?? true) !== false,
            'source' => is_string($server['source'] ?? null) ? $server['source'] : 'start_turn',
        ];
    }

    /**
     * Records the game's result of an action, runs the owner's plugin.action.completed and its follow-up line.
     *
     * Only an action of this load is recorded. Its first result moves it from sent; a later result,
     * within LATER_RESULT_SECONDS of sending, replaces the stored one and runs the hook again with firstResult false.
     * Anything else answers null. A followUp() starts a short turn only for a succeeded or failed result, never for a
     * cancelled, unanswered or expired action.
     *
     * @return array{status: string, follow_up: ?string, first: bool}|null
     */
    public function completeAction(string $requestId, string $playthroughId, string $sessionId, string $status, string $detail, PluginHost $host): ?array
    {
        Database::boot();
        $row = PluginGameDAO::findRequest($requestId);
        if ($row === null || $row['kind'] !== 'action' || $row['playthrough_id'] !== $playthroughId || $row['session_id'] !== $sessionId) {
            return null;
        }
        $now = self::now();
        $stored = $detail === '' ? null : $detail;
        $first = PluginGameDAO::moveRequest($requestId, ['sent'], $status, $stored, $now);
        if (!$first && (new DateTimeImmutable((string) $row['created_at']) < $now->modify('-' . self::LATER_RESULT_SECONDS . ' seconds')
            || !PluginGameDAO::moveRequest($requestId, ActionCompletedPayload::STATUSES, $status, $stored, $now))) {
            return null;
        }
        $pluginId = (string) $row['plugin_id'];
        $payload = new ActionCompletedPayload(
            $pluginId, $requestId, (string) $row['action'], $row['character_id'], $status, $detail, firstResult: $first
        );
        $followUp = null;
        if ($host->isUsed(Hooks::PLUGIN_ACTION_COMPLETED)) {
            $payload = $host->filterFor($pluginId, Hooks::PLUGIN_ACTION_COMPLETED, $payload);
            if ($payload->followUpInstruction !== null && !in_array($status, self::FOLLOW_UP_STATUSES, true)) {
                Logger::log(Logger::DEBUG, 'Plugins', "Follow-up of action {$requestId} ignored: the result is {$status}.");
            } elseif ($payload->followUpInstruction !== null && $payload->actorCharacterId === null) {
                Logger::log(Logger::INFO, 'Plugins', "Follow-up of action {$requestId} ignored: the action has no actor character to speak it.");
            } elseif ($payload->followUpInstruction !== null) {
                try {
                    $followUp = $this->startTurn(
                        $pluginId, $payload->actorCharacterId, $payload->followUpInstruction, null, $payload->followUpMaxWords, 'follow_up'
                    );
                } catch (Throwable $exception) {
                    Logger::log(Logger::INFO, 'Plugins', "Follow-up of action {$requestId} not started: " . $exception->getMessage());
                }
            }
        }

        return ['status' => $status, 'follow_up' => $followUp, 'first' => $first];
    }

    /**
     * Sends the delayed pushes that are due; a push whose load ended meanwhile is dropped. Returns how many were sent.
     *
     * It also ends the turns that can no longer end on their own: one the game never asked for within
     * TURN_LIFETIME_SECONDS expires, and one taken that long ago without a line fails with the reason no_reply (a
     * newer player line, a cell change or a load cancelled it, or the reply failed).
     */
    public function deliverDue(int $limit = 20): int
    {
        Database::boot();
        $now = self::now();
        $session = Playthrough::findActiveSession();
        $expiry = $now->modify('-' . self::TURN_LIFETIME_SECONDS . ' seconds');
        foreach (PluginGameDAO::unfinishedTurns($expiry, $expiry, self::UNFINISHED_TURNS_PER_RUN) as $turn) {
            $sent = $turn['status'] === 'sent';
            self::completeTurn($turn['request_id'], $sent ? TurnCompletedEvent::EXPIRED : TurnCompletedEvent::FAILED, $sent ? 'not_asked' : 'no_reply');
        }
        PluginGameDAO::tidy($session['session_id'] ?? null, $now, $now->modify('-' . self::KEEP_DAYS . ' days'));
        $sent = 0;
        foreach (PluginGameDAO::takeDue($now, $limit) as $row) {
            $wire = is_array($row['params']['wire'] ?? null) ? $row['params']['wire'] : [];
            $current = $session !== null && $row['session_id'] === $session['session_id'];
            if ($current && $this->deliver(self::METHODS[$row['kind']], $wire)) {
                $sent++;
                continue;
            }
            PluginGameDAO::moveRequest($row['request_id'], ['sent'], 'dropped', $current ? 'not_delivered' : 'load_changed', self::now());
        }

        return $sent;
    }

    /**
     * Counts the delayed pushes that are due and the turns deliverDue() would end, for the worker's pending units.
     */
    public static function countDue(): int
    {
        Database::boot();
        $now = self::now();
        $expiry = $now->modify('-' . self::TURN_LIFETIME_SECONDS . ' seconds');

        return PluginGameDAO::countDue($now) + count(PluginGameDAO::unfinishedTurns($expiry, $expiry, self::UNFINISHED_TURNS_PER_RUN));
    }

    /**
     * Makes one call to the game; false when it is not connected, refuses, or does not answer in time.
     *
     * @param array<string, mixed> $params
     */
    private function deliver(string $method, array $params): bool
    {
        try {
            if ($this->send !== null) {
                ($this->send)($method, $params);
            } else {
                GameRpcClient::fromConfig(require self::CONFIG_FILE)->call($method, $params, self::GAME_TIMEOUT_MS);
            }

            return true;
        } catch (GameRpcException $exception) {
            Logger::log(Logger::INFO, 'Plugins', "Push {$method} not delivered: " . $exception->getMessage());

            return false;
        }
    }

    /**
     * Returns the current time in UTC.
     */
    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Builds a random version 4 UUID.
     */
    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
