<?php

/**
 * Imitates every service one dialogue turn calls, for DialogueTurnHarness; run with PHP's built-in web server.
 *
 * Paths: /llm (the dialogue model, an OpenAI-style SSE stream), /decision (decision model), /tts (a voice provider),
 * /minime (MiniMe), and everything else as notify-server (/rpc game reads, notifications). What each answers comes
 * from the scenario file named by CHIM_TURN_SCENARIO. Every request is appended to CHIM_TURN_LOG as one JSON line
 * with its path, body and start and end times, in milliseconds since the turn started (CHIM_TURN_EPOCH_FILE).
 */
declare(strict_types=1);

use Chim\Drivers\Llm\Drivers\DecisionModelDriver;

// Only the pinned model name is read from the driver.
require_once __DIR__ . '/../../../drivers/llm/Drivers/DecisionModelDriver.php';

$started = hrtime(true);
// A turn may close a stream it no longer wants; the call is still logged.
ignore_user_abort(true);
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$body = (string) file_get_contents('php://input');
$scenario = json_decode((string) file_get_contents((string) getenv('CHIM_TURN_SCENARIO')), true, 64, JSON_THROW_ON_ERROR);
$status = 200;

/**
 * Sends text at once, so the client receives it as its own network piece.
 */
function sendNow(string $text): void
{
    echo $text;
    flush();
}

/**
 * Sends one JSON answer with its status.
 *
 * @param array<mixed> $answer
 */
function sendJson(int $status, array $answer): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    sendNow(json_encode($answer, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
}

/**
 * Runs a scenario's SQL on the test schema, as another request of the game would change it mid-turn.
 */
function runSql(string $sql): void
{
    $parts = parse_url((string) getenv('CHIM_TEST_DATABASE_URL'));
    $pdo = new PDO(
        sprintf('pgsql:host=%s;port=%d;dbname=%s', $parts['host'], $parts['port'] ?? 5432, ltrim($parts['path'], '/')),
        rawurldecode($parts['user'] ?? ''),
        rawurldecode($parts['pass'] ?? '')
    );
    $pdo->exec('SET search_path TO ' . getenv('CHIM_TURN_SCHEMA') . ', public');
    $pdo->exec($sql);
}

switch (true) {
    case str_starts_with($path, '/llm'):
        // The reply text arrives in the scenario's pieces; a piece may wait first or run SQL once it is sent.
        header('Content-Type: text/event-stream');
        foreach ($scenario['llm'] as $index => $piece) {
            usleep(1000 * (int) ($piece['delay_ms'] ?? 0));
            sendNow('data: ' . json_encode([
                'id' => 'gen-turn',
                'model' => 'test/dialogue',
                'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => $piece['text']], 'finish_reason' => null]],
            ], JSON_THROW_ON_ERROR) . "\n\n");
            if (isset($piece['sql'])) {
                runSql($piece['sql']);
            }
        }
        sendNow('data: ' . json_encode([
            'id' => 'gen-turn',
            'model' => 'test/dialogue',
            'choices' => [['index' => 0, 'delta' => ['content' => ''], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20, 'total_tokens' => 120],
        ], JSON_THROW_ON_ERROR) . "\n\ndata: [DONE]\n\n");
        break;

    case str_starts_with($path, '/decision'):
        // Every question gets the scenario's choice for it, or its first option.
        $request = json_decode($body, true) ?? [];
        $answers = [];
        foreach (($request['questions'] ?? []) as $key => $question) {
            $options = array_keys($question['criteria'] ?? $question['options'] ?? ['o1' => '']);
            $choice = $scenario['decision'][$key] ?? $options[0];
            $answers[$key] = ['type' => 'choice', 'choice' => $choice, 'confidence' => 1,
                'probabilities' => array_map(static fn ($option): float => $option === $choice ? 1.0 : 0.0, array_combine($options, $options))];
        }
        sendJson(200, ['model' => DecisionModelDriver::MODEL . '-20260917', 'answers' => $answers, 'id' => 'gen-dec', 'provider' => 'TypeSafe']);
        break;

    case str_starts_with($path, '/tts'):
        // A short silent WAV, or the scenario's failure status.
        if (($scenario['tts_status'] ?? 200) !== 200) {
            $status = (int) $scenario['tts_status'];
            sendJson($status, ['error' => 'scripted TTS failure']);
            break;
        }
        usleep(1000 * (int) ($scenario['tts_delay_ms'] ?? 0));
        $samples = str_repeat("\0\0", 2205);
        header('Content-Type: audio/wav');
        sendNow('RIFF' . pack('V', 36 + strlen($samples)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 22050, 44100, 2, 16)
            . 'data' . pack('V', strlen($samples)) . $samples);
        break;

    case str_starts_with($path, '/minime'):
        // TRIGGER for the memory trigger and no embedding: memories use full-text search.
        usleep(1000 * (int) ($scenario['minime_delay_ms'] ?? 0));
        sendJson(200, str_ends_with($path, '/memory-trigger') ? ['label' => 'TRIGGER'] : ['embedding' => null]);
        break;

    case str_ends_with($path, '/rpc'):
        // A game read answers with the scenario's result for its method, or as a game that is not connected.
        $call = json_decode($body, true) ?? [];
        $result = $scenario['rpc'][$call['method'] ?? ''] ?? null;
        usleep(1000 * (int) ($scenario['rpc_delay_ms'] ?? 0));
        $status = $result === null ? 503 : 200;
        sendJson($status, $result === null ? ['ok' => false, 'error' => 'no_game_client'] : ['ok' => true, 'result' => $result]);
        break;

    default:
        // notify-server's notifications reach one connected game, which fetches each announced line at once.
        $notification = json_decode($body, true) ?? [];
        if (($notification['type'] ?? null) === 'message_available' && is_int($notification['message_id'] ?? null)) {
            runSql("UPDATE core_message_queue SET status = 'delivered', delivered_at = NOW() WHERE status = 'completed' AND id = {$notification['message_id']}");
        }
        sendJson(200, ['ok' => true, 'sent' => 1]);
}

$epoch = (int) file_get_contents((string) getenv('CHIM_TURN_EPOCH_FILE'));
file_put_contents((string) getenv('CHIM_TURN_LOG'), json_encode([
    'path' => $path,
    'body' => $body,
    'status' => $status,
    'start_ms' => round(($started - $epoch) / 1e6, 1),
    'end_ms' => round((hrtime(true) - $epoch) / 1e6, 1),
], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
