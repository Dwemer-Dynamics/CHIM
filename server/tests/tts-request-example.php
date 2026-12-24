<?php

/**
 * Produces one line of speech through a configured TTS connector (#4, local audio.cpp) and prints the file path.
 *
 * Run from the project directory: php tests/tts-request-example.php
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;

require __DIR__ . '/../vendor/autoload.php';

Database::boot();

$tts = TTSWrapper::fromConnectorId(4);

$text = 'Whiterun? Good walls, strong mead, and too many cats.';
$request = new TTSRequest($text, md5($text) . '.wav', voiceId: 'femalenord', replaceExisting: true);

// Start the speech, do other work, then wait for the file.
$job = $tts->open($request);
echo "Speech started; the caller is free to do other work.\n";

try {
    $result = $tts->process($job);
    printf("Audio ready: %s (%d bytes, %.2f s)\n", $result->audioPath, $result->audioBytes, $result->durationSeconds);
} finally {
    $tts->close($job);
}
