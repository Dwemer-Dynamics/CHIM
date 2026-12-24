<?php

/**
 * Code-owned Interact effect registry: every effect name, its bounds, and the evidence a receipt must carry.
 *
 * The bounds are the donor catalog chimInteractCatalog() in HerikaServer
 * lib/item_interaction.php at 015c076e. Every donor name is registered. Each
 * definition says which target kinds it may touch, whether it needs an item or
 * a magic choice, whether it takes a duration, and which evidence kind proves
 * an applied step. The bounds live only here: a plan or run step echoes min,
 * max and whole so the game never keeps its own table.
 *
 * heal, restore_stamina and restore_magicka keep their first-wave definitions:
 * actor_value evidence of an increase no larger than the requested magnitude
 * plus OBSERVED_EPSILON, fractional magnitudes kept. They are the only effects
 * a stored composition may name (composable), so compositions are unchanged.
 * The other effects are offered through the free-text planner only.
 * A plugin-reported result is not an effect and is not registered here.
 */
declare(strict_types=1);

namespace Chim\Managers\InteractManager;

final class InteractEffects
{
    public const DONOR = '015c076e';

    public const VERSION = 1;

    /** Largest accepted witness delta above the requested magnitude. */
    public const OBSERVED_EPSILON = 0.05;

    /** Longest duration in seconds a timed step may ask for. */
    public const MAX_DURATION = 60;

    /** Target kinds a plan or run names. A definition may also say "actor" (living or dead) or "any". @var list<string> */
    public const TARGET_KINDS = ['living', 'dead', 'object', 'self'];

    /** @var list<string> */
    public const EVIDENCE_KINDS = ['actor_value', 'active_effect', 'state', 'inventory', 'position', 'visual', 'none'];

    /** @var list<string> */
    public const NEEDS = ['none', 'item', 'magic'];

    /** @var list<string> */
    public const DIRECTIONS = ['', 'toward', 'away', 'up', 'left', 'right', 'forward', 'back', 'down'];

    /** @var list<string> */
    public const AXES = ['', 'x', 'y', 'z'];

    /** @var list<string> */
    public const STATE_FIELDS = [
        'dead', 'disabled', 'locked', 'lock_level', 'open', 'in_combat', 'staggered', 'commanded',
        'destruction_stage', 'scale', 'has_effect', 'equipped', 'deleted',
    ];

    /** @var list<string> */
    public const INVENTORY_OWNERS = ['player', 'target', 'world'];

    /**
     * Donor bounds, copied from chimInteractCatalog() at DONOR.
     *
     * @var array<string, array{0: int|float, 1: int|float}>
     */
    public const DONOR_CATALOG = [
        'frost' => [1, 10], 'shock' => [1, 10], 'drain_stamina' => [1, 10], 'drain_magicka' => [1, 10],
        'slow' => [1, 50], 'haste' => [1, 50], 'weaken_armor' => [1, 100], 'fortify_armor' => [1, 100],
        'weaken_weapon' => [1, 50], 'fortify_weapon' => [1, 50], 'stagger' => [0, 1],
        'absorb_health' => [1, 10], 'absorb_stamina' => [1, 10], 'absorb_magicka' => [1, 10],
        'ethereal' => [1, 1], 'soul_trap' => [1, 1], 'reanimate' => [1, 100], 'banish' => [1, 100], 'turn_undead' => [1, 100],
        'extinguish' => [0, 0], 'neutralize_poison' => [0, 0], 'release_paralysis' => [0, 0], 'dispel' => [0, 7],
        'directional_throw' => [1, 100], 'rotate' => [-180, 180], 'move' => [1, 256],
        'frost_visual' => [1, 1], 'shock_visual' => [1, 1], 'impact_burst' => [1, 1],
        'heal' => [1, 100], 'restore_stamina' => [1, 100], 'restore_magicka' => [1, 100],
        'burning_visual' => [1, 1], 'poison' => [1, 10], 'burning' => [1, 10], 'paralysis' => [1, 1],
        'calm' => [1, 100], 'fear' => [1, 100], 'frenzy' => [1, 100],
        'disarm' => [0, 1], 'unequip' => [30, 61], 'drop' => [1, 100], 'place' => [1, 100],
        'consume_world' => [0, 0], 'pickup' => [0, 0], 'observe' => [0, 0], 'give' => [1, 100], 'store' => [1, 100], 'consume' => [1, 1], 'equip' => [1, 1],
        'injure' => [1, 100], 'kill' => [0, 0], 'push' => [1, 10], 'lock' => [0, 100], 'unlock' => [0, 0],
        'activate' => [0, 0], 'open' => [0, 0], 'close' => [0, 0], 'destroy' => [1, 100], 'disable' => [0, 0],
        'cast_selected_magic' => [0, 0], 'resize' => [0.25, 2], 'magic' => [0, 0], 'combat' => [0, 0],
    ];

    /**
     * What each effect touches and proves, beside its DONOR_CATALOG bounds.
     *
     * Columns: whole, target (one kind or a list), needs, timed, evidence, other accepted evidence,
     * actor value ('' for none). A timed effect takes a duration of 1 to MAX_DURATION seconds.
     *
     * @var array<string, array{0: bool, 1: string|list<string>, 2: string, 3: bool, 4: string, 5: list<string>, 6: string}>
     */
    private const TRAITS = [
        'heal' => [false, 'living', 'none', false, 'actor_value', [], 'health'],
        'restore_stamina' => [false, 'living', 'none', false, 'actor_value', [], 'stamina'],
        'restore_magicka' => [false, 'living', 'none', false, 'actor_value', [], 'magicka'],
        'injure' => [false, 'living', 'none', false, 'actor_value', [], 'health'],
        'frost' => [false, 'living', 'none', true, 'active_effect', ['actor_value'], 'health'],
        'shock' => [false, 'living', 'none', true, 'active_effect', ['actor_value'], 'health'],
        'drain_stamina' => [false, 'living', 'none', true, 'active_effect', ['actor_value'], 'stamina'],
        'drain_magicka' => [false, 'living', 'none', true, 'active_effect', ['actor_value'], 'magicka'],
        'absorb_health' => [false, 'living', 'none', true, 'active_effect', ['actor_value'], 'health'],
        'absorb_stamina' => [false, 'living', 'none', true, 'active_effect', ['actor_value'], 'stamina'],
        'absorb_magicka' => [false, 'living', 'none', true, 'active_effect', ['actor_value'], 'magicka'],
        'poison' => [false, 'living', 'none', true, 'active_effect', [], ''],
        'burning' => [false, 'living', 'none', true, 'active_effect', [], ''],
        'paralysis' => [true, 'living', 'none', true, 'active_effect', [], ''],
        'calm' => [false, 'living', 'none', true, 'active_effect', [], ''],
        'fear' => [false, 'living', 'none', true, 'active_effect', [], ''],
        'frenzy' => [false, 'living', 'none', true, 'active_effect', [], ''],
        'slow' => [false, 'living', 'none', true, 'active_effect', [], ''],
        'haste' => [false, ['living', 'self'], 'none', true, 'active_effect', [], ''],
        'weaken_armor' => [false, 'living', 'none', true, 'active_effect', [], ''],
        'fortify_armor' => [false, ['living', 'self'], 'none', true, 'active_effect', [], ''],
        'weaken_weapon' => [false, 'living', 'none', true, 'active_effect', [], ''],
        'fortify_weapon' => [false, ['living', 'self'], 'none', true, 'active_effect', [], ''],
        'ethereal' => [true, ['living', 'self'], 'none', true, 'active_effect', [], ''],
        'soul_trap' => [true, 'living', 'none', true, 'active_effect', [], ''],
        'turn_undead' => [false, 'living', 'none', true, 'active_effect', [], ''],
        'cast_selected_magic' => [true, 'any', 'magic', false, 'active_effect', [], ''],
        'reanimate' => [false, 'dead', 'none', true, 'state', [], ''],
        'banish' => [false, 'living', 'none', false, 'state', [], ''],
        'kill' => [true, 'living', 'none', false, 'state', [], ''],
        'disable' => [true, ['living', 'dead', 'object'], 'none', false, 'state', [], ''],
        'lock' => [true, 'object', 'none', false, 'state', [], ''],
        'unlock' => [true, 'object', 'none', false, 'state', [], ''],
        'open' => [true, 'object', 'none', false, 'state', [], ''],
        'close' => [true, 'object', 'none', false, 'state', [], ''],
        'activate' => [true, 'object', 'none', false, 'state', [], ''],
        'combat' => [true, 'living', 'none', false, 'state', [], ''],
        'stagger' => [true, 'living', 'none', false, 'state', [], ''],
        'destroy' => [true, 'object', 'none', false, 'state', [], ''],
        'resize' => [false, ['living', 'dead', 'object', 'self'], 'none', false, 'state', [], ''],
        'extinguish' => [true, ['living', 'object'], 'none', false, 'state', [], ''],
        'neutralize_poison' => [true, ['living', 'self'], 'none', false, 'state', [], ''],
        'release_paralysis' => [true, 'living', 'none', false, 'state', [], ''],
        'dispel' => [true, ['living', 'self'], 'none', false, 'state', [], ''],
        'disarm' => [true, 'living', 'none', false, 'state', [], ''],
        'unequip' => [true, 'actor', 'none', false, 'state', [], ''],
        'give' => [true, 'living', 'item', false, 'inventory', [], ''],
        'store' => [true, 'object', 'item', false, 'inventory', [], ''],
        'consume' => [true, ['living', 'self'], 'item', false, 'inventory', [], ''],
        'equip' => [true, ['living', 'self'], 'item', false, 'inventory', [], ''],
        'magic' => [true, 'any', 'magic', false, 'inventory', [], ''],
        'drop' => [true, 'any', 'item', false, 'inventory', [], ''],
        'place' => [true, ['object', 'dead'], 'item', false, 'inventory', [], ''],
        'pickup' => [true, 'object', 'none', false, 'inventory', [], ''],
        'consume_world' => [true, 'object', 'none', false, 'inventory', [], ''],
        'push' => [false, ['living', 'dead', 'object'], 'none', false, 'position', [], ''],
        'directional_throw' => [false, ['dead', 'object'], 'none', false, 'position', [], ''],
        'move' => [false, 'object', 'none', false, 'position', [], ''],
        'rotate' => [false, 'object', 'none', false, 'position', [], ''],
        'burning_visual' => [true, 'any', 'none', true, 'visual', [], ''],
        'frost_visual' => [true, 'any', 'none', true, 'visual', [], ''],
        'shock_visual' => [true, 'any', 'none', true, 'visual', [], ''],
        'impact_burst' => [true, 'any', 'none', false, 'visual', [], ''],
        'observe' => [true, 'any', 'none', false, 'none', [], ''],
    ];

    /**
     * The state fields each state effect may report, and the change it must show.
     *
     * true and false are the required after value; 'changed' is any different value,
     * 'increased' a larger number, and 'any' allows no change (activating may leave a door as it was).
     *
     * @var array<string, array<string, bool|string>>
     */
    private const STATE_RULES = [
        'kill' => ['dead' => true],
        'disable' => ['disabled' => true],
        'lock' => ['locked' => true, 'lock_level' => 'changed'],
        'unlock' => ['locked' => false],
        'open' => ['open' => true],
        'close' => ['open' => false],
        'activate' => ['open' => 'any', 'locked' => 'any', 'disabled' => 'any', 'has_effect' => 'any'],
        'combat' => ['in_combat' => true],
        'stagger' => ['staggered' => true],
        'reanimate' => ['dead' => false, 'commanded' => true],
        'banish' => ['deleted' => true, 'disabled' => true],
        // An object without authored destruction data is disabled instead, as old CHIM did.
        'destroy' => ['destruction_stage' => 'increased', 'disabled' => true],
        'resize' => ['scale' => 'changed'],
        'extinguish' => ['has_effect' => false, 'disabled' => true],
        'neutralize_poison' => ['has_effect' => false],
        'release_paralysis' => ['has_effect' => false],
        'dispel' => ['has_effect' => false],
        'disarm' => ['equipped' => false],
        'unequip' => ['equipped' => false],
    ];

    /**
     * Which way the counted stack must move for each owner an inventory effect may report.
     *
     * 'down' is fewer after, 'up' more after, 'any' may stay the same (equipping keeps the count).
     *
     * @var array<string, array<string, string>>
     */
    private const INVENTORY_RULES = [
        'give' => ['player' => 'down', 'target' => 'up'],
        'store' => ['player' => 'down', 'target' => 'up'],
        'consume' => ['player' => 'down', 'target' => 'down'],
        'equip' => ['player' => 'any', 'target' => 'any'],
        'magic' => ['player' => 'down'],
        'drop' => ['player' => 'down', 'world' => 'up'],
        'place' => ['player' => 'down', 'target' => 'up', 'world' => 'up'],
        'pickup' => ['player' => 'up', 'world' => 'down'],
        'consume_world' => ['world' => 'down', 'player' => 'any'],
    ];

    /** Effects a stored composition may name: the first-wave restores. @var list<string> */
    private const COMPOSABLE = ['heal', 'restore_stamina', 'restore_magicka'];

    /** Actor value effects that raise the value; every other actor value effect lowers it. @var list<string> */
    private const RAISES = ['heal', 'restore_stamina', 'restore_magicka'];

    /**
     * Returns registered or unknown for one effect name.
     *
     * Every donor name is registered. A composition still reports a registered
     * effect it may not name as effect_unregistered (see composable()).
     */
    public static function status(string $name): string
    {
        return self::definition($name) === null ? 'unknown' : 'registered';
    }

    /**
     * Returns every registered effect name, in catalog order.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::TRAITS);
    }

    /**
     * Returns the registered declaration, or null for a name this server does not know.
     *
     * The three restores keep their first-wave fields. alive is true when the
     * effect only touches a living target, as compositions already compared.
     *
     * @return array{name: string, min: int|float, max: int|float, whole: bool, target: string|list<string>, needs: string, alive: bool, timed: bool, evidence: string, evidence_also: list<string>, actor_value: string, composable: bool, version: int}|null
     */
    public static function definition(string $name): ?array
    {
        $traits = self::TRAITS[$name] ?? null;
        $bounds = self::DONOR_CATALOG[$name] ?? null;
        if ($traits === null || $bounds === null) {
            return null;
        }

        return [
            'name' => $name,
            'min' => $bounds[0],
            'max' => $bounds[1],
            'whole' => $traits[0],
            'target' => $traits[1],
            'needs' => $traits[2],
            'alive' => $traits[1] === 'living',
            'timed' => $traits[3],
            'evidence' => $traits[4],
            'evidence_also' => $traits[5],
            'actor_value' => $traits[6],
            'composable' => in_array($name, self::COMPOSABLE, true),
            'version' => self::VERSION,
        ];
    }

    /**
     * Tells whether a stored composition may name this effect.
     *
     * Only the first-wave restores: a composition carries no duration, item,
     * magic choice or direction, so every other effect stays with the planner.
     */
    public static function composable(string $name): bool
    {
        return in_array($name, self::COMPOSABLE, true);
    }

    /**
     * Tells whether an effect may touch one target kind (living, dead, object or self).
     */
    public static function allowsTarget(string $name, string $targetKind): bool
    {
        $definition = self::definition($name);
        if ($definition === null || !in_array($targetKind, self::TARGET_KINDS, true)) {
            return false;
        }
        $targets = is_array($definition['target']) ? $definition['target'] : [$definition['target']];
        foreach ($targets as $target) {
            if ($target === $targetKind || $target === 'any') {
                return true;
            }
            if ($target === 'actor' && ($targetKind === 'living' || $targetKind === 'dead')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the actor value an actor-value effect witnesses, or null.
     */
    public static function actorValue(string $name): ?string
    {
        $actorValue = self::definition($name)['actor_value'] ?? '';

        return $actorValue === '' ? null : $actorValue;
    }

    /**
     * Tells whether a before/after pair is a positive change no larger than the requested value plus epsilon.
     *
     * This is the first-wave rule of the three restores and is unchanged.
     */
    public static function plausibleChange(string $effect, mixed $before, mixed $after, int|float $value): bool
    {
        $before = self::finiteNumber($before);
        $after = self::finiteNumber($after);
        $definition = self::definition($effect);
        if ($before === null || $after === null || $definition === null || !is_finite((float) $value)
            || $value < $definition['min'] || $value > $definition['max']) {
            return false;
        }
        if ($before < 0 || $after < 0 || $before > 1000000 || $after > 1000000) {
            return false;
        }
        $delta = $after - $before;

        return $delta > 0 && $delta <= (float) $value + self::OBSERVED_EPSILON;
    }

    /**
     * Checks the evidence of one applied step and returns it in the form the receipt stores, or null.
     *
     * The kind must be one this effect accepts, every number finite, and the
     * change must go the way the effect works. A restore's actor value
     * evidence is stored in its first-wave shape {av, before, after}, so a
     * repeated composition receipt still compares equal. $step is the stored
     * plan step (effect, value, duration); $item is the stored plan item, or null.
     *
     * @param array<string, mixed> $step
     * @param array<string, mixed>|null $observed The parsed evidence object from the receipt.
     * @param array<string, mixed>|null $item
     * @return array<string, mixed>|null
     */
    public static function acceptedEvidence(array $step, ?array $observed, ?array $item = null): ?array
    {
        $effect = is_string($step['effect'] ?? null) ? $step['effect'] : '';
        $definition = self::definition($effect);
        $value = $step['value'] ?? null;
        if ($definition === null || $observed === null || (!is_int($value) && !is_float($value))) {
            return null;
        }
        // The first-wave restore shape has no kind; it is actor_value.
        $kind = $observed['kind'] ?? 'actor_value';
        if (!in_array($kind, [$definition['evidence'], ...$definition['evidence_also']], true)) {
            return null;
        }
        $duration = is_int($step['duration'] ?? null) ? $step['duration'] : 0;

        return match ($kind) {
            'actor_value' => self::actorValueEvidence($definition, $observed, $value),
            'active_effect' => self::activeEffectEvidence($effect, $observed, $duration),
            'state' => self::stateEvidence($effect, $observed),
            'inventory' => self::inventoryEvidence($definition, $observed, $value, $item),
            'position' => self::positionEvidence($effect, $observed),
            'visual' => ($observed['shader'] ?? null) === true ? ['kind' => 'visual', 'shader' => true] : null,
            'none' => ['kind' => 'none'],
            default => null,
        };
    }

    /**
     * Stores a whole float as an int so a repeated receipt compares equal.
     */
    public static function canonicalNumber(int|float $value): int|float
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_finite($value) && floor($value) === $value && abs($value) <= 1000000) {
            return (int) $value;
        }

        return $value;
    }

    /**
     * Checks actor value evidence: a restore rises within the requested value, every other effect lowers it.
     *
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $observed
     * @return array<string, mixed>|null
     */
    private static function actorValueEvidence(array $definition, array $observed, int|float $value): ?array
    {
        $name = $definition['name'];
        $before = self::finiteNumber($observed['before'] ?? null);
        $after = self::finiteNumber($observed['after'] ?? null);
        if (($observed['av'] ?? null) !== $definition['actor_value'] || $before === null || $after === null) {
            return null;
        }
        if (in_array($name, self::RAISES, true)) {
            if (!self::plausibleChange($name, $observed['before'], $observed['after'], $value)) {
                return null;
            }

            // The first-wave shape, without kind, so stored composition receipts keep comparing equal.
            return [
                'av' => $definition['actor_value'],
                'before' => self::canonicalNumber($observed['before']),
                'after' => self::canonicalNumber($observed['after']),
            ];
        }
        if ($before > 1000000 || $after < -1000000 || $after >= $before) {
            return null;
        }

        return [
            'kind' => 'actor_value',
            'av' => $definition['actor_value'],
            'before' => self::canonicalNumber($observed['before']),
            'after' => self::canonicalNumber($observed['after']),
        ];
    }

    /**
     * Checks that the effect's own family is active, for no longer than the step asked plus one second.
     *
     * @param array<string, mixed> $observed
     * @return array<string, mixed>|null
     */
    private static function activeEffectEvidence(string $effect, array $observed, int $duration): ?array
    {
        $seconds = self::finiteNumber($observed['duration'] ?? null);
        if (($observed['effect'] ?? null) !== $effect || ($observed['present'] ?? null) !== true
            || $seconds === null || $seconds < 0 || $seconds > 3600) {
            return null;
        }
        if ($duration > 0 && $seconds > $duration + 1) {
            return null;
        }

        return ['kind' => 'active_effect', 'effect' => $effect, 'present' => true, 'duration' => self::canonicalNumber($observed['duration'])];
    }

    /**
     * Checks that a state field this effect may change moved the way the effect works.
     *
     * @param array<string, mixed> $observed
     * @return array<string, mixed>|null
     */
    private static function stateEvidence(string $effect, array $observed): ?array
    {
        $field = $observed['field'] ?? null;
        $rules = self::STATE_RULES[$effect] ?? [];
        $before = $observed['before'] ?? null;
        $after = $observed['after'] ?? null;
        if (!is_string($field) || !array_key_exists($field, $rules) || !self::stateValue($before) || !self::stateValue($after)) {
            return null;
        }
        $rule = $rules[$field];
        if (is_bool($rule)) {
            $holds = $after === $rule && $before !== $after;
        } elseif ($rule === 'increased') {
            $holds = !is_bool($before) && !is_bool($after) && $after > $before;
        } elseif ($rule === 'changed') {
            $holds = $before !== $after;
        } else {
            $holds = true;
        }
        if (!$holds) {
            return null;
        }

        return [
            'kind' => 'state',
            'field' => $field,
            'before' => is_bool($before) ? $before : self::canonicalNumber($before),
            'after' => is_bool($after) ? $after : self::canonicalNumber($after),
        ];
    }

    /**
     * Checks a counted stack change for one owner: the right direction and no more than the requested count.
     *
     * An effect that needs an item must report the item the plan named.
     *
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $observed
     * @param array<string, mixed>|null $item
     * @return array<string, mixed>|null
     */
    private static function inventoryEvidence(array $definition, array $observed, int|float $value, ?array $item): ?array
    {
        $owner = $observed['owner'] ?? null;
        $baseRid = is_string($observed['base_rid'] ?? null) ? strtoupper($observed['base_rid']) : '';
        $before = $observed['before'] ?? null;
        $after = $observed['after'] ?? null;
        $rules = self::INVENTORY_RULES[$definition['name']] ?? [];
        if (!is_string($owner) || !isset($rules[$owner]) || preg_match('/^[0-9A-F]{8}$/', $baseRid) !== 1
            || !is_int($before) || !is_int($after) || $before < 0 || $after < 0 || $before > 1000000 || $after > 1000000) {
            return null;
        }
        if ($definition['needs'] === 'item' && ($item === null || ($item['base_rid'] ?? null) !== $baseRid)) {
            return null;
        }
        $direction = $rules[$owner];
        if ($direction === 'down') {
            $moved = $after < $before;
        } elseif ($direction === 'up') {
            $moved = $after > $before;
        } else {
            $moved = true;
        }
        if (!$moved || abs($after - $before) > max(1, (int) ceil((float) $value))) {
            return null;
        }

        return ['kind' => 'inventory', 'base_rid' => $baseRid, 'owner' => $owner, 'before' => $before, 'after' => $after];
    }

    /**
     * Checks a witnessed move: a finite distance and angle, a real distance for a push, move or throw,
     * and a real turn for a rotation.
     *
     * @param array<string, mixed> $observed
     * @return array<string, mixed>|null
     */
    private static function positionEvidence(string $effect, array $observed): ?array
    {
        $distance = self::finiteNumber($observed['distance'] ?? null);
        $angle = self::finiteNumber($observed['angle'] ?? null);
        if ($distance === null || $angle === null || $distance < 0 || $distance > 100000 || abs($angle) > 360) {
            return null;
        }
        if ($effect === 'rotate' && $angle == 0.0) {
            return null;
        }
        if ($effect !== 'rotate' && $distance <= 0.0) {
            return null;
        }

        return [
            'kind' => 'position',
            'distance' => self::canonicalNumber($observed['distance']),
            'angle' => self::canonicalNumber($observed['angle']),
        ];
    }

    /**
     * A state value is a boolean or a finite number.
     */
    private static function stateValue(mixed $value): bool
    {
        return is_bool($value) || self::finiteNumber($value) !== null;
    }

    /**
     * Returns a finite number, or null when the value is not one.
     */
    private static function finiteNumber(mixed $value): ?float
    {
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        if (!is_finite((float) $value)) {
            return null;
        }

        return (float) $value;
    }
}
