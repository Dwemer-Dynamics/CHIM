<?php

/**
 * Check inventory: the answering NPC reads its own inventory, then says what the game reported.
 *
 * Donor name CheckInventory. ListInventory is only an alias of that name, not a second action.
 * Offered when the original direct player line sent check_inventory: 1 and the game reads
 * dialogue.action. Two-step mode resolves the name from the reply's intent. Single-step mode writes
 * the name on that reply. A supplied target, item, mode or amount drops the single-step choice.
 * Nothing is added to the spoken reply. The model names no target, item or amount.
 * Native CHIM Commands.cpp CheckInventory (the answering
 * NPC's GetInventory, lines 2484-2514) counts each item and marks a worn one "(currently equipped)".
 * It never reads the optional parameter, so an item name is ignored and this server does not send one.
 * Nothing here transfers, drops, equips or trades an item.
 * The published dialogue.action carries result.check_inventory true. The game posts one action_result
 * observation bound to that message. That comment is the grounded line and offers this action again
 * to nobody. A second report of the same message is refused. An action receipt
 * is not required before that observation and does not start it.
 * A current game may also send dialogue.inventory_observation (CheckInventoryDetail). That object is
 * fenced before request hooks and replaces the text observation once, under FOLLOW_UP, only after
 * this bound check accepts. An older game sends none.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\PromptManager\PromptWording;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use DateTimeImmutable;

final class CheckInventoryAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'check_inventory';

    /** Donor function name. ListInventory in getFunctionNameAliases points here and is not offered. */
    public const DONOR_NAME = 'CheckInventory';

    /** Donor alias of CheckInventory. This server does not publish it as its own action. */
    public const DONOR_ALIAS = 'ListInventory';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'check_inventory';

    /** The dialogue.action field. Boolean true tells the game to read this NPC's inventory, with no target. */
    public const RESULT_FIELD = 'check_inventory';

    /**
     * The follow-up instruction pinned from the donor action seed.
     * The game report is the action_observation section under it.
     */
    public const FOLLOW_UP = 'Reply with one short in-character line about the inventory result below.';

    // The fixed rules after the editable FOLLOW_UP wording.
    private const FOLLOW_UP_RULES = 'Do not ask follow-up questions.';

    /** Returns the editable reply wording followed by the fixed rule. */
    public static function followUp(): string
    {
        return PromptWording::owned('check_inventory_reply') . ' ' . self::FOLLOW_UP_RULES;
    }

    /** Shown in the prompt's action list only while this line offered the action. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Search in your inventory, backpack or pocket and list what you carry.',
            'description' => 'Search your own inventory, backpack, or pocket and list what you are carrying. '
                . 'The game reads that inventory fresh and reports each count, and which items are equipped. '
                . 'Name no item and no one. An optional item name is ignored: the game does not filter by it. '
                . 'Use when the player asks what you are carrying.',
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
     * @return array{check_inventory: true}
     */
    public static function result(): array
    {
        return [self::RESULT_FIELD => true];
    }

    /**
     * Checks one stored dialogue.action against the observation that claims to answer it.
     *
     * Null when a check fails, including a report already stored for this message.
     * The caller uses null only after it has seen result.action check_inventory.
     *
     * @param array<string, mixed> $payload The queued message payload.
     * @param array<string, mixed>|null $requestPayload The request stored with that message.
     * @param array<string, mixed> $input The observation request.
     * @return array{inventory: true, chain_id: string, character_id: int}|null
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
            'inventory',
            $messageType,
            $payload,
            $requestPayload,
            $status,
            $completedAt,
            $input,
            $now,
            $alreadyReported
        );
        $result = is_array($payload['result'] ?? null) ? $payload['result'] : [];
        foreach (['target', 'item', 'amount', 'action_target', 'action_item'] as $field) {
            if (array_key_exists($field, $result)) {
                return null;
            }
        }

        return is_array($accepted) ? [
            'inventory' => true,
            'chain_id' => $accepted['chain_id'],
            'character_id' => $accepted['character_id'],
        ] : null;
    }

    /**
     * Loads the dialogue.action the observation names.
     *
     * Null when the message is not a check_inventory action. False when it is that action
     * but the session, owner, playthrough, chain, lifetime or single-report check fails.
     *
     * @param array<string, mixed> $input
     * @return array{inventory: true, chain_id: string, character_id: int}|false|null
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
}
