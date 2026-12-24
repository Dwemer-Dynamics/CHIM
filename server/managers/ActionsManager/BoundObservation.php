<?php

/**
 * Shared checks for one fresh game report that answers a dialogue.action with no model target.
 *
 * Inspect surroundings and check inventory both use it. The report must be the same session,
 * chain, owner and character, on the original playthrough, and it may be stored once.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\Entities\System\DialogueRequest;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use DateTimeImmutable;

final class BoundObservation
{
    /**
     * Checks one stored dialogue.action against the observation that claims to answer it.
     *
     * Null when a check fails, including a report already stored for this message.
     *
     * @param array<string, mixed> $payload The queued message payload.
     * @param array<string, mixed>|null $requestPayload The request stored with that message.
     * @param array<string, mixed> $input The observation request.
     * @return array<string, mixed>|null
     */
    public static function accept(
        string $action,
        string $resultField,
        string $marker,
        string $messageType,
        array $payload,
        ?array $requestPayload,
        MessageStatus $status,
        ?DateTimeImmutable $completedAt,
        array $input,
        DateTimeImmutable $now,
        bool $alreadyReported
    ): ?array {
        $result = is_array($payload['result'] ?? null) ? $payload['result'] : null;
        $routing = is_array($input['routing'] ?? null) ? $input['routing'] : [];
        if ($result === null || $messageType !== DialogueActions::MESSAGE_TYPE
            || !in_array($status, [MessageStatus::Completed, MessageStatus::Delivered], true)
            || $completedAt === null
            || $now->getTimestamp() - $completedAt->getTimestamp() > InspectAction::OBSERVATION_LIFETIME
            || ($result['action'] ?? null) !== $action
            || ($result[$resultField] ?? null) !== true
            || self::hasForeignResult($result, $resultField)
            || ($payload['session_id'] ?? null) !== ($input['session_id'] ?? null)
            || ($payload['chain_id'] ?? null) !== ($input['chain_id'] ?? null)
            || !is_string($payload['chain_id'] ?? null) || $payload['chain_id'] === ''
            || ($requestPayload['playthrough_id'] ?? null) !== ($input['playthrough_id'] ?? null)
            || ($result['owner_rid'] ?? null) !== ($routing['listener_rid'] ?? null)
            || !is_int($result['character_id'] ?? null) || $result['character_id'] < 1
            || !is_string($payload['origin_request_id'] ?? null) || $payload['origin_request_id'] === ''
            || $alreadyReported) {
            return null;
        }

        return [$marker => true, 'chain_id' => $payload['chain_id'], 'character_id' => $result['character_id']];
    }

    /**
     * Tells whether this chain already stored an action_result for the same dialogue.action message.
     *
     * The observation keeps action_message_id on its stored request. Targeted inspect removes that
     * field before it is stored, so this lookup does not apply to it.
     */
    public static function alreadyReported(int $messageId, string $chainId): bool
    {
        if ($chainId === '') {
            return false;
        }
        foreach (DialogueRequest::findRequestIdsByChain($chainId) as $requestId) {
            $payload = DialogueRequest::findByRequestId($requestId)?->getRequestPayload() ?? [];
            $dialogue = is_array($payload['dialogue'] ?? null) ? $payload['dialogue'] : [];
            $stored = $payload[InspectAction::MESSAGE_FIELD] ?? null;
            $sameId = $stored === $messageId
                || (is_string($stored) && preg_match('/^[1-9][0-9]*$/', $stored) === 1 && (int) $stored === $messageId);
            if (($dialogue['input_mode'] ?? null) === InspectAction::INPUT_MODE && $sameId) {
                return true;
            }
        }

        return false;
    }

    /**
     * A mixed result is not this observation. The accepted field itself is checked separately.
     *
     * @param array<string, mixed> $result
     */
    private static function hasForeignResult(array $result, string $resultField): bool
    {
        foreach ([
            InspectAction::RESULT_FIELD,
            CompanionOrders::RESULT_FIELD,
            ConfirmedTrading::RESULT_FIELD,
            'inspect_surroundings',
            'check_inventory',
        ] as $field) {
            if ($field !== $resultField && isset($result[$field])) {
                return true;
            }
        }

        return false;
    }
}
