<?php

/**
 * Inspect surroundings: the NPC looks around from where it stands, and then says what the game reported.
 *
 * Offered when the original direct player line sent inspect_surroundings: 1 and the game reads
 * dialogue.action. Two-step mode resolves the name from the reply's intent. Single-step mode writes
 * the name on that reply. A supplied target, item, mode or amount drops the single-step choice.
 * Nothing is added to the spoken reply. The published dialogue.action carries
 * result.inspect_surroundings true. The game looks around and posts one action_result observation
 * bound to that message. That comment is the grounded line and offers this action again to nobody.
 * A second report of the same message is refused. An action receipt is not
 * required before that observation and does not start it.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\PromptManager\PromptWording;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use DateTimeImmutable;

final class InspectSurroundingsAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'inspect_surroundings';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'inspect_surroundings';

    /** The dialogue.action field. Boolean true tells the game to look around, with no target. */
    public const RESULT_FIELD = 'inspect_surroundings';

    /**
     * The follow-up instruction pinned from the donor action seed.
     * The game report is the action_observation section under it.
     */
    public const FOLLOW_UP = 'Reply with one short in-character observation about the surroundings using the tool result below.';

    // The fixed rules after the editable FOLLOW_UP wording. The NPC already answered the player's line before it
    // looked around, and that answer is the last line in the history, so the report must add to it, not say it again.
    public const FOLLOW_UP_RULES = 'Your last line, already in the history, answered the player before you looked around. '
        . 'Do not repeat or rephrase it: build on it with what the result shows that you have not said yet. '
        . 'Do not ask follow-up questions.';

    /** Returns the editable reply wording followed by the fixed rule. */
    public static function followUp(): string
    {
        return PromptWording::owned('inspect_surroundings_reply') . ' ' . self::FOLLOW_UP_RULES;
    }

    /** Shown in the prompt's action list only while this line offered the action. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Look around and assess the people, creatures and possible threats nearby.',
            'description' => 'Look around from where you stand and assess who or what is nearby, including people, creatures, and possible threats. '
                . 'Name nobody and nothing. The game looks and reports what is there. '
                . 'Use when the player asks you to look around, or you want to see who is nearby.',
        ],
    ];

    /**
     * Returns the action for the prompt.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function actions(): array
    {
        return self::ACTIONS;
    }

    /**
     * Binds the original direct player line the same way a dialogue.action does.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Builds the dialogue.action field. It carries no target and no model-supplied value.
     *
     * @return array{inspect_surroundings: true}
     */
    public static function result(): array
    {
        return [self::RESULT_FIELD => true];
    }

    /**
     * Checks one stored dialogue.action against the observation that claims to answer it.
     *
     * Null when a check fails, including a report already stored for this message.
     * The caller uses null only after it has seen result.action inspect_surroundings.
     *
     * @param array<string, mixed> $payload The queued message payload.
     * @param array<string, mixed>|null $requestPayload The request stored with that message.
     * @param array<string, mixed> $input The observation request.
     * @return array{surroundings: true, chain_id: string, character_id: int}|null
     */
    public static function accept(
        string $messageType,
        array $payload,
        ?array $requestPayload,
        MessageStatus $status,
        ?DateTimeImmutable $completedAt,
        array $input,
        DateTimeImmutable $now,
        bool $alreadyReported
    ): ?array {
        $accepted = BoundObservation::accept(
            self::ACTION,
            self::RESULT_FIELD,
            'surroundings',
            $messageType,
            $payload,
            $requestPayload,
            $status,
            $completedAt,
            $input,
            $now,
            $alreadyReported
        );

        return is_array($accepted) ? [
            'surroundings' => true,
            'chain_id' => $accepted['chain_id'],
            'character_id' => $accepted['character_id'],
        ] : null;
    }

    /**
     * Loads the dialogue.action the observation names.
     *
     * Null when the message is not an inspect_surroundings action. False when it is that action
     * but the session, owner, playthrough, chain, lifetime or single-report check fails.
     *
     * @param array<string, mixed> $input
     * @return array{surroundings: true, chain_id: string, character_id: int}|false|null
     */
    public static function boundAction(array $input, DateTimeImmutable $now): array|false|null
    {
        $messageId = $input[InspectAction::MESSAGE_FIELD] ?? null;
        if (!is_int($messageId) || $messageId < 1) {
            return null;
        }
        $message = QueuedMessage::findById($messageId);
        $payload = $message?->getPayload();
        $result = is_array($payload) && is_array($payload['result'] ?? null) ? $payload['result'] : null;
        if ($message === null || !is_array($payload) || !is_array($result) || ($result['action'] ?? null) !== self::ACTION) {
            return null;
        }
        $chainId = is_string($payload['chain_id'] ?? null) ? $payload['chain_id'] : '';
        $accepted = self::accept(
            $message->getMessageType(),
            $payload,
            $message->getRequestPayload(),
            $message->getStatus(),
            $message->getCompletedAt(),
            $input,
            $now,
            BoundObservation::alreadyReported($messageId, $chainId)
        );

        return $accepted ?? false;
    }

    /**
     * Tells whether this chain already stored an action_result for the same dialogue.action message.
     *
     * The observation keeps action_message_id on its stored request. Targeted inspect removes that
     * field before it is stored, so this lookup does not apply to it.
     */
    public static function alreadyReported(int $messageId, string $chainId): bool
    {
        return BoundObservation::alreadyReported($messageId, $chainId);
    }
}
