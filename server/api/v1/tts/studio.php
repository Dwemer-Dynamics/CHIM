<?php

/**
 * Serves the TTS Studio page: stored voice samples, replacing one, and auditioning a connector with one.
 *
 * GET  /api/v1/tts/studio lists {samples: [{voice_id, sha256, bytes,
 *      source_path?}], connectors: [{id, label, driver}], active_connector_id}
 *      without contacting a provider. active_connector_id is the connector
 *      NPCs speak with by default (NpcVoice), or null when it cannot be read.
 * GET  /api/v1/tts/studio/sample?voice_id=... answers the stored WAV sample
 *      (audio/wav, at most TtsStudio::MAX_SAMPLE_BYTES) with its SHA-256 in
 *      X-Chim-Sample-Sha256.
 * POST /api/v1/tts/studio/sample with {voice_id, audio (base64),
 *      expected_sha256 (null when the page shows no sample)} converts and
 *      stores the file and answers the new sample; 409 "sample_changed", with
 *      the sample kept, when it is no longer the one expected.
 * POST /api/v1/tts/studio/audition with {connector_id, voice_id, text}
 *      answers one line spoken with that connector and voice (audio/wav).
 *      On Inworld or Cartesia, a voice the connector does not speak yet is
 *      first linked or cloned from its local sample, as the original Studio's
 *      voice test did (StudioAdmin "sync", a billed provider call).
 * Provider administration is separate and is described in StudioAdmin:
 * providers, provider/status, speakers, libraries, voice, cache, fallbacks
 * and provider-test. The browser names a connector; it cannot send an address.
 *
 * Every request needs LocalAccess; a POST also the X-Chim-Request
 * "tts-studio" marker from a page of this server (TtsStudio::refusal()).
 * Failures answer {"error", "code"} with fixed text; details are logged.
 * Expects $route and $method from api/index.php. See TtsStudio and README.md.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\TtsConnector;
use Chim\Core\Entities\System\TtsFiller;
use Chim\Drivers\Tts\Storage\VoiceSampleConflictException;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\CharacterManager\NpcVoice;
use Chim\Managers\CharacterManager\VoicePreview;
use Chim\Managers\TtsStudio\StudioAdmin;
use Chim\Managers\TtsStudio\StudioVoiceBindings;
use Chim\Managers\TtsStudio\TtsStudio;

require_once __DIR__ . '/../../../vendor/autoload.php';

// The methods each Studio route answers.
const TTS_STUDIO_ROUTES = [
    'tts/studio' => ['GET'],
    'tts/studio/sample' => ['GET', 'POST'],
    'tts/studio/audition' => ['POST'],
    'tts/studio/pronunciation-test' => ['POST'],
    'tts/studio/providers' => ['GET'],
    'tts/studio/provider/status' => ['POST'],
    'tts/studio/speakers' => ['POST'],
    'tts/studio/libraries' => ['POST'],
    'tts/studio/voice' => ['POST'],
    'tts/studio/cache' => ['POST'],
    'tts/studio/fallbacks' => ['GET', 'POST'],
    'tts/studio/fillers' => ['GET', 'POST'],
    'tts/studio/provider-test' => ['POST'],
];

// An audition the browser stops waiting for still finishes, so its audio file is always removed.
ignore_user_abort(true);

try {
    $code = TtsStudio::refusal($_SERVER, $method);
    if ($code !== null) {
        throw new DomainException($code);
    }
    if (!isset(TTS_STUDIO_ROUTES[$route])) {
        throw new DomainException('not_found');
    }
    if (!in_array($method, TTS_STUDIO_ROUTES[$route], true)) {
        throw new DomainException('method_not_allowed');
    }
    $studio = new TtsStudio();

    if (!in_array($route, ['tts/studio', 'tts/studio/sample', 'tts/studio/audition', 'tts/studio/pronunciation-test'], true)) {
        Database::boot();
        sendStudioAdmin($route, $method);
        return;
    }

    if ($route === 'tts/studio') {
        Database::boot();
        header('Cache-Control: no-store');
        sendJsonResponse(200, $studio->overview() + ['active_connector_id' => studioActiveConnectorId()]);
        return;
    }

    if ($method === 'GET') {
        $sample = $studio->sample(TtsStudio::voiceId($_GET['voice_id'] ?? null));
        sendStudioAudio($sample['audio'], ['X-Chim-Sample-Sha256: ' . $sample['sha256']]);
        return;
    }

    // api/index.php bounded the body before plugins ran; one a plugin replaced is checked by the reader.
    $body = RequestBody::read();
    $body = $body === false ? '' : $body;

    if ($route === 'tts/studio/sample') {
        $input = TtsStudio::readSampleInput($body);
        try {
            $stored = $studio->storeSample($input['voice_id'], $input['audio'], $input['expected_sha256']);
        } catch (VoiceSampleConflictException $conflict) {
            [$status, $error] = TtsStudio::ERRORS['sample_changed'];
            sendJsonResponse($status, ['error' => $error, 'code' => 'sample_changed', 'sample' => $studio->currentSample($conflict->voiceId)]);
            return;
        }
        header('Cache-Control: no-store');
        sendJsonResponse(200, $stored);
        return;
    }

    $input = TtsStudio::readAuditionInput($body);
    Database::boot();
    $connector = TtsConnector::findById($input['connector_id']) ?? throw new DomainException('connector_missing');
    if ($route === 'tts/studio/audition') {
        // As the original Studio's voice test did, so the game then speaks the tested voice too.
        StudioVoiceBindings::prepare($connector, $input['voice_id']);
    }
    // The voice preview's speech: its own audio directory, lock and cleanup (see api/v1/tts/README.md).
    $preview = new VoicePreview();
    $speaking = new TtsStudio(
        speak: static fn (TtsConnector $connector, string $voiceId, string $text): string =>
            $preview->speakWith($connector, $voiceId, $text, applyPronunciation: $route !== 'tts/studio/pronunciation-test'),
    );
    sendStudioAudio($speaking->audition($connector, $input['voice_id'], $input['text']));
} catch (DomainException $exception) {
    // Only codes of the fixed table are shown; anything else is reported as unavailable.
    $code = isset(TtsStudio::ERRORS[$exception->getMessage()]) ? $exception->getMessage() : 'unavailable';
    if ($code !== $exception->getMessage()) {
        Logger::log(Logger::ERROR, 'TtsStudioApi', $exception->getMessage());
    }
    [$status, $error] = TtsStudio::ERRORS[$code];
    sendJsonResponse($status, ['error' => $error, 'code' => $code]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'TtsStudioApi', $exception->getMessage());
    [$status, $error] = TtsStudio::ERRORS['unavailable'];
    sendJsonResponse($status, ['error' => $error, 'code' => 'unavailable']);
}

/**
 * Returns the connector NPCs speak with when their profile chooses none, so the page tests voices on it first.
 */
function studioActiveConnectorId(): ?int
{
    try {
        return NpcVoice::connectorId(null);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'TtsStudioApi', 'The active TTS connector could not be read: ' . $exception->getMessage());

        return null;
    }
}

/**
 * Sends WAV audio that is never cached nor taken for another type.
 *
 * @param list<string> $headers More headers to send.
 */
/**
 * Answers one provider-administration route. The connector comes from storage, never from a URL in the body.
 */
function sendStudioAdmin(string $route, string $method): void
{
    $admin = new StudioAdmin();
    header('Cache-Control: no-store');
    if ($route === 'tts/studio/fillers') {
        if ($method === 'POST') {
            $body = RequestBody::read();
            TtsFiller::save(StudioAdmin::readJson($body === false ? '' : $body, TtsStudio::MAX_ADMIN_BODY_BYTES,
                ['action', 'id', 'revision', 'value']));
        }
        sendJsonResponse(200, TtsFiller::library());
        return;
    }
    if ($route === 'tts/studio/providers') {
        sendJsonResponse(200, $admin->inventory(TtsConnector::listAll()));
        return;
    }
    if ($route === 'tts/studio/fallbacks' && $method === 'GET') {
        sendJsonResponse(200, $admin->fallbacks());
        return;
    }

    $body = RequestBody::read();
    $body = $body === false ? '' : $body;
    if ($route === 'tts/studio/fallbacks') {
        $input = StudioAdmin::readJson($body, TtsStudio::MAX_FALLBACK_BODY_BYTES, ['fallbacks']);
        if (!is_array($input['fallbacks']) || array_is_list($input['fallbacks'])) {
            throw new DomainException('invalid_input');
        }
        sendJsonResponse(200, $admin->saveFallbacks($input['fallbacks']));
        return;
    }

    $connector = studioConnector($body, $route);
    if ($route === 'tts/studio/provider/status') {
        sendJsonResponse(200, $admin->status($connector));
        return;
    }
    if ($route === 'tts/studio/cache') {
        sendJsonResponse(200, $admin->clearCache($connector));
        return;
    }
    if ($route === 'tts/studio/speakers') {
        $input = StudioAdmin::readJson($body, TtsStudio::MAX_ADMIN_BODY_BYTES, ['connector_id', 'language']);
        sendJsonResponse(200, $admin->speakers($connector, StudioAdmin::language($input['language'])));
        return;
    }
    if ($route === 'tts/studio/libraries') {
        $input = StudioAdmin::readJson($body, TtsStudio::MAX_ADMIN_BODY_BYTES, ['connector_id', 'language']);
        sendJsonResponse(200, $admin->libraries($connector, StudioAdmin::language($input['language'])));
        return;
    }
    if ($route === 'tts/studio/voice') {
        $input = StudioAdmin::readJson($body, TtsStudio::MAX_ADMIN_BODY_BYTES, ['connector_id', 'voice_id', 'operation', 'language']);
        sendJsonResponse(200, $admin->voice(
            $connector,
            studioProviderVoice($connector, $input['voice_id']),
            StudioAdmin::operation($input['operation']),
            StudioAdmin::language($input['language']),
        ));
        return;
    }

    $input = StudioAdmin::readJson($body, TtsStudio::MAX_AUDITION_BODY_BYTES, ['connector_id', 'voice_id', 'language']);
    $tested = $admin->providerTest($connector, studioProviderVoice($connector, $input['voice_id']), StudioAdmin::language($input['language']));
    $prepared = in_array($tested['prepared'], ['none', 'uploaded', 'cloned', 'linked'], true) ? $tested['prepared'] : 'none';
    sendStudioAudio($tested['audio'], ['X-Chim-Studio-Prepared: ' . $prepared]);
}

/**
 * Loads the connector named in the body. A body that names anything else is refused before this runs.
 */
function studioConnector(string $body, string $route): TtsConnector
{
    $keys = match ($route) {
        'tts/studio/provider/status', 'tts/studio/cache' => ['connector_id'],
        'tts/studio/speakers', 'tts/studio/libraries' => ['connector_id', 'language'],
        'tts/studio/voice' => ['connector_id', 'voice_id', 'operation', 'language'],
        default => ['connector_id', 'voice_id', 'language'],
    };
    $limit = $route === 'tts/studio/provider-test' ? TtsStudio::MAX_AUDITION_BODY_BYTES : TtsStudio::MAX_ADMIN_BODY_BYTES;
    $input = StudioAdmin::readJson($body, $limit, $keys);

    return TtsConnector::findById(StudioAdmin::connectorId($input['connector_id'])) ?? throw new DomainException('connector_missing');
}

/** Uses native case for a named voice and the local sample ID for a cloud voice. */
function studioProviderVoice(TtsConnector $connector, mixed $voice): string
{
    return in_array($connector->getDriver(), ['cartesia', 'inworld'], true)
        ? TtsStudio::voiceId($voice)
        : StudioAdmin::providerVoiceId($voice);
}

function sendStudioAudio(string $audio, array $headers = []): void
{
    http_response_code(200);
    header('Content-Type: audio/wav');
    header('Content-Length: ' . strlen($audio));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    foreach ($headers as $header) {
        header($header);
    }
    echo $audio;
}
