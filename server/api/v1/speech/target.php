<?php

/**
 * Answers an ordinary push-to-talk or open mic target question without creating dialogue.
 *
 * Resolve a direct address locally. Only lines without a name match can use the optional connector.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\RequestBody;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\DecisionManager\SpeechTarget;
use Chim\Managers\DecisionManager\TypedChoice;

header('Cache-Control: no-store');
$id = null;
try {
    $body = RequestBody::read();
    $input = SpeechTarget::parse($body === false ? '' : $body);
    Database::boot();
    $config = new ConfigManager();
    // Fence both ends without holding a timeline lock across the provider call.
    $sessionCurrent = static fn (): bool => (
        Playthrough::withActivePlaythrough(
            $input['playthrough_id'],
            static fn (): bool => Playthrough::companionCommentSessionMatches($input['playthrough_id'], $input['session_id']),
        )['result'] ?? false
    ) === true;
    // Never ask a connector to break a tie between similar names.
    $named = SpeechTarget::candidatesNamedAtStart($input);
    if (count($named) === 1) {
        $id = $sessionCurrent() ? $named[0] : null;
    } elseif (count($named) > 1) {
        $id = $sessionCurrent() ? SpeechTarget::AMBIGUOUS : null;
    } elseif (($connectorId = $config->decisionConnectorId(ConfigManager::SPEECH_TARGET_CONNECTOR_ID)) !== null) {
        if ($sessionCurrent()) {
            $service = TypedChoice::forDecisionConnector($connectorId);
            // The built-in cap is the whole-call limit. Closing the connection still cancels the call.
            $id = SpeechTarget::choose(
                $input,
                $service->choose(...),
                SpeechTarget::MAX_TIMEOUT_MS,
                static fn (): bool => connection_aborted() !== 0,
            );
            if ($id !== null && !$sessionCurrent()) {
                $id = null;
            }
        }
    }
} catch (Throwable $exception) {
    \Chim\Lib\Logger::log(\Chim\Lib\Logger::WARN, 'SpeechTargetApi', 'Listener routing failed; the game routes the line itself (' . $exception::class . ')');
    // The game can still route the line locally. Never log the transcript, candidate list or provider body.
    $id = null;
}

sendJsonResponse(200, $id === SpeechTarget::AMBIGUOUS
    ? ['type' => 'speech.ambiguous', 'id' => null]
    : ['type' => 'speech.target', 'id' => $id]);
