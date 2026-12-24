<?php

/**
 * Checks one delivered Director scene line and builds the action messages it may publish.
 *
 * The game posts this after the line was spoken. A skipped or interrupted line
 * is not a completion: that stop uses the existing dialogue cancel route, which
 * retires the plan. A repeat of a line already prepared returns the stored
 * message ids and does not claim a hold or enqueue again. Only an argument-free
 * action already frozen for that actor, and still allowed, becomes a
 * dialogue.action. follow_actor and inspect publish only when their stored
 * fields still match the frozen targets. rent_room publishes only when its
 * stored room_offer still matches the fee frozen for that actor. A command
 * string is never a payload.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use InvalidArgumentException;

final class DirectorSceneLine
{
    public const TYPE = 'dialogue.director.scene.line';
    public const ROUTE = 'dialogue/director-scene/line';
    public const MAX_BODY_BYTES = 2048;

    /** Names that would carry a raw command. They are never published. */
    private const COMMANDS = [
        'command', 'rolecommand', 'approvedcommand', 'directorconfirm', 'console', 'papyrus', 'script',
    ];

    /**
     * Capture possible bystanders around the first cast member on the same game socket as the scene.
     * The game query includes a whole interior cell, so apply the hearing ceiling indoors too.
     *
     * @return array<string, int> Runtime references bound to their registered characters.
     */
    public static function nearbyActors(GameRpcClient $game, string $witness, string $anchor): array {
        $radius = 1024;
        $sample = $game->call('bgl.nearby.get', ['actor' => ['rid' => $anchor], 'radius' => $radius, 'limit' => 40], 500);
        if (($sample['actor']['rid'] ?? null) !== $anchor || !is_array($sample['nearby'] ?? null)
            || !array_is_list($sample['nearby']) || count($sample['nearby']) > 40) {
            return [];
        }
        // A reconnect during the read invalidates the entire sample.
        $socket = $game->exchange('game.socket.current', [], 150, $witness);
        if (($socket['result']['current'] ?? null) !== true) {
            return [];
        }
        $nearby = [];
        $resolver = RuntimeReferenceResolver::createDefault();
        foreach ($sample['nearby'] as $row) {
            $rid = RuntimeId::tryParse($row['rid'] ?? null);
            $distance = $row['distance'] ?? null;
            if ($rid === null || $rid->isPlayer() || !is_int($distance) || $distance < 0 || $distance > $radius) {
                continue;
            }
            $actor = $resolver->resolve(ActorReferenceResolver::REFERENCE_TYPE, $rid->value);
            if ($actor->isResolved() && is_int($actor->stableId)) {
                $nearby[$rid->value] = $actor->stableId;
            }
        }

        return $nearby;
    }

    /**
     * Checks the posted object. The plan id is the scene chain.
     *
     * @param array<string, mixed> $wire
     * @return array{
     *     playthrough_id: string,
     *     session_id: string,
     *     chain_id: string,
     *     plan_id: string,
     *     line_index: int,
     *     plan_message_id: int,
     *     speaker_rid: string,
     *     speaker_character_id: int
     * }
     */
    public static function parse(array $wire): array
    {
        if (array_is_list($wire) || ($wire['type'] ?? null) !== self::TYPE) {
            throw new InvalidArgumentException('Expected a completed Director scene line.');
        }
        $allowed = [
            'type', 'playthrough_id', 'session_id', 'chain_id', 'plan_id', 'line_index',
            'plan_message_id', 'speaker_rid', 'speaker_character_id', 'conversation_id', 'hearers',
        ];
        foreach (array_keys($wire) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new InvalidArgumentException('The Director scene line has a field it cannot carry.');
            }
        }
        $playthrough = self::uuid($wire['playthrough_id'] ?? null, 'playthrough_id');
        $session = self::uuid($wire['session_id'] ?? null, 'session_id');
        $chain = self::uuid($wire['chain_id'] ?? null, 'chain_id');
        $plan = self::uuid($wire['plan_id'] ?? null, 'plan_id');
        if ($chain !== $plan) {
            throw new InvalidArgumentException('The plan id is the scene chain.');
        }
        $line = $wire['line_index'] ?? null;
        $message = $wire['plan_message_id'] ?? null;
        $character = $wire['speaker_character_id'] ?? null;
        if (!is_int($line) || $line < 1 || $line > DirectorSceneScript::MAX_LINES
            || !is_int($message) || $message < 1
            || !is_int($character) || $character < 1 || $character > 2147483647) {
            throw new InvalidArgumentException('The Director scene line needs its index, plan message, and speaker.');
        }
        $rid = RuntimeId::tryParse($wire['speaker_rid'] ?? null);
        if ($rid === null || $rid->isPlayer() || $rid->value === '00000000') {
            throw new InvalidArgumentException('The Director scene line needs its speaker.');
        }

        $scope = isset($wire['conversation_id']) ? ['conversation_id' => self::uuid($wire['conversation_id'], 'conversation_id')] : [];

        if (array_key_exists('hearers', $wire)) {
            if (!$scope || !is_array($wire['hearers']) || !array_is_list($wire['hearers']) || count($wire['hearers']) > 48) {
                throw new InvalidArgumentException('Expected a bounded list of nearby actors.');
            }
            $scope['hearers'] = [];
            foreach ($wire['hearers'] as $value) {
                $actor = RuntimeId::tryParse($value);
                if ($actor === null || $actor->isPlayer() || $actor->value === '00000000') {
                    throw new InvalidArgumentException('Invalid nearby actor.');
                }
                $scope['hearers'][] = ['rid' => $actor->value];
            }
        }

        return $scope + [
            'playthrough_id' => $playthrough,
            'session_id' => $session,
            'chain_id' => $chain,
            'plan_id' => $plan,
            'line_index' => $line,
            'plan_message_id' => $message,
            'speaker_rid' => $rid->value,
            'speaker_character_id' => $character,
        ];
    }

    /**
     * Decides the line against the stored plan. A repeat does not ask whether an action is still live.
     *
     * $stillLive is the scoped recheck. It is called only for an action the frozen
     * catalog still names, and only when this line has not been prepared before.
     *
     * @param array<string, mixed> $completion
     * @param array<string, mixed> $document
     * @param callable(string): bool $stillLive
     * @param bool $sleepAllowed The sleep policy read again at dispatch. False publishes no go_to_sleep.
     * @return array<string, mixed>
     */
    public static function preparation(
        array $completion,
        array $document,
        bool $delivered,
        bool $currentLoad,
        int $gamets,
        int $gametm,
        string $requestId,
        bool $waitAllowed,
        callable $stillLive,
        bool $sleepAllowed = false,
    ): array {
        if (!$delivered || !$currentLoad) {
            return ['http' => 409, 'error' => 'The Director scene is not the delivered plan for this load.'];
        }
        if (self::spokenLine($document, $completion) === null) {
            return ['http' => 409, 'error' => 'This Director scene line names a different actor.'];
        }
        $recorded = self::recorded($document, $completion);
        if ($recorded !== null) {
            return $recorded;
        }
        if (!self::sequential($document, $completion['line_index'])) {
            return ['http' => 409, 'error' => 'This Director scene line is out of order.'];
        }
        $eligible = self::eligible($document, $completion['speaker_rid'], $completion['speaker_character_id']);
        $origin = ['chain_id' => $completion['chain_id'], 'owner_rid' => $completion['speaker_rid']];
        $input = [
            'session_id' => $completion['session_id'],
            'gamets' => $gamets,
            'gametm' => $gametm,
        ];
        $actions = [];
        foreach (self::chosen($document, $completion) as $choice) {
            $name = $choice['action'];
            $fields = self::preparedFields($name, $choice['fields'], $document, $completion, $origin);
            if ($fields === null || !in_array($name, $eligible, true)) {
                continue;
            }
            if ($name === CompanionOrders::WAIT_ACTION && !$waitAllowed) {
                continue;
            }
            if ($name === CompanionOrders::SLEEP_ACTION && !$sleepAllowed) {
                continue;
            }
            if (!$stillLive($name)) {
                continue;
            }
            $payload = DialogueActions::payload(
                $input,
                $requestId,
                $origin,
                $completion['speaker_character_id'],
                $name,
                $fields
            );
            if ($name === CompanionOrders::SLEEP_ACTION) {
                // The same receipt gate a direct sleep message uses. An unmarked order is not sent.
                if (!ActionReceipt::covers(['action' => $name, 'fields' => $fields])) {
                    continue;
                }
                $payload = ActionReceipt::mark($payload);
            } elseif ($name !== ToastAction::ACTION && ActionReceipt::covers(['action' => $name, 'fields' => $fields])) {
                // A scene toast plays through Toast::runScene in the game, which posts no receipt, so it stays unmarked.
                $payload = ActionReceipt::mark($payload);
            }
            $actions[] = ['action' => $name, 'payload' => $payload];
        }

        return ['http' => 200, 'duplicate' => false, 'actions' => $actions];
    }

    /**
     * True when the delivered plan and the stored plan name the same spoken line.
     *
     * Follow and Inspect must publish the same target_rid the stored fields
     * name. A sealed room quote must publish the same cost_gold as room_offer.
     * Any other stored field fails the line.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $delivered
     * @param array<string, mixed> $completion
     */
    public static function matchesDelivered(array $stored, array $delivered, array $completion): bool
    {
        $index = $completion['line_index'] - 1;
        $left = $stored['lines'][$index] ?? null;
        $right = $delivered['lines'][$index] ?? null;
        if (!is_array($left) || !is_array($right)) {
            return false;
        }
        $actionsForLine = static function (array $plan) use ($completion): array {
            $actions = [];
            foreach (DirectorSceneScript::withoutStoredFields($plan)['actions'] as $action) {
                if (is_array($action) && ($action['after_line'] ?? null) === $completion['line_index']) {
                    ksort($action);
                    $actions[] = $action;
                }
            }

            return $actions;
        };

        foreach ($stored['actions'] ?? [] as $action) {
            if (($action['after_line'] ?? null) !== $completion['line_index'] || !isset($action[DirectorSceneScript::STORED_FIELDS])) {
                continue;
            }
            $name = $action['action'] ?? '';
            if ($name === FollowActorAction::ACTION || $name === InspectAction::ACTION) {
                if (!is_string($action['target_rid'] ?? null)
                    || $action['target_rid'] !== ($action[DirectorSceneScript::STORED_FIELDS][$name]['target_rid'] ?? null)) {
                    return false;
                }
                continue;
            }
            if ($name === RentRoomAction::ACTION) {
                $offer = $action[DirectorSceneScript::STORED_FIELDS][RentRoomAction::RESULT_FIELD] ?? null;
                if (!is_array($offer)
                    || ($offer[RentRoomAction::COST_FIELD] ?? null) !== ($action[RentRoomAction::COST_FIELD] ?? null)
                    || ($offer['owner_rid'] ?? null) !== ($action['speaker_rid'] ?? null)
                    || ($offer['character_id'] ?? null) !== ($action['speaker_character_id'] ?? null)
                    || ($offer['chain_id'] ?? null) !== ($stored['chain_id'] ?? null)) {
                    return false;
                }
                continue;
            }

            return false;
        }

        return ($left['line'] ?? null) === $completion['line_index']
            && ($right['line'] ?? null) === $completion['line_index']
            && ($left['speaker_rid'] ?? null) === ($right['speaker_rid'] ?? null)
            && ($left['speaker_character_id'] ?? null) === ($right['speaker_character_id'] ?? null)
            && ($left['text'] ?? null) === ($right['text'] ?? null)
            && ($left['speaker_rid'] ?? null) === $completion['speaker_rid']
            && ($left['speaker_character_id'] ?? null) === $completion['speaker_character_id']
            && $actionsForLine($stored) === $actionsForLine($delivered);
    }

    /**
     * Re-reads the hold that dialogue already uses for this action.
     *
     * An action with no hold stays allowed. This does not record the hold.
     */
    public static function stillAllowed(string $action, string $playthroughId, int $characterId, int $gamets): bool
    {
        return match ($action) {
            ComeCloserAction::ACTION => ComeCloserAction::available($playthroughId, $characterId, $gamets),
            ToastAction::ACTION => ToastAction::available($playthroughId, $characterId, $gamets),
            CompanionOrders::FOLLOW_ACTION, CompanionOrders::WAIT_ACTION => !in_array(
                $action,
                CompanionOrders::withheld($playthroughId, $characterId, $gamets),
                true
            ),
            FollowActorAction::ACTION => FollowActorAction::available($playthroughId, $characterId, $gamets),
            OpenInventoryAction::ACTION, AcceptGiftAction::ACTION => OpenInventoryAction::available($playthroughId, $characterId, $gamets),
            default => true,
        };
    }

    /**
     * Records the hold for an action that has one. An action without a hold is ready.
     *
     * Call this only after the line has been reserved, and only inside the dialogue lock.
     */
    public static function claim(string $action, string $playthroughId, int $characterId, int $gamets): bool
    {
        return match ($action) {
            ComeCloserAction::ACTION => ComeCloserAction::claimIssued($playthroughId, $characterId, $gamets),
            ToastAction::ACTION => ToastAction::claimIssued($playthroughId, $characterId, $gamets),
            CompanionOrders::FOLLOW_ACTION, CompanionOrders::WAIT_ACTION => CompanionOrders::claimIssued(
                $action,
                $playthroughId,
                $characterId,
                $gamets
            ),
            FollowActorAction::ACTION => FollowActorAction::claimIssued($playthroughId, $characterId, $gamets),
            OpenInventoryAction::ACTION, AcceptGiftAction::ACTION => OpenInventoryAction::claimIssued($playthroughId, $characterId, $gamets),
            default => true,
        };
    }

    /**
     * Builds the result fields of one supported action, or null when this scene cannot send it.
     *
     * Parameterized actions, plugin actions, and raw command names stay null.
     * The caller publishes nothing for them.
     *
     * @param array{chain_id: string, owner_rid: string} $origin
     * @return array<string, mixed>|null
     */
    public static function fields(string $action, array $origin, int $characterId): ?array
    {
        if (in_array($action, self::COMMANDS, true) || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $action) !== 1) {
            return null;
        }
        // Sleep maps only when this action is go_to_sleep. Follow, Wait, Release and Sit stay as they were.
        $verb = CompanionOrders::verbFor($action, true, $action === CompanionOrders::SLEEP_ACTION);
        if ($verb !== null) {
            return [CompanionOrders::RESULT_FIELD => CompanionOrders::result($verb, $origin, $characterId)];
        }

        return match ($action) {
            InspectSurroundingsAction::ACTION => InspectSurroundingsAction::result(),
            CheckInventoryAction::ACTION => CheckInventoryAction::result(),
            SheatheWeaponAction::ACTION => SheatheWeaponAction::result(),
            ComeCloserAction::ACTION => ComeCloserAction::result(),
            ToastAction::ACTION => ToastAction::result(),
            OpenInventoryAction::ACTION => OpenInventoryAction::result(),
            AcceptGiftAction::ACTION => AcceptGiftAction::result(),
            TrainingAction::ACTION => TrainingAction::result(),
            default => null,
        };
    }

    /**
     * Returns the stored preparation when this exact line and speaker were already reserved.
     *
     * A different speaker for that index is a conflict. Null means the line is new.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $completion
     * @return array<string, mixed>|null
     */
    private static function recorded(array $document, array $completion): ?array
    {
        $rows = $document['completions'] ?? [];
        if (!is_array($rows)) {
            return ['http' => 409, 'error' => 'This Director scene line is out of order.'];
        }
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['line'] ?? null) !== $completion['line_index']) {
                continue;
            }
            if (($row['speaker_rid'] ?? null) !== $completion['speaker_rid']
                || ($row['speaker_character_id'] ?? null) !== $completion['speaker_character_id']
                || !is_array($row['actions'] ?? null)) {
                return ['http' => 409, 'error' => 'This Director scene line names a different actor.'];
            }
            $actions = [];
            foreach ($row['actions'] as $action) {
                if (!is_array($action) || !is_string($action['action'] ?? null) || !is_int($action['message_id'] ?? null)) {
                    return ['http' => 409, 'error' => 'This Director scene line was already prepared.'];
                }
                $prepared = ['action' => $action['action'], 'message_id' => $action['message_id']];
                if (is_string($action['target_rid'] ?? null)) {
                    $prepared['target_rid'] = $action['target_rid'];
                }
                $actions[] = $prepared;
            }

            return ['http' => 200, 'duplicate' => true, 'actions' => $actions];
        }

        return null;
    }

    /**
     * True when every earlier line of this plan is already reserved, in order.
     *
     * @param array<string, mixed> $document
     */
    private static function sequential(array $document, int $line): bool
    {
        $done = [];
        $rows = $document['completions'] ?? [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (is_array($row) && is_int($row['line'] ?? null)) {
                    $done[$row['line']] = true;
                }
            }
        }
        for ($index = 1; $index < $line; $index++) {
            if (!isset($done[$index])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns the spoken line when the posted speaker is exactly that line of the stored plan.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $completion
     * @return array<string, mixed>|null
     */
    private static function spokenLine(array $document, array $completion): ?array
    {
        $lines = $document['lines'] ?? null;
        if (!is_array($lines) || !array_is_list($lines)) {
            return null;
        }
        $line = $lines[$completion['line_index'] - 1] ?? null;
        if (!is_array($line) || ($line['line'] ?? null) !== $completion['line_index']
            || ($line['speaker_rid'] ?? null) !== $completion['speaker_rid']
            || ($line['speaker_character_id'] ?? null) !== $completion['speaker_character_id']) {
            return null;
        }
        $cast = $document['cast'] ?? null;
        if (!is_array($cast)) {
            return null;
        }
        foreach ($cast as $actor) {
            if (is_array($actor) && ($actor['rid'] ?? null) === $completion['speaker_rid']
                && ($actor['character_id'] ?? null) === $completion['speaker_character_id']) {
                return $line;
            }
        }

        return null;
    }

    /**
     * Returns the action ids frozen for this actor, or none when the snapshot has no such row.
     *
     * @param array<string, mixed> $document
     * @return list<string>
     */
    private static function eligible(array $document, string $rid, int $characterId): array
    {
        $rows = $document['eligible'] ?? null;
        if (!is_array($rows)) {
            return [];
        }
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['rid'] ?? null) !== $rid || ($row['character_id'] ?? null) !== $characterId) {
                continue;
            }
            $names = [];
            foreach ($row['actions'] ?? [] as $name) {
                if (is_string($name)) {
                    $names[] = $name;
                }
            }

            return $names;
        }

        return [];
    }

    /**
     * Returns the actions the plan attached to this speaker's line, in plan order.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $completion
     * @return list<array{action: string, fields: array<string, mixed>|null}>
     */
    private static function chosen(array $document, array $completion): array
    {
        $rows = $document['actions'] ?? null;
        if (!is_array($rows)) {
            return [];
        }
        $names = [];
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['after_line'] ?? null) !== $completion['line_index']
                || ($row['speaker_rid'] ?? null) !== $completion['speaker_rid']
                || ($row['speaker_character_id'] ?? null) !== $completion['speaker_character_id']
                || !is_string($row['action'] ?? null)) {
                continue;
            }
            $names[] = [
                'action' => $row['action'],
                'fields' => is_array($row[DirectorSceneScript::STORED_FIELDS] ?? null)
                    ? $row[DirectorSceneScript::STORED_FIELDS]
                    : null,
            ];
        }

        return $names;
    }

    /**
     * Returns the dialogue.action fields for one stored choice, or null when it cannot be sent.
     *
     * Argument-free actions use the existing result object. A targeted action is
     * sent only when its stored fields still match ActionResolver::fieldsFor()
     * against this actor's frozen targets.
     *
     * @param array<string, mixed>|null $stored
     * @param array<string, mixed> $document
     * @param array<string, mixed> $completion
     * @param array{chain_id: string, owner_rid: string} $origin
     * @return array<string, mixed>|null
     */
    private static function preparedFields(string $action, ?array $stored, array $document, array $completion, array $origin): ?array
    {
        if ($action === RentRoomAction::ACTION) {
            $offer = is_array($stored) ? ($stored[RentRoomAction::RESULT_FIELD] ?? null) : null;
            $fee = self::rentFee($document, $completion['speaker_rid'], $completion['speaker_character_id']);
            if (!is_int($fee) || !is_array($stored) || count($stored) !== 1) {
                return null;
            }
            $expected = RentRoomAction::sealed($origin, $completion['speaker_character_id'], $fee);
            if ($expected === null || !is_array($offer)) {
                return null;
            }
            // JSONB can reorder object keys. Keep the fee and identity checks strict.
            $canonical = $expected;
            ksort($canonical);
            ksort($offer);

            return $offer === $canonical ? [RentRoomAction::RESULT_FIELD => $expected] : null;
        }
        if ($action === FollowActorAction::ACTION || $action === InspectAction::ACTION) {
            if ($stored === null) {
                return null;
            }
            $target = $action === FollowActorAction::ACTION
                ? ($stored[FollowActorAction::RESULT_FIELD]['target_rid'] ?? null)
                : ($stored[InspectAction::RESULT_FIELD]['target_rid'] ?? null);
            if (!is_string($target)) {
                return null;
            }
            $candidates = self::candidates($document, $completion['speaker_rid'], $completion['speaker_character_id'], $action);
            $fields = DirectorSceneScript::boundFields($action, ['target' => $target], $candidates);

            return $fields == $stored ? $fields : null;
        }
        if ($stored !== null) {
            return null;
        }

        return self::fields($action, $origin, $completion['speaker_character_id']);
    }

    /**
     * Returns the targets frozen for this actor and action.
     *
     * @param array<string, mixed> $document
     * @return list<array<string, mixed>>
     */
    private static function candidates(array $document, string $rid, int $characterId, string $action): array
    {
        $rows = $document['eligible'] ?? null;
        if (!is_array($rows)) {
            return [];
        }
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['rid'] ?? null) !== $rid || ($row['character_id'] ?? null) !== $characterId) {
                continue;
            }
            $candidates = $row['candidates'][$action] ?? null;

            return is_array($candidates) && array_is_list($candidates) ? $candidates : [];
        }

        return [];
    }

    /**
     * Returns the room fee frozen for this actor, or null when this scene did not seal one.
     *
     * @param array<string, mixed> $document
     */
    private static function rentFee(array $document, string $rid, int $characterId): ?int
    {
        $rows = $document['eligible'] ?? null;
        if (!is_array($rows)) {
            return null;
        }
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['rid'] ?? null) !== $rid || ($row['character_id'] ?? null) !== $characterId) {
                continue;
            }
            $fee = $row['rent_fee'] ?? null;

            return is_int($fee) && $fee >= 1 && $fee <= ConfirmedTrading::MAX_PRICE ? $fee : null;
        }

        return null;
    }

    /**
     * Returns a canonical UUID, or refuses the field.
     */
    private static function uuid(mixed $value, string $field): string
    {
        $uuid = is_string($value) ? strtolower(trim($value)) : '';
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $uuid) !== 1) {
            throw new InvalidArgumentException("The {$field} field must be a UUID.");
        }

        return $uuid;
    }
}
