<?php

/**
 * Runs the WebSocket notification server and its internal HTTP notification endpoint.
 */
declare(strict_types=1);

use Chim\Lib\DiagnosticEvents;
use Chim\Managers\MessageHandler\Message\MessageNotification;

/**
 * Small process server:
 *   - WebSocket listener: 127.0.0.1:8101
 *   - Internal notification HTTP listener: 127.0.0.1:8102
 *
 * Run:
 *   php bin/notify-server.php [--ws-address=tcp://127.0.0.1:8101] [--http-address=tcp://127.0.0.1:8102]
 *
 * There is no authentication: both listeners stay on 127.0.0.1. The game and
 * browsers reach CHIM through Apache on port 8100, which proxies /chim/ws to 8101.
 *
 * POST JSON to http://127.0.0.1:8102/notify:
 *   {"type":"message_available","message_id":123,"message_type":"dialogue","request_id":"<uuid>"}
 *                                               Tell clients a queued message is ready
 *   {"message":"hello"}                         Broadcast
 *   {"client_id":"client-1","message":{"x":1}} Send to one client
 *   {"client_ids":["client-1","client-2"],"data":"hello"}  Send to several
 *
 * POST JSON to http://127.0.0.1:8102/rpc to call the game and wait for its answer:
 *   {"method":"actor.inventory.get","params":{"plugin":"Skyrim.esm","refid":"0001A694"},"timeout_ms":3000}
 * The request stays open until the game client sends a matching
 * {"type":"rpc.response","id":...} or the time limit passes. Answers:
 *   200 {"ok":true,"result":...} or {"ok":false,"error":{"code":...}}  The game answered
 *   503 {"error":"no_game_client"|"busy"|"game_client_disconnected"}  The game cannot answer
 *   504 {"error":"timeout"}                                            No answer in time
 * Calls waiting for an answer are kept only in memory and never outlive their time limit.
 *
 * The WebSocket client ID is returned in the "X-Client-Id" response header
 * during the handshake and is also included in the connected client's
 * "welcome" message.
 */

const WS_ADDRESS = 'tcp://127.0.0.1:8101';
const HTTP_ADDRESS = 'tcp://127.0.0.1:8102';
const MAX_HTTP_BODY_BYTES = 1048576;
const MAX_FRAME_BYTES = 1048576;
// Methods the game client implements; anything else is refused before it reaches the game.
const RPC_METHODS = ['character.menu', 'character.items', 'character.spawn', 'ping', 'actor.inventory.get', 'bgl.position.get', 'bgl.roster.sync', 'bgl.encounter.observe', 'bgl.encounter.apply', 'bgl.encounter.loot', 'bgl.letter.queue', 'bgl.letter.status', 'bgl.letter.collect', 'bgl.drive', 'bgl.drive.for_dialogue', 'bgl.release', 'bgl.release.for_dialogue', 'bgl.drive.list', 'bgl.arrive', 'bgl.merchant.get', 'bgl.merchant.list', 'bgl.actor.find', 'bgl.item.find', 'bgl.transfer', 'bgl.nearby.get', 'bgl.npc.register', 'book.lookup', 'dialogue.factions.get', 'dialogue.nearby_items.get', 'dialogue.journal.get', 'ai_quest.progress.get', 'ai_quest.progress.advance', 'ai_quest.assets.sync', 'ai_quest.assets.retain', 'quests.active.get', 'player.summary.get', 'actor.info.get', 'npc.travel', 'schedule.clock.get', 'schedule.routines.get', 'schedule.task.apply', 'schedule.task.status', 'schedule.task.release', 'schedule.task.arrive', 'npc_plan.step.apply', 'npc_plan.step.status', 'npc_plan.step.release', 'game.state',
    // NPC script calls (managers/NpcPlanManager/NpcScriptInterpreter.php).
    'script.call.apply', 'script.call.status', 'script.call.release', 'script.console', 'script.describe', 'script.watch.start',
    'script.watch.status', 'script.watch.release', 'script.refs.check',
    // Plugin pushes (managers/PluginManager/GameBridge.php); each only queues work in game and answers at once.
    'plugin.notify', 'plugin.turn', 'plugin.action', 'plugin.mod_event', 'plugin.override', 'plugin.say', 'plugin.interrupt', 'plugin.letter', 'plugin.director', 'plugin.core_event'];
const DIALOGUE_OBSERVATION_METHODS = ['dialogue.factions.get', 'dialogue.nearby_items.get', 'dialogue.journal.get'];
// Scoped calls, and the fields of their params a successful answer must echo unchanged: an AI quest batch read its
// playthrough and load session (QuestProgressRpc checks every quest of it), an advance also its quest, revision and action,
// the Skyrim active quests read its playthrough, load session and request (ActiveQuestsRead checks the rest), the
// player summary reads the same three (PlayerSummaryRead checks the rest), and an NPC info read also names the
// canonical plugin and refid (NpcInfoRead checks the rest). There is no unscoped fallback.
const QUEST_PROGRESS_METHODS = [
    'ai_quest.progress.get' => ['playthrough_id', 'session_id'],
    'ai_quest.progress.advance' => ['playthrough_id', 'session_id', 'quest_id', 'revision', 'action_id'],
    'character.items' => ['playthrough_id', 'session_id', 'scan'],
    'character.menu' => ['playthrough_id', 'session_id', 'request_id', 'operation'],
    'character.spawn' => ['playthrough_id', 'session_id', 'creation_key', 'request_id'],
    'ai_quest.assets.sync' => ['playthrough_id', 'session_id', 'quest_id'],
    'ai_quest.assets.retain' => ['playthrough_id', 'session_id'],
    'quests.active.get' => ['playthrough_id', 'session_id', 'request_id'],
    'player.summary.get' => ['playthrough_id', 'session_id', 'request_id'],
    'actor.info.get' => ['playthrough_id', 'session_id', 'request_id', 'plugin', 'refid'],
    'npc.travel' => ['playthrough_id', 'session_id', 'request_id', 'plugin', 'refid', 'action'],
    'bgl.encounter.observe' => ['playthrough_id', 'session_id', 'request_id'],
    'bgl.encounter.apply' => ['playthrough_id', 'session_id', 'operation_id'],
    'bgl.encounter.loot' => ['playthrough_id', 'session_id', 'operation_id'],
    'bgl.letter.queue' => ['playthrough_id', 'session_id', 'letter_id'],
    'bgl.letter.status' => ['playthrough_id', 'session_id', 'letter_id'],
    'bgl.letter.collect' => ['playthrough_id', 'session_id', 'request_id'],
    // NPC plan steps the game runs (managers/NpcPlanManager/NpcPlanRunner.php): the load and the step's token.
    'npc_plan.step.apply' => ['playthrough_id', 'session_id', 'operation_token'],
    'npc_plan.step.status' => ['playthrough_id', 'session_id', 'operation_token'],
    'npc_plan.step.release' => ['playthrough_id', 'session_id', 'operation_token'],
    // NPC script calls (managers/NpcPlanManager/NpcScriptInterpreter.php): the load and the call or watch id.
    'script.call.apply' => ['playthrough_id', 'session_id', 'call_id'],
    'script.call.status' => ['playthrough_id', 'session_id', 'call_id'],
    'script.call.release' => ['playthrough_id', 'session_id', 'call_id'],
    'script.console' => ['playthrough_id', 'session_id', 'call_id'],
    'script.describe' => ['playthrough_id', 'session_id'],
    'script.watch.start' => ['playthrough_id', 'session_id', 'watch_id'],
    'script.watch.status' => ['playthrough_id', 'session_id', 'watch_id'],
    'script.watch.release' => ['playthrough_id', 'session_id', 'watch_id'],
    'script.refs.check' => ['playthrough_id', 'session_id'],
];
// Scoped reads answered only while the socket they went to is still the newest connected game.
const NEWEST_GAME_ONLY_METHODS = ['character.menu', 'character.items', 'character.spawn', 'quests.active.get', 'ai_quest.assets.sync', 'ai_quest.assets.retain', 'player.summary.get', 'actor.info.get', 'npc.travel', 'bgl.encounter.observe', 'bgl.encounter.apply', 'bgl.encounter.loot', 'bgl.letter.queue', 'bgl.letter.status', 'bgl.letter.collect', 'npc_plan.step.apply', 'npc_plan.step.status', 'npc_plan.step.release', 'script.call.apply', 'script.call.status', 'script.call.release', 'script.console', 'script.describe', 'script.watch.start', 'script.watch.status', 'script.watch.release', 'script.refs.check'];
// Schedule calls use the same newest handshaken game. The clock issues that socket's witness on success.
// A task is forwarded only when the caller repeats that witness, and the witness stays out of the game's params.
// A successful answer must come from that same socket, still the newest, and repeat these fields exactly.
// Ordinary Background Life drive and list may name a load. All three ids, or none. A drive may also name only its
// playthrough and load session (no assignment): the game requires that load on every Background Life write.
// Any other partial scope is refused here. A legacy answer that leaves the scope out is still delivered.
const BGL_ASSIGNMENT_METHODS = [
    'bgl.drive' => 'assignment_id',
    'bgl.drive.list' => 'request_id',
];
const SCHEDULE_CLOCK_METHOD = 'schedule.clock.get';
const SCHEDULE_SCOPE_FIELDS = [
    'schedule.clock.get' => ['playthrough_id', 'session_id'],
    'schedule.task.apply' => ['playthrough_id', 'session_id', 'operation_token'],
    'schedule.task.status' => ['playthrough_id', 'session_id', 'operation_token'],
    'schedule.task.release' => ['playthrough_id', 'session_id', 'operation_token'],
    'schedule.task.arrive' => ['playthrough_id', 'session_id', 'operation_token'],
];
const DEFAULT_RPC_TIMEOUT_MS = 3000;
const MAX_RPC_TIMEOUT_MS = 10000;
const MAX_PENDING_RPC = 32;
// Longest wait between two checks of the calls waiting for an answer.
const RPC_SWEEP_MICROSECONDS = 1000000;

require __DIR__ . '/../vendor/autoload.php';

$options = getopt('', ['ws-address:', 'http-address:']);
$webSocketAddress = is_string($options['ws-address'] ?? null) ? $options['ws-address'] : WS_ADDRESS;
$httpAddress = is_string($options['http-address'] ?? null) ? $options['http-address'] : HTTP_ADDRESS;

/** @var array<int, array{socket: resource, id: string, buffer: string, handshaken: bool, witness: string}> $clients */
$clients = [];
$nextClientNumber = 1;
/** @var array<string, array{socket: resource, deadline: float, started: float, method: string, client: int, clientId: string}> $pendingRpc */
$pendingRpc = [];
$nextRpcNumber = 1;

try {
    $webSocketServer = createServer($webSocketAddress);
    $httpServer = createServer($httpAddress);
} catch (Throwable $exception) {
    DiagnosticEvents::failure(DiagnosticEvents::NOTIFY_UNAVAILABLE);
    throw $exception;
}
DiagnosticEvents::startup(DiagnosticEvents::ROLE_NOTIFY);
DiagnosticEvents::recover(DiagnosticEvents::NOTIFY_RECOVERED);

fwrite(STDOUT, "WebSocket server listening on " . $webSocketAddress . PHP_EOL);
fwrite(STDOUT, "Internal HTTP server listening on " . $httpAddress . PHP_EOL);

while (true) {
    $read = [$webSocketServer, $httpServer];
    foreach ($clients as $client) {
        $read[] = $client['socket'];
    }

    $write = null;
    $except = null;
    // Without waiting calls the loop sleeps until a socket is ready; with them it wakes up in time to expire them.
    $waitMicroseconds = rpcSelectWait($pendingRpc);
    error_clear_last();
    $ready = $waitMicroseconds === null
        ? @stream_select($read, $write, $except, null)
        : @stream_select($read, $write, $except, intdiv($waitMicroseconds, 1000000), $waitMicroseconds % 1000000);
    if ($ready === false) {
        $selectError = error_get_last()['message'] ?? 'unknown error';
        // A signal that arrives while select waits interrupts it (EINTR, errno 4); nothing failed, so wait again.
        if (str_contains($selectError, '[4]') || stripos($selectError, 'Interrupted system call') !== false) {
            continue;
        }
        fwrite(STDERR, "stream_select failed ({$selectError}); stopping server." . PHP_EOL);
        DiagnosticEvents::failure(DiagnosticEvents::NOTIFY_STOPPED);
        break;
    }

    if (in_array($webSocketServer, $read, true)) {
        $socket = @stream_socket_accept($webSocketServer, 0);
        if (is_resource($socket)) {
            stream_set_blocking($socket, false);
            $id = 'client-' . $nextClientNumber++;
            $clients[(int) $socket] = [
                'socket' => $socket,
                'id' => $id,
                'buffer' => '',
                'handshaken' => false,
                'witness' => 'nw' . bin2hex(random_bytes(16)),
            ];
        }
        unset($read[array_search($webSocketServer, $read, true)]);
    }

    if (in_array($httpServer, $read, true)) {
        $requestSocket = @stream_socket_accept($httpServer, 0);
        if (is_resource($requestSocket)) {
            stream_set_timeout($requestSocket, 2);
            // An /rpc call keeps its socket open until the game answers; every other request is finished here.
            if (!handleHttpRequest($requestSocket, $clients, $pendingRpc, $nextRpcNumber)) {
                fclose($requestSocket);
            }
        }
        unset($read[array_search($httpServer, $read, true)]);
    }

    foreach ($read as $socket) {
        $key = (int) $socket;
        if (!isset($clients[$key])) {
            continue;
        }

        $chunk = @fread($socket, 8192);
        if ($chunk === false || $chunk === '') {
            removeClient($clients, $key);
            continue;
        }

        $clients[$key]['buffer'] .= $chunk;
        if (!$clients[$key]['handshaken']) {
            if (!finishWebSocketHandshake($clients[$key])) {
                removeClient($clients, $key);
                continue;
            }
            if (!$clients[$key]['handshaken']) {
                continue;
            }
        }

        processWebSocketFrames($clients, $key, $pendingRpc);
    }

    expireRpcRequests($pendingRpc, $clients);
}

foreach ($clients as $client) {
    fclose($client['socket']);
}
fclose($webSocketServer);
fclose($httpServer);

/**
 * @return resource
 */
function createServer(string $address)
{
    // Create a non-blocking listening socket for one server endpoint.
    $context = stream_context_create([
        'socket' => [
            'so_reuseport' => true,
            'backlog' => 128,
        ],
    ]);
    $server = @stream_socket_server(
        $address,
        $errorNumber,
        $errorMessage,
        STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
        $context
    );
    if (!is_resource($server)) {
        throw new RuntimeException("Unable to listen on {$address}: {$errorMessage} ({$errorNumber})");
    }
    stream_set_blocking($server, false);
    return $server;
}

/**
 * Completes the WebSocket handshake when the client's request is available.
 *
 * @param array{socket: resource, id: string, buffer: string, handshaken: bool, witness: string} &$client
 */
function finishWebSocketHandshake(array &$client): bool
{
    // Wait for the complete HTTP upgrade request before parsing it.
    if (strlen($client['buffer']) > 16384) {
        return false;
    }
    $end = strpos($client['buffer'], "\r\n\r\n");
    if ($end === false) {
        return true;
    }

    $request = substr($client['buffer'], 0, $end + 4);
    $client['buffer'] = substr($client['buffer'], $end + 4);
    $lines = preg_split('/\r\n/', trim($request));
    if (!$lines || !preg_match('/^GET\s+\S+\s+HTTP\/1\.[01]$/', $lines[0])) {
        return false;
    }

    $headers = [];
    foreach (array_slice($lines, 1) as $line) {
        $parts = explode(':', $line, 2);
        if (count($parts) === 2) {
            $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
        }
    }

    $key = $headers['sec-websocket-key'] ?? '';
    $upgrade = strtolower($headers['upgrade'] ?? '');
    $version = $headers['sec-websocket-version'] ?? '';
    if ($key === '' || $upgrade !== 'websocket' || $version !== '13') {
        return false;
    }

    $accept = base64_encode(pack(
        'H*',
        sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11')
    ));
    $response = "HTTP/1.1 101 Switching Protocols\r\n"
        . "Upgrade: websocket\r\n"
        . "Connection: Upgrade\r\n"
        . "Sec-WebSocket-Accept: {$accept}\r\n"
        . "X-Client-Id: {$client['id']}\r\n\r\n";

    if (@fwrite($client['socket'], $response) === false) {
        return false;
    }
    $client['handshaken'] = true;
    sendWebSocketText($client['socket'], json_encode([
        'type' => 'welcome',
        'client_id' => $client['id'],
    ], JSON_THROW_ON_ERROR));
    return true;
}

/**
 * Reads complete WebSocket frames and handles client control or message frames.
 *
 * A text frame of type "rpc.response" answers a waiting /rpc call; any other
 * text frame is echoed back to its client as before.
 *
 * @param array<int, array{socket: resource, id: string, buffer: string, handshaken: bool, witness: string}> &$clients
 * @param array<string, array{socket: resource, deadline: float, started: float, method: string, client: int, clientId: string}> &$pendingRpc
 */
function processWebSocketFrames(array &$clients, int $key, array &$pendingRpc): void
{
    // Continue until the client's buffered data no longer contains a full frame.
    while (isset($clients[$key])) {
        $buffer = $clients[$key]['buffer'];
        if (strlen($buffer) < 2) {
            return;
        }

        $first = ord($buffer[0]);
        $second = ord($buffer[1]);
        $fin = ($first & 0x80) !== 0;
        $opcode = $first & 0x0f;
        $masked = ($second & 0x80) !== 0;
        $length = $second & 0x7f;
        $offset = 2;

        if (!$fin || !$masked || $opcode === 0) {
            removeClient($clients, $key);
            return;
        }
        if ($length === 126) {
            if (strlen($buffer) < 4) {
                return;
            }
            $length = unpack('n', substr($buffer, 2, 2))[1];
            $offset = 4;
        } elseif ($length === 127) {
            if (strlen($buffer) < 10) {
                return;
            }
            $parts = unpack('N2', substr($buffer, 2, 8));
            if ($parts[1] !== 0) {
                removeClient($clients, $key);
                return;
            }
            $length = $parts[2];
            $offset = 10;
        }
        if ($length > MAX_FRAME_BYTES || strlen($buffer) < $offset + 4 + $length) {
            if ($length > MAX_FRAME_BYTES) {
                removeClient($clients, $key);
            }
            return;
        }

        $mask = substr($buffer, $offset, 4);
        $payload = substr($buffer, $offset + 4, $length);
        $clients[$key]['buffer'] = substr($buffer, $offset + 4 + $length);
        for ($i = 0; $i < $length; $i++) {
            $payload[$i] = $payload[$i] ^ $mask[$i % 4];
        }

        switch ($opcode) {
            case 0x1:
                $message = json_decode($payload, true);
                if (is_array($message) && ($message['type'] ?? null) === 'rpc.response') {
                    completeRpcRequest($pendingRpc, $message, $key, $clients[$key]['id'], $clients);
                    break;
                }
                sendWebSocketText($clients[$key]['socket'], json_encode([
                    'type' => 'message',
                    'client_id' => $clients[$key]['id'],
                    'data' => $payload,
                ], JSON_THROW_ON_ERROR));
                break;
            case 0x8:
                sendWebSocketControl($clients[$key]['socket'], 0x8, $payload);
                removeClient($clients, $key);
                return;
            case 0x9:
                sendWebSocketControl($clients[$key]['socket'], 0xA, $payload);
                break;
            case 0xA:
                break;
            default:
                removeClient($clients, $key);
                return;
        }
    }
}

/**
 * Reads an internal HTTP request: a notification for the WebSocket clients, or a call to the game.
 *
 * A "message_available" notification is checked field by field and relayed
 * as is; any other notification is wrapped and broadcast as before. Returns
 * true only when an /rpc call was forwarded to the game: its socket must
 * then stay open until the answer or the time limit.
 *
 * @param array<int, array{socket: resource, id: string, buffer: string, handshaken: bool, witness: string}> &$clients
 * @param array<string, array{socket: resource, deadline: float, started: float, method: string, client: int, clientId: string}> &$pendingRpc
 * @param resource $socket
 */
function handleHttpRequest($socket, array &$clients, array &$pendingRpc, int &$nextRpcNumber): bool
{
    // Read the headers first, then use Content-Length to read the JSON body.
    logMessage('HTTP connection accepted');
    $request = '';
    while (strpos($request, "\r\n\r\n") === false && strlen($request) <= MAX_HTTP_BODY_BYTES + 16384) {
        $chunk = fread($socket, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $request .= $chunk;
    }

    $headerEnd = strpos($request, "\r\n\r\n");
    if ($headerEnd === false) {
        writeHttpResponse($socket, 400, ['error' => 'Malformed HTTP request']);
        return false;
    }
    [$requestHeaders, $body] = [substr($request, 0, $headerEnd), substr($request, $headerEnd + 4)];
    $lines = preg_split('/\r\n/', $requestHeaders);
    $parts = explode(' ', $lines[0] ?? '', 3);
    $headers = [];
    foreach (array_slice($lines ?: [], 1) as $line) {
        $header = explode(':', $line, 2);
        if (count($header) === 2) {
            $headers[strtolower(trim($header[0]))] = trim($header[1]);
        }
    }
    if (($parts[0] ?? '') === 'GET' && ($parts[1] ?? '') === '/health') {
        writeHttpResponse($socket, 200, ['status' => 'ok']);
        return false;
    }

    $contentLength = (int) ($headers['content-length'] ?? 0);
    if ($contentLength > MAX_HTTP_BODY_BYTES) {
        writeHttpResponse($socket, 413, ['error' => 'Request body is too large']);
        return false;
    }
    while (strlen($body) < $contentLength) {
        $chunk = fread($socket, min(8192, $contentLength - strlen($body)));
        if ($chunk === false || $chunk === '') {
            break;
        }
        $body .= $chunk;
    }
    if (($parts[0] ?? '') === 'POST' && ($parts[1] ?? '') === '/rpc') {
        return startRpcRequest($socket, $body, $clients, $pendingRpc, $nextRpcNumber);
    }
    if (($parts[0] ?? '') !== 'POST' || ($parts[1] ?? '') !== '/notify') {
        writeHttpResponse($socket, 404, ['error' => 'Use GET /health, POST /notify or POST /rpc']);
        return false;
    }
    try {
        $notification = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (is_array($notification) && ($notification['type'] ?? null) === MessageNotification::TYPE) {
            $messageNotification = MessageNotification::fromArray($notification);
            $sent = 0;
            foreach ($clients as $client) {
                if ($client['handshaken']) {
                    sendWebSocketText($client['socket'], json_encode($messageNotification->toArray(), JSON_THROW_ON_ERROR));
                    $sent++;
                }
            }
            logMessage(sprintf('Message #%d announced to %d client(s)', $messageNotification->messageId, $sent));
            writeHttpResponse($socket, 200, ['ok' => true, 'sent' => $sent]);
            return false;
        }
        if (!is_array($notification) || (!array_key_exists('message', $notification) && !array_key_exists('data', $notification))) {
            throw new InvalidArgumentException('JSON must contain message or data');
        }
        $targets = [];
        if (isset($notification['client_id']) && is_string($notification['client_id'])) {
            $targets = [$notification['client_id']];
        } elseif (isset($notification['client_ids']) && is_array($notification['client_ids'])) {
            $targets = array_values(array_filter($notification['client_ids'], 'is_string'));
        }

        $sent = 0;
        foreach ($clients as $client) {
            // A client still in its WebSocket handshake would read the frame as a broken handshake.
            if (!$client['handshaken'] || ($targets !== [] && !in_array($client['id'], $targets, true))) {
                continue;
            }
            sendWebSocketText($client['socket'], json_encode([
                'type' => 'notification',
                'data' => $notification['message'] ?? $notification['data'],
            ], JSON_THROW_ON_ERROR));
            $sent++;
        }
        logMessage(sprintf('Notification dispatched to %d client(s)', $sent));
        writeHttpResponse($socket, 200, ['ok' => true, 'sent' => $sent]);
    } catch (JsonException|InvalidArgumentException $exception) {
        writeHttpResponse($socket, 400, ['error' => $exception->getMessage()]);
    }

    return false;
}

/**
 * Checks an /rpc call, forwards it to the game client and parks its HTTP socket until the answer.
 *
 * Returns true when the call is waiting for the game. A call that cannot be
 * forwarded is answered at once (400, 409 or 503) and false is returned, so the
 * caller closes the socket. A schedule task whose witness is not the newest
 * game's is 409 and is not sent.
 *
 * @param resource $socket
 * @param array<int, array{socket: resource, id: string, buffer: string, handshaken: bool, witness: string}> $clients
 * @param array<string, array{socket: resource, deadline: float, started: float, method: string, client: int, clientId: string}> &$pendingRpc
 */
function startRpcRequest($socket, string $body, array $clients, array &$pendingRpc, int &$nextRpcNumber): bool
{
    // Refuse malformed calls and unknown methods before anything reaches the game.
    $call = json_decode($body, true);
    $method = is_array($call) ? ($call['method'] ?? null) : null;
    $params = is_array($call) ? ($call['params'] ?? []) : null;
    $timeoutMs = is_array($call) ? ($call['timeout_ms'] ?? DEFAULT_RPC_TIMEOUT_MS) : null;
    // Only the broker knows the live socket witness. Never send this check to the game or return the witness.
    if ($method === 'game.socket.current') {
        $key = newestGameClientKey($clients);
        $witness = $call['witness'] ?? null;
        $current = $key !== null && is_string($witness) && hash_equals($clients[$key]['witness'], $witness);
        writeHttpResponse($socket, 200, ['ok' => true, 'result' => ['current' => $current]]);
        return false;
    }
    if (!is_string($method) || !in_array($method, RPC_METHODS, true)) {
        writeHttpResponse($socket, 400, ['error' => 'method must be one of: ' . implode(', ', RPC_METHODS)]);
        return false;
    }
    if (!is_array($params) || ($params !== [] && array_is_list($params))) {
        writeHttpResponse($socket, 400, ['error' => 'params must be a JSON object']);
        return false;
    }
    if (!is_int($timeoutMs) || $timeoutMs < 1 || $timeoutMs > MAX_RPC_TIMEOUT_MS) {
        writeHttpResponse($socket, 400, ['error' => 'timeout_ms must be between 1 and ' . MAX_RPC_TIMEOUT_MS]);
        return false;
    }

    // Schedule scope is held here. A witness stuffed into params would reach the game, so it is refused.
    $scheduleScope = null;
    $scheduleWitness = null;
    if (isset(SCHEDULE_SCOPE_FIELDS[$method])) {
        if (array_key_exists('witness', $params)) {
            writeHttpResponse($socket, 400, ['error' => 'witness_outside_params']);
            return false;
        }
        $suppliedWitness = is_array($call) && array_key_exists('witness', $call) ? $call['witness'] : null;
        if ($method === SCHEDULE_CLOCK_METHOD) {
            if ($suppliedWitness !== null) {
                writeHttpResponse($socket, 400, ['error' => 'unexpected_witness']);
                return false;
            }
        } elseif (!is_string($suppliedWitness) || $suppliedWitness === '') {
            writeHttpResponse($socket, 400, ['error' => 'witness_required']);
            return false;
        } else {
            $scheduleWitness = $suppliedWitness;
        }
        $scheduleScope = array_combine(SCHEDULE_SCOPE_FIELDS[$method], array_map(
            static fn (string $field): mixed => $params[$field] ?? null,
            SCHEDULE_SCOPE_FIELDS[$method]
        ));
        if (!is_array($scheduleScope)) {
            writeHttpResponse($socket, 400, ['error' => 'bad_request']);
            return false;
        }
    }

    $gameKey = newestGameClientKey($clients);
    if ($gameKey === null) {
        writeHttpResponse($socket, 503, ['error' => 'no_game_client']);
        return false;
    }
    // A task witness must be the newest handshaken game's own. A replaced or other socket is not asked.
    if (is_string($scheduleWitness) && $clients[$gameKey]['witness'] !== $scheduleWitness) {
        writeHttpResponse($socket, 409, ['error' => 'stale_witness']);
        return false;
    }
    if ($method === SCHEDULE_CLOCK_METHOD) {
        $scheduleWitness = $clients[$gameKey]['witness'];
    }
    $assignmentPresence = null;
    $assignmentScope = null;
    if (isset(BGL_ASSIGNMENT_METHODS[$method])) {
        $assignmentPresence = bglRequestPresence($params, BGL_ASSIGNMENT_METHODS[$method], $method === 'bgl.drive');
        if ($assignmentPresence === 'invalid') {
            writeHttpResponse($socket, 400, ['error' => 'bad_params']);
            return false;
        }
        if ($assignmentPresence === 'ready') {
            $third = BGL_ASSIGNMENT_METHODS[$method];
            $assignmentScope = [
                'playthrough_id' => $params['playthrough_id'],
                'session_id' => $params['session_id'],
                $third => $params[$third],
            ];
        }
    }
    if (count($pendingRpc) >= MAX_PENDING_RPC) {
        writeHttpResponse($socket, 503, ['error' => 'busy']);
        return false;
    }

    $id = 'rpc-' . $nextRpcNumber++;
    sendWebSocketText($clients[$gameKey]['socket'], json_encode([
        'type' => 'rpc.request',
        'id' => $id,
        'method' => $method,
        'params' => (object) $params,
        'timeout_ms' => $timeoutMs,
    ], JSON_THROW_ON_ERROR));
    $now = microtime(true);
    $pendingRpc[$id] = [
        'socket' => $socket,
        'deadline' => $now + $timeoutMs / 1000,
        'started' => $now,
        'method' => $method,
        'client' => $gameKey,
        'clientId' => $clients[$gameKey]['id'],
        'observationRequest' => in_array($method, DIALOGUE_OBSERVATION_METHODS, true) ? ($params['request_id'] ?? null) : null,
        // Every scope field is kept, a missing one as null, so a call without it can never be answered successfully.
        'questScope' => isset(QUEST_PROGRESS_METHODS[$method])
            ? array_combine(QUEST_PROGRESS_METHODS[$method], array_map(
                static fn (string $field): mixed => $params[$field] ?? null, QUEST_PROGRESS_METHODS[$method]
            )) : null,
        'scheduleScope' => $scheduleScope,
        'scheduleWitness' => $scheduleWitness,
        'assignmentPresence' => $assignmentPresence,
        'assignmentScope' => $assignmentScope,
    ];
    logMessage("RPC {$id} {$method} sent to {$clients[$gameKey]['id']}");

    return true;
}

/**
 * Classifies optional load scope on a drive or list call.
 *
 * Absent when none of the three fields is present. Ready when each is a lowercase UUID. Load when a drive names
 * only playthrough_id and session_id, both lowercase UUIDs. Anything else is invalid.
 */
function bglRequestPresence(array $params, string $third, bool $loadOnly = false): string
{
    if ($loadOnly && !array_key_exists($third, $params) && bglUuid($params['playthrough_id'] ?? null) && bglUuid($params['session_id'] ?? null)) {
        return 'load';
    }
    $present = [];
    foreach (['playthrough_id', 'session_id', $third] as $field) {
        if (array_key_exists($field, $params)) {
            $present[$field] = $params[$field];
        }
    }
    if ($present === []) {
        return 'absent';
    }
    if (count($present) !== 3) {
        return 'invalid';
    }
    foreach ($present as $value) {
        if (!bglUuid($value)) {
            return 'invalid';
        }
    }

    return 'ready';
}

/**
 * Classifies a drive or list answer. Absent is a legacy result. Ready repeats a full scope. Anything between is invalid.
 */
function bglAnswerPresence(string $method, mixed $result): string
{
    if (!is_array($result) || array_is_list($result)) {
        return 'invalid';
    }
    $third = BGL_ASSIGNMENT_METHODS[$method] ?? null;
    if ($third === null) {
        return 'invalid';
    }
    $present = 0;
    foreach (['playthrough_id', 'session_id', $third] as $field) {
        if (array_key_exists($field, $result)) {
            $present++;
        }
    }
    $slotAssignment = false;
    if ($method === 'bgl.drive.list') {
        foreach (is_array($result['slots'] ?? null) ? $result['slots'] : [] as $slot) {
            if (is_array($slot) && array_key_exists('assignment_id', $slot)) {
                $slotAssignment = true;
            }
        }
    }
    $driveScope = $method === 'bgl.drive' && (array_key_exists('actor_rid', $result) || array_key_exists('mode', $result));
    if ($present === 0 && !$slotAssignment && !$driveScope) {
        return 'absent';
    }
    if ($present !== 3 || !bglUuid($result['playthrough_id'] ?? null) || !bglUuid($result['session_id'] ?? null) || !bglUuid($result[$third] ?? null)) {
        return 'invalid';
    }
    if ($method === 'bgl.drive' && (!is_string($result['actor_rid'] ?? null) || preg_match('/\A[0-9A-F]{8}\z/', $result['actor_rid']) !== 1
        || !is_string($result['mode'] ?? null) || $result['mode'] === '' || !is_string($result['target_rid'] ?? null)
        || preg_match('/\A[0-9A-F]{8}\z/', $result['target_rid']) !== 1 || !is_int($result['slot'] ?? null))) {
        return 'invalid';
    }

    return 'ready';
}

function bglUuid(mixed $value): bool
{
    return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value) === 1;
}

/**
 * Tells whether a quest progress answer repeats every scope field of its call exactly, without conversion.
 *
 * @param array<string, mixed>|null $scope The call's own scope fields (QUEST_PROGRESS_METHODS).
 */
function questAnswerEchoes(?array $scope, mixed $result): bool
{
    if ($scope === null || $scope === [] || !is_array($result)) {
        return false;
    }
    foreach ($scope as $field => $value) {
        if ($value === null || !array_key_exists($field, $result) || $result[$field] !== $value) {
            return false;
        }
    }

    return true;
}

/**
 * Returns the key of the client /rpc calls go to: only the game connects to the WebSocket, and the newest
 * connection that finished its handshake is the live one. Null when there is none.
 *
 * @param array<int, array{socket: resource, id: string, buffer: string, handshaken: bool, witness: string}> $clients
 */
function newestGameClientKey(array $clients): ?int
{
    $gameKey = null;
    foreach ($clients as $key => $client) {
        if ($client['handshaken']) {
            $gameKey = $key;
        }
    }

    return $gameKey;
}

/**
 * Answers the waiting /rpc call that a game "rpc.response" belongs to.
 *
 * An answer for a call that is no longer waiting (it timed out, or the id is
 * unknown) is logged and dropped.
 *
 * @param array<string, array{socket: resource, deadline: float, started: float, method: string, client: int, clientId: string}> &$pendingRpc
 * @param array<string, mixed> $message
 * @param array<int, array{socket: resource, id: string, buffer: string, handshaken: bool, witness: string}> $clients
 */
function completeRpcRequest(array &$pendingRpc, array $message, int $clientKey, string $clientId, array $clients): void
{
    $id = $message['id'] ?? null;
    if (!is_string($id) || !isset($pendingRpc[$id])) {
        logMessage('RPC answer dropped: no call is waiting for id ' . json_encode($id));
        return;
    }
    $call = $pendingRpc[$id];
    if (in_array($call['method'], DIALOGUE_OBSERVATION_METHODS, true)) {
        if ($call['client'] !== $clientKey || $call['clientId'] !== $clientId) {
            return;
        }
        // A successful result from a prior daemon instance cannot consume a reused RPC sequence number.
        if (($message['ok'] ?? null) === true
            && (!is_string($call['observationRequest']) || !is_array($message['result'] ?? null)
                || ($message['result']['request_id'] ?? null) !== $call['observationRequest'])) {
            return;
        }
    }
    if (isset(QUEST_PROGRESS_METHODS[$call['method']])) {
        if ($call['client'] !== $clientKey || $call['clientId'] !== $clientId) {
            return;
        }
        // A successful answer must be for this exact load (and, for an advance, quest, revision and action),
        // so a stale one never stands in for it.
        if (($message['ok'] ?? null) === true && !questAnswerEchoes($call['questScope'], $message['result'] ?? null)) {
            return;
        }
        // A game that connected since is the live one, loaded or not, so the old socket's answer of any kind is
        // dropped and the call times out.
        if (in_array($call['method'], NEWEST_GAME_ONLY_METHODS, true) && newestGameClientKey($clients) !== $clientKey) {
            return;
        }
    }
    // The socket, its witness and the load named at send time are the only success that counts.
    // A replaced game, a stale socket or a different playthrough, session or token is not a success.
    if (isset(SCHEDULE_SCOPE_FIELDS[$call['method']])) {
        if ($call['client'] !== $clientKey || $call['clientId'] !== $clientId) {
            return;
        }
        if (!is_string($call['scheduleWitness'] ?? null) || ($clients[$clientKey]['witness'] ?? null) !== $call['scheduleWitness']) {
            return;
        }
        if (newestGameClientKey($clients) !== $clientKey) {
            return;
        }
        $scheduleScope = $call['scheduleScope'] ?? null;
        if (($message['ok'] ?? null) === true && !questAnswerEchoes(is_array($scheduleScope) ? $scheduleScope : null, $message['result'] ?? null)) {
            return;
        }
    }
    // A scoped drive or list, or a drive that names only its load, is accepted only from the socket it was sent to,
    // while that socket is still the newest. An answer with no scope is the legacy game and is delivered. A partial
    // scope is dropped. A load-only drive answers without assignment fields, so there is nothing to echo.
    if (in_array($call['assignmentPresence'] ?? null, ['ready', 'load'], true)) {
        if ($call['client'] !== $clientKey || $call['clientId'] !== $clientId || newestGameClientKey($clients) !== $clientKey) {
            return;
        }
        if (($message['ok'] ?? null) === true) {
            $answerPresence = bglAnswerPresence($call['method'], $message['result'] ?? null);
            if ($answerPresence === 'invalid') {
                return;
            }
            $assignmentScope = $call['assignmentScope'] ?? null;
            if ($call['assignmentPresence'] === 'load' && $answerPresence !== 'absent') {
                return;
            }
            if ($answerPresence === 'ready' && !questAnswerEchoes(is_array($assignmentScope) ? $assignmentScope : null, $message['result'] ?? null)) {
                return;
            }
        }
    }
    unset($pendingRpc[$id]);

    // The game's own error is passed through; a malformed answer becomes a bad_response error.
    // The clock's witness is the broker's, added beside the game's result, never inside the params that were sent.
    if (($message['ok'] ?? null) === true) {
        $answer = ['ok' => true, 'result' => $message['result'] ?? null];
        if ($call['method'] === SCHEDULE_CLOCK_METHOD && is_string($call['scheduleWitness'] ?? null)) {
            $answer['witness'] = $call['scheduleWitness'];
        }
    } else {
        $error = $message['error'] ?? null;
        $answer = ['ok' => false, 'error' => is_array($error) ? $error : ['code' => 'bad_response']];
    }
    writeHttpResponse($call['socket'], 200, $answer);
    fclose($call['socket']);
    logMessage(sprintf('RPC %s %s answered in %d ms', $id, $call['method'], (int) round((microtime(true) - $call['started']) * 1000)));
    // The game answered, so an earlier RPC timeout (game paused, alt-tabbed or loading) is over.
    DiagnosticEvents::recover(DiagnosticEvents::NOTIFY_RECOVERED);
}

/**
 * Answers and forgets every waiting /rpc call whose time ran out or whose game client is gone.
 *
 * Runs on every pass of the main loop, so the table only ever holds calls
 * that can still be answered.
 *
 * @param array<string, array{socket: resource, deadline: float, started: float, method: string, client: int, clientId: string}> &$pendingRpc
 * @param array<int, array{socket: resource, id: string, buffer: string, handshaken: bool, witness: string}> $clients
 */
function expireRpcRequests(array &$pendingRpc, array $clients): void
{
    $now = microtime(true);
    foreach ($pendingRpc as $id => $call) {
        // The client id is compared too, because a new connection can reuse a closed socket's number.
        if (($clients[$call['client']]['id'] ?? null) !== $call['clientId']) {
            writeHttpResponse($call['socket'], 503, ['error' => 'game_client_disconnected']);
            logMessage("RPC {$id} {$call['method']} failed: the game client disconnected");
        } elseif ($call['deadline'] <= $now) {
            writeHttpResponse($call['socket'], 504, ['error' => 'timeout']);
            logMessage("RPC {$id} {$call['method']} timed out");
            DiagnosticEvents::failure(DiagnosticEvents::NOTIFY_RPC_TIMEOUT);
        } else {
            continue;
        }
        fclose($call['socket']);
        unset($pendingRpc[$id]);
    }
}

/**
 * Returns how long stream_select may sleep, in microseconds, or null to sleep until a socket is ready.
 *
 * With calls waiting, it wakes up when the nearest one expires, and at least
 * once every RPC_SWEEP_MICROSECONDS.
 *
 * @param array<string, array{socket: resource, deadline: float, started: float, method: string, client: int, clientId: string}> $pendingRpc
 */
function rpcSelectWait(array $pendingRpc): ?int
{
    if ($pendingRpc === []) {
        return null;
    }
    $nearest = min(array_column($pendingRpc, 'deadline'));
    $wait = (int) ceil(($nearest - microtime(true)) * 1000000);

    return max(0, min(RPC_SWEEP_MICROSECONDS, $wait));
}

/**
 * Writes a timestamped message to the server's standard output.
 */
function logMessage(string $message): void
{
    // Include milliseconds so events from concurrent clients can be ordered.
    $microtime = microtime(true);
    $seconds = (int) $microtime;
    $milliseconds = (int) (($microtime - $seconds) * 1000);
    $timestamp = date('Y-m-d H:i:s', $seconds)
        . '.' . str_pad((string) $milliseconds, 3, '0', STR_PAD_LEFT)
        . date(' P', $seconds);
    fwrite(STDOUT, '[' . $timestamp . '] ' . $message . PHP_EOL);
}

/**
 * Sends a text message using a WebSocket data frame.
 *
 * @param resource $socket
 */
function sendWebSocketText($socket, string $payload): void
{
    sendWebSocketControl($socket, 0x1, $payload);
}

/**
 * Sends a WebSocket frame with the requested opcode.
 *
 * @param resource $socket
 */
function sendWebSocketControl($socket, int $opcode, string $payload): void
{
    // Use the smallest valid header representation for the payload length.
    $length = strlen($payload);
    if ($length < 126) {
        $header = chr(0x80 | $opcode) . chr($length);
    } elseif ($length <= 65535) {
        $header = chr(0x80 | $opcode) . chr(126) . pack('n', $length);
    } else {
        $header = chr(0x80 | $opcode) . chr(127) . pack('N2', 0, $length);
    }
    @fwrite($socket, $header . $payload);
}

/**
 * Writes a JSON response and closes the HTTP connection at the caller.
 *
 * @param resource $socket
 * @param array<string, mixed> $body
 */
function writeHttpResponse($socket, int $status, array $body): void
{
    $json = json_encode($body, JSON_THROW_ON_ERROR);
    $reason = [
        200 => 'OK',
        400 => 'Bad Request',
        403 => 'Forbidden',
        404 => 'Not Found',
        409 => 'Conflict',
        413 => 'Payload Too Large',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
        504 => 'Gateway Timeout',
    ][$status] ?? 'Error';
    fwrite($socket, "HTTP/1.1 {$status} {$reason}\r\nContent-Type: application/json\r\n"
        . "Content-Length: " . strlen($json) . "\r\nConnection: close\r\n\r\n{$json}");
}

/**
 * Closes a client socket and removes its state from the active client list.
 *
 * @param array<int, array{socket: resource, id: string, buffer: string, handshaken: bool, witness: string}> &$clients
 */
function removeClient(array &$clients, int $key): void
{
    if (isset($clients[$key])) {
        fclose($clients[$key]['socket']);
        unset($clients[$key]);
    }
}
