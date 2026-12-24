<?php

/**
 * Decides one combat action from the player's line before the NPC replies.
 *
 * While the player or the answering NPC is fighting, attack, surrender, consume, equip_gear and cast_known_spell are
 * asked of the Decisions model first, straight from the player's line, so the action can start at once. The NPC's
 * reply is then written to match the decision. The game opts in per line with the integer combat_decide_first 1.
 *
 * The question gives the model the fight as finished labels (health words, who the NPC fights, enemies by distance
 * band), one line per option with a few example phrasings, and a "none" that names when nothing should happen.
 * Options that make no sense in a fight are never offered: attacking the player or anyone not hostile, a helpful
 * spell on an enemy, a harmful spell on anyone else, and food or drink. Wording and floor were chosen on labelled
 * combat lines, scored on lines kept back from tuning.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\CharacterManager\ConditionObservation;
use Chim\Managers\ContextManager\SceneObservation;
use Chim\Managers\ReferenceResolver\RuntimeId;

final class CombatDecision
{
    /** Request flag: integer 1 on the original direct line. Also the health capability the game reads. */
    public const CAPABILITY = 'combat_decide_first';

    /** Decision purpose, logged as decision.dialogue.combat. */
    public const PURPOSE = 'dialogue.combat';

    /** The actions decided before the reply. */
    public const ACTIONS = [
        CombatAction::ATTACK, CombatAction::SURRENDER, ConsumeAction::ACTION, EquipGearAction::ACTION, CastKnownSpellAction::ACTION,
    ];

    /** Actions the game runs without its confirmation dialog when they come from this decision. */
    public const DIRECT_ACTIONS = [CombatAction::ATTACK, CombatAction::SURRENDER];

    /** dialogue.action key telling the game a direct action needs no confirmation. Integer 1 only. */
    public const DIRECT_FIELD = 'combat_direct';

    /** Lowest top probability accepted. Wrong actions here run without asking, so this sits above the default. */
    public const CONFIDENCE_FLOOR = 0.55;

    /** The reply waits for this decision, so it gets a short limit of its own. */
    public const TIMEOUT_MS = 2500;
    public const SHARED_TIMEOUT_MS = 6000;

    public const INSTRUCTION = 'The player spoke `player_line` to `npc.name` during a fight. Choose the one offered action '
        . 'that does what the player tells the NPC to do right now, or none. Use `npc`, `player` and `enemies` only to '
        . 'work out which person, spell or item the player means. Words like close, far or in the back refer to '
        . '`enemies[].distance`. Attack or use a harmful spell only on the person the player names or clearly points to. '
        . 'Healing the player needs a spell that can target the player. Do not choose an action the player only '
        . 'mentions, asks about, tells the NPC not to do, or wants later. An order with if, when, once, after, later or '
        . 'next is not for now: choose none. When two or more enemies could be the one meant by him, her, it or that '
        . 'one, and nothing in the line tells them apart, choose none.';

    public const NONE = 'No action now: the player only encourages, praises or describes the fight, asks a question, '
        . 'tells the NPC not to do something or to wait, plans it for later or only if something happens, gives an order '
        . 'none of these options covers (like running, covering or watching out), or names no clear target.';

    /** Whether the player or the answering NPC is fighting, as the game observed it on this line. */
    public static function inCombat(array $input, ?string $listenerRid): bool
    {
        $state = SceneObservation::speaker($input, $listenerRid)['state'] ?? null;
        $player = $input[SceneObservation::FIELD]['player'] ?? null;

        return (is_array($state) && ($state['in_combat'] ?? null) === true)
            || (is_array($player) && ($player['in_combat'] ?? null) === true);
    }

    /**
     * Runtime IDs of the living actors this line marks hostile to the player, plus the one the NPC is fighting.
     *
     * @return array<string, string> Runtime ID => name.
     */
    public static function enemies(array $input, ?string $listenerRid): array
    {
        $fighting = self::fighting($input, $listenerRid);
        $enemies = [];
        foreach (['present', 'nearby'] as $list) {
            $actors = $input['actors'][$list] ?? null;
            foreach (is_array($actors) ? $actors : [] as $actor) {
                $rid = is_array($actor) ? RuntimeId::tryParse(is_string($actor['rid'] ?? null) ? $actor['rid'] : null) : null;
                $name = is_array($actor) && is_string($actor['name'] ?? null) ? $actor['name'] : '';
                if ($rid === null || $name === '' || $rid->value === RuntimeId::PLAYER || ($actor['dead'] ?? null) === true) {
                    continue;
                }
                if (($actor['hostile'] ?? null) === true || ($fighting !== '' && $name === $fighting)) {
                    $enemies[$rid->value] = $name;
                }
            }
        }

        return $enemies;
    }

    /**
     * The fight as labels for the decision state.
     *
     * @param array<string, string> $enemies Runtime ID => name.
     * @param array<string, float> $distances Runtime ID => distance from the player.
     * @return array<string, mixed>
     */
    public static function state(array $input, ?string $listenerRid, string $npcName, string $playerLine, array $enemies,
        array $distances): array
    {
        $condition = is_array($input['condition_snapshot'] ?? null) ? $input['condition_snapshot'] : [];
        $listener = ConditionObservation::describe($condition['listener'] ?? null);
        $player = ConditionObservation::describe($condition['player'] ?? null);
        $state = SceneObservation::speaker($input, $listenerRid)['state'] ?? null;
        $npc = ['name' => $npcName];
        if (isset($listener['health'])) {
            $npc['health'] = $listener['health'];
        }
        if (isset($listener['magicka'])) {
            $npc['magicka'] = $listener['magicka'];
        }
        $fighting = self::fighting($input, $listenerRid);
        if ($fighting !== '') {
            $npc['fighting'] = $fighting;
        }
        $npc['weapon'] = is_array($state) && ($state['weapon_drawn'] ?? null) === true ? 'drawn' : 'sheathed';
        $playerRow = ['in_combat' => ($input[SceneObservation::FIELD]['player']['in_combat'] ?? null) === true];
        if (isset($player['health'])) {
            $playerRow = ['health' => $player['health']] + $playerRow;
        }
        $enemyRows = [];
        foreach ($enemies as $rid => $name) {
            $enemyRows[] = isset($distances[$rid]) ? ['name' => $name, 'distance' => self::distanceBand($distances[$rid])] : ['name' => $name];
        }

        return [
            'input' => 'a line the player spoke during combat',
            'player_line' => $playerLine,
            'npc' => $npc,
            'player' => $playerRow,
            'enemies' => $enemyRows,
        ];
    }

    /**
     * Whether an answer makes sense in a fight. Called with the answer's facts, before it is shown to the model.
     *
     * @param array<string, string> $enemies Runtime ID => name.
     */
    public static function keeps(string $action, string $target, array $enemies, ?array $consumeForm, ?array $spell): bool
    {
        return match ($action) {
            CombatAction::ATTACK => isset($enemies[$target]),
            ConsumeAction::ACTION => ($consumeForm['consume_kind'] ?? null) === 'potion',
            CastKnownSpellAction::ACTION => is_array($spell) && (($spell['hostile'] ?? null) === true
                ? isset($enemies[$target])
                : !isset($enemies[$target])),
            default => in_array($action, self::ACTIONS, true),
        };
    }

    /**
     * One option line: the action with its facts, then a few phrasings it fits.
     *
     * @param array<string, string> $enemies Runtime ID => name.
     * @param array<string, float> $distances Runtime ID => distance from the player.
     */
    public static function line(string $action, string $target, string $targetName, string $itemName, ?array $spell,
        array $enemies, array $distances): string
    {
        return self::label($action, $target, $targetName, $itemName, $spell, $enemies, $distances) . ' Fits: '
            . implode(', ', array_map(static fn (string $phrase): string => '"' . $phrase . '"', self::phrases($action, $spell)))
            . '.';
    }

    /**
     * The decided action in words, for the option line and for the reply instruction.
     *
     * @param array<string, string> $enemies Runtime ID => name.
     * @param array<string, float> $distances Runtime ID => distance from the player.
     */
    public static function label(string $action, string $target, string $targetName, string $itemName, ?array $spell,
        array $enemies, array $distances): string
    {
        if ($action === CombatAction::ATTACK) {
            return isset($distances[$target])
                ? "Attack {$targetName} (enemy, " . self::distanceBand($distances[$target]) . ').'
                : "Attack {$targetName} (enemy).";
        }
        if ($action === CombatAction::SURRENDER) {
            return 'Surrender: stop fighting now, lower your weapon and yield to the enemy.';
        }
        if ($action === ConsumeAction::ACTION) {
            return "Drink {$itemName} (potion).";
        }
        if ($action === EquipGearAction::ACTION) {
            return "Equip {$itemName}.";
        }
        $effect = ($spell['hostile'] ?? null) === true ? 'harmful' : 'helpful';
        $on = match (true) {
            $target === '' || $target === 'self' => 'yourself',
            $target === RuntimeId::PLAYER => 'the player',
            isset($enemies[$target]) => $targetName,
            default => $targetName . ' (ally)',
        };

        return "Cast {$itemName} ({$effect} spell) on {$on}.";
    }

    /** close, near or far, from a distance in game units. */
    private static function distanceBand(float $units): string
    {
        return match (true) {
            $units < 300.0 => 'close',
            $units < 700.0 => 'near',
            default => 'far',
        };
    }

    /** The name of the actor the answering NPC is fighting, or ''. */
    private static function fighting(array $input, ?string $listenerRid): string
    {
        $state = SceneObservation::speaker($input, $listenerRid)['state'] ?? null;

        return is_array($state) && is_string($state['combat_target'] ?? null) ? $state['combat_target'] : '';
    }

    /**
     * Typical phrasings for one kind of option. They teach the model the kind, not a case.
     *
     * @return list<string>
     */
    private static function phrases(string $action, ?array $spell): array
    {
        return match (true) {
            $action === CombatAction::ATTACK => ['kill that one', 'go after him', 'take him down'],
            $action === CombatAction::SURRENDER => ['lay down your arms', 'yield', 'stop fighting'],
            $action === ConsumeAction::ACTION => ['drink a potion', 'use one of your potions', 'quick, drink'],
            $action === EquipGearAction::ACTION => ['use that', 'switch to it', 'ready it'],
            ($spell['hostile'] ?? null) === true => ['blast him', 'hit that one with magic', 'use your spell on him'],
            default => ['heal', 'help with magic', 'cast it'],
        };
    }
}
