<?php

/**
 * Serves a read-only voice readiness check and one explicit narrator audition.
 *
 * Access matches NPC voice preview: LocalAccess allows any browser. A POST also needs the
 * voice-preview marker and this server's own page. Speech uses the saved
 * narrator only and holds VoicePreview's lock, so a second preview is refused
 * at once. This route keeps its shorter provider timeouts.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\Narrator\NarratorVoicePreview;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers a narrator voice preview. Failures use NarratorVoicePreview's fixed codes.
 */
function handleNarratorVoicePreview(string $method): void
{
    header('Cache-Control: no-store');
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        sendJsonResponse(405, ['error' => 'Method not allowed.']);
        return;
    }
    $refusal = NarratorVoicePreview::refusal($_SERVER, $method);
    if ($refusal !== null) {
        narratorVoicePreviewError($refusal);
        return;
    }

    try {
        if ($method === 'GET') {
            $request = NarratorVoicePreview::readinessQuery($_GET);
        } else {
            if ($_GET !== []) {
                throw new DomainException('invalid_input');
            }
            $declaredLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
            if (!ctype_digit($declaredLength)) {
                throw new DomainException('length_required');
            }
            if ((int) $declaredLength > NarratorVoicePreview::MAX_BODY_BYTES) {
                throw new DomainException('too_large');
            }
            RequestBody::limit(NarratorVoicePreview::MAX_BODY_BYTES);
            $raw = RequestBody::read();
            $request = NarratorVoicePreview::readInput($raw === false ? '' : $raw);
        }
    } catch (DomainException $exception) {
        narratorVoicePreviewError($exception->getMessage());
        return;
    }

    try {
        Database::boot();
        $settings = NarratorVoicePreview::savedSettings($request['playthrough_id'], $request['narrator_id']);
        $preview = new NarratorVoicePreview(new \Chim\Managers\CharacterManager\VoicePreview(timeouts: [4.0, 18.0, 24.0]));
        if ($method === 'GET') {
            sendJsonResponse(200, $preview->describe($settings['profile_id'], $settings['voice']));
            return;
        }
        ignore_user_abort(true);
        $audio = $preview->synthesize(
            $settings['profile_id'],
            $settings['voice'],
            $request['text'],
            $request['voice_filter_preset'],
        );
        http_response_code(200);
        header('Content-Type: audio/wav');
        header('Content-Length: ' . strlen($audio));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $audio;
    } catch (DomainException $exception) {
        narratorVoicePreviewError($exception->getMessage());
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'NarratorVoicePreview', 'narrator_voice_preview_failed (' . $exception::class . ')');
        narratorVoicePreviewError('unavailable');
    }
}

/**
 * Sends one fixed preview failure. An unexpected code becomes "unavailable" and is not echoed.
 */
function narratorVoicePreviewError(string $code): void
{
    if (!isset(NarratorVoicePreview::ERRORS[$code])) {
        Logger::log(Logger::ERROR, 'NarratorVoicePreview', 'unexpected narrator voice preview failure');
        $code = 'unavailable';
    }
    [$status, $error] = NarratorVoicePreview::ERRORS[$code];
    sendJsonResponse($status, ['error' => $error, 'code' => $code]);
}

handleNarratorVoicePreview($method);
