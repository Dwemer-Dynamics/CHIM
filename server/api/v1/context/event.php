<?php

/**
 * Records one game event sent by the DLL for the dialogue context of the active playthrough.
 *
 * The event is stored before answering, so the response can give its ID and
 * the actors that are not registered yet; the DLL can send npc.add for them,
 * and the event picks them up later. A spell cast left out by the spell
 * settings (SpellCastPolicy) is answered as ignored and not stored. A quest objective is checked and stored
 * by QuestObjectiveIngress before a plugin filter can see or change it. An identified time skip is
 * shown to the plugin filter, which may drop it but not change it, and WaitIngress then stores it; it
 * may queue automatic diaries.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\QuestObjectiveIngress;
use Chim\Managers\ContextManager\SpellCastPolicy;
use Chim\Managers\Diary\WaitIngress;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\GameEventPayload;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Lib\RequestBody;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > ContextEventInput::MAX_REQUEST_BYTES) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $event = json_decode($body, true, ContextEventInput::MAX_REQUEST_DEPTH, JSON_THROW_ON_ERROR);
    if (QuestObjectiveIngress::isRequest($event)) {
        Database::boot();
        $recorded = (new QuestObjectiveIngress(ContextManager::createDefault()))->record($event);
        if (is_string($recorded)) {
            sendJsonResponse(409, ['error' => questObjectiveRefusal($recorded), 'reason' => $recorded]);
            return;
        }
        sendJsonResponse(200, recordedReceipt($recorded));
        return;
    }
    if (WaitIngress::isRequest($event)) {
        // Classified as a time skip first, so the filter sees it but cannot turn it into another event.
        if (PluginHost::shared()->isUsed(Hooks::GAME_EVENT_RECEIVED)) {
            $filtered = PluginHost::shared()->filter(Hooks::GAME_EVENT_RECEIVED, new GameEventPayload($event));
            if ($filtered->dropped) {
                sendJsonResponse(200, ['type' => 'context.event.ignored', 'event_type' => $filtered->type()]);
                return;
            }
            if ($filtered->event !== $event) {
                Logger::log(Logger::INFO, 'ContextApi', 'A plugin changed a time skip; it is stored as the game sent it.');
            }
        }
        Database::boot();
        $recorded = (new WaitIngress(ContextManager::createDefault()))->record($event, LocalAccess::allows($_SERVER));
        if (is_string($recorded)) {
            $error = match ($recorded) {
                WaitIngress::STALE_SESSION => 'The load this time skip ended in is no longer the one playing.',
                WaitIngress::REQUEST_ID_CONFLICT => 'This request_id was already used for another event.',
                default => 'The playthrough is not the active one; send save/loaded or save/created first.',
            };
            sendJsonResponse(409, ['error' => $error, 'reason' => $recorded]);
            return;
        }
        sendJsonResponse(200, recordedReceipt($recorded));
        return;
    }
    // Plugins may change or drop the event before it is checked; the result is checked like any event.
    if (is_array($event) && PluginHost::shared()->isUsed(Hooks::GAME_EVENT_RECEIVED)) {
        $filtered = PluginHost::shared()->filter(Hooks::GAME_EVENT_RECEIVED, new GameEventPayload($event));
        if ($filtered->dropped) {
            sendJsonResponse(200, ['type' => 'context.event.ignored', 'event_type' => $filtered->type()]);
            return;
        }
        $event = $filtered->event;
        if (WaitIngress::isRequest($event)) {
            sendJsonResponse(400, ['error' => 'A time.skip with session_id is accepted only as the game sent it.']);
            return;
        }
        checkEventLimits($event);
    }
    $input = ContextEventInput::fromGameRequest($event);

    Database::boot();
    // Only the playthrough the server follows has a timeline to add events to.
    if (Playthrough::findActiveId() !== $input->playthroughId) {
        sendJsonResponse(409, [
            'error' => 'The playthrough is not the active one; send save/loaded or save/created first.',
            'reason' => 'inactive_playthrough',
        ]);
        return;
    }
    // A spell cast the user chose not to record gets the same answer as an event a plugin dropped.
    // The settings are read only for a spell cast.
    if (SpellCastPolicy::isSpellCast($input) && SpellCastPolicy::fromSettings(new ConfigManager())->ignores($input)) {
        sendJsonResponse(200, ['type' => 'context.event.ignored', 'event_type' => $input->typeName]);
        return;
    }

    $event = ContextManager::createDefault()->record($input);
    sendJsonResponse(200, recordedReceipt($event));
} catch (JsonException|InvalidArgumentException $exception) {
    // CHIM_API.SendContextEvent already returned true in the game, so a refused plugin event is logged with its plugin.
    $type = is_array($event ?? null) && is_string($event['event_type'] ?? null) ? $event['event_type'] : '';
    if (preg_match('/\Aplugin\.([a-z][a-z0-9-]*)\./', $type, $plugin) === 1) {
        Logger::log(Logger::WARN, 'ContextApi', "plugin_event_refused plugin={$plugin[1]} event_type=" . mb_substr($type, 0, 100)
            . ' reason=' . mb_substr($exception->getMessage(), 0, 300));
    }
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'ContextApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}

/**
 * Describes a stored event for the DLL: its ID, type, dialogue status and the actors not registered yet.
 *
 * A retried quest objective gets the receipt of the event first stored for it, built here the same way.
 *
 * @return array<string, mixed>
 */
function recordedReceipt(ContextEvent $event): array
{
    return [
        'type' => 'context.event.recorded',
        'event_id' => $event->getId(),
        'event_type' => $event->getEventType(),
        'dialogue_status' => $event->getDialogueStatus(),
        'unresolved_references' => array_map(
            static fn (array $reference): array => [
                'rid' => $reference['rid'],
                'field' => $reference['field'],
                'role' => $reference['role'],
                'reason' => $reference['reason'],
            ],
            $event->getContextMetadata()['unresolved_references'] ?? []
        ),
    ];
}

/**
 * Returns the message that goes with a refused quest objective.
 */
function questObjectiveRefusal(string $reason): string
{
    return match ($reason) {
        QuestObjectiveIngress::STALE_SESSION => 'The load this objective was shown in is no longer the one playing.',
        QuestObjectiveIngress::REQUEST_ID_CONFLICT => 'This request_id was already used for another event.',
        default => 'The playthrough is not the active one; send save/loaded or save/created first.',
    };
}

/**
 * Refuses an event changed by a plugin that the DLL could not have sent: over 64 KiB or nested deeper than 16.
 *
 * @throws JsonException When the event cannot be encoded as JSON or is nested too deeply.
 */
function checkEventLimits(mixed $event): void
{
    // Only the size and depth are checked here; the decoded copy is discarded and the PHP values are validated as they are.
    $body = json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    if (strlen($body) > ContextEventInput::MAX_REQUEST_BYTES) {
        throw new InvalidArgumentException('The event changed by a plugin is too large.');
    }
    json_decode($body, true, ContextEventInput::MAX_REQUEST_DEPTH, JSON_THROW_ON_ERROR);
}
