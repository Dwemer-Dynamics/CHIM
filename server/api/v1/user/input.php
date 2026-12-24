<?php

/**
 * Accepts player input and optionally queues its synthesized audio for the DLL.
 *
 * The request is acknowledged only after the input has been validated and the
 * queue item has been created. Provider work continues after the response.
 * session_id, the UUID the DLL created for the load it is playing, is
 * required like on /dialogue/request; its canonical lowercase form is kept
 * unchanged and echoed at the top level of the dialogue.result, so the DLL
 * can drop a line of a load it no longer plays. It is never taken from
 * anywhere else.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\Logger;
use Chim\Managers\CharacterManager\PlayerVoiceFilter;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ListenerManager\InlineNarration;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Lib\RequestBody;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 1048576) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }

    $input = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    // Every later application log line of this request carries the game's request ID.
    \Chim\Lib\Logger::setRequestId(is_array($input) && is_string($input['request_id'] ?? null) ? $input['request_id'] : null);
    if (!is_array($input)) {
        throw new InvalidArgumentException('The request body must be a JSON object.');
    }
    validateUserInput($input);
    // The canonical session the line was sent in; the result echoes exactly this value.
    $input['session_id'] = requiredSessionId($input['session_id'] ?? null);

    Database::boot();
    $config = new ConfigManager();
    if ($config->get(ConfigManager::PLAYER_TTS) !== true) {
        sendJsonResponse(200, ['type' => 'user.input.accepted', 'status' => 'tts_disabled']);
        return;
    }

    $messages = MessageHandler::createDefault();
    // Its own scope, so a new input only replaces older user/input lines, not
    // undelivered /dialogue/request work in the 'player' scope.
    $request = $messages->createRequest('user_input', $input);
    $messages->cancelOlderRequests($request);
    $message = $messages->enqueue($request, 'dialogue');
    sendAcceptedResponse();

    ignore_user_abort(true);
    processPlayerTts($input, $request, $message->id);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'UserInputApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}

/**
 * Validates the request shape before anything is queued.
 *
 * @param array<string, mixed> $input
 */
function validateUserInput(array $input): void
{
    if (($input['type'] ?? null) !== 'user.input') {
        throw new InvalidArgumentException('The request type must be user.input.');
    }
    requiredTimestamp($input['gamets'] ?? null, 'gamets');
    requiredTimestamp($input['gametm'] ?? null, 'gametm');
    requiredText($input['text'] ?? null);
}

/**
 * Generates the player's voice and completes the same dialogue queue flow used by NPC replies.
 *
 * @param array<string, mixed> $input
 */
function processPlayerTts(array $input, MessageRequest $request, int $messageId): void
{
    $messages = MessageHandler::createDefault();
    try {
        $text = requiredText($input['text']);
        $voiceText = InlineNarration::playerVoiceText(
            $text,
            (new ConfigManager())->get(ConfigManager::PLAYER_INPUT_ASTERISKS)
        );
        $cacheKey = '';
        $audio = null;
        if ($voiceText !== '') {
            $voiceId = ConfigManager::getPlayerVoiceId();
            if ($voiceId === '') {
                $voiceId = is_string($input['voice_id'] ?? null) ? $input['voice_id'] : '';
            }
            $cacheKey = hash('sha256', 'player|' . $voiceText . '|' . $voiceId) . '.wav';
            $tts = TTSWrapper::fromConnectorId(ConfigManager::getPlayerTtsConnectorId());
            $ttsRequest = new TTSRequest(
                text: $voiceText,
                cacheKey: $cacheKey,
                voiceId: $voiceId,
                language: is_string($input['language'] ?? null) ? $input['language'] : null,
            );
            $job = $tts->open($ttsRequest);
            try {
                $result = $tts->process($job);
                if (!$result->isCompleted() || $result->audioPath === null) {
                    throw new TTSException('TTS synthesis did not produce a completed audio file.');
                }
            } finally {
                $tts->close($job);
            }
            // The player's voice filter, if any, gives the delivered file; a failed filter keeps the dry one.
            $result = PlayerVoiceFilter::apply($result, ConfigManager::getPlayerTtsFilterPreset(), requestId: $request->requestId);
            $cacheKey = $result->cacheKey;
            $audio = [
                'path' => $result->audioPath,
                'bytes' => $result->audioBytes,
                'from_cache' => $result->fromCache,
            ];
        }

        $messages->complete($messageId, [
            'type' => 'dialogue.result',
            'origin_request_id' => $request->requestId,
            'chain_id' => $input['chain_id'] ?? $request->requestId,
            'session_id' => $input['session_id'],
            'gamets' => $input['gamets'],
            'gametm' => $input['gametm'],
            'result' => [
                'speaker_rid' => $input['speaker_rid'] ?? '',
                'speaker_character_id' => $input['speaker_character_id'] ?? null,
                'listener_rid' => $input['listener_rid'] ?? '',
                'speech' => [
                    'text' => $text,
                    'subtitle' => $text,
                    'audio_file' => $cacheKey,
                    'mood' => '',
                    'gesture' => '',
                ],
                'audio' => $audio,
            ],
        ]);
    } catch (Throwable $exception) {
        try {
            $messages->cancel($messageId);
        } catch (Throwable $cancelException) {
            Logger::log(Logger::ERROR, 'UserInputApi', $cancelException->getMessage());
        }
        Logger::log(Logger::ERROR, 'UserInputApi', $exception->getMessage());
    }
}

/**
 * Returns the session_id in its canonical lowercase form, the one the DLL compares.
 */
function requiredSessionId(mixed $value): string
{
    $uuid = is_string($value) ? strtolower(trim($value)) : '';
    if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $uuid) !== 1) {
        throw new InvalidArgumentException('The session_id field must be a UUID.');
    }

    return $uuid;
}

function requiredTimestamp(mixed $value, string $field): int
{
    if (!is_int($value) || $value < 0) {
        throw new InvalidArgumentException("The {$field} field must be a non-negative integer.");
    }

    return $value;
}

function requiredText(mixed $value): string
{
    if (!is_string($value) || trim($value) === '') {
        throw new InvalidArgumentException('The text field must be a non-empty string.');
    }

    return trim($value);
}

function sendAcceptedResponse(): void
{
    $response = json_encode(
        ['type' => 'user.input.accepted', 'status' => 'accepted'],
        JSON_THROW_ON_ERROR
    );
    http_response_code(202);
    header('Content-Type: application/json; charset=utf-8');
    header('Connection: close');
    header('Content-Length: ' . strlen($response));
    echo $response;
    flush();
}
