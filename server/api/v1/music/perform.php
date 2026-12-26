<?php

/**
 * The chat's Perform mode: the player names a topic, the bard pipeline writes and records a song, and the player's
 * character performs it. It is a player mode, never an NPC action, so no dialogue model decides whether it happens.
 *
 *   POST music/perform {action: "start", playthrough_id, session_id, operation_id, topic, gamets?, location?}
 *       202 {"status":"accepted"}; later a message of type "player_song" carries
 *       {operation_id, outcome: ready|busy|limit|failed, title, lyrics, audio_file, song}. song is the library
 *       recording key the game sends back once the performance was heard.
 *   POST music/perform {action: "performed", playthrough_id, session_id, operation_id, song, gamets, gametm, nearby}
 *       200 {"recorded": bool}. nearby is a list of up to 24 {"rid"}; the resolved NPCs, at most 12, get one public
 *       editor.event with the title and lyrics, so they remember the song. The operation is told at most once.
 * 400 malformed, 409 {reason: session|off}, 503.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ActionsManager\PerformSongAction;
use Chim\Managers\Bard\BardSong;
use Chim\Managers\CharacterManager\NpcDialogueModel;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\Diary\WaitDiaries;
use Chim\Managers\MessageHandler\MessageHandler;

const PLAYER_SONG_MAX_BODY = 4096;
const PLAYER_SONG_UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
const PLAYER_SONG_MESSAGE_TYPE = 'player_song';
// The verse may take up to 120 s and the music job up to 180 s.
const PLAYER_SONG_MESSAGE_SECONDS = 330;
const PLAYER_SONG_MAX_LISTENERS = 12;

header('Cache-Control: no-store');
if ($method !== 'POST') {
    header('Allow: POST');
    sendJsonResponse(405, ['error' => 'Method not allowed']);
    return;
}
RequestBody::limit(PLAYER_SONG_MAX_BODY);
$raw = RequestBody::read();
$input = is_string($raw) && strlen($raw) <= PLAYER_SONG_MAX_BODY ? json_decode($raw, true, 4) : null;
try {
    if (!is_array($input) || array_is_list($input)) {
        throw new InvalidArgumentException();
    }
    Database::boot();
    match ($input['action'] ?? null) {
        'start' => playerSongStart($input),
        'performed' => playerSongPerformed($input),
        default => throw new InvalidArgumentException(),
    };
} catch (InvalidArgumentException) {
    sendJsonResponse(400, ['error' => 'Invalid performance request']);
} catch (DomainException $exception) {
    sendJsonResponse(409, ['error' => 'Performance unavailable', 'reason' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'PlayerSong', 'request_failed (' . $exception::class . ')');
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}

/**
 * Queues the result message, answers 202, then writes and records the song in this request.
 *
 * @param array<mixed> $input
 */
function playerSongStart(array $input): void
{
    playerSongKeys($input, ['action', 'playthrough_id', 'session_id', 'operation_id', 'topic'], ['gamets', 'location']);
    [$playthrough, $session, $operation] = playerSongIds($input);
    $topic = is_string($input['topic']) ? trim((string) preg_replace('/\s+/u', ' ', $input['topic'])) : '';
    $gamets = $input['gamets'] ?? null;
    $location = $input['location'] ?? '';
    if ($topic === '' || mb_strlen($topic) > 300 || preg_match('/\p{Cc}/u', $topic) !== 0
        || ($gamets !== null && (!is_int($gamets) || $gamets < 0)) || !is_string($location) || mb_strlen($location) > 180) {
        throw new InvalidArgumentException();
    }
    if (!Playthrough::companionCommentSessionMatches($playthrough, $session)) {
        throw new DomainException('session');
    }
    $config = new ConfigManager();
    if (!PerformSongAction::hasMusicConnector($config)) {
        throw new DomainException('off');
    }
    $messages = MessageHandler::createDefault();
    $messageId = $messages->enqueue(
        $messages->createRequest('player_song:' . $playthrough),
        PLAYER_SONG_MESSAGE_TYPE,
        new DateTimeImmutable('+' . PLAYER_SONG_MESSAGE_SECONDS . ' seconds')
    )->id;
    playerSongAccepted();
    set_time_limit(PLAYER_SONG_MESSAGE_SECONDS + 30);

    $result = ['operation_id' => $operation, 'outcome' => 'failed', 'title' => '', 'lyrics' => '', 'audio_file' => '', 'song' => ''];
    try {
        // A load or a new game ends the job; the bard pipeline checks this between and during its calls.
        $cancelled = static fn (): bool => !Playthrough::companionCommentSessionMatches($playthrough, $session);
        $song = BardSong::prepare(
            $config->get(ConfigManager::MUSIC_CONNECTOR_ID), $topic, $playthrough, 0,
            Playthrough::findCharacterName($playthrough) ?: 'Player',
            NpcDialogueModel::forProfile(null, NpcDialogueModel::activeMode())['connector_id'],
            $operation, $cancelled, '', $location, $gamets, player: true
        );
        $result = ['outcome' => 'ready', 'title' => $song['title'], 'lyrics' => $song['lyrics'],
            'audio_file' => $song['audio']['cache_key'], 'song' => $song['recording_key']] + $result;
    } catch (Throwable $failure) {
        // A provider error may contain credentials or lyrics, so only the kind is logged.
        $result['outcome'] = match ($failure->getMessage()) {
            'Another performance is being prepared.' => 'busy',
            'Song limit reached.' => 'limit',
            default => 'failed',
        };
        Logger::log(Logger::ERROR, 'PlayerSong', "Performance {$operation} {$result['outcome']} (" . $failure::class . ').');
    }
    try {
        $messages->complete($messageId, $result);
    } catch (Throwable $exception) {
        Logger::log(Logger::WARN, 'PlayerSong', 'message_complete_failed (' . $exception::class . ')');
    }
}

/**
 * Gives a heard performance to the NPCs who were nearby, once per operation.
 *
 * @param array<mixed> $input
 */
function playerSongPerformed(array $input): void
{
    playerSongKeys($input, ['action', 'playthrough_id', 'session_id', 'operation_id', 'song', 'gamets', 'gametm', 'nearby'], []);
    [$playthrough, $session, $operation] = playerSongIds($input);
    if (!is_string($input['song']) || preg_match('/^[0-9a-f]{64}$/D', $input['song']) !== 1
        || !is_int($input['gamets']) || $input['gamets'] < 0 || !is_int($input['gametm']) || $input['gametm'] < 0
        || !is_array($input['nearby']) || !array_is_list($input['nearby']) || count($input['nearby']) > 24) {
        throw new InvalidArgumentException();
    }
    if (!Playthrough::companionCommentSessionMatches($playthrough, $session)) {
        throw new DomainException('session');
    }
    // The title and lyrics come from the library, never from the game.
    $song = Database::getEntityManager()->getConnection()->fetchAssociative(
        'SELECT performer, title, lyrics FROM core_bard_song WHERE recording_key = ? AND playthrough_id = ? AND character_id = 0',
        [$input['song'], $playthrough]
    );
    if ($song === false || ContextEvent::findFirstByRequestId($playthrough, $operation) !== null) {
        sendJsonResponse(200, ['recorded' => false]);
        return;
    }
    [$listeners] = WaitDiaries::resolvedNearby($input['nearby']);
    $recipients = array_map(static fn (int $id): array => ['character_id' => $id, 'role' => 'recipient'],
        array_slice($listeners, 0, PLAYER_SONG_MAX_LISTENERS));
    if ($recipients === []) {
        sendJsonResponse(200, ['recorded' => false]);
        return;
    }
    $text = "{$song['performer']} performed a song, \"{$song['title']}\": " . str_replace("\n", ' / ', $song['lyrics']);
    ContextEvent::record($playthrough, ContextEventType::EditorEvent->value, $input['gamets'], $input['gametm'], null,
        $recipients, null, [], ['text' => $text], ['source' => PLAYER_SONG_MESSAGE_TYPE], $operation, null,
        new DateTimeImmutable('now', new DateTimeZone('UTC')));
    sendJsonResponse(200, ['recorded' => true]);
}

/**
 * Refuses a body without every required key or with a key outside required and optional.
 *
 * @param array<mixed> $input
 * @param list<string> $required
 * @param list<string> $optional
 */
function playerSongKeys(array $input, array $required, array $optional): void
{
    if (array_diff(array_keys($input), [...$required, ...$optional]) !== [] || array_diff($required, array_keys($input)) !== []) {
        throw new InvalidArgumentException();
    }
}

/**
 * Returns the playthrough, session and operation, each a lowercase UUID.
 *
 * @param array<mixed> $input
 * @return array{0: string, 1: string, 2: string}
 */
function playerSongIds(array $input): array
{
    $ids = [];
    foreach (['playthrough_id', 'session_id', 'operation_id'] as $key) {
        $value = $input[$key] ?? null;
        if (!is_string($value) || preg_match(PLAYER_SONG_UUID, $value) !== 1) {
            throw new InvalidArgumentException();
        }
        $ids[] = $value;
    }

    return $ids;
}

/**
 * Sends the 202 and closes the HTTP response, so the game's 10 s read timeout never waits on the song.
 */
function playerSongAccepted(): void
{
    $response = json_encode(['status' => 'accepted'], JSON_THROW_ON_ERROR);
    http_response_code(202);
    header('Content-Type: application/json; charset=utf-8');
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Connection: close');
    ignore_user_abort(true);
    ob_start();
    echo $response;
    header('Content-Length: ' . (string) ob_get_length());
    ob_end_flush();
    flush();
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
}
