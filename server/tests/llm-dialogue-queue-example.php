<?php

/**
 * Produces one spoken NPC line the way a player request will be handled:
 * queue the work, ask the LLM (connector #1), store the reply, voice it with
 * TTS (connector #4), store the audio details, and notify the DLL of each.
 *
 * Run from the project directory while notify-server is running:
 *
 *   php tests/llm-dialogue-queue-example.php --session-id=<uuid> [--internal-api=http://127.0.0.1:8102]
 *
 * A connected DLL receives a "message_available" notification for each message
 * and fetches it with GET /api/v1/messages/{id}: first the text, then the audio.
 * The DLL drops a dialogue.result whose session_id is not the session of its
 * current load, so --session-id is required and must be the UUID that load
 * sent with its own requests; this probe cannot find out the current session.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Response\DialogueResponseParser;
use Chim\Drivers\Llm\StreamResult;
use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Managers\MessageHandler\Notification\HttpMessageNotifier;

require __DIR__ . '/../vendor/autoload.php';

Database::boot();

// The notify-server address comes from config/config.inc.php unless given on the command line.
$config = require __DIR__ . '/../config/config.inc.php';
$options = getopt('', ['internal-api:', 'session-id:']);
$config['internal_api'] = $options['internal-api'] ?? $config['internal_api'];
$sessionId = is_string($options['session-id'] ?? null) ? strtolower(trim($options['session-id'])) : '';
if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $sessionId) !== 1) {
    fwrite(STDERR, "--session-id must be the UUID of the DLL's current load session.\n");
    exit(2);
}
$messages = new MessageHandler(HttpMessageNotifier::fromConfig($config));

// 1. A new player line: start a request, keeping what the DLL sent for tracking,
//    and drop older work from the same conversation.
$playerLine = ['speaker' => 'Varek', 'listener' => 'Xana', 'text' => 'Xana, what do you think of Whiterun?'];
$request = $messages->createRequest('player', $playerLine);
$messages->cancelOlderRequests($request);

// 2. Queue only the final dialogue response. TTS is internal work, not a DLL queue message.
$dialogue = $messages->enqueue($request, 'dialogue');
echo "Queued message #{$dialogue->id} (dialogue) for request {$request->requestId}\n";

// 3. Ask the LLM, printing the line as it streams in.
$llm = LLMWrapper::fromConnectorId(1);
$llmRequest = LLMRequest::forDialogue([
    ['role' => 'system', 'content' => 'You are Xana, a Nord warrior in Skyrim. Reply only with a JSON object with the '
        . 'fields character, listener, emotion, emotion_intensity, message, gesture, action and lang.'],
    ['role' => 'user', 'content' => "{$playerLine['speaker']}: {$playerLine['text']}"],
], new DialogueResponseParser());

try {
    $response = $llm->run($llmRequest, static function (StreamResult $result): void {
        echo $result->getFragment('message');
    });
} catch (DriverException $exception) {
    // Nothing useful will arrive, so withdraw the work instead of letting it wait for expiry.
    $messages->cancelRequest($request->requestId);
    echo "\nThe LLM request failed: {$exception->getMessage()}\n";
    exit(1);
}
echo "\n\n";

// 4. Voice the line before completing the single DLL message.
$tts = TTSWrapper::fromConnectorId(4);
$text = (string) $response->getField('message');
$ttsRequest = new TTSRequest($text, md5($text) . '.wav', voiceId: 'femalenord');
$job = $tts->open($ttsRequest);

try {
    $audio = $tts->process($job);
} catch (TTSException $exception) {
    // The dialogue message remains pending until both text and audio are ready.
    $messages->cancel($dialogue->id);
    echo "The TTS request failed: {$exception->getMessage()}\n";
    exit(1);
} finally {
    $tts->close($job);
}

$messages->complete($dialogue->id, [
    'type' => 'dialogue.result',
    'session_id' => $sessionId,
    'speech' => $response->data,
    'cache_key' => $audio->cacheKey,
    'audio_path' => $audio->audioPath,
    'audio_bytes' => $audio->audioBytes,
    'from_cache' => $audio->fromCache,
]);
printf("Message #%d (dialogue) is ready: %s (%d bytes)\n", $dialogue->id, $audio->audioPath, $audio->audioBytes);
