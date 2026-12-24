<?php

/**
 * Plugin actions and recipes the free-text planner may use beside the built-in effects.
 *
 * Plugin actions. The game sends the Papyrus plugin actions registered for this
 * load in the plan body's plugins list, each
 * {id, description, targets, item, min, max, whole, rev}: id is
 * "namespace:action" (lowercase, the namespaces chim and recipe reserved),
 * targets a non-empty subset of living, dead and object, item optional,
 * required or forbidden, and rev the registration revision. The old CHIM shape
 * {version: 1, id, description, targets (living_actor, dead_actor, object),
 * item, min, max, whole} is read too, without a revision. They are untrusted
 * game data: a bad descriptor is dropped and logged, two with the same id are
 * both dropped, and the description reaches the model only as data. A plan
 * step may name an eligible id; it is stored with its declared bounds and
 * revision under "plugin" and answered with plugin_rev (when it had one), so the game can refuse
 * a registration that changed. Such a step carries no evidence: the receipt
 * keeps the plugin labelling of dialogue plugin actions (REASON_OUTCOMES), and
 * only plugin_succeeded counts as done for later steps and the narration.
 *
 * Recipes. Every runnable Interact composition (code-owned, as edited in the
 * composition editor) whose target matches and whose every step is eligible is
 * offered as recipe:<composition id>. A recipe step is a planner macro: it is
 * replaced by the recipe's own built-in steps before the plan is checked and
 * stored, so the game only ever receives built-in effects.
 */
declare(strict_types=1);

namespace Chim\Managers\InteractManager;

use Chim\Lib\Logger;

final class InteractPlugins
{
    /** Most plugin descriptors one plan may carry. */
    public const MAX = 16;

    /** Name prefix of a recipe step. */
    public const RECIPE_PREFIX = 'recipe:';

    public const ID_PATTERN = '/^([a-z][a-z0-9_]{0,30}):([a-z][a-z0-9_]{0,30})$/';

    /** Target kinds a plugin action may declare; the player (self) is never a plugin target. @var list<string> */
    public const TARGETS = ['living', 'dead', 'object'];

    /** @var list<string> */
    public const ITEM_RULES = ['optional', 'required', 'forbidden'];

    /** Largest absolute bound a plugin action may declare. */
    public const VALUE_LIMIT = 1000000;

    /**
     * Receipt reasons a plugin step may carry, with the outcomes each allows (the first is the dialogue label).
     *
     * The same labels as dialogue plugin actions: the handler's own success is
     * plugin_succeeded with outcome unknown, because the server did not see it
     * happen. Native closes by the game's registry are the other reasons.
     *
     * @var array<string, list<string>>
     */
    public const REASON_OUTCOMES = [
        'plugin_succeeded' => ['unknown'],
        'plugin_failed' => ['failed'],
        'plugin_skipped' => ['skipped', 'refused'],
        'plugin_unknown' => ['unknown'],
        'handler_timeout' => ['expired', 'unknown'],
        'handler_unavailable' => ['failed', 'refused'],
        'registration_changed' => ['refused'],
    ];

    /** The reason that marks the handler's report of its own success. */
    public const REPORTED_SUCCESS = 'plugin_succeeded';

    /** @var list<string> */
    private const RESERVED_NAMESPACES = ['chim', 'recipe'];

    /** @var list<string> */
    private const FIELDS = ['description', 'id', 'item', 'max', 'min', 'rev', 'targets', 'whole'];

    /** The old CHIM descriptor: version 1, actor targets spelled living_actor and dead_actor, no revision. @var list<string> */
    private const LEGACY_FIELDS = ['description', 'id', 'item', 'max', 'min', 'targets', 'version', 'whole'];

    /** @var array<string, string> */
    private const LEGACY_TARGETS = ['living_actor' => 'living', 'dead_actor' => 'dead', 'object' => 'object'];

    /**
     * Checks the game's descriptors one by one and returns the usable ones by id.
     *
     * @param list<array<string, mixed>> $list Objects already shape-checked by the planner.
     * @return array<string, array{id: string, description: string, targets: list<string>, item: string, min: int|float, max: int|float, whole: bool, rev: int}>
     */
    public static function accept(array $list): array
    {
        $parsed = [];
        $count = [];
        $rejected = 0;
        foreach (array_slice($list, 0, self::MAX) as $entry) {
            $descriptor = self::descriptor($entry);
            if ($descriptor === null) {
                $rejected++;
                continue;
            }
            $count[$descriptor['id']] = ($count[$descriptor['id']] ?? 0) + 1;
            $parsed[] = $descriptor;
        }
        $accepted = [];
        foreach ($parsed as $descriptor) {
            if ($count[$descriptor['id']] !== 1) {
                $rejected++;
                continue;
            }
            $accepted[$descriptor['id']] = $descriptor;
        }
        if ($rejected > 0) {
            Logger::log(Logger::WARN, 'InteractPlanner', 'interact_plugin_descriptors_rejected count=' . $rejected . ' accepted=' . count($accepted));
        }

        return $accepted;
    }

    /**
     * Returns the plugin actions that fit this target kind and the item choice.
     *
     * @param array<string, array<string, mixed>> $descriptors
     * @param array<string, mixed>|null $item
     * @return array<string, array<string, mixed>>
     */
    public static function eligible(array $descriptors, string $targetKind, ?array $item): array
    {
        $eligible = [];
        foreach ($descriptors as $id => $descriptor) {
            if (!in_array($targetKind, $descriptor['targets'], true)) {
                continue;
            }
            if (($descriptor['item'] === 'required' && $item === null) || ($descriptor['item'] === 'forbidden' && $item !== null)) {
                continue;
            }
            $eligible[$id] = $descriptor;
        }

        return $eligible;
    }

    /**
     * Returns the runnable recipes this request may use, by step name (recipe:<id>).
     *
     * A recipe is offered when its target is the request's target kind (or any),
     * it has no more than $maxSteps steps, and every one of its effects is
     * eligible for this request.
     *
     * @param array<string, array<string, mixed>> $eligible Eligible built-in effects by name.
     * @return array<string, array<string, mixed>>
     */
    public static function recipes(array $eligible, string $targetKind, int $maxSteps): array
    {
        $offered = [];
        foreach (InteractCompositions::admitted() as $composition) {
            if (($composition['target'] !== $targetKind && $composition['target'] !== 'any')
                || count($composition['steps']) > $maxSteps) {
                continue;
            }
            foreach ($composition['steps'] as $step) {
                if (!isset($eligible[$step['effect']])) {
                    continue 2;
                }
            }
            $offered[self::RECIPE_PREFIX . $composition['id']] = $composition;
        }

        return $offered;
    }

    /**
     * Tells whether a stored plan step is a plugin action.
     *
     * @param array<mixed> $planStep
     */
    public static function isPluginStep(array $planStep): bool
    {
        return is_array($planStep['plugin'] ?? null);
    }

    /**
     * Tells whether a plugin step's receipt outcome and reason fit the plugin labelling.
     *
     * applied is never accepted (the server saw nothing). A plugin_* or handler
     * reason must carry one of its outcomes; any other reason is a native close
     * (for example interrupted) and keeps the outcome it was sent with.
     */
    public static function receiptFits(string $outcome, ?string $reason): bool
    {
        if ($outcome === 'applied') {
            return false;
        }
        if ($reason !== null && isset(self::REASON_OUTCOMES[$reason])) {
            return in_array($outcome, self::REASON_OUTCOMES[$reason], true);
        }

        return !str_starts_with((string) $reason, 'plugin_');
    }

    /**
     * Tells whether an optional receipt source fits the reason: plugin_reported only with a plugin_* reason, native only without one.
     */
    public static function sourceFits(?string $source, ?string $reason): bool
    {
        if ($source === null) {
            return true;
        }
        $plugin = str_starts_with((string) $reason, 'plugin_');

        return $source === 'plugin_reported' ? $plugin : !$plugin;
    }

    /**
     * Tells whether a receipt step is the plugin's own report of success, which later steps and the narration treat as done.
     *
     * @param array<mixed> $planStep
     */
    public static function reportedSuccess(array $planStep, string $outcome, ?string $reason): bool
    {
        return self::isPluginStep($planStep) && $outcome === 'unknown' && $reason === self::REPORTED_SUCCESS;
    }

    /**
     * Reads one descriptor, or null when any field is unusable.
     *
     * @return array{id: string, description: string, targets: list<string>, item: string, min: int|float, max: int|float, whole: bool, rev: int|null}|null
     */
    private static function descriptor(mixed $entry): ?array
    {
        if (!is_array($entry)) {
            return null;
        }
        $keys = array_keys($entry);
        sort($keys);
        $legacy = $keys === self::LEGACY_FIELDS;
        if (!$legacy && $keys !== self::FIELDS) {
            return null;
        }
        if ($legacy) {
            // The old CHIM shape: version 1, old target names, no registration revision.
            if ($entry['version'] !== 1 || !is_array($entry['targets']) || !array_is_list($entry['targets'])) {
                return null;
            }
            $mapped = [];
            foreach ($entry['targets'] as $target) {
                if (!is_string($target) || !isset(self::LEGACY_TARGETS[$target])) {
                    return null;
                }
                $mapped[] = self::LEGACY_TARGETS[$target];
            }
            $entry['targets'] = $mapped;
            $entry['rev'] = null;
        }
        $id = $entry['id'];
        if (!is_string($id) || preg_match(self::ID_PATTERN, $id, $parts) !== 1 || in_array($parts[1], self::RESERVED_NAMESPACES, true)) {
            return null;
        }
        $description = is_string($entry['description']) ? trim($entry['description']) : '';
        if ($description === '' || strlen($description) > 240 || !mb_check_encoding($description, 'UTF-8')
            || preg_match('/\p{Cc}/u', $description) === 1) {
            return null;
        }
        $targets = $entry['targets'];
        if (!is_array($targets) || !array_is_list($targets) || $targets === [] || count($targets) > count(self::TARGETS)) {
            return null;
        }
        foreach ($targets as $target) {
            if (!is_string($target) || !in_array($target, self::TARGETS, true)) {
                return null;
            }
        }
        if (count(array_unique($targets)) !== count($targets)) {
            return null;
        }
        if (!is_string($entry['item']) || !in_array($entry['item'], self::ITEM_RULES, true)) {
            return null;
        }
        [$min, $max, $whole, $rev] = [$entry['min'], $entry['max'], $entry['whole'], $entry['rev']];
        if ((!is_int($min) && !is_float($min)) || (!is_int($max) && !is_float($max)) || !is_bool($whole)
            || !is_finite((float) $min) || !is_finite((float) $max) || $min > $max
            || abs($min) > self::VALUE_LIMIT || abs($max) > self::VALUE_LIMIT || ($whole && ceil($min) > floor($max))) {
            return null;
        }
        // Only the old CHIM shape has no registration revision; the current shape must name one.
        if ((!$legacy && $rev === null) || ($rev !== null && (!is_int($rev) || $rev < 1 || $rev > 2147483647))) {
            return null;
        }
        $ordered = [];
        foreach (self::TARGETS as $target) {
            if (in_array($target, $targets, true)) {
                $ordered[] = $target;
            }
        }

        return [
            'id' => $id,
            'description' => $description,
            'targets' => $ordered,
            'item' => $entry['item'],
            'min' => InteractEffects::canonicalNumber($min),
            'max' => InteractEffects::canonicalNumber($max),
            'whole' => $whole,
            'rev' => $rev,
        ];
    }
}
