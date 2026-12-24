<?php

/**
 * Sends one dialogue.request payload to the dialogue API.
 *
 * Run from the project directory while Apache is running:
 *
 *   php tests/dialogue-request-example.php
 *
 * Override the API URL when the project is served from another host or path:
 *
 *   php tests/dialogue-request-example.php --api=http://localhost:8100/chim/api/v1
 *
 * The request names the playthrough it was spoken in, which must be the
 * active one (409 inactive_playthrough otherwise); pass it with
 * --playthrough=<uuid>. Like the DLL after each load, the example makes a new
 * session_id per run; every dialogue.result it produces echoes that value at
 * the top level, next to chain_id.
 */
declare(strict_types=1);

$options = getopt('', ['api:', 'playthrough:']);
$apiUrl = rtrim($options['api'] ?? 'http://localhost:8100/chim/api/v1', '/');
$payload = [
    'type' => 'dialogue.request',
    'playthrough_id' => $options['playthrough'] ?? '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77',
    'session_id' => randomUuid(),
    'gamets' => 1681783040,
    'gametm' => 2967478298665300,
    'chain_id' => 'chain_test_01',
    'location' => [
        'name' => 'The Bannered Mare',
        'cell_rid' => 'AB0002F2',
        'passages' => ['Exit to Skyrim'],
    ],
    'actors' => [
        'present' => [
            [
                'rid' => 'FF000014',
                'name' => 'Tonhir the Merchant',
                'distance' => 93.06,
                'is_creature' => false,
                'managed' => true,
            ],
            [
                'rid' => '00000014',
                'name' => 'Varek',
                'distance' => 0,
                'is_creature' => false,
                'managed' => false,
            ],
        ],
        'companions' => [
            [
                'rid' => 'FF000014',
                'name' => 'Tonhir the Merchant',
            ],
        ],
    ],
    'crosshair_target' => [
        'rid' => 'FF001234',
        'name' => 'Iron Sword',
        'form_type' => 'WEAP',
        'distance' => 65.4,
    ],
    'dialogue' => [
        'speaker_rid' => '00000014',
        'speaker_name' => 'Varek',
        'text' => 'Look at this',
        'mood' => 'happy',
        'emotion' => null,
        'input_mode' => 'standard',
    ],
    'routing' => [
        'target_mode' => 'direct',
        'listener_rid' => 'FF000014',
        'listener_name' => 'Tonhir the Merchant',
        'audience_radius_units' => 2368,
        'source' => 'dialogue-request-example',
        'reason' => 'nearest',
    ],
    'listener_inventory' => [
        'owner_rid' => 'FF000014',
        'items' => [
            ['name' => 'Iron Sword', 'count' => 1, 'equipped' => true],
            ['name' => 'Bread', 'count' => 2, 'equipped' => false],
        ],
        'gold' => 120,
        'truncated' => false,
    ],
    'options' => [],
];

$response = postDialogueRequest("{$apiUrl}/dialogue/request", $payload);
echo "HTTP {$response['status']}\n";
echo $response['body'] . PHP_EOL;

if ($response['status'] < 200 || $response['status'] >= 300) {
    exit(1);
}

/**
 * Returns a random lowercase version 4 UUID, the form the DLL sends.
 */
function randomUuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

/**
 * Sends the example payload and returns the HTTP status and response body.
 *
 * @param array<string, mixed> $payload
 * @return array{status: int, body: string}
 */
function postDialogueRequest(string $url, array $payload): array
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $handle = curl_init($url);
    if ($handle === false) {
        throw new RuntimeException('Unable to initialize cURL.');
    }

    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Content-Length: ' . strlen($body),
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    $responseBody = curl_exec($handle);
    if ($responseBody === false) {
        $error = curl_error($handle);
        curl_close($handle);
        throw new RuntimeException('Dialogue request failed: ' . $error);
    }

    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);

    return ['status' => $status, 'body' => $responseBody];
}
