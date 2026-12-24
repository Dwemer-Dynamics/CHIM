<?php

/**
 * Imitates an LLM provider for the cURL integration tests; run with PHP's built-in web server.
 */
declare(strict_types=1);

use Chim\Drivers\Llm\Drivers\DecisionModelDriver;

// Only the pinned model name is read from the driver.
require_once __DIR__ . '/../../../drivers/llm/Drivers/DecisionModelDriver.php';

$route = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

/**
 * Sends text immediately, so the client receives it in separate network pieces.
 */
function sendNow(string $text): void
{
    echo $text;
    flush();
}

switch ($route) {
    case '/stream':
        // Streams the dialogue fixture in small, delayed pieces.
        header('Content-Type: text/event-stream');
        foreach (str_split((string) file_get_contents(__DIR__ . '/openrouter-dialogue.sse'), 50) as $piece) {
            sendNow($piece);
            usleep(3000);
        }
        break;

    case '/complete':
        // Returns a whole, non-streamed reply.
        header('Content-Type: application/json');
        sendNow(json_encode([
            'id' => 'gen-3',
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'Plain text.'], 'finish_reason' => 'stop']],
        ]));
        break;

    case '/unauthorized':
        // Echoes the received key in the error, as some providers do.
        http_response_code(401);
        header('Content-Type: application/json');
        sendNow(json_encode(['error' => ['message' => 'Rejected ' . ($_SERVER['HTTP_AUTHORIZATION'] ?? '')]]));
        break;

    case '/large':
        // Sends far more data than a reply should ever need.
        header('Content-Type: text/event-stream');
        for ($i = 0; $i < 100; $i++) {
            sendNow(': ' . str_repeat('x', 1000) . "\n\n");
        }
        break;

    case '/stall':
        // Starts the reply, then goes quiet.
        header('Content-Type: text/event-stream');
        sendNow(": OPENROUTER PROCESSING\n\n");
        sleep(3);
        break;

    case '/api/alpha/decisions':
        // Imitates the decision model API: answers question "q1" for the pinned model, or stalls when asked to.
        if (isset($_GET['stall'])) {
            sleep(3);
            break;
        }
        $request = json_decode((string) file_get_contents('php://input'), true);
        $criteria = $request['questions']['q1']['criteria'] ?? null;
        if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') === '' || ($request['model'] ?? null) !== DecisionModelDriver::MODEL || !is_array($criteria)) {
            http_response_code(400);
            break;
        }
        $probabilities = array_fill_keys(array_keys($criteria), 0.0);
        $probabilities['o2'] = 1.0;
        header('Content-Type: application/json');
        sendNow(json_encode([
            'model' => DecisionModelDriver::MODEL . '-20260917',
            'answers' => ['q1' => ['type' => 'choice', 'choice' => 'o2', 'probabilities' => $probabilities, 'confidence' => 1]],
            'id' => 'gen-dec-1',
            'provider' => 'TypeSafe',
        ], JSON_PRESERVE_ZERO_FRACTION));
        break;

    case '/api/v1/decisions':
        // Imitates NanoGPT's documented decisions reply; "malformed" answers with probabilities that do not sum to 1.
        $request = json_decode((string) file_get_contents('php://input'), true);
        $criteria = $request['questions']['q1']['criteria'] ?? null;
        if (!str_starts_with($_SERVER['HTTP_AUTHORIZATION'] ?? '', 'Bearer ') || ($request['model'] ?? null) !== DecisionModelDriver::MODEL
            || !is_array($request['state'] ?? null) || !is_array($criteria)) {
            http_response_code(400);
            break;
        }
        $probabilities = array_fill_keys(array_keys($criteria), 0.02);
        $probabilities['o1'] = isset($_GET['malformed']) ? 0.5 : 0.98;
        header('Content-Type: application/json');
        sendNow(json_encode([
            'id' => 'decision_1',
            'model' => DecisionModelDriver::MODEL,
            'answers' => ['q1' => ['type' => 'choice', 'choice' => 'o1', 'confidence' => 0.98, 'probabilities' => $probabilities]],
            'usage' => ['input_tokens' => 126, 'output_tokens' => 8, 'estimated_cost' => 0.000005292],
        ], JSON_PRESERVE_ZERO_FRACTION));
        break;

    default:
        http_response_code(404);
}
