<?php

/**
 * Imitates TTS providers for the cURL integration tests; run with PHP's built-in web server.
 */
declare(strict_types=1);

$route = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

/**
 * Sends bytes immediately, so the client receives them in separate network pieces.
 */
function sendNow(string $bytes): void
{
    echo $bytes;
    flush();
}

switch ($route) {
    case '/ok/v1/audio/speech':
        // Streams a WAV file in small, delayed pieces and echoes the voice in a header.
        $request = json_decode((string) file_get_contents('php://input'), true);
        header('Content-Type: audio/wav');
        header('X-Voice: ' . ($request['voice'] ?? ''));
        $audio = str_repeat("\x10\x20", 4000);
        $wav = 'RIFF' . pack('V', 36 + strlen($audio)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
            . 'data' . pack('V', strlen($audio)) . $audio;
        foreach (str_split($wav, 1000) as $piece) {
            sendNow($piece);
            usleep(2000);
        }
        break;

    case '/unauthorized/v1/audio/speech':
        // Echoes the received key in the error, as some providers do.
        http_response_code(401);
        header('Content-Type: application/json');
        sendNow(json_encode(['error' => ['message' => 'Rejected ' . ($_SERVER['HTTP_AUTHORIZATION'] ?? '')]]));
        break;

    case '/large/v1/audio/speech':
        // Sends far more audio than the test allows.
        header('Content-Type: audio/wav');
        for ($i = 0; $i < 100; $i++) {
            sendNow(str_repeat("\0", 1000));
        }
        break;

    case '/voices/v1/voices':
        // Lists one voice, only for GET requests.
        header('Content-Type: application/json');
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            http_response_code(405);
            break;
        }
        sendNow(json_encode(['voices' => [['voiceId' => 'Ashley', 'displayName' => 'Ashley', 'langCode' => 'en-US']]]));
        break;

    default:
        http_response_code(404);
}
