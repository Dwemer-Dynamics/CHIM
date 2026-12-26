<?php

/**
 * Combat dialogue actions: attack, brawl and surrender.
 *
 * The donor plugin had Attack, Brawl and Surrender. Its Surrender zeroed Aggression and Confidence
 * for good, so these are rebuilt rather than ported. Each one is a separate game offer on the original
 * direct player line, beside integer dialogue_actions: 1 and action_receipts: 1:
 *
 * - attack: 1 with combat_targets, a frozen list of exact {rid, name, player, distance} rows within
 *   1024 units of the answering NPC (the player and nearby actors the game allows), plus actors hostile to the
 *   NPC or the player up to 4096 units. The model names one.
 * - brawl: 1. A non-lethal fist fight with the player. It takes no argument.
 * - surrender: 1. The NPC yields to the player and stops fighting. It takes no argument.
 *
 * All three are off by default. Each has its own enabled switch in action metadata. They are offered only
 * on resolver lines: the reply names an intent and ActionResolver picks one closed option built from the
 * frozen offer. The published dialogue.action carries result.<action> as exactly {target_rid}. Brawl and
 * surrender always name the player (00000014). The game asks the player to confirm every one of them
 * before anything happens, and reports a receipt, except an attack or surrender decided in a fight before
 * the reply (CombatDecision), which runs at once. Cancelling the confirmation hard-cancels the action and
 * creates no reply. This server never starts a fight or changes an actor value itself.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Lib\Logger;
use Chim\Lib\PlayerName;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Throwable;

final class CombatAction
{
    public const ATTACK = 'attack';

    public const BRAWL = 'brawl';

    public const SURRENDER = 'surrender';

    /** Every combat action, in prompt order. Each name is also its request flag and its result field. */
    public const ACTIONS = [self::ATTACK, self::BRAWL, self::SURRENDER];

    /** Health capability. The game sends the three flags and the target list only when it is JSON true. */
    public const HEALTH_CAPABILITY = 'combat_actions';

    /** Frozen attack targets, held outside the request body before plugins run. */
    public const TARGETS = 'combat_targets';

    /** Single-step reply field for the attack target. The resolver fills it from target. */
    public const TARGET_FIELD = 'action_target';

    /** Private key on the resolver's copy of the attack row. It is never part of a prompt. */
    public const OFFER_KEY = 'combat_offer_targets';

    /** Most rows one line may freeze. A longer list offers no attack. */
    public const MAX_TARGETS = FollowActorAction::MAX_TARGETS;

    /** Radius, in game units, for the player and for actors that are not hostile, measured from the answering NPC. */
    public const CANDIDATE_RANGE = FollowActorAction::CANDIDATE_RANGE;

    /**
     * Farthest row the game may send. Beyond CANDIDATE_RANGE the game lists only actors hostile to the NPC or to
     * the player, so a wolf a few hundred steps away can still be attacked (log 16677). Shared with CHIM
     * CombatActions::HOSTILE_RANGE.
     */
    public const HOSTILE_RANGE = 4096;

    /** Resolver kind for attack: one frozen actor. */
    public const RESOLUTION_TARGET = 'combat_target';

    /** Resolver kind for brawl and surrender: no model argument; the opponent is the player. */
    public const RESOLUTION_PLAYER = 'combat_player';

    /** Reason codes the game reports on a receipt, shared with CHIM CombatActions and its ActionReceipts allowlist. */
    public const RECEIPT_REASONS = [
        'applied' => ['combat_started', 'brawl_started', 'surrendered'],
        'refused' => ['binding_mismatch', 'actors_unavailable', 'already_in_combat', 'not_in_combat', 'busy'],
        'cancelled' => ['player_declined', 'dismissed', 'superseded', 'player_cancel', 'push_to_talk', 'load'],
        'failed' => ['helper_unavailable', 'confirmation_unavailable'],
        'expired' => ['expired'],
        'unknown' => ['not_observed', 'actor_lost'],
    ];

    private const ROWS = [
        self::ATTACK => [
            'name' => self::ATTACK,
            'summary' => 'Attack one person who is here, starting a real fight.',
            'description' => 'Draw your weapon and attack one person who is here. This starts a real, possibly lethal fight '
                . 'and may be a crime. Use it only when you truly mean to fight now, such as when you are threatened, '
                . 'provoked beyond words, or defending someone. Name that person with the exact offered name, or player. '
                . 'Never yourself, an item or an amount. The player is asked to confirm before it happens.',
            'arguments' => [
                'target' => 'The exact name of one offered person, or player if offered. Never yourself.',
            ],
            'fields' => [
                'target' => self::TARGET_FIELD,
            ],
        ],
        self::BRAWL => [
            'name' => self::BRAWL,
            'summary' => 'Start a fist fight with the player, not to the death.',
            'description' => 'Start a fist fight with the player. It is a brawl, not a duel to the death: nobody dies, '
                . 'it ends when one of you yields, and it is not a crime. Use it when the player challenges you to a '
                . 'brawl, or when you would settle this with your fists. It takes no target, item or amount. '
                . 'The player is asked to confirm before it starts.',
            'arguments' => [],
        ],
        self::SURRENDER => [
            'name' => self::SURRENDER,
            'summary' => 'Yield to the player and stop fighting.',
            'description' => 'Give up the fight you are in: lower your weapon, stop attacking and yield to the player. '
                . 'Use it only while you are fighting and you mean to give up, such as when you are losing or the player '
                . 'offers mercy. It takes no target, item or amount. The player is asked to confirm it.',
            'arguments' => [],
        ],
    ];

    /**
     * Returns the three prompt rows, in prompt order.
     *
     * @return list<array<string, mixed>>
     */
    public static function actions(): array
    {
        return array_values(self::ROWS);
    }

    /**
     * Returns the one prompt row of $name, as a list. Each combat action is its own registry family.
     *
     * @return list<array<string, mixed>>
     */
    public static function rowsFor(string $name): array
    {
        return isset(self::ROWS[$name]) ? [self::ROWS[$name]] : [];
    }

    /**
     * Whether $name is one of the combat actions.
     */
    public static function isCombat(mixed $name): bool
    {
        return is_string($name) && in_array($name, self::ACTIONS, true);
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
     * Whether the request names any combat key, so the API strips it before plugins run.
     */
    public static function present(object $decoded): bool
    {
        foreach ([...self::ACTIONS, self::TARGETS, CombatDecision::CAPABILITY] as $key) {
            if (property_exists($decoded, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the combat offer this line froze: the actions flagged with integer 1, and the attack targets.
     *
     * Attack is kept only with at least one eligible target. A target row must be exactly
     * {rid, name, player, distance}, the same rows follow_actor reads: never the answering NPC, a player
     * flag that matches 00000014, and a distance from 0 to HOSTILE_RANGE (4096). A repeated runtime id drops every copy.
     * Null when no combat action is flagged.
     *
     * @param array<string, mixed> $input
     * @return array{actions: list<string>, targets: list<array{rid: string, name: string}>}|null
     */
    public static function offer(array $input, string $ownerRid): ?array
    {
        $rows = $input[self::TARGETS] ?? null;
        $targets = is_array($rows) && array_is_list($rows) && count($rows) <= self::MAX_TARGETS
            ? FollowActorAction::candidates([FollowActorAction::TARGETS => $rows], $ownerRid, self::HOSTILE_RANGE)
            : [];
        $actions = [];
        foreach (self::ACTIONS as $name) {
            if (($input[$name] ?? null) !== 1) {
                continue;
            }
            if ($name === self::ATTACK && $targets === []) {
                continue;
            }
            $actions[] = $name;
        }
        if ($actions === []) {
            return null;
        }

        return ['actions' => $actions, 'targets' => in_array(self::ATTACK, $actions, true) ? $targets : []];
    }

    /**
     * Removes every combat key from a decoded or array request.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function strip(array $input): array
    {
        foreach ([...self::ACTIONS, self::TARGETS, CombatDecision::CAPABILITY] as $key) {
            unset($input[$key]);
        }

        return $input;
    }

    /**
     * Reads one action's enabled flag and model text from metadata, or null when it cannot be applied.
     *
     * Each action ships disabled. A stored row the declaration rejects blocks that action.
     *
     * @return array{enabled: bool, summary: string, description: string}|null
     */
    public static function readPolicy(string $name): ?array
    {
        if (!self::isCombat($name)) {
            return null;
        }
        $definition = ActionMetadata::definition(ActionMetadata::OWNER, $name);
        if ($definition === null) {
            return null;
        }
        try {
            $row = ActionMetadataDAO::readOverride(ActionMetadata::OWNER, $name);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'CombatAction', 'Action metadata could not be read (' . $exception::class . ')');

            return null;
        }
        $stored = $row === null ? [] : $row['overrides'];
        if ($row !== null && (!is_array($stored) || ($stored !== [] && array_is_list($stored)))) {
            return null;
        }
        foreach (ActionMetadata::problems($definition, $stored) as $problem) {
            if (in_array($problem['field'] ?? '', ['', 'enabled'], true)) {
                return null;
            }
        }
        $projected = ActionMetadata::project($definition, 0, $stored);
        $enabled = $projected['fields']['enabled']['effective'] ?? null;
        $summary = $projected['fields']['summary']['effective'] ?? null;
        $description = $projected['fields']['description']['effective'] ?? null;
        if (!is_bool($enabled) || !is_string($summary) || $summary === '' || !is_string($description) || $description === '') {
            return null;
        }

        return ['enabled' => $enabled, 'summary' => $summary, 'description' => $description];
    }

    /**
     * Returns the prompt rows for the offered and enabled combat actions.
     *
     * $policies maps an action name to readPolicy()'s answer. A missing, null or disabled policy leaves
     * that action out. The attack row lists the frozen target names.
     *
     * @param array{actions: list<string>, targets: list<array{rid: string, name: string}>}|null $offer
     * @param array<string, array{enabled: bool, summary: string, description: string}|null> $policies
     * @return list<array<string, mixed>>
     */
    public static function offeredRows(?array $offer, array $policies): array
    {
        if ($offer === null) {
            return [];
        }
        $rows = [];
        foreach (self::ACTIONS as $name) {
            $policy = $policies[$name] ?? null;
            if (!in_array($name, $offer['actions'], true) || !is_array($policy) || $policy['enabled'] !== true) {
                continue;
            }
            if ($name === self::ATTACK && $offer['targets'] === []) {
                continue;
            }
            $row = self::ROWS[$name];
            $row['summary'] = $policy['summary'];
            $row['description'] = $policy['description'];
            if ($name === self::ATTACK) {
                $names = self::nameList($offer['targets']);
                $row['description'] = rtrim($row['description']) . ' Accepted people: ' . $names . '.';
                $row['arguments']['target'] = 'One of these exact names: ' . $names . '. Player is accepted when present.';
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Returns the offered action names from offeredRows().
     *
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    public static function names(array $rows): array
    {
        $names = [];
        foreach ($rows as $row) {
            if (is_array($row) && self::isCombat($row['name'] ?? null)) {
                $names[] = $row['name'];
            }
        }

        return $names;
    }

    /**
     * Attaches the frozen targets to the resolver's copy of the attack row.
     *
     * The key is read by ActionResolver only. The prompt rows are not changed.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array{rid: string, name: string}> $targets
     * @return list<array<string, mixed>>
     */
    public static function withResolverTargets(array $rows, array $targets): array
    {
        foreach ($rows as $index => $row) {
            if (is_array($row) && ($row['name'] ?? null) === self::ATTACK) {
                $rows[$index][self::OFFER_KEY] = $targets;
            }
        }

        return $rows;
    }

    /**
     * Returns the frozen targets the resolver's attack row carries.
     *
     * @param array<string, mixed> $row
     * @return list<array{rid: string, name: string}>
     */
    public static function resolverTargets(array $row): array
    {
        $targets = $row[self::OFFER_KEY] ?? null;
        if (!is_array($targets) || !array_is_list($targets)) {
            return [];
        }

        return array_values(array_filter(
            $targets,
            static fn (mixed $target): bool => is_array($target) && is_string($target['rid'] ?? null) && is_string($target['name'] ?? null)
        ));
    }

    /**
     * Resolves one reply for $name against the frozen offer.
     *
     * Attack needs exactly one frozen target and nothing else. Brawl and surrender always name the player:
     * they take no target, but a target that only names the player (see namesPlayer()) is the same answer.
     * Any other target, an item, a mode or a nonzero amount drops every combat action.
     *
     * @param array<string, mixed> $reply
     * @param list<array{rid: string, name: string}> $targets
     * @return array{target_rid: string}|null
     */
    public static function selection(string $name, array $reply, array $targets): ?array
    {
        if (!self::isCombat($name) || self::filled($reply, 'mode') || self::filled($reply, 'item') || self::filled($reply, 'action_item')) {
            return null;
        }
        $amount = $reply['amount'] ?? null;
        if ($amount !== null && $amount !== '' && $amount !== 0 && $amount !== 0.0) {
            return null;
        }
        $replyTarget = self::filled($reply, self::TARGET_FIELD);
        $resolverTarget = self::filled($reply, 'target');
        if ($name !== self::ATTACK) {
            foreach ([self::TARGET_FIELD => $replyTarget, 'target' => $resolverTarget] as $field => $filled) {
                if ($filled && !self::namesPlayer($reply[$field])) {
                    return null;
                }
            }

            return ['target_rid' => RuntimeId::PLAYER];
        }
        if ($replyTarget === $resolverTarget) {
            return null;
        }
        $target = $replyTarget ? $reply[self::TARGET_FIELD] : $reply['target'];
        if (!is_string($target)) {
            return null;
        }
        $actor = FollowActorAction::match($target, $targets);

        return $actor === null ? null : ['target_rid' => $actor['rid']];
    }

    /**
     * Builds the dialogue.action object from a checked selection.
     *
     * @param array{target_rid: string} $selection
     * @return array<string, array{target_rid: string}>
     */
    public static function result(string $name, array $selection): array
    {
        return [$name => ['target_rid' => $selection['target_rid']]];
    }

    /**
     * Whether a dialogue.action's fields are exactly one combat result the receipt route may mark.
     *
     * @param array<string, mixed> $fields
     */
    public static function coversReceipt(array $fields, string $action): bool
    {
        if (!self::isCombat($action) || count($fields) !== 1) {
            return false;
        }
        $result = $fields[$action] ?? null;
        if (!is_array($result) || array_keys($result) !== ['target_rid'] || !is_string($result['target_rid'])
            || preg_match('/\A[0-9A-F]{8}\z/', $result['target_rid']) !== 1 || $result['target_rid'] === '00000000') {
            return false;
        }

        return $action === self::ATTACK || $result['target_rid'] === RuntimeId::PLAYER;
    }

    /**
     * Tells whether a target the model wrote for brawl or surrender is only the player, who is always the opponent.
     *
     * Models often repeat the player's name ("brawl Varek") or write player, you or me. The player's character name
     * comes from PlayerName::configured(); while it is unknown, only the generic words count.
     */
    public static function namesPlayer(mixed $target): bool
    {
        if (!is_string($target)) {
            return false;
        }
        $target = mb_strtolower(trim($target));
        if (in_array($target, ['player', 'the player', 'you', 'me', RuntimeId::PLAYER, strtolower(RuntimeId::PLAYER)], true)) {
            return true;
        }
        $playerName = mb_strtolower(trim(PlayerName::configured()));

        return $playerName !== '' && $target === $playerName;
    }

    /**
     * Tells whether a reply field carries a value this action would have to read. An empty string is unused.
     *
     * @param array<string, mixed> $reply
     */
    private static function filled(array $reply, string $field): bool
    {
        if (!array_key_exists($field, $reply)) {
            return false;
        }
        $value = $reply[$field];
        if (is_string($value)) {
            return trim($value) !== '';
        }

        return $value !== null;
    }

    /**
     * Renders the offered names as one JSON list the model can copy.
     *
     * @param list<array{rid: string, name: string}> $targets
     */
    private static function nameList(array $targets): string
    {
        return json_encode(
            array_map(static fn (array $target): string => $target['name'], $targets),
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE
        );
    }
}
