<?php

/**
 * Follow-up turn after an action: once the game reports a built-in action applied, the NPC that did it gets one more
 * dialogue turn of its own, with its actions offered, so it can go on from the result (take the item the player
 * holds, then eat or equip it).
 *
 * Each built-in that reports a receipt declares two metadata fields, edited in Configuration > Actions:
 * - follow_up (boolean, off by default): grant the turn after an applied receipt;
 * - follow_up_instruction (text, empty = the standard wording): the direction the NPC gets for that turn.
 *   Tokens: {{npc}}, {{player}}, {{action}} (the action's label, its item and the game's reason), {{item}} (the item
 *   the reply line noted with the action, such as the held item taken, or '') and {{result}} (the game's reason, such as
 *   item_transferred).
 *
 * The turn is a full core turn (GameBridge::startTurn, plugin id GameBridge::CORE_PLUGIN_ID, source follow_up,
 * no Rechat), so the game runs it as the ordinary player-turn pipeline: it waits for the floor, reads the NPC's
 * inventory again and sends every action offer it would send on a typed line. Only an action published for an
 * original direct player line (standard or voice) grants it, and a receipt of an action chosen on a follow-up turn
 * grants nothing, so the depth stays at one turn per player line.
 *
 * The actions with a follow-up of their own (inspect, surroundings, inventory, Soul Gaze, bounties), the terminal
 * ones (end conversation, arrest) and the fights and narrator actions do not declare the fields.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Lib\Logger;
use Chim\Lib\SoftFailure;
use Chim\Managers\PluginManager\GameBridge;

final class ActionFollowUp
{
    /** The switch field. */
    public const FIELD = 'follow_up';

    /** The direction field; empty uses DEFAULT_INSTRUCTION. */
    public const INSTRUCTION_FIELD = 'follow_up_instruction';

    /** Longest stored direction, in characters. */
    public const INSTRUCTION_MAX = 1000;

    /** The turn source the plugin turn rows carry (TurnCompletedEvent::SOURCES). */
    public const SOURCE = 'follow_up';

    /** Longest line of the turn, in words; a full turn uses the ordinary reply length, this only bounds the row. */
    private const MAX_WORDS = 60;

    /** The direction used when follow_up_instruction is empty. */
    public const DEFAULT_INSTRUCTION = 'You have just done this: {{action}}. Go on from it now, in one short line, without waiting for '
        . '{{player}}. If it fits the moment, you may do one more action now, for example use, eat, drink, equip or hand over '
        . 'what you just got; otherwise only talk.';

    /**
     * Added to every follow-up turn's direction, after the editable text: chat models otherwise speak of the result in
     * the past ("Good meat") and leave the action empty, as if the game had already done it.
     */
    public const ACTION_RULE = 'The action field is what your body does together with this line. If the line is about using, '
        . 'eating, drinking, equipping or handing over what you just got, even in the immediate past ("Good meat.", "There, it fits."), '
        . 'name that action: saying it does not do it. Do not repeat the action you just finished. Leave action empty only when you '
        . 'only talk.';

    /** Built-ins that never declare the fields: own follow-up, terminal, fights and narrator actions. */
    private const EXCLUDED = [
        InspectAction::ACTION,
        InspectSurroundingsAction::ACTION,
        CheckInventoryAction::ACTION,
        UseSoulGazeAction::ACTION,
        AddBountyAction::ACTION,
        PayBountyAction::ACTION,
        ArrestPlayerAction::ACTION,
        EndConversationAction::ACTION,
        CombatAction::ATTACK,
        CombatAction::BRAWL,
        VampireFeedAction::ACTION,
    ];

    /**
     * Tells whether a built-in declares the follow-up fields: it reports a receipt and is not excluded.
     */
    public static function supports(string $id): bool
    {
        return !in_array($id, self::EXCLUDED, true)
            && !in_array($id, NarratorActions::ACTIONS, true)
            && in_array($id, ActionDefinitions::receiptActions(), true);
    }

    /**
     * Returns the metadata fields a supported built-in declares, or [] for every other action.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function fields(string $id): array
    {
        if (!self::supports($id)) {
            return [];
        }

        return [
            self::FIELD => ['type' => 'boolean', 'default' => false],
            self::INSTRUCTION_FIELD => [
                'type' => 'string',
                'default' => '',
                'optional' => true,
                'min_length' => 0,
                'max_length' => self::INSTRUCTION_MAX,
            ],
        ];
    }

    /**
     * Tells whether this stored receipt grants the follow-up turn, from the locked dialogue.action message's request.
     *
     * @param array{action: string, outcome: string, owner_rid: string, character_id: ?int} $receipt
     * @param array<string, mixed>|null $request The request payload stored with the dialogue.action message.
     */
    public static function grants(array $receipt, ?array $request): bool
    {
        if ($receipt['outcome'] !== 'applied' || !is_int($receipt['character_id']) || !self::supports($receipt['action'])
            || !is_array($request)) {
            return false;
        }
        // Only the NPC's answer to the player's own typed or spoken line; an action_result, Rechat or Director line is not.
        if (!in_array($request['dialogue']['input_mode'] ?? null, ['standard', 'voice'], true)) {
            return false;
        }
        // A follow-up turn is a core plugin turn: an action it chose does not start another one.
        if (is_array($request['plugin_turn'] ?? null) && ($request['plugin_turn']['plugin_id'] ?? null) === GameBridge::CORE_PLUGIN_ID) {
            return false;
        }
        $origin = DialogueActions::origin($request);
        if (!is_array($origin) || ($origin['owner_rid'] ?? null) !== $receipt['owner_rid']) {
            return false;
        }

        return self::enabled($receipt['action']);
    }

    /**
     * Tells whether the user switched the follow-up on for this built-in (and the action itself is not switched off).
     */
    public static function enabled(string $id): bool
    {
        $effective = ActionMetadata::effective(ActionMetadata::OWNER, $id);

        return $effective !== null && $effective['blocked'] !== true && ($effective['values'][self::FIELD] ?? false) === true;
    }

    /**
     * Tells whether a plugin turn GameBridge::takeTurn() handed out is a follow-up turn this class started.
     *
     * @param array<string, mixed>|null $pluginTurn
     */
    public static function isTurn(?array $pluginTurn): bool
    {
        return is_array($pluginTurn) && ($pluginTurn['plugin_id'] ?? null) === GameBridge::CORE_PLUGIN_ID
            && ($pluginTurn['source'] ?? null) === self::SOURCE;
    }

    /**
     * Returns the direction for the turn, with its tokens filled.
     */
    public static function instruction(string $id, ?string $reason, string $npcName, string $playerName, string $item = ''): string
    {
        $item = trim($item);
        $effective = ActionMetadata::effective(ActionMetadata::OWNER, $id);
        $template = is_string($effective['values'][self::INSTRUCTION_FIELD] ?? null) ? trim($effective['values'][self::INSTRUCTION_FIELD]) : '';
        if ($template === '') {
            $template = self::DEFAULT_INSTRUCTION;
        }
        $label = is_string($effective['values']['label'] ?? null) && $effective['values']['label'] !== ''
            ? $effective['values']['label'] : ActionMetadata::defaultLabel($id);
        $result = $reason === null ? '' : str_replace('_', ' ', $reason);
        $action = $item === '' ? $label : $label . ': ' . $item;

        return strtr($template, [
            '{{npc}}' => $npcName === '' ? 'you' : $npcName,
            '{{player}}' => $playerName === '' ? 'the player' : $playerName,
            '{{action}}' => $result === '' ? $action : $action . ' (' . $result . ')',
            '{{item}}' => $item,
            '{{result}}' => $result,
        ]);
    }

    /**
     * Starts the follow-up turn for a recorded, granted receipt. A failure is logged and changes nothing else.
     *
     * @param array{action: string, reason: ?string, character_id: ?int, action_message_id: int, origin_request_id: string} $receipt
     * @param array<string, mixed>|null $request The request payload stored with the dialogue.action message.
     * @param \Closure(string, int, string, ?string, int, string, bool, bool): string|null $startTurn Takes
     *     GameBridge::startTurn's arguments in order; null uses a new GameBridge.
     * @param \Closure(string, int): string|null $itemOf The item noted with (origin request, action message) on its reply
     *     line; null reads ContextEvent::replyActionItem().
     */
    public static function start(array $receipt, ?array $request, ?\Closure $startTurn = null, ?\Closure $itemOf = null): ?string
    {
        if (!is_int($receipt['character_id'])) {
            return null;
        }
        $npcName = is_string($request['routing']['listener_name'] ?? null) ? $request['routing']['listener_name'] : '';
        $playerName = is_string($request['dialogue']['speaker_name'] ?? null) ? $request['dialogue']['speaker_name'] : '';
        $item = '';
        try {
            $item = ($itemOf ?? ContextEvent::replyActionItem(...))((string) ($receipt['origin_request_id'] ?? ''), $receipt['action_message_id']);
        } catch (\Throwable $exception) {
            SoftFailure::log('ActionFollowUp', "Reading the item of {$receipt['action']}", $exception);
        }
        try {
            $startTurn ??= static fn (string $pluginId, int $speaker, string $instruction, ?string $asPlayer, int $maxWords,
                string $source, bool $full, bool $rechat): string => (new GameBridge())->startTurn(
                    $pluginId, $speaker, $instruction, $asPlayer, $maxWords, $source, $full, $rechat
                );
            $turnId = $startTurn(
                GameBridge::CORE_PLUGIN_ID,
                $receipt['character_id'],
                self::instruction($receipt['action'], $receipt['reason'], $npcName, $playerName, $item),
                null,
                self::MAX_WORDS,
                self::SOURCE,
                true,
                false,
            );
            Logger::log(Logger::INFO, 'ActionFollowUp', "Follow-up turn {$turnId} started after {$receipt['action']} "
                . "(message {$receipt['action_message_id']}) for character {$receipt['character_id']}.");

            return $turnId;
        } catch (\Throwable $exception) {
            SoftFailure::log('ActionFollowUp', "Starting the follow-up turn after {$receipt['action']}", $exception);

            return null;
        }
    }
}
