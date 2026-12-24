<?php

/**
 * Admits one Interact run (a code-owned composition or a free-text plan) and stores its per-step receipt.
 *
 * The run is bound to the playthrough, the load session, the target, the
 * client request id and the composition revision. On the active playthrough
 * and its load session, a request already stored is resolved before today's
 * composition declaration is read. An exact match returns that stored plan.
 * A different immutable field is refused. A free-text plan (FREETEXT_ID,
 * written by InteractPlanner) is stored and answered through storedPlan()
 * and insertPlan(); it may hold no step at all.
 *
 * The receipt checks each applied step's evidence against the effect
 * registry (InteractEffects::acceptedEvidence()). record() only writes the
 * database. The first stored receipt hands back what InteractDelivery then
 * does after the transaction: the player.action context event
 * (CONTEXT_EVENT), the Narrator line and the NPC reaction. This class does
 * not call a plugin handler or write a dialogue action receipt.
 */
declare(strict_types=1);

namespace Chim\Managers\InteractManager;

use Chim\Core\DbManager\Dao\InteractRunDAO;
use Chim\Core\Entities\System\Playthrough;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class InteractRuns
{
    public const MAX_BODY_BYTES = 4096;

    public const DEADLINE_S = 15;

    public const MAX_NARRATION_BYTES = 600;

    public const MAX_NARRATION_PARTS = 6;

    /** The composition id and revision every free-text plan is stored under. */
    public const FREETEXT_ID = 'chim:freetext';

    public const FREETEXT_REV = 1;

    /** Most supported effects a client may advertise: the whole registry with room to grow. */
    public const MAX_SUPPORTED_EFFECTS = 96;

    /**
     * The context event InteractDelivery writes after the first stored receipt of any run.
     */
    public const CONTEXT_EVENT = 'player.action';

    /** The line of a described action whose steps confirmed nothing either way; it claims no effect. */
    public const NOTHING_CONFIRMED = 'The attempt ended before anything came of it.';

    /** The delivery block of a receipt that started nothing: a duplicate, or nothing to say. */
    public const NO_DELIVERY = ['narration' => 'none', 'reaction' => 'none'];

    /** @var list<string> */
    public const OUTCOMES = ['applied', 'refused', 'failed', 'expired', 'skipped', 'unknown'];

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    private const REASON_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

    /** @var list<string> */
    private const TARGETS = ['living', 'dead', 'object', 'any', 'self'];

    /**
     * Opens a run, or returns the run already stored for the same session and request.
     *
     * The stored row is compared on playthrough, session, request, composition
     * id and revision, target id and kind, and the sorted effect versions.
     * That answer is the stored plan and its original expiry. It does not
     * read today's declaration, apply an effect, or write a narration.
     *
     * @param array<string, mixed> $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function admit(array $input, ?DateTimeImmutable $now = null): array
    {
        $request = self::parsedRun($input);
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $saved = Playthrough::withActivePlaythrough($request['playthrough_id'], static function () use ($request, $now): array {
            if (!Playthrough::companionCommentSessionMatches($request['playthrough_id'], $request['session_id'])) {
                return ['status' => 409, 'body' => ['error' => 'interact_session_mismatch']];
            }
            $supported = self::versionSet($request['effects_supported']);
            $identity = [
                'request_id' => $request['request_id'],
                'playthrough_id' => $request['playthrough_id'],
                'session_id' => $request['session_id'],
                'composition_id' => $request['composition_id'],
                'composition_rev' => $request['rev'],
                'target_rid' => $request['target_rid'],
                'target_kind' => $request['target_kind'],
                'effects_supported' => $supported,
            ];
            $stored = InteractRunDAO::findStored($identity);
            if ($stored !== null) {
                if ($stored['status'] === InteractRunDAO::MISMATCH) {
                    return ['status' => 409, 'body' => ['error' => 'interact_run_mismatch']];
                }

                return ['status' => 200, 'body' => self::runBody($stored['row'], $stored['status'])];
            }
            $composition = InteractCompositions::find($request['composition_id']);
            if ($composition === null) {
                return ['status' => 409, 'body' => ['error' => 'unknown_composition']];
            }
            if ($composition['rev'] !== $request['rev']) {
                return ['status' => 409, 'body' => ['error' => 'stale_rev']];
            }
            if ($composition['target'] !== $request['target_kind']) {
                return ['status' => 409, 'body' => ['error' => 'target_kind_mismatch']];
            }
            foreach ($composition['steps'] as $step) {
                $definition = InteractEffects::definition($step['effect']);
                if ($definition === null || ($request['effects_supported'][$step['effect']] ?? null) !== $definition['version']) {
                    return ['status' => 409, 'body' => ['error' => 'effect_undeclared']];
                }
            }
            $expiresAt = $now->modify('+' . (self::DEADLINE_S * count($composition['steps'])) . ' seconds');
            if (!$expiresAt instanceof DateTimeImmutable) {
                throw new \RuntimeException('The interact run deadline could not be calculated.');
            }
            $plan = [
                'composition_id' => $composition['id'],
                'rev' => $composition['rev'],
                'label' => $composition['label'],
                'target' => $composition['target'],
                'target_kind' => $request['target_kind'],
                'effects_supported' => $supported,
                'deadline_s' => self::DEADLINE_S,
                'failure_narration' => $composition['failure_narration'],
                'steps' => $composition['steps'],
            ];
            $stored = InteractRunDAO::insert($identity + [
                'run_id' => self::uuid4(),
                'plan' => self::json($plan),
                'created_at' => $now,
                'expires_at' => $expiresAt,
            ]);
            if ($stored['status'] === InteractRunDAO::MISMATCH) {
                return ['status' => 409, 'body' => ['error' => 'interact_run_mismatch']];
            }

            return ['status' => 200, 'body' => self::runBody($stored['row'], $stored['status'])];
        }, serializeDialogue: true);
        if (($saved['outcome'] ?? null) !== Playthrough::ACCEPTED) {
            return ['status' => 409, 'body' => ['error' => 'inactive_playthrough']];
        }

        return $saved['result'];
    }

    /**
     * Stores the game's per-step receipt, or returns the narration already stored for that run.
     *
     * Only database work happens here. The first stored receipt also returns
     * "recorded" (the run, its plan, the accepted steps and the narration) so
     * the route can hand it to InteractDelivery after the transaction; a
     * duplicate never does. The body's delivery block says none until then.
     *
     * @param array<string, mixed> $input
     * @return array{status: int, body: array<string, mixed>, recorded?: array<string, mixed>}
     */
    public static function record(array $input, ?DateTimeImmutable $now = null): array
    {
        $report = self::parsedReceipt($input);
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $saved = Playthrough::withActivePlaythrough($report['playthrough_id'], static function () use ($report, $now): array {
            $run = InteractRunDAO::lockRun($report['run_id']);
            if ($run === null || !self::runMatches($run, $report)) {
                return ['status' => 409, 'body' => ['error' => 'interact_receipt_mismatch']];
            }
            $plan = json_decode((string) $run['plan'], true);
            $planSteps = is_array($plan) ? ($plan['steps'] ?? null) : null;
            if (!is_array($plan) || !is_array($planSteps) || !is_string($plan['failure_narration'] ?? null)) {
                return ['status' => 409, 'body' => ['error' => 'interact_receipt_mismatch']];
            }
            $item = is_array($plan['item'] ?? null) ? $plan['item'] : null;
            $accepted = self::acceptSteps($planSteps, $report['steps'], $item);
            if ($accepted === null) {
                return ['status' => 409, 'body' => ['error' => 'interact_receipt_mismatch']];
            }
            $existing = InteractRunDAO::findReceipt($report['run_id']);
            if ($existing !== null) {
                return self::stepsEqual($existing['steps'], $accepted)
                    ? ['status' => 200, 'body' => self::receiptBody(InteractRunDAO::DUPLICATE, $existing['narration'])]
                    : ['status' => 409, 'body' => ['error' => 'interact_receipt_mismatch']];
            }
            if (!Playthrough::companionCommentSessionMatches($report['playthrough_id'], $report['session_id'])) {
                return ['status' => 409, 'body' => ['error' => 'interact_receipt_late']];
            }
            $expires = new DateTimeImmutable((string) $run['expires_at']);
            if ($now > $expires) {
                return ['status' => 409, 'body' => ['error' => 'interact_receipt_late']];
            }
            // A described action always gets a line, even when no step could be confirmed either way.
            $nothing = ($plan['composition_id'] ?? null) === self::FREETEXT_ID ? self::NOTHING_CONFIRMED : '';
            $narration = self::narrate($plan['failure_narration'], self::narrationSteps($planSteps, $accepted), $nothing);
            $stored = InteractRunDAO::insertReceipt($report['run_id'], self::json($accepted), self::json($narration), $now);
            if ($stored['status'] === InteractRunDAO::MISMATCH) {
                return ['status' => 409, 'body' => ['error' => 'interact_receipt_mismatch']];
            }
            $answer = ['status' => 200, 'body' => self::receiptBody($stored['status'], $stored['narration'])];
            if ($stored['status'] === InteractRunDAO::RECORDED) {
                // Only the first receipt is told, context, narration and reaction, after this transaction.
                $answer['recorded'] = [
                    'run_id' => $report['run_id'],
                    'playthrough_id' => $report['playthrough_id'],
                    'session_id' => $report['session_id'],
                    'target_rid' => $report['target_rid'],
                    'plan' => $plan,
                    'steps' => $accepted,
                    'narration' => $stored['narration'],
                ];
            }

            return $answer;
        }, serializeDialogue: true);
        if (($saved['outcome'] ?? null) !== Playthrough::ACCEPTED) {
            return ['status' => 409, 'body' => ['error' => 'inactive_playthrough']];
        }

        return $saved['result'];
    }

    /**
     * Builds the bounded narration for one stored plan and its outcomes.
     *
     * Skipped, expired, unknown and refused steps add no line. A refusal is not
     * a failed effect. Every step failed uses the composition failure line. A
     * mix uses the success line of an applied step and the failure line of a
     * failed step. A free-text plan with no step at all uses its failure line.
     * When steps ran but none adds a line (all refused, skipped, expired or
     * unknown), $nothingLine is said instead, if given: it claims no effect.
     *
     * @param list<array{outcome: string, narration: string, failure_narration: string}> $steps
     * @return array{text: string, parts: list<string>}
     */
    public static function narrate(string $failureNarration, array $steps, string $nothingLine = ''): array
    {
        $outcomes = array_column($steps, 'outcome');
        $allApplied = $steps !== [] && count(array_filter(
            $outcomes,
            static fn (mixed $outcome): bool => $outcome === 'applied'
        )) === count($steps);
        $allFailed = $steps !== [] && count(array_filter(
            $outcomes,
            static fn (mixed $outcome): bool => $outcome === 'failed'
        )) === count($steps);
        $parts = [];
        if ($steps === []) {
            if ($failureNarration !== '') {
                $parts[] = $failureNarration;
            }
        } elseif ($allApplied) {
            foreach ($steps as $step) {
                $parts[] = $step['narration'];
            }
        } elseif ($allFailed) {
            if ($failureNarration !== '') {
                $parts[] = $failureNarration;
            }
        } else {
            foreach ($steps as $step) {
                if ($step['outcome'] === 'applied') {
                    $parts[] = $step['narration'];
                } elseif ($step['outcome'] === 'failed') {
                    $parts[] = $step['failure_narration'];
                }
            }
        }
        $parts = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
        if ($parts === [] && $steps !== [] && $nothingLine !== '') {
            $parts[] = $nothingLine;
        }
        while (count($parts) > self::MAX_NARRATION_PARTS) {
            array_pop($parts);
        }
        while (count($parts) > 1 && strlen(implode("\n", $parts)) > self::MAX_NARRATION_BYTES) {
            array_pop($parts);
        }
        $text = implode("\n", $parts);
        if (strlen($text) > self::MAX_NARRATION_BYTES) {
            $text = self::clipBytes($text, self::MAX_NARRATION_BYTES);
            $parts = $text === '' ? [] : [$text];
        }

        return ['text' => $text, 'parts' => array_values($parts)];
    }

    /**
     * Lists the recorded outcome of each step for the context event and the reaction prompt.
     *
     * Each row is {effect, outcome}. A plugin action step adds source
     * (plugin_reported when the handler gave a plugin_* reason, else native)
     * and its reason; a step a recipe expanded into adds recipe.
     *
     * @param array<mixed> $planSteps
     * @param list<array<string, mixed>> $accepted
     * @return list<array<string, string>>
     */
    public static function outcomes(array $planSteps, array $accepted): array
    {
        $rows = [];
        foreach ($accepted as $index => $step) {
            $row = ['effect' => (string) $step['effect'], 'outcome' => (string) $step['outcome']];
            $planStep = $planSteps[$index] ?? null;
            if (is_array($planStep) && InteractPlugins::isPluginStep($planStep)) {
                $reason = is_string($step['reason'] ?? null) ? $step['reason'] : '';
                $row['source'] = str_starts_with($reason, 'plugin_') ? 'plugin_reported' : 'native';
                if ($reason !== '') {
                    $row['reason'] = $reason;
                }
            }
            if (is_array($planStep) && is_string($planStep['recipe'] ?? null)) {
                $row['recipe'] = $planStep['recipe'];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{request_id: string, playthrough_id: string, session_id: string, composition_id: string, rev: int, target_rid: string, target_kind: string, effects_supported: array<string, int>}
     */
    private static function parsedRun(array $input): array
    {
        $allowed = [
            'composition_id', 'rev', 'playthrough_id', 'session_id', 'target_rid',
            'target_kind', 'effects_supported', 'request_id',
        ];
        if (array_diff(array_keys($input), $allowed) !== [] || array_diff($allowed, array_keys($input)) !== []) {
            throw new InvalidArgumentException('The interact run has unexpected or missing fields.');
        }
        $compositionId = $input['composition_id'];
        if (!is_string($compositionId) || preg_match(InteractCompositions::ID_PATTERN, $compositionId) !== 1) {
            throw new InvalidArgumentException('The composition id is not usable.');
        }
        if (!is_int($input['rev']) || $input['rev'] < 1 || $input['rev'] > 2147483647) {
            throw new InvalidArgumentException('The composition revision is not usable.');
        }
        if (!is_string($input['target_kind']) || !in_array($input['target_kind'], self::TARGETS, true)) {
            throw new InvalidArgumentException('The target kind is not usable.');
        }

        return [
            'request_id' => self::uuid($input['request_id'], 'request_id'),
            'playthrough_id' => self::uuid($input['playthrough_id'], 'playthrough_id'),
            'session_id' => self::uuid($input['session_id'], 'session_id'),
            'composition_id' => $compositionId,
            'rev' => $input['rev'],
            'target_rid' => self::form($input['target_rid'], 'target_rid'),
            'target_kind' => $input['target_kind'],
            'effects_supported' => self::supportedEffects($input['effects_supported']),
        ];
    }

    /**
     * Keeps versions for effects this server registers.
     *
     * A well-formed name that is not registered is ignored. Admission still
     * requires each step to be present here at that effect's registered
     * version. A bad entry is refused. Names follow the receipt effect bound
     * of 64 bytes, and the list holds at most MAX_SUPPORTED_EFFECTS entries.
     *
     * @param mixed $supported
     * @return array<string, int>
     */
    public static function supportedEffects(mixed $supported): array
    {
        if (!is_array($supported) || !array_is_list($supported) || count($supported) > self::MAX_SUPPORTED_EFFECTS) {
            throw new InvalidArgumentException('The supported effects are not a short list.');
        }
        $effects = [];
        foreach ($supported as $entry) {
            if (!is_array($entry) || array_diff(['name', 'v'], array_keys($entry)) !== []
                || array_diff(array_keys($entry), ['name', 'v']) !== []) {
                throw new InvalidArgumentException('A supported effect must name itself and its version.');
            }
            $name = $entry['name'];
            if (!is_string($name) || $name === '' || strlen($name) > 64 || isset($effects[$name])) {
                throw new InvalidArgumentException('A supported effect is not registered.');
            }
            if (!is_int($entry['v']) || $entry['v'] < 1) {
                throw new InvalidArgumentException('A supported effect version is not usable.');
            }
            if (InteractEffects::definition($name) === null) {
                continue;
            }
            $effects[$name] = $entry['v'];
        }

        return $effects;
    }

    /**
     * Sorts one supported-effect map into the list a stored run compares.
     *
     * @param array<string, int> $effects
     * @return list<array{name: string, v: int}>
     */
    public static function versionSet(array $effects): array
    {
        ksort($effects, SORT_STRING);
        $supported = [];
        foreach ($effects as $name => $version) {
            $supported[] = ['name' => $name, 'v' => $version];
        }

        return $supported;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{run_id: string, request_id: string, session_id: string, playthrough_id: string, target_rid: string, steps: list<array{index: int, effect: string, outcome: string, reason: ?string, observed: ?array<string, mixed>, source: ?string}>}
     */
    private static function parsedReceipt(array $input): array
    {
        $allowed = ['run_id', 'request_id', 'session_id', 'playthrough_id', 'target_rid', 'steps'];
        if (array_diff(array_keys($input), $allowed) !== [] || array_diff($allowed, array_keys($input)) !== []) {
            throw new InvalidArgumentException('The interact receipt has unexpected or missing fields.');
        }
        $steps = $input['steps'];
        if (!is_array($steps) || !array_is_list($steps) || count($steps) > InteractCompositions::MAX_STEPS) {
            throw new InvalidArgumentException('The interact receipt steps are not a short list.');
        }
        $parsed = [];
        foreach ($steps as $step) {
            if (!is_array($step)) {
                throw new InvalidArgumentException('An interact receipt step must be an object.');
            }
            $stepAllowed = ['index', 'effect', 'outcome', 'reason', 'observed', 'source'];
            if (array_diff(array_keys($step), $stepAllowed) !== []
                || array_diff(['index', 'effect', 'outcome'], array_keys($step)) !== []) {
                throw new InvalidArgumentException('An interact receipt step has unexpected or missing fields.');
            }
            if (!is_int($step['index']) || $step['index'] < 0 || $step['index'] > 4) {
                throw new InvalidArgumentException('An interact receipt step index is not usable.');
            }
            if (!is_string($step['effect']) || $step['effect'] === '' || strlen($step['effect']) > 64) {
                throw new InvalidArgumentException('An interact receipt step effect is not usable.');
            }
            if (!is_string($step['outcome']) || !in_array($step['outcome'], self::OUTCOMES, true)) {
                throw new InvalidArgumentException('An interact receipt step outcome is not usable.');
            }
            $reason = null;
            if (array_key_exists('reason', $step)) {
                $reason = $step['reason'];
                if (!is_string($reason) || preg_match(self::REASON_PATTERN, $reason) !== 1) {
                    throw new InvalidArgumentException('An interact receipt reason must be a short code.');
                }
            }
            // Who wrote a plugin step's result; checked against the plan later, never stored.
            $source = $step['source'] ?? null;
            if ($source !== null && $source !== 'plugin_reported' && $source !== 'native') {
                throw new InvalidArgumentException('An interact receipt source must be plugin_reported or native.');
            }
            $observed = null;
            if (array_key_exists('observed', $step)) {
                if ($step['outcome'] !== 'applied') {
                    throw new InvalidArgumentException('Only an applied step carries observed evidence.');
                }
                $observed = self::observed($step['observed']);
            }
            $parsed[] = [
                'index' => $step['index'],
                'effect' => $step['effect'],
                'outcome' => $step['outcome'],
                'reason' => $reason,
                'observed' => $observed,
                'source' => $source,
            ];
        }

        return [
            'run_id' => self::uuid($input['run_id'], 'run_id'),
            'request_id' => self::uuid($input['request_id'], 'request_id'),
            'session_id' => self::uuid($input['session_id'], 'session_id'),
            'playthrough_id' => self::uuid($input['playthrough_id'], 'playthrough_id'),
            'target_rid' => self::form($input['target_rid'], 'target_rid'),
            'steps' => $parsed,
        ];
    }

    /**
     * Reads one evidence object by its kind, with exactly that kind's fields and finite numbers.
     *
     * An object without kind is the first-wave restore shape {av, before, after}.
     * Whether the evidence fits the planned effect is checked later, against
     * the stored plan (InteractEffects::acceptedEvidence()).
     *
     * @return array<string, mixed>
     */
    private static function observed(mixed $observed): array
    {
        if (!is_array($observed) || array_is_list($observed)) {
            throw new InvalidArgumentException('Observed evidence must be an object.');
        }
        $kind = $observed['kind'] ?? null;
        $fields = match ($kind) {
            null, 'actor_value' => ['av', 'before', 'after'],
            'active_effect' => ['effect', 'present', 'duration'],
            'state' => ['field', 'before', 'after'],
            'inventory' => ['base_rid', 'owner', 'before', 'after'],
            'position' => ['distance', 'angle'],
            'visual' => ['shader'],
            'none' => [],
            default => throw new InvalidArgumentException('The observed evidence kind is not usable.'),
        };
        if ($kind !== null) {
            $fields[] = 'kind';
        }
        if (array_diff($fields, array_keys($observed)) !== [] || array_diff(array_keys($observed), $fields) !== []) {
            throw new InvalidArgumentException('Observed evidence has unexpected or missing fields.');
        }
        foreach ($observed as $field => $value) {
            if (is_string($value)) {
                if ($value === '' || strlen($value) > 64) {
                    throw new InvalidArgumentException("The observed {$field} is not usable.");
                }
                continue;
            }
            if (is_bool($value)) {
                continue;
            }
            if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
                throw new InvalidArgumentException('The observed evidence holds a value that is not a finite number.');
            }
        }
        if ($kind === 'state' && !in_array($observed['field'], InteractEffects::STATE_FIELDS, true)) {
            throw new InvalidArgumentException('The observed state field is not usable.');
        }
        if ($kind === 'inventory' && !in_array($observed['owner'], InteractEffects::INVENTORY_OWNERS, true)) {
            throw new InvalidArgumentException('The observed inventory owner is not usable.');
        }

        return $observed;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{run_id: string, request_id: string, session_id: string, playthrough_id: string, target_rid: string} $report
     */
    private static function runMatches(array $row, array $report): bool
    {
        return strtolower((string) $row['request_id']) === $report['request_id']
            && strtolower((string) $row['session_id']) === $report['session_id']
            && strtolower((string) $row['playthrough_id']) === $report['playthrough_id']
            && (string) $row['target_rid'] === $report['target_rid'];
    }

    /**
     * Returns the canonical steps, or null when the report does not match the stored plan.
     *
     * An applied step needs evidence of the kind its effect accepts, moving the
     * way the effect works (InteractEffects::acceptedEvidence()). A free-text
     * plan with no step matches only an empty report.
     *
     * @param array<mixed> $planSteps
     * @param list<array{index: int, effect: string, outcome: string, reason: ?string, observed: ?array<string, mixed>, source: ?string}> $reportSteps
     * @param array<string, mixed>|null $item The item the plan named, or null.
     * @return list<array{index: int, effect: string, outcome: string, reason: ?string, observed: ?array<string, mixed>}>|null
     */
    private static function acceptSteps(array $planSteps, array $reportSteps, ?array $item = null): ?array
    {
        if (!array_is_list($planSteps) || count($planSteps) !== count($reportSteps)) {
            return null;
        }
        $canonical = [];
        $outcomes = [];
        $cautious = [];
        foreach ($planSteps as $index => $planStep) {
            if (!is_array($planStep) || !is_string($planStep['effect'] ?? null) || self::number($planStep['value'] ?? null) === null) {
                return null;
            }
            $requires = $planStep['requires'] ?? null;
            if (!is_array($requires)) {
                return null;
            }
            $report = $reportSteps[$index];
            if ($report['index'] !== $index || $report['effect'] !== $planStep['effect']) {
                return null;
            }
            // A plugin's own report of success counts as done; a game that still treats it as
            // uncertain may skip what follows it instead, so either answer is accepted there.
            $mustSkip = self::mustSkip($outcomes, $requires);
            $maySkip = $mustSkip || self::mustSkip($cautious, $requires);
            $skipped = $report['outcome'] === 'skipped';
            if (($mustSkip && !$skipped) || ($skipped && !$maySkip)) {
                return null;
            }
            $observed = null;
            if (InteractPlugins::isPluginStep($planStep)) {
                // A plugin step never carries evidence; it keeps the plugin labelling of its outcome.
                if (!InteractPlugins::receiptFits($report['outcome'], $report['reason']) || $report['observed'] !== null
                    || !InteractPlugins::sourceFits($report['source'] ?? null, $report['reason'])) {
                    return null;
                }
            } elseif (($report['source'] ?? null) !== null) {
                // Only a plugin step names who reported it.
                return null;
            } elseif ($report['outcome'] === 'applied') {
                $observed = InteractEffects::acceptedEvidence($planStep, $report['observed'], $item);
                if ($observed === null) {
                    return null;
                }
            }
            // The plugin's own report of success lets later steps run, as an applied step does.
            $outcomes[] = InteractPlugins::reportedSuccess($planStep, $report['outcome'], $report['reason']) ? 'applied' : $report['outcome'];
            $cautious[] = $report['outcome'];
            $canonical[] = [
                'index' => $index,
                'effect' => $planStep['effect'],
                'outcome' => $report['outcome'],
                'reason' => $report['reason'],
                'observed' => $observed,
            ];
        }

        return $canonical;
    }

    /**
     * @param list<string> $prior
     * @param array<mixed> $requires
     */
    private static function mustSkip(array $prior, array $requires): bool
    {
        foreach ($prior as $outcome) {
            if ($outcome === 'expired' || $outcome === 'unknown') {
                return true;
            }
        }
        foreach ($requires as $dependency) {
            if (!is_int($dependency) || ($prior[$dependency] ?? null) !== 'applied') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $planSteps
     * @param list<array{outcome: string}> $accepted
     * @return list<array{outcome: string, narration: string, failure_narration: string}>
     */
    private static function narrationSteps(array $planSteps, array $accepted): array
    {
        $steps = [];
        foreach ($accepted as $index => $step) {
            $planStep = $planSteps[$index];
            // A plugin's own report of success is narrated as the plugin reported it.
            $reported = is_array($planStep) && InteractPlugins::reportedSuccess($planStep, $step['outcome'], $step['reason'] ?? null);
            $steps[] = [
                'outcome' => $reported ? 'applied' : $step['outcome'],
                'narration' => is_array($planStep) && is_string($planStep['narration'] ?? null) ? $planStep['narration'] : '',
                'failure_narration' => is_array($planStep) && is_string($planStep['failure_narration'] ?? null) ? $planStep['failure_narration'] : '',
            ];
        }

        return $steps;
    }

    /**
     * @param list<array<string, mixed>> $stored
     * @param list<array<string, mixed>> $expected
     */
    private static function stepsEqual(array $stored, array $expected): bool
    {
        if (count($stored) !== count($expected)) {
            return false;
        }
        foreach ($expected as $index => $step) {
            $row = $stored[$index] ?? null;
            if (!is_array($row)) {
                return false;
            }
            $reason = $row['reason'] ?? null;
            if ((int) ($row['index'] ?? -1) !== $step['index']
                || (string) ($row['effect'] ?? '') !== $step['effect']
                || (string) ($row['outcome'] ?? '') !== $step['outcome']
                || ($reason === null ? null : (string) $reason) !== $step['reason']
                || !self::observedEqual($row['observed'] ?? null, $step['observed'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Compares stored evidence with expected evidence field by field; numbers compare in their canonical form.
     *
     * @param array<string, mixed>|null $expected
     */
    private static function observedEqual(mixed $stored, ?array $expected): bool
    {
        if ($expected === null) {
            return $stored === null;
        }
        if (!is_array($stored) || count($stored) !== count($expected)) {
            return false;
        }
        foreach ($expected as $field => $value) {
            if (!array_key_exists($field, $stored)) {
                return false;
            }
            $storedValue = $stored[$field];
            if (is_int($value) || is_float($value)) {
                if (self::number($storedValue) !== InteractEffects::canonicalNumber($value)) {
                    return false;
                }
            } elseif ($storedValue !== $value) {
                return false;
            }
        }

        return true;
    }

    private static function number(mixed $value): int|float|null
    {
        if (is_int($value) || (is_float($value) && is_finite($value))) {
            return InteractEffects::canonicalNumber($value);
        }
        if (is_string($value) && is_numeric($value)) {
            return InteractEffects::canonicalNumber((float) $value);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function runBody(array $row, string $status): array
    {
        $plan = json_decode((string) $row['plan'], true);
        $steps = [];
        foreach (is_array($plan) && is_array($plan['steps'] ?? null) ? $plan['steps'] : [] as $step) {
            if (is_array($step)) {
                $steps[] = self::wireStep($step);
            }
        }
        $body = [
            'type' => 'interact.composition_run',
            'status' => $status,
            'run_id' => strtolower((string) $row['run_id']),
            'steps' => $steps,
            'deadline_s' => is_array($plan) ? (int) ($plan['deadline_s'] ?? self::DEADLINE_S) : self::DEADLINE_S,
            'expires_at' => self::wireTime(new DateTimeImmutable((string) $row['expires_at'])),
        ];
        // A free-text plan answers under its own type, with the line the server narrates when nothing works.
        if ((string) $row['composition_id'] === self::FREETEXT_ID) {
            $body['type'] = 'interact.plan_run';
            // A new plan is "created" (contract section 3); a repeated request stays "duplicate".
            $body['status'] = $status === InteractRunDAO::RECORDED ? 'created' : $status;
            $body['failure_narration'] = is_array($plan) && is_string($plan['failure_narration'] ?? null) ? $plan['failure_narration'] : '';
        }

        return $body;
    }

    /**
     * Shapes one stored plan step for the game, echoing the effect's bounds from the registry.
     *
     * A composition step has no duration, direction or axis; it answers 0 and
     * empty strings. A plugin action step answers its declared min, max and
     * whole and adds plugin_rev. Narration lines stay on the server.
     *
     * @param array<string, mixed> $step
     * @return array<string, mixed>
     */
    private static function wireStep(array $step): array
    {
        if (InteractPlugins::isPluginStep($step)) {
            // A plugin action echoes the bounds and the registration revision it was planned against.
            return [
                'index' => $step['index'],
                'effect' => $step['effect'],
                'value' => $step['value'],
                'requires' => $step['requires'],
                'alive' => $step['alive'],
                'duration' => 0,
                'direction' => '',
                'axis' => '',
                'min' => $step['plugin']['min'],
                'max' => $step['plugin']['max'],
                'whole' => $step['plugin']['whole'],
            ] + (is_int($step['plugin']['rev'] ?? null) ? ['plugin_rev' => $step['plugin']['rev']] : []);
        }
        $definition = InteractEffects::definition(is_string($step['effect'] ?? null) ? $step['effect'] : '');

        return [
            'index' => $step['index'],
            'effect' => $step['effect'],
            'value' => $step['value'],
            'requires' => $step['requires'],
            'alive' => $step['alive'],
            'duration' => is_int($step['duration'] ?? null) ? $step['duration'] : 0,
            'direction' => is_string($step['direction'] ?? null) ? $step['direction'] : '',
            'axis' => is_string($step['axis'] ?? null) ? $step['axis'] : '',
            'min' => $definition['min'] ?? 0,
            'max' => $definition['max'] ?? 0,
            'whole' => $definition['whole'] ?? true,
        ];
    }

    /**
     * Answers one stored receipt; delivery says none until InteractDelivery has started something.
     *
     * @param array{text: string, parts: list<string>} $narration
     * @return array<string, mixed>
     */
    private static function receiptBody(string $status, array $narration): array
    {
        return [
            'type' => 'interact.composition_receipt',
            'status' => $status,
            'narration' => $narration,
            'delivery' => self::NO_DELIVERY,
        ];
    }

    /**
     * Returns the free-text run already stored for this session and request, or null when none exists.
     *
     * Runs inside the caller's active-playthrough transaction, before the planner is asked.
     * A stored row whose immutable fields differ is refused as interact_run_mismatch.
     *
     * @param array{request_id: string, playthrough_id: string, session_id: string, composition_id: string, composition_rev: int, target_rid: string, target_kind: string, effects_supported: list<array{name: string, v: int}>, request_digest?: string} $identity
     * @return array{status: int, body: array<string, mixed>}|null
     */
    public static function storedPlan(array $identity): ?array
    {
        $stored = InteractRunDAO::findStored($identity);
        if ($stored === null) {
            return null;
        }
        if ($stored['status'] === InteractRunDAO::MISMATCH) {
            return ['status' => 409, 'body' => ['error' => 'interact_run_mismatch']];
        }

        return ['status' => 200, 'body' => self::runBody($stored['row'], $stored['status'])];
    }

    /**
     * Stores one validated free-text plan as a run and answers it; a concurrent first insert wins.
     *
     * $plan holds the steps (with their narration), the failure line, the
     * intent, the item and the magic choice. Its deadline is DEADLINE_S per
     * step, and one DEADLINE_S for a plan with no step.
     *
     * @param array{request_id: string, playthrough_id: string, session_id: string, composition_id: string, composition_rev: int, target_rid: string, target_kind: string, effects_supported: list<array{name: string, v: int}>, request_digest?: string} $identity
     * @param array<string, mixed> $plan
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function insertPlan(array $identity, array $plan, DateTimeImmutable $now): array
    {
        $count = is_array($plan['steps'] ?? null) ? count($plan['steps']) : 0;
        $expiresAt = $now->modify('+' . (self::DEADLINE_S * max(1, $count)) . ' seconds');
        if (!$expiresAt instanceof DateTimeImmutable) {
            throw new \RuntimeException('The interact plan deadline could not be calculated.');
        }
        $stored = InteractRunDAO::insert($identity + [
            'run_id' => self::uuid4(),
            'plan' => self::json($plan + [
                'composition_id' => $identity['composition_id'],
                'rev' => $identity['composition_rev'],
                'target_kind' => $identity['target_kind'],
                'effects_supported' => $identity['effects_supported'],
                'deadline_s' => self::DEADLINE_S,
                'request_digest' => $identity['request_digest'] ?? null,
            ]),
            'created_at' => $now,
            'expires_at' => $expiresAt,
        ]);
        if ($stored['status'] === InteractRunDAO::MISMATCH) {
            return ['status' => 409, 'body' => ['error' => 'interact_run_mismatch']];
        }

        return ['status' => 200, 'body' => self::runBody($stored['row'], $stored['status'])];
    }

    private static function wireTime(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * @param array<mixed> $value
     */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function clipBytes(string $text, int $max): string
    {
        if (strlen($text) <= $max) {
            return $text;
        }
        $text = substr($text, 0, $max);
        while ($text !== '' && (ord($text[strlen($text) - 1]) & 0xC0) === 0x80) {
            $text = substr($text, 0, -1);
        }
        if ($text !== '' && (ord($text[strlen($text) - 1]) & 0xC0) === 0xC0) {
            $text = substr($text, 0, -1);
        }

        return $text;
    }

    private static function uuid(mixed $value, string $field): string
    {
        $uuid = is_string($value) ? strtolower(trim($value)) : '';
        if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
            throw new InvalidArgumentException("The {$field} field must be a UUID.");
        }

        return $uuid;
    }

    private static function form(mixed $value, string $field): string
    {
        $form = is_string($value) ? strtoupper(trim($value)) : '';
        if (preg_match('/^[0-9A-F]{8}$/', $form) !== 1 || $form === '00000000') {
            throw new InvalidArgumentException("The {$field} field must be an 8-digit form id.");
        }

        return $form;
    }

    private static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
            . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }
}
