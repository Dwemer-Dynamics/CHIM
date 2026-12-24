<?php

/**
 * Code-owned Interact compositions and the closed validator for their declarations.
 *
 * The shipped chim recipes stay in this file. A stored row in
 * core_interact_composition can disable one, replace its label, failure line
 * or whole step list, and publish a new revision. Id, target and the chim
 * owner stay fixed. Alive and duration still come from the effect registry.
 * An invalid row, or a non-null override based on an older code revision, is left out.
 * A NULL reset still publishes the new stock recipe after the code revision rises,
 * at code_rev * 65536 + its row revision, so the old wire revision is not reused.
 * Admitted runs keep the plan copied at admission; this class does not write them.
 *
 * A declaration that fails validation is left out and logged. The routes never
 * accept a client-authored plan. Narration text stays on the server until a
 * receipt is stored.
 */
declare(strict_types=1);

namespace Chim\Managers\InteractManager;

use Chim\Core\DbManager\Dao\InteractCompositionDAO;
use InvalidArgumentException;

final class InteractCompositions
{
    public const ID_PATTERN = '/^[a-z][a-z0-9_]{0,16}:[a-z][a-z0-9_]{0,32}$/';

    public const MAX_STEPS = 5;

    public const STEP_NARRATION_CHARS = 160;

    public const FAILURE_NARRATION_CHARS = 500;

    /** Largest overrides::text value. jsonb reprinting, not compact JSON, is what the migration measures. */
    public const MAX_OVERRIDE_BYTES = 12000;

    /** Code revisions at or below this stay disjoint from an edited row and inside a signed 32-bit rev. */
    public const MAX_CODE_REV = 32767;

    /** Highest row revision. The next edit is refused rather than wrapping. */
    public const MAX_ROW_REVISION = 65535;

    /** Gap between the code revision and the first edited revision. */
    public const REV_SPACE = 65536;

    /** Only recipes declared in this namespace can be stored. */
    public const OWNER = 'chim';

    /** @var list<string> */
    public const EDITABLE_FIELDS = ['enabled', 'label', 'failure_narration', 'steps'];

    /** @var list<string> */
    private const STEP_FIELDS = ['effect', 'value', 'requires', 'narration', 'failure_narration'];

    /** @var list<string> */
    private const TARGETS = ['living', 'dead', 'object', 'any'];

    /**
     * Returns the recipes a player may run, after stored overrides and validation.
     *
     * A disabled, invalid or stale recipe is left out. With no stored row, the
     * code recipe is returned unchanged.
     *
     * @return list<array<string, mixed>>
     */
    public static function admitted(): array
    {
        $included = [];
        foreach (self::snapshot()['projections'] as $projection) {
            if ($projection['included'] === true && is_array($projection['effective'])) {
                $included[] = $projection['effective'];
            }
        }

        return $included;
    }

    /**
     * Returns one runnable recipe, including the narration lines the list route omits.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $id): ?array
    {
        $definition = self::definition($id);
        if ($definition === null) {
            return null;
        }
        $row = self::editable($id) ? InteractCompositionDAO::readOne($id) : null;
        $projected = self::projectStored($definition, $row);
        self::logExclusion($projected);

        return $projected['included'] === true && is_array($projected['effective']) ? $projected['effective'] : null;
    }

    /**
     * Returns the cache key of the runnable id and rev pairs from one read.
     */
    public static function revSet(): string
    {
        return self::catalog()['rev_set'];
    }

    /**
     * Returns the list the game may cache. Narration lines are not included.
     *
     * The rev_set is the hash of this same list, not a second read.
     *
     * @return array{type: string, rev_set: string, compositions: list<array{id: string, rev: int, label: string, target: string, steps: list<array{effect: string, value: int|float}>}>}
     */
    public static function catalog(): array
    {
        return self::snapshot()['catalog'];
    }

    /**
     * Checks one declaration. A string result is the refusal code.
     *
     * @param array<mixed> $declaration
     * @return array<string, mixed>|string
     */
    public static function validate(array $declaration): array|string
    {
        $keys = self::keys($declaration, ['id', 'rev', 'label', 'target', 'steps', 'failure_narration'], []);
        if ($keys !== null) {
            return $keys;
        }
        $id = $declaration['id'];
        $rev = $declaration['rev'];
        $label = $declaration['label'];
        $target = $declaration['target'];
        $steps = $declaration['steps'];
        $failure = $declaration['failure_narration'];
        if (!is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) {
            return 'invalid_id';
        }
        if (!is_int($rev) || $rev < 1 || $rev > 2147483647) {
            return 'invalid_rev';
        }
        if (!is_string($label) || $label === '' || trim($label) !== $label || mb_strlen($label) > 80 || !mb_check_encoding($label, 'UTF-8')) {
            return 'invalid_label';
        }
        if (!is_string($target) || !in_array($target, self::TARGETS, true)) {
            return 'invalid_target';
        }
        $failureText = self::narration($failure, self::FAILURE_NARRATION_CHARS);
        if ($failureText === null) {
            return 'narration_length';
        }
        if (!is_array($steps) || !array_is_list($steps) || count($steps) < 1 || count($steps) > self::MAX_STEPS) {
            return 'step_count';
        }
        $normalized = [];
        foreach ($steps as $index => $step) {
            if (!is_array($step) || array_is_list($step)) {
                return 'invalid_type';
            }
            // The registry fills alive only for an effect a composition may name. Classify any other
            // effect before the step is required to carry that field. A registered effect that only
            // the free-text planner offers is still effect_unregistered here.
            $named = $step['effect'] ?? null;
            if (is_string($named) && !InteractEffects::composable($named)) {
                return InteractEffects::status($named) === 'registered' ? 'effect_unregistered' : 'unknown_effect';
            }
            $stepKeys = self::keys($step, ['effect', 'value', 'requires', 'alive', 'narration', 'failure_narration'], ['duration']);
            if ($stepKeys !== null) {
                return $stepKeys;
            }
            $effect = $step['effect'];
            if (!is_string($effect)) {
                return 'invalid_type';
            }
            $definition = InteractEffects::definition($effect);
            if ($definition === null || !InteractEffects::composable($effect)) {
                return InteractEffects::status($effect) === 'registered' ? 'effect_unregistered' : 'unknown_effect';
            }
            if ($target !== $definition['target']) {
                return 'target_mismatch';
            }
            $value = $step['value'];
            if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)
                || $value < $definition['min'] || $value > $definition['max']) {
                return 'value_range';
            }
            $value = InteractEffects::canonicalNumber($value);
            if ($definition['whole'] && !is_int($value)) {
                return 'whole_required';
            }
            if (!is_bool($step['alive'])) {
                return 'invalid_type';
            }
            if ($step['alive'] !== $definition['alive']) {
                return 'alive_mismatch';
            }
            if (array_key_exists('duration', $step) && (!is_int($step['duration']) || $step['duration'] !== 0 || $definition['timed'])) {
                return 'invalid_duration';
            }
            $requires = self::requires($step['requires'], $index);
            if (is_string($requires)) {
                return $requires;
            }
            $success = self::narration($step['narration'], self::STEP_NARRATION_CHARS);
            $stepFailure = self::narration($step['failure_narration'], self::STEP_NARRATION_CHARS);
            if (!is_string($success) || !is_string($stepFailure)) {
                return 'narration_length';
            }
            $normalized[] = [
                'index' => $index,
                'effect' => $effect,
                'value' => $value,
                'requires' => $requires,
                'alive' => $step['alive'],
                'narration' => $success,
                'failure_narration' => $stepFailure,
            ];
        }

        return [
            'id' => $id,
            'rev' => $rev,
            'label' => $label,
            'target' => $target,
            'failure_narration' => $failureText,
            'steps' => $normalized,
        ];
    }

    /**
     * Returns the code revision of each shipped recipe. Those numbers may rise and must not fall.
     *
     * @return array<string, int>
     */
    public static function codeRevisions(): array
    {
        $revisions = [];
        foreach (self::declarations() as $declaration) {
            $revisions[$declaration['id']] = $declaration['rev'];
        }

        return $revisions;
    }

    /**
     * Returns the revision the game matches. No row keeps the code revision.
     * A row, including a reset, uses code_rev * 65536 + row revision.
     */
    public static function publishedRevision(int $codeRev, ?int $rowRevision): ?int
    {
        if ($codeRev < 1 || $codeRev > self::MAX_CODE_REV) {
            return null;
        }
        if ($rowRevision === null) {
            return $codeRev;
        }
        if ($rowRevision < 1 || $rowRevision > self::MAX_ROW_REVISION) {
            return null;
        }
        $published = $codeRev * self::REV_SPACE + $rowRevision;
        if ($published > 2147483647) {
            return null;
        }

        return $published;
    }

    /**
     * Returns the code recipe, or null when this file does not declare that id.
     *
     * @return array<string, mixed>|null
     */
    public static function definition(string $id): ?array
    {
        foreach (self::declarations() as $declaration) {
            if ($declaration['id'] === $id) {
                return $declaration;
            }
        }

        return null;
    }

    /**
     * Tells whether this slice may store an override for that code recipe.
     */
    public static function editable(string $id): bool
    {
        return str_starts_with($id, self::OWNER . ':') && self::definition($id) !== null;
    }

    /**
     * Rejects an edit that names a fixed field or a value this slice cannot store.
     *
     * Range and effect checks happen later, against the merged recipe.
     *
     * @param array<string, mixed> $set
     * @param list<mixed> $clear
     * @throws InvalidArgumentException When the edit is not one this slice can apply.
     */
    public static function checkEdit(bool $reset, array $set, array $clear): void
    {
        if ($reset) {
            if ($set !== [] || $clear !== []) {
                throw new InvalidArgumentException('A reset does not also set fields.');
            }

            return;
        }
        if ($set !== [] && array_is_list($set)) {
            throw new InvalidArgumentException('A composition edit is not usable.');
        }
        if (array_diff(array_keys($set), self::EDITABLE_FIELDS) !== []) {
            throw new InvalidArgumentException('A composition field is not editable.');
        }
        $cleared = [];
        foreach ($clear as $name) {
            if (!is_string($name) || !in_array($name, self::EDITABLE_FIELDS, true)) {
                throw new InvalidArgumentException('A composition field is not editable.');
            }
            if (isset($cleared[$name])) {
                throw new InvalidArgumentException('Each field is named once.');
            }
            $cleared[$name] = true;
        }
        if (array_intersect(array_keys($cleared), array_keys($set)) !== []) {
            throw new InvalidArgumentException('A field cannot be set and cleared together.');
        }
        if ($set !== [] && self::overrideShape($set) !== null) {
            throw new InvalidArgumentException('A composition edit is not usable.');
        }
    }

    /**
     * Decides the next stored overrides for one locked recipe. Nothing is written here.
     *
     * The same logical overrides on the current code revision do not advance the
     * counter. A reset of a real override does, and it stores NULL rather than
     * returning to the code revision.
     *
     * @param array<string, mixed> $definition
     * @param array{revision?: int|null, based_on_code_rev?: int|null, overrides?: mixed}|null $row
     * @param array<string, mixed> $set
     * @param list<string> $clear
     * @return array{kind: string, overrides: array<string, mixed>|null, revision: int, detail: string|null}
     */
    public static function planEdit(array $definition, ?array $row, bool $reset, array $set, array $clear): array
    {
        $revision = is_int($row['revision'] ?? null) ? $row['revision'] : 0;
        $invalid = static function (string $detail) use ($revision): array {
            return ['kind' => 'invalid', 'overrides' => null, 'revision' => $revision, 'detail' => $detail];
        };
        $codeRev = $definition['rev'];
        if (!is_int($codeRev)) {
            return $invalid('invalid_rev');
        }
        if (!$reset && $row !== null && ($row['overrides'] ?? null) !== null) {
            $stored = $row['overrides'];
            if (!is_array($stored) || is_string(self::interpret($definition, $stored, $codeRev))) {
                return $invalid('invalid_override');
            }
        }
        if ($reset) {
            $next = null;
        } else {
            $raw = is_array($row['overrides'] ?? null) ? $row['overrides'] : [];
            foreach ($clear as $field) {
                unset($raw[$field]);
            }
            foreach ($set as $name => $value) {
                $raw[$name] = $value;
            }
            $interpreted = self::interpret($definition, $raw === [] ? null : $raw, $codeRev);
            if (is_string($interpreted)) {
                return $invalid($interpreted);
            }
            $next = $interpreted['sparse'];
            if ($next !== null && self::storedOverrideBytes($next) > self::MAX_OVERRIDE_BYTES) {
                return $invalid('invalid_override');
            }
        }
        $current = null;
        if ($row !== null && is_array($row['overrides'] ?? null)) {
            $stored = self::interpret($definition, $row['overrides'], $codeRev);
            $current = is_string($stored) ? false : $stored['sparse'];
        } elseif ($row !== null && ($row['overrides'] ?? null) !== null) {
            $current = false;
        }
        $sameContent = $current !== false && self::canonicalJson($current) === self::canonicalJson($next);
        $baseMatches = $row !== null && ($row['based_on_code_rev'] ?? null) === $codeRev;
        if ($row === null) {
            $kind = $next === null ? 'same' : 'insert';
        } elseif ($sameContent && $baseMatches) {
            $kind = 'same';
        } else {
            $kind = 'increment';
        }
        if ($kind === 'increment' && $revision >= self::MAX_ROW_REVISION) {
            $kind = 'exhausted';
        }

        return ['kind' => $kind, 'overrides' => $next, 'revision' => $revision, 'detail' => null];
    }

    /**
     * Projects stored rows onto the shipped recipes. The catalog and rev_set come from this one result.
     *
     * @param list<array{id: string, revision: int|null, based_on_code_rev: int|null, overrides: mixed}> $rows
     * @return array{catalog: array<string, mixed>, projections: list<array<string, mixed>>}
     */
    public static function projectRows(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            if (!is_string($id)) {
                continue;
            }
            if (isset($byId[$id])) {
                $byId[$id]['revision'] = null;
                $byId[$id]['overrides'] = false;
                continue;
            }
            $byId[$id] = $row;
        }
        $projections = [];
        $included = [];
        foreach (self::declarations() as $declaration) {
            $stored = self::editable($declaration['id']) ? ($byId[$declaration['id']] ?? null) : null;
            $projection = self::projectStored($declaration, $stored);
            $projections[] = $projection;
            if ($projection['included'] === true && is_array($projection['effective'])) {
                $included[] = $projection['effective'];
            }
        }

        return ['catalog' => self::catalogBody($included), 'projections' => $projections];
    }

    /**
     * Projects one code recipe and, when present, its stored row.
     *
     * @param array<string, mixed> $definition
     * @param array{revision?: int|null, based_on_code_rev?: int|null, overrides?: mixed}|null $row
     * @return array<string, mixed>
     */
    public static function projectStored(array $definition, ?array $row): array
    {
        $codeRev = $definition['rev'] ?? null;
        $revision = $row['revision'] ?? null;
        $based = $row['based_on_code_rev'] ?? null;
        $supplied = $row['overrides'] ?? null;
        $problems = [];
        if (!is_int($codeRev)) {
            $problems[] = 'invalid_rev';
        }
        if ($row !== null && (!is_int($revision) || !is_int($based))) {
            $problems[] = 'invalid_rev';
        }
        // NULL is a reset and holds no override. The new code revision is published at
        // this row's wire revision. A stored override from the older revision stays out.
        if ($row !== null && is_int($based) && is_int($codeRev) && $based !== $codeRev && $supplied !== null) {
            $problems[] = 'stale_base';
        }
        $effectiveRev = is_int($codeRev)
            ? self::publishedRevision($codeRev, $row === null ? null : (is_int($revision) ? $revision : 0))
            : null;
        if ($effectiveRev === null) {
            $problems[] = 'invalid_rev';
        }
        $shapeBlocked = false;
        if ($supplied === false || (is_array($supplied) && array_is_list($supplied) && $supplied !== [])) {
            $problems[] = 'invalid_override';
            $shapeBlocked = true;
        } elseif (is_array($supplied) && $supplied !== [] && self::overrideShape($supplied) !== null) {
            $problems[] = 'invalid_override';
            $shapeBlocked = true;
        }
        $problems = array_values(array_unique($problems));
        $effective = null;
        $blocking = $shapeBlocked || in_array('stale_base', $problems, true) || in_array('invalid_rev', $problems, true);
        if (!$blocking && is_int($effectiveRev)) {
            $fields = is_array($supplied) && $supplied !== [] ? $supplied : null;
            $interpreted = self::interpret($definition, $fields, $effectiveRev);
            if (is_string($interpreted)) {
                $problems[] = $interpreted;
            } else {
                $effective = $interpreted['declaration'];
                if ($interpreted['enabled'] === false) {
                    $problems[] = 'disabled';
                }
            }
        }
        $problems = array_values(array_unique($problems));
        $prefix = strstr((string) $definition['id'], ':', true);
        $included = is_array($effective) && !in_array('disabled', $problems, true) && !$blocking;

        return [
            'id' => $definition['id'],
            'owner' => is_string($prefix) ? $prefix : '',
            'target' => $definition['target'],
            'code_rev' => is_int($codeRev) ? $codeRev : null,
            'revision' => $row === null ? 0 : (is_int($revision) ? $revision : null),
            'based_on_code_rev' => $row === null ? null : (is_int($based) ? $based : null),
            'effective_rev' => $effectiveRev,
            'included' => $included,
            'problems' => $problems,
            'immutable' => ['id', 'target', 'owner'],
            'default' => [
                'enabled' => true,
                'label' => $definition['label'],
                'failure_narration' => $definition['failure_narration'],
                'steps' => self::editableSteps($definition['steps']),
            ],
            'supplied' => is_array($supplied) ? $supplied : null,
            'effective' => $effective,
        ];
    }

    /**
     * Encodes sparse overrides as a JSON object, or null when the code recipe should stand.
     *
     * @param array<string, mixed>|null $overrides
     */
    public static function encodeOverrides(?array $overrides): ?string
    {
        if ($overrides === null) {
            return null;
        }
        ksort($overrides);

        return json_encode($overrides, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Returns the bytes PostgreSQL stores as overrides::text.
     *
     * The migration check is octet_length(overrides::text). jsonb reprints the same
     * escapes this encoder emits and adds one space after every structural colon and comma.
     * A compact document under the limit can still fail that check.
     *
     * @param array<string, mixed> $overrides
     */
    private static function storedOverrideBytes(array $overrides): int
    {
        $encoded = self::encodeOverrides($overrides);
        if (!is_string($encoded)) {
            return 0;
        }
        $spaces = 0;
        $length = strlen($encoded);
        $inString = false;
        $escaped = false;
        for ($i = 0; $i < $length; $i++) {
            $char = $encoded[$i];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                    continue;
                }
                if ($char === '\\') {
                    $escaped = true;
                    continue;
                }
                if ($char === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($char === '"') {
                $inString = true;
                continue;
            }
            if ($char === ':' || $char === ',') {
                $spaces++;
            }
        }

        return $length + $spaces;
    }

    /**
     * Reads the override table once and builds the list and its rev_set together.
     *
     * @return array{catalog: array<string, mixed>, projections: list<array<string, mixed>>}
     */
    private static function snapshot(): array
    {
        $projected = self::projectRows(InteractCompositionDAO::readRows());
        foreach ($projected['projections'] as $projection) {
            self::logExclusion($projection);
        }

        return $projected;
    }

    /**
     * Builds the list body from the recipes this same projection kept.
     *
     * @param list<array<string, mixed>> $included
     * @return array{type: string, rev_set: string, compositions: list<array{id: string, rev: int, label: string, target: string, steps: list<array{effect: string, value: int|float}>}>}
     */
    private static function catalogBody(array $included): array
    {
        $compositions = [];
        $lines = [];
        foreach ($included as $composition) {
            $steps = [];
            foreach ($composition['steps'] as $step) {
                $steps[] = ['effect' => $step['effect'], 'value' => $step['value']];
            }
            $compositions[] = [
                'id' => $composition['id'],
                'rev' => $composition['rev'],
                'label' => $composition['label'],
                'target' => $composition['target'],
                'steps' => $steps,
            ];
            $lines[] = $composition['id'] . ' ' . $composition['rev'];
        }
        sort($lines, SORT_STRING);

        return [
            'type' => 'interact.compositions',
            'rev_set' => hash('sha256', implode("\n", $lines)),
            'compositions' => $compositions,
        ];
    }

    /**
     * Logs a recipe that cannot be offered. A deliberate disable is not an error.
     *
     * @param array<string, mixed> $projection
     */
    private static function logExclusion(array $projection): void
    {
        if ($projection['included'] === true) {
            return;
        }
        $problems = $projection['problems'];
        if (!is_array($problems) || $problems === [] || $problems === ['disabled']) {
            return;
        }
        \Chim\Lib\Logger::log(\Chim\Lib\Logger::WARN, 'InteractCompositions', 'interact_composition_excluded id=' . $projection['id'] . ' reason=' . implode(',', $problems));
    }

    /**
     * Merges sparse overrides onto the code recipe and checks the result with the closed validator.
     *
     * @param array<string, mixed> $definition
     * @param array<string, mixed>|null $overrides
     * @return array{enabled: bool, declaration: array<string, mixed>, sparse: array<string, mixed>|null}|string
     */
    private static function interpret(array $definition, ?array $overrides, int $rev): array|string
    {
        if ($overrides !== null) {
            $shape = self::overrideShape($overrides);
            if ($shape !== null) {
                return $shape;
            }
        }
        $enabled = true;
        $label = $definition['label'];
        $failure = $definition['failure_narration'];
        $steps = self::editableSteps($definition['steps']);
        if ($overrides !== null) {
            if (array_key_exists('enabled', $overrides)) {
                $enabled = $overrides['enabled'];
            }
            if (array_key_exists('label', $overrides)) {
                $label = $overrides['label'];
            }
            if (array_key_exists('failure_narration', $overrides)) {
                $failure = $overrides['failure_narration'];
            }
            if (array_key_exists('steps', $overrides)) {
                $steps = $overrides['steps'];
            }
        }
        $valid = self::validate([
            'id' => $definition['id'],
            'rev' => $rev,
            'label' => $label,
            'target' => $definition['target'],
            'failure_narration' => $failure,
            'steps' => self::withRegistry(is_array($steps) ? $steps : []),
        ]);
        if (is_string($valid)) {
            return $valid;
        }
        if (!is_bool($enabled)) {
            return 'invalid_override';
        }
        $sparse = [];
        if ($enabled !== true) {
            $sparse['enabled'] = false;
        }
        if ($valid['label'] !== $definition['label']) {
            $sparse['label'] = $valid['label'];
        }
        if ($valid['failure_narration'] !== $definition['failure_narration']) {
            $sparse['failure_narration'] = $valid['failure_narration'];
        }
        $editedSteps = self::editableSteps($valid['steps']);
        if ($editedSteps !== self::editableSteps($definition['steps'])) {
            $sparse['steps'] = $editedSteps;
        }
        ksort($sparse);

        return [
            'enabled' => $enabled,
            'declaration' => $valid,
            'sparse' => $sparse === [] ? null : $sparse,
        ];
    }

    /**
     * Returns invalid_override when a stored object uses a field this slice does not edit.
     *
     * @param array<mixed> $overrides
     */
    private static function overrideShape(array $overrides): ?string
    {
        if (array_diff(array_keys($overrides), self::EDITABLE_FIELDS) !== []) {
            return 'invalid_override';
        }
        if (array_key_exists('enabled', $overrides) && !is_bool($overrides['enabled'])) {
            return 'invalid_override';
        }
        if (array_key_exists('label', $overrides) && !is_string($overrides['label'])) {
            return 'invalid_override';
        }
        if (array_key_exists('failure_narration', $overrides) && !is_string($overrides['failure_narration'])) {
            return 'invalid_override';
        }
        if (!array_key_exists('steps', $overrides)) {
            return null;
        }
        $steps = $overrides['steps'];
        if (!is_array($steps) || !array_is_list($steps)) {
            return 'invalid_override';
        }
        foreach ($steps as $step) {
            if (!is_array($step) || array_is_list($step)) {
                return 'invalid_override';
            }
            if (array_diff(array_keys($step), self::STEP_FIELDS) !== [] || array_diff(self::STEP_FIELDS, array_keys($step)) !== []) {
                return 'invalid_override';
            }
        }

        return null;
    }

    /**
     * Copies the fields an editor may replace. Alive and duration stay with the effect registry.
     *
     * @param list<array<string, mixed>>|array<mixed> $steps
     * @return list<array<string, mixed>>
     */
    private static function editableSteps(array $steps): array
    {
        $editable = [];
        foreach ($steps as $step) {
            if (!is_array($step)) {
                continue;
            }
            $editable[] = [
                'effect' => $step['effect'] ?? null,
                'value' => $step['value'] ?? null,
                'requires' => $step['requires'] ?? null,
                'narration' => $step['narration'] ?? null,
                'failure_narration' => $step['failure_narration'] ?? null,
            ];
        }

        return $editable;
    }

    /**
     * Fills alive from the effect registry and drops a stored duration.
     *
     * @param list<mixed> $steps
     * @return list<mixed>
     */
    private static function withRegistry(array $steps): array
    {
        $filled = [];
        foreach ($steps as $step) {
            if (!is_array($step) || array_is_list($step)) {
                $filled[] = $step;
                continue;
            }
            $effect = $step['effect'] ?? null;
            $definition = is_string($effect) ? InteractEffects::definition($effect) : null;
            if ($definition !== null) {
                $step['alive'] = $definition['alive'];
                unset($step['duration']);
            }
            $filled[] = $step;
        }

        return $filled;
    }

    /**
     * Encodes a value with object keys sorted, so two equal overrides compare equal.
     */
    private static function canonicalJson(mixed $value): string
    {
        return json_encode(self::sortKeys($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Sorts associative keys and leaves step order alone.
     */
    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::sortKeys(...), $value);
        }
        ksort($value);
        foreach ($value as $key => $item) {
            $value[$key] = self::sortKeys($item);
        }

        return $value;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function declarations(): array
    {
        return [
            [
                'id' => 'chim:mend',
                'rev' => 1,
                'label' => 'Mend',
                'target' => 'living',
                'failure_narration' => 'The body does not answer.',
                'steps' => [
                    [
                        'effect' => 'heal',
                        'value' => 25,
                        'requires' => [],
                        'alive' => true,
                        'narration' => 'The wound closes and color returns to the face.',
                        'failure_narration' => 'The wound does not close.',
                    ],
                    [
                        'effect' => 'restore_stamina',
                        'value' => 25,
                        'requires' => [0],
                        'alive' => true,
                        'narration' => 'Breath steadies and the limbs feel lighter.',
                        'failure_narration' => 'The body stays spent.',
                    ],
                ],
            ],
            [
                'id' => 'chim:revive_focus',
                'rev' => 1,
                'label' => 'Revive focus',
                'target' => 'living',
                'failure_narration' => 'Neither focus nor breath returns.',
                'steps' => [
                    [
                        'effect' => 'restore_magicka',
                        'value' => 30,
                        'requires' => [],
                        'alive' => true,
                        'narration' => 'Focus gathers and the mind clears.',
                        'failure_narration' => 'Focus does not return.',
                    ],
                    [
                        'effect' => 'restore_stamina',
                        'value' => 30,
                        'requires' => [],
                        'alive' => true,
                        'narration' => 'Breath returns and the stance steadies.',
                        'failure_narration' => 'The stance stays heavy.',
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<mixed> $value
     * @param list<string> $required
     * @param list<string> $optional
     */
    private static function keys(array $value, array $required, array $optional): ?string
    {
        if (array_diff(array_keys($value), array_merge($required, $optional)) !== []) {
            return 'unknown_key';
        }
        if (array_diff($required, array_keys($value)) !== []) {
            return 'missing_field';
        }

        return null;
    }

    /**
     * Returns trimmed narration, or null when it is empty or too long.
     */
    private static function narration(mixed $text, int $maxChars): ?string
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
            return null;
        }
        $trimmed = trim($text);
        if ($trimmed === '' || mb_strlen($trimmed) > $maxChars) {
            return null;
        }

        return $trimmed;
    }

    /**
     * @return list<int>|string
     */
    private static function requires(mixed $requires, int $index): array|string
    {
        if (!is_array($requires) || !array_is_list($requires)) {
            return 'invalid_dependency';
        }
        $unique = [];
        foreach ($requires as $dependency) {
            if (!is_int($dependency) || $dependency < 0 || $dependency >= $index) {
                return 'invalid_dependency';
            }
            $unique[$dependency] = $dependency;
        }
        $values = array_values($unique);
        sort($values);

        return $values;
    }
}
