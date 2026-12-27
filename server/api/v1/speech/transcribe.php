<?php

/**
 * GET/PUT speech/stream probes or consumes opt-in NPC audio before release.
 * Turns a push-to-talk recording into text for the DLL (POST /api/v1/speech/transcribe).
 *
 * The POST body is one 16 kHz mono 16-bit WAV (audio/wav) of 0.3 to 30 seconds. The
 * answer is {"type": "speech.transcript", "text": "..."} and nothing else: no
 * dialogue is created, and the DLL sends the text as a normal dialogue request.
 * Unlike dialogue, the answer comes in the same request, because the work is one
 * bounded provider call; see drivers/stt/PLAN.md. The audio is never stored or logged.
 * The provider is the STT connector chosen by the global stt.connector_id setting.
 *
 * The DLL may add the headers X-Chim-Listener-Rid and X-Chim-Playthrough-Id:
 * the NPC chosen when the key went down and the playthrough of that load. When
 * both are valid, that playthrough is active and the NPC is a registered placed
 * actor, its profile name starts the provider hint (listenerName()). Anything
 * else, including no headers at all, uses the configured vocabulary alone.
 *
 * X-Chim-Input-Source names how the game recorded: "open_mic" for open mic,
 * anything else or nothing for push-to-talk. Open mic recordings are counted
 * against speech.open_mic.max_per_minute (OpenMicRateLimit) once the speech
 * lock is held; over the cap the answer is 429 with code open_mic_limit. The
 * header only chooses that cap, which protects the player's own provider bill.
 *
 * Before answering an open mic recording, TranscriptGuard may empty the text:
 * the filler filter (speech.filler_filter) and, when the playthrough header is
 * valid, the echo guard (speech.echo_guard) against that playthrough's recent
 * NPC lines. Push-to-talk transcripts are never checked. An
 * emptied transcript answers 200 with "text": "" and "dropped": "filler" or
 * "echo"; the game treats it as nothing heard. Neither applies to the private
 * narrator transcription that shares this script.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Drivers\Stt\Exception\STTConfigurationException;
use Chim\Drivers\Stt\Exception\STTException;
use Chim\Drivers\Stt\OpenMicRateLimit;
use Chim\Drivers\Stt\SpeechWav;
use Chim\Drivers\Stt\STTWrapper;
use Chim\Drivers\Stt\TranscriptGuard;
use Chim\Lib\DiagnosticEvents;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\SpeechTranscriptPayload;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;

require_once __DIR__ . '/../../../vendor/autoload.php';

// Held while a provider call runs, so only one transcription runs at a time.
const SPEECH_LOCK_FILE = __DIR__ . '/../../../cache/stt.lock';
// The optional listener headers, as PHP names them, and their only accepted forms:
// the DLL writes the rid as eight uppercase hexadecimal digits and the playthrough as a UUID.
const LISTENER_RID_HEADER = 'HTTP_X_CHIM_LISTENER_RID';
const PLAYTHROUGH_ID_HEADER = 'HTTP_X_CHIM_PLAYTHROUGH_ID';
const LISTENER_RID_PATTERN = '/\A[0-9A-F]{8}\z/';
const PLAYTHROUGH_ID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
const INPUT_SOURCE_HEADER = 'HTTP_X_CHIM_INPUT_SOURCE';
const INPUT_SOURCE_OPEN_MIC = 'open_mic';

/** Raised inside the speech lock when an open mic recording is over the per-minute cap. */
final class OpenMicLimitReached extends RuntimeException
{
}

try {
    if ($route === 'speech/stream') {
        // Never cache the selected connector across takes or accept hands-free audio here.
        header('Cache-Control: no-store');
        if (isset($_SERVER[INPUT_SOURCE_HEADER]) || ($method === 'PUT'
            && ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/octet-stream')) {
            sendJsonResponse(415, ['error' => 'Only push-to-talk PCM is accepted.']);
            return;
        }
        $stt = STTWrapper::fromConnectorId(selectedSttConnectorId());
        $mode = $stt->streamingMode();
        if ($mode === null) {
            sendJsonResponse(409, ['error' => 'Use a completed recording.']);
            return;
        }
        if ($method === 'GET') {
            header('X-Chim-Speech: pcm16-v1');
            header('X-Chim-Speech-Mode: ' . $mode);
            sendJsonResponse(200, ['type' => 'speech.stream']);
            return;
        }

        // A 30 s streaming take plus local transcription exceeds PHP's default 30 s wall-clock limit on Windows.
        set_time_limit(SpeechWav::MAX_SECONDS + 60);
        // Stream directly from the request while holding the same single-provider lock as WAV uploads.
        $text = transcribeAlone($stt, null);
        if ($text === null) {
            sendJsonResponse(429, ['error' => 'Speech input is busy; try again.']);
            return;
        }
        $kept = pluginTranscript($text, false, true);
        sendJsonResponse(200, ['type' => 'speech.transcript', 'text' => $kept ?? ''] + ($kept === null ? ['dropped' => 'plugin'] : []));
        return;
    }

    $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if (!in_array($contentType, ['audio/wav', 'audio/wave', 'audio/x-wav'], true)) {
        sendJsonResponse(415, ['error' => 'The recording must be sent as audio/wav.']);
        return;
    }

    // api/index.php already refused a larger Content-Length and bounds the read; an
    // plugin may still have replaced the body, so its size is checked again.
    $body = RequestBody::read();
    if ($body === false) {
        throw new InvalidArgumentException('The recording could not be read.');
    }
    if (strlen($body) > SpeechWav::MAX_BYTES) {
        sendJsonResponse(413, ['error' => 'The recording is too long.']);
        return;
    }
    $recording = SpeechWav::fromBytes($body);

    // The chosen connector is loaded once per request, so a changed choice applies to the next recording.
    $stt = STTWrapper::fromConnectorId(selectedSttConnectorId());

    if ($recording->isSilent()) {
        sendJsonResponse(200, ['type' => 'speech.transcript', 'text' => '']);
        return;
    }

    $openMic = !$privateNarrator && ($_SERVER[INPUT_SOURCE_HEADER] ?? null) === INPUT_SOURCE_OPEN_MIC;
    try {
        $text = transcribeAlone($stt, $body, $privateNarrator, $openMic);
    } catch (OpenMicLimitReached) {
        Logger::log(Logger::INFO, 'SpeechTranscribeApi', 'Open mic recording refused: the per-minute limit is reached.');
        sendJsonResponse(429, ['error' => 'Open mic is paused: too many lines this minute.', 'code' => 'open_mic_limit']);
        return;
    }
    if ($text === null) {
        sendJsonResponse(429, ['error' => 'Speech input is busy; try again.']);
        return;
    }
    // Only open mic recordings are checked: a push-to-talk line is one the player chose to send.
    $dropped = $openMic ? droppedTranscriptReason($text, $body) : null;
    if ($dropped !== null) {
        Logger::log(
            Logger::INFO,
            'SpeechTranscribeApi',
            sprintf('Dropped a transcript of %.1f s (%s, %s).', $recording->seconds, $dropped, $openMic ? 'open mic' : 'push-to-talk')
        );
        sendJsonResponse(200, ['type' => 'speech.transcript', 'text' => '', 'dropped' => $dropped]);
        return;
    }
    Logger::log(
        Logger::INFO,
        'SpeechTranscribeApi',
        sprintf('Transcribed %.1f s of speech into %d characters.', $recording->seconds, mb_strlen($text, 'UTF-8'))
    );
    DiagnosticEvents::recover(DiagnosticEvents::STT_RECOVERED);
    // Private narrator and assistant speech never reaches plugins.
    $kept = $privateNarrator ? $text : pluginTranscript($text, $openMic, false);
    if ($kept === null) {
        sendJsonResponse(200, ['type' => 'speech.transcript', 'text' => '', 'dropped' => 'plugin']);
        return;
    }
    sendJsonResponse(200, ['type' => 'speech.transcript', 'text' => $kept]);
} catch (InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $privateNarrator ? 'Private speech transcription failed.' : $exception->getMessage()]);
} catch (STTConfigurationException $exception) {
    Logger::log(Logger::ERROR, 'SpeechTranscribeApi', $privateNarrator ? 'Private speech transcription failed.' : $exception->getMessage());
    DiagnosticEvents::failure(DiagnosticEvents::STT_CONFIG);
    sendJsonResponse(503, ['error' => 'Speech input is not configured on the server: choose a working STT connector in stt.connector_id.']);
} catch (STTException $exception) {
    Logger::log(Logger::ERROR, 'SpeechTranscribeApi', $privateNarrator ? 'Private speech transcription failed.' : $exception->getMessage());
    DiagnosticEvents::failure(DiagnosticEvents::STT_PROVIDER);
    sendJsonResponse(502, ['error' => 'The speech provider failed; try again.']);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'SpeechTranscribeApi', $privateNarrator ? 'Private speech transcription failed.' : $exception->getMessage());
    DiagnosticEvents::failure(DiagnosticEvents::STT_PROVIDER);
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}

/**
 * Lets server plugins fix or drop a transcript (the speech.transcript hook); returns the text, or null when dropped.
 *
 * An empty transcript is returned as it is, without asking plugins.
 */
function pluginTranscript(string $text, bool $openMic, bool $streaming): ?string
{
    $plugins = PluginHost::shared();
    if (trim($text) === '' || !$plugins->isUsed(Hooks::SPEECH_TRANSCRIPT)) {
        return $text;
    }
    $payload = $plugins->filter(Hooks::SPEECH_TRANSCRIPT, new SpeechTranscriptPayload($text, $openMic, $streaming));

    return $payload->dropped ? null : $payload->text;
}

/**
 * Boots the database and returns the ID of the STT connector chosen by the global stt.connector_id setting.
 *
 * Missing database settings are a server fault, so they are reported as
 * unusable speech input (503) rather than as a bad recording (400). Other
 * database failures reach the route's generic 503.
 *
 * @throws STTConfigurationException When the database settings are incomplete.
 */
function selectedSttConnectorId(): int
{
    try {
        Database::boot();

        return (int) (new ConfigManager())->get(ConfigManager::STT_CONNECTOR_ID);
    } catch (InvalidArgumentException $exception) {
        throw new STTConfigurationException($exception->getMessage(), 0, $exception);
    }
}

/**
 * Returns the profile name of the NPC the player spoke to, or null when the request does not identify one.
 *
 * Both headers must be present and in the exact form the DLL writes, checked
 * before any lookup. The player and runtime (FF) actors give no name: an FF
 * link has no plugin and is kept across loads, so after a load it may still
 * point at an actor that held the same FormID earlier. The actor is resolved
 * only while the given playthrough is the active one, never another, inside
 * a short read-only transaction that ends before the provider is called. An
 * unknown or shared plugin prefix, an actor that is not registered or is
 * linked more than once, a missing profile and an inactive playthrough give
 * no name. The playthrough check cannot tell an older load of the same
 * playthrough; the DLL drops those takes itself.
 *
 * @throws RuntimeException When the database fails during the lookup.
 */
function listenerName(): ?string
{
    $rid = $_SERVER[LISTENER_RID_HEADER] ?? null;
    $playthroughId = $_SERVER[PLAYTHROUGH_ID_HEADER] ?? null;
    if (
        !is_string($rid) || strlen($rid) !== 8 || preg_match(LISTENER_RID_PATTERN, $rid) !== 1
        || !is_string($playthroughId) || strlen($playthroughId) !== 36 || preg_match(PLAYTHROUGH_ID_PATTERN, $playthroughId) !== 1
    ) {
        return null;
    }
    $listener = RuntimeId::tryParse($rid);
    if ($listener === null || $listener->isPlayer() || $listener->isRuntime()) {
        return null;
    }

    // decode() and the actor resolver are the resolver's steps without its outcome log, so the rid is not logged.
    $read = static function () use ($listener): ?string {
        $formId = RuntimeReferenceResolver::createDefault()->decode($listener->value);
        if ($formId === null) {
            return null;
        }
        $resolution = (new ActorReferenceResolver())->resolve($formId);
        if (!$resolution->isResolved() || !is_int($resolution->stableId)) {
            return null;
        }

        return Npc::findByCharacterId($resolution->stableId)?->getCanonicalName();
    };
    try {
        // withActivePlaythrough runs $read only while $playthroughId is active; $read changes nothing.
        $outcome = Playthrough::withActivePlaythrough($playthroughId, $read);
    } catch (Throwable $exception) {
        // Only the kind of failure is kept, so neither header nor name reaches the log.
        throw new RuntimeException('The listener name lookup failed (' . $exception::class . ').', 0, $exception);
    }

    return $outcome['outcome'] === Playthrough::ACCEPTED ? $outcome['result'] : null;
}

/**
 * Runs the provider call while holding the speech lock, or returns null at once when another call holds it.
 *
 * The lock is non-blocking, so a second request never queues behind a slow
 * provider; it is released when the call ends, even when the call fails.
 * A null WAV selects the live request body for NPC push-to-talk only.
 * Once the lock is held, listenerName() runs and its transaction ends before
 * the provider call; a busy request skips the lookup.
 *
 * @throws STTException When the provider fails.
 * @throws RuntimeException When the lock file cannot be opened or the name lookup fails.
 */
function transcribeAlone(STTWrapper $stt, ?string $wav, bool $privateNarrator = false, bool $openMic = false): ?string
{
    // 'c' never truncates or replaces an existing lock file. When another account
    // created it and it is not writable here, a read-only handle can still be locked.
    // Warnings are suppressed so a failure still answers JSON.
    $lock = @fopen(SPEECH_LOCK_FILE, 'c');
    if ($lock === false && is_file(SPEECH_LOCK_FILE)) {
        $lock = @fopen(SPEECH_LOCK_FILE, 'r');
    }
    if ($lock === false) {
        throw new RuntimeException('The speech lock file cannot be opened: ' . SPEECH_LOCK_FILE);
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            return null;
        }
        try {
            if ($openMic && !openMicAdmitted()) {
                throw new OpenMicLimitReached('Open mic per-minute limit reached.');
            }

            if ($wav === null) {
                $input = fopen('php://input', 'rb');
                if ($input === false) {
                    throw new RuntimeException('The speech stream could not be opened.');
                }
                try {
                    return $stt->transcribeStream($input, listenerName());
                } finally {
                    fclose($input);
                }
            }

            return $stt->transcribe($wav, $privateNarrator ? null : listenerName());
        } finally {
            flock($lock, LOCK_UN);
        }
    } finally {
        fclose($lock);
    }
}

/**
 * Counts one open mic recording against speech.open_mic.max_per_minute and tells whether it may go on.
 *
 * The cap only protects the player's provider bill, so a limit file that cannot be opened or locked
 * lets the recording through (logged) rather than failing speech input.
 */
function openMicAdmitted(): bool
{
    try {
        return OpenMicRateLimit::createDefault()->admit((int) ConfigManager::openMicSettings()['max_per_minute']);
    } catch (RuntimeException $exception) {
        Logger::log(Logger::WARN, 'SpeechTranscribeApi', 'The open mic limit was not checked: ' . $exception->getMessage());

        return true;
    }
}

/**
 * Returns why the transcript should be answered as nothing heard ("filler" or "echo"), or null to keep it.
 *
 * The filler filter reads only the recording; the echo guard reads the NPC lines recorded in the
 * playthrough named by X-Chim-Playthrough-Id during the last TranscriptGuard::ECHO_WINDOW_SECONDS,
 * and is skipped when that header is missing or malformed. A failed history read keeps the transcript.
 */
function droppedTranscriptReason(string $text, string $wav): ?string
{
    $settings = (new ConfigManager())->getMany(ConfigManager::SPEECH_FILLER_FILTER, ConfigManager::SPEECH_ECHO_GUARD);
    if (($settings[ConfigManager::SPEECH_FILLER_FILTER] ?? true) !== false
        && TranscriptGuard::isFiller($text, TranscriptGuard::voicedSeconds($wav))) {
        return 'filler';
    }
    $playthroughId = $_SERVER[PLAYTHROUGH_ID_HEADER] ?? null;
    if (($settings[ConfigManager::SPEECH_ECHO_GUARD] ?? true) === false
        || !is_string($playthroughId) || preg_match(PLAYTHROUGH_ID_PATTERN, $playthroughId) !== 1) {
        return null;
    }
    try {
        $lines = ContextEventDAO::recentNpcLineTexts($playthroughId, TranscriptGuard::ECHO_WINDOW_SECONDS, TranscriptGuard::ECHO_MAX_LINES);
    } catch (Throwable $exception) {
        Logger::log(Logger::WARN, 'SpeechTranscribeApi', 'The echo guard could not read recent lines (' . $exception::class . ').');

        return null;
    }

    return TranscriptGuard::echoesLine($text, $lines) ? 'echo' : null;
}
