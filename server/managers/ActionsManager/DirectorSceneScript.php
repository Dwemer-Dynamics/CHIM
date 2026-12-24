<?php

/**
 * Checks a Director model's scene and turns it into the plan the game is allowed to read.
 *
 * The cast and each actor's actions were frozen at admission. The planning
 * prompt lists those leaves. When one speaker's own catalog has two or more
 * modes of a donor group, that speaker's summaries are labeled with the
 * selector and mode. Another speaker is not consulted. The model may only use
 * the frozen speaker ids, and the plan still binds the leaf action to the
 * admitted runtime id and character id. The queue action carries no parameters
 * and no command text. A targeted action keeps its normalized fields on the
 * stored plan only, and publishes target_rid for the client check. A sealed
 * room quote keeps room_offer on the stored plan and publishes cost_gold.
 * Each line carries an instruction for its speaker, not words to speak; DirectorScenePerformance has every NPC
 * write its own line from it. Any line may be addressed to the player.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\TypedChoice;
use Closure;
use InvalidArgumentException;

final class DirectorSceneScript
{
    public const SCHEMA = 'chim.director_scene.plan.v1';
    public const MESSAGE_TYPE = 'dialogue.director.scene';
    public const PLAYER = 'player';
    public const MAX_ACTORS = 6;
    public const MAX_LINES = 5;
    public const MAX_ACTIONS = 3;
    public const MAX_LINE_CHARS = 600;

    /** Keys that would carry a command, a script, or another actor's private data. */
    private const FORBIDDEN_KEYS = [
        'arguments', 'parameters', 'command', 'command_name', 'script', 'raw', 'console',
        'papyrus', 'authority', 'dispatch', 'action_source', 'memory', 'memories',
        'biography', 'inventory', 'prompt',
    ];

    /** Normalized dialogue.action fields kept on the stored plan and removed from the queue copy. */
    public const STORED_FIELDS = 'fields';

    /**
     * Builds the public plan. A problem rejects the whole scene.
     *
     * @param list<array{token: string, order: int, rid: string, character_id: int, name: string}> $cast
     * @param array<string, list<string>> $catalogs Speaker token => action ids frozen for that actor.
     * @param array<string, mixed> $model
     * @param array<string, array<string, list<array<string, mixed>>>> $evidence Speaker token => action id => frozen targets.
     * @param array<string, int> $sealedFees Speaker token => fee freezeFee() kept for that actor.
     * @return array<string, mixed>
     */
    public static function assemble(
        string $planId,
        string $playthroughId,
        string $sessionId,
        array $cast,
        array $catalogs,
        array $model,
        array $evidence = [],
        array $sealedFees = [],
        bool $spectating = false,
    ): array {
        if (array_keys($model) !== ['lines', 'actions'] && array_keys($model) !== ['actions', 'lines']) {
            $allowed = ['lines' => true, 'actions' => true];
            foreach (array_keys($model) as $key) {
                if (!isset($allowed[$key]) || in_array($key, self::FORBIDDEN_KEYS, true)) {
                    throw new InvalidArgumentException('The scene contains a field the plan cannot carry.');
                }
            }
            if (!isset($model['lines'], $model['actions'])) {
                throw new InvalidArgumentException('The scene needs lines and actions.');
            }
        }
        $lines = $model['lines'];
        $actions = $model['actions'];
        if (!is_array($lines) || !array_is_list($lines) || count($lines) < 1
            || count($lines) > self::MAX_LINES
            || !is_array($actions) || !array_is_list($actions) || count($actions) > self::MAX_ACTIONS) {
            throw new InvalidArgumentException('The scene has too many lines or actions, or too few lines.');
        }

        $byToken = [];
        foreach ($cast as $actor) {
            $byToken[$actor['token']] = $actor;
        }
        $kept = [];
        foreach ($lines as $index => $line) {
            $kept[] = self::line($line, $index + 1, $byToken, $spectating);
        }

        $boundActions = [];
        $rentalOffered = false;
        foreach ($actions as $action) {
            $bound = self::action($action, $kept, $byToken, $catalogs, $evidence, $planId, $sealedFees);
            if ($bound['action'] === RentRoomAction::ACTION) {
                if ($rentalOffered) {
                    throw new InvalidArgumentException('A Director scene can prepare only one room rental.');
                }
                $rentalOffered = true;
            }
            $boundActions[] = $bound;
        }

        $publicCast = [];
        foreach ($cast as $actor) {
            $publicCast[] = [
                'order' => $actor['order'],
                'rid' => $actor['rid'],
                'character_id' => $actor['character_id'],
                'name' => $actor['name'],
            ];
        }

        return [
            'type' => self::MESSAGE_TYPE,
            'schema' => self::SCHEMA,
            'plan_id' => $planId,
            'chain_id' => $planId,
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
            'cast' => $publicCast,
            'lines' => $kept,
            'actions' => $boundActions,
        ];
    }

    /**
     * Lists one frozen speaker's actions for the planning prompt.
     *
     * The catalog is the action ids already offered and validated for this speaker.
     * Donor groups are read from that list alone. Two or more modes label the
     * summary this speaker would already have been shown. One mode leaves that
     * summary unchanged. The action id stays the leaf.
     *
     * @param list<string> $catalog
     * @param array<string, list<array<string, mixed>>> $evidence Action id => frozen target rows.
     * @param array<string, mixed>|null $rentPolicy Effective rent policy for this speaker, when a fee was kept.
     * @param array<string, mixed>|null $sleepPolicy Effective Go To Sleep policy for this speaker, when sleep was offered.
     * @return list<array<string, mixed>>
     */
    public static function plannerActions(
        array $catalog,
        array $evidence,
        ?array $rentPolicy,
        ?array $sleepPolicy,
    ): array {
        // Another speaker's leaves are not in this catalog, so they cannot open a group.
        $active = ActionGroups::active($catalog);
        $listed = [];
        foreach ($catalog as $action) {
            $entry = ['action' => $action, 'summary' => DirectorSceneCatalog::summary($action)];
            if ($action === RentRoomAction::ACTION && is_array($rentPolicy)) {
                $entry['summary'] = DialogueActions::summaryOf(
                    RentRoomAction::withPolicy(RentRoomAction::actions()[0], $rentPolicy)
                );
            }
            if ($action === CompanionOrders::SLEEP_ACTION && is_array($sleepPolicy)) {
                $sleepRow = ActionRegistry::find(CompanionOrders::SLEEP_ACTION)?->promptRow;
                if (is_array($sleepRow)) {
                    $entry['summary'] = DialogueActions::summaryOf(
                        CompanionOrders::withPolicy($sleepRow, $sleepPolicy)
                    );
                }
            }
            $rows = $evidence[$action] ?? null;
            if (is_array($rows) && $rows !== []) {
                $names = [];
                foreach ($rows as $candidate) {
                    if (is_array($candidate) && is_string($candidate['name'] ?? null)) {
                        $names[] = $candidate['name'];
                    }
                }
                $entry['summary'] .= ' Name one of these targets exactly: ' . implode(', ', $names) . '.';
                $entry['arguments'] = ['target' => 'One exact target name from this speaker\'s list.'];
            }
            // Policy text and target names are already in the summary. The label only prefixes them.
            $entry['summary'] = ActionGroups::facing($action, $entry['summary'], $active);
            $listed[] = $entry;
        }

        return $listed;
    }

    /** Requires the decision model to approve every validated scene action before any can reach the game. */
    public static function approvesActions(
        array $actions,
        array $cast,
        array $evidence,
        string $instruction,
        ?TypedChoice $service,
        ?Closure $cancelWhen = null
    ): bool {
        if ($service === null || $actions === [] || ($cancelWhen !== null && $cancelWhen())) {
            return false;
        }
        $proposals = [];
        $byRid = array_column($cast, null, 'rid');
        foreach ($actions as $action) {
            $actor = $byRid[$action['speaker_rid']];
            $proposal = ['actor' => $actor['name'], 'action' => DirectorSceneCatalog::summary($action['action'])];
            if (isset($action['target_rid'])) {
                $candidates = $evidence[$actor['token']][$action['action']] ?? [];
                $targets = array_column($candidates, 'name', 'rid');
                $proposal['target'] = $targets[$action['target_rid']] ?? null;
                if ($proposal['target'] === null) {
                    return false;
                }
            }
            $proposals[] = $proposal;
        }
        $choice = $service->choose(new ChoiceQuestion(
            purpose: 'director.scene_actions',
            instruction: 'Approve only if every action and target is explicitly authorized by the player direction. Scene improvisation alone does not authorize a game action.',
            context: ['direction' => $instruction, 'actions' => $proposals],
            options: [['id' => 'approve', 'description' => 'The player explicitly authorized every proposed action.']],
            fallback: ChoiceQuestion::NONE,
            allowNone: true,
            cancelWhen: $cancelWhen,
            noneDescription: 'At least one proposed action or target was not explicitly authorized by the direction.',
        ));

        return $choice->isFromModel() && $choice->chosen === 'approve' && ($cancelWhen === null || !$cancelWhen());
    }

    /**
     * Returns the provider JSON schema for this frozen cast and action list.
     *
     * The server still checks the reply. The schema only tells the model which ids exist.
     *
     * $typedSpeakers limits a targeted action to the actors who were offered it.
     * An empty map keeps the argument-free action object this route already sends.
     *
     * @param list<string> $speakerIds
     * @param list<string> $actionIds
     * @param array<string, list<string>> $typedSpeakers Action id => speaker tokens.
     * @return array<string, mixed>
     */
    public static function responseSchema(array $speakerIds, array $actionIds, array $typedSpeakers = [], bool $spectating = false): array
    {
        // In spectator mode the player is not there; a cast of one still needs a listener, and its line stays the player's.
        $listeners = $spectating && count($speakerIds) > 1 ? $speakerIds : array_values(array_unique([...$speakerIds, self::PLAYER]));
        $actionItem = self::actionSchema($speakerIds, $actionIds, $typedSpeakers);

        return [
            'name' => 'director_scene_plan',
            'strict' => false,
            'schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'lines' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => self::MAX_LINES,
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => [
                                'speaker' => ['type' => 'string', 'enum' => $speakerIds],
                                'listener' => ['type' => 'string', 'enum' => $listeners],
                                'instruction' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_LINE_CHARS],
                            ],
                            'required' => ['speaker', 'listener', 'instruction'],
                        ],
                    ],
                    'actions' => [
                        'type' => 'array',
                        'maxItems' => ($actionIds === [] && $typedSpeakers === []) ? 0 : self::MAX_ACTIONS,
                        'items' => $actionItem,
                    ],
                ],
                'required' => ['lines', 'actions'],
            ],
        ];
    }

    /**
     * Checks one planned line and binds it to the admitted actor.
     *
     * In spectator mode a line to the player or to oneself goes to the next actor of the cast instead, when there is one.
     *
     * @param array<string, array{token: string, order: int, rid: string, character_id: int, name: string}> $byToken
     * @return array<string, mixed>
     */
    private static function line(mixed $line, int $number, array $byToken, bool $spectating = false): array
    {
        if (!is_array($line) || array_is_list($line)) {
            throw new InvalidArgumentException("Director scene line {$number} is not an object.");
        }
        foreach (array_keys($line) as $key) {
            if (!in_array($key, ['speaker', 'listener', 'instruction'], true) || in_array($key, self::FORBIDDEN_KEYS, true)) {
                throw new InvalidArgumentException('The scene contains a field the plan cannot carry.');
            }
        }
        $speaker = $line['speaker'] ?? null;
        $listener = $line['listener'] ?? null;
        $instruction = $line['instruction'] ?? null;
        if (!is_string($speaker) || !isset($byToken[$speaker]) || !is_string($listener) || !is_string($instruction)) {
            throw new InvalidArgumentException("Director scene line {$number} is not in the frozen cast.");
        }
        $instruction = trim($instruction);
        if ($instruction === '' || mb_strlen($instruction) > self::MAX_LINE_CHARS || preg_match('/\p{Cc}/u', $instruction) === 1) {
            throw new InvalidArgumentException("Director scene line {$number} has an instruction the plan cannot carry.");
        }
        if ($spectating && ($listener === $speaker || $listener === self::PLAYER) && count($byToken) > 1) {
            $tokens = array_keys($byToken);
            $listener = $tokens[(array_search($speaker, $tokens, true) + 1) % count($tokens)];
        }
        if ($listener === $speaker) {
            // A remark to oneself is heard by the player, who is always there. It does not cost the whole scene.
            $listener = self::PLAYER;
        }
        $speakerActor = $byToken[$speaker];
        $listenerActor = $listener === self::PLAYER ? null : ($byToken[$listener] ?? null);
        if ($listener !== self::PLAYER && $listenerActor === null) {
            throw new InvalidArgumentException("Director scene line {$number} is not in the frozen cast.");
        }

        return [
            'line' => $number,
            'speaker_rid' => $speakerActor['rid'],
            'speaker_character_id' => $speakerActor['character_id'],
            'speaker_name' => $speakerActor['name'],
            'listener_rid' => $listenerActor['rid'] ?? null,
            'listener_character_id' => $listenerActor['character_id'] ?? null,
            'listener_name' => $listenerActor['name'] ?? self::PLAYER,
            'instruction' => $instruction,
        ];
    }

    /**
     * Binds one action to the line its actor speaks there, or to that actor's nearest earlier line.
     *
     * An actor with no line up to there, or any other mismatch, rejects the scene.
     *
     * @param list<array<string, mixed>> $kept
     * @param array<string, array{token: string, order: int, rid: string, character_id: int, name: string}> $byToken
     * @param array<string, list<string>> $catalogs
     * @param array<string, array<string, list<array<string, mixed>>>> $evidence
     * @param array<string, int> $sealedFees
     * @return array<string, mixed>
     */
    private static function action(
        mixed $action,
        array $kept,
        array $byToken,
        array $catalogs,
        array $evidence,
        string $planId,
        array $sealedFees,
    ): array {
        if (!is_array($action) || array_is_list($action)) {
            throw new InvalidArgumentException('A Director scene action is not an object.');
        }
        $speaker = $action['speaker'] ?? null;
        $after = $action['after_line'] ?? null;
        $name = $action['action'] ?? null;
        if (!is_string($speaker) || !isset($byToken[$speaker]) || !is_int($after) || !is_string($name)
            || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name) !== 1) {
            throw new InvalidArgumentException('A Director scene action is not in the frozen cast.');
        }
        $candidates = $evidence[$speaker][$name] ?? null;
        $typed = is_array($candidates) && $candidates !== [];
        $allowed = ['speaker', 'after_line', 'action'];
        if ($typed) {
            $allowed[] = 'arguments';
        }
        foreach (array_keys($action) as $key) {
            if (!in_array($key, $allowed, true) || ($key !== 'arguments' && in_array($key, self::FORBIDDEN_KEYS, true))) {
                throw new InvalidArgumentException('The scene contains a field the plan cannot carry.');
            }
        }
        $fields = null;
        if ($typed) {
            if (!array_key_exists('arguments', $action)) {
                throw new InvalidArgumentException('A Director scene action is missing its target.');
            }
            $fields = self::argumentsFor($action['arguments'], $name, $candidates);
        }
        // "Finally Nodie sits down" names the last line, whoever speaks it. The game runs an action only after its own
        // actor's line, so it goes to that actor's nearest one before it.
        for ($own = min($after, count($kept)); $own > 0; $own--) {
            if ($kept[$own - 1]['speaker_rid'] === $byToken[$speaker]['rid']) {
                $after = $own;
                break;
            }
        }
        $line = $kept[$after - 1] ?? null;
        if ($line === null || $line['speaker_character_id'] !== $byToken[$speaker]['character_id']
            || $line['speaker_rid'] !== $byToken[$speaker]['rid']) {
            throw new InvalidArgumentException('A Director scene action does not follow that actor\'s line.');
        }
        if (!in_array($name, $catalogs[$speaker] ?? [], true)) {
            throw new InvalidArgumentException('The action is not one this actor can take.');
        }
        $bound = [
            'after_line' => $after,
            'speaker_rid' => $byToken[$speaker]['rid'],
            'speaker_character_id' => $byToken[$speaker]['character_id'],
            'action' => $name,
        ];
        if ($name === RentRoomAction::ACTION) {
            $fee = $sealedFees[$speaker] ?? null;
            $quote = is_int($fee)
                ? RentRoomAction::sealed(
                    ['chain_id' => $planId, 'owner_rid' => $byToken[$speaker]['rid']],
                    $byToken[$speaker]['character_id'],
                    $fee,
                )
                : null;
            if ($quote === null) {
                throw new InvalidArgumentException('The action is not one this actor can take.');
            }
            // The client checks this fee against room_offer before playback.
            $bound[RentRoomAction::COST_FIELD] = $quote[RentRoomAction::COST_FIELD];
            $bound[self::STORED_FIELDS] = [RentRoomAction::RESULT_FIELD => $quote];
        } elseif ($fields !== null) {
            // The client checks this reference against the acting NPC's captured targets.
            $bound['target_rid'] = $fields[$name]['target_rid'];
            $bound[self::STORED_FIELDS] = $fields;
        }

        return $bound;
    }

    /**
     * Returns the action schema. With no targeted speakers this is the argument-free object.
     *
     * @param list<string> $speakerIds
     * @param list<string> $actionIds
     * @param array<string, list<string>> $typedSpeakers
     * @return array<string, mixed>
     */
    private static function actionSchema(array $speakerIds, array $actionIds, array $typedSpeakers): array
    {
        if ($typedSpeakers === []) {
            return $actionIds === []
                ? ['type' => 'object', 'additionalProperties' => false, 'properties' => new \stdClass()]
                : self::freeActionSchema($speakerIds, $actionIds);
        }
        $free = array_values(array_filter(
            $actionIds,
            static fn (string $id): bool => !array_key_exists($id, $typedSpeakers)
        ));
        $branches = [];
        if ($free !== []) {
            $branches[] = self::freeActionSchema($speakerIds, $free);
        }
        foreach ($typedSpeakers as $action => $speakers) {
            if (!is_string($action) || !is_array($speakers) || $speakers === []) {
                continue;
            }
            $branches[] = self::targetedActionSchema(array_values($speakers), $action);
        }
        if ($branches === []) {
            return ['type' => 'object', 'additionalProperties' => false, 'properties' => new \stdClass()];
        }

        return count($branches) === 1 ? $branches[0] : ['anyOf' => $branches];
    }

    /**
     * @param list<string> $speakerIds
     * @param list<string> $actionIds
     * @return array<string, mixed>
     */
    private static function freeActionSchema(array $speakerIds, array $actionIds): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'speaker' => ['type' => 'string', 'enum' => $speakerIds],
                'after_line' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LINES],
                'action' => ['type' => 'string', 'enum' => $actionIds],
            ],
            'required' => ['speaker', 'after_line', 'action'],
        ];
    }

    /**
     * @param list<string> $speakerIds
     * @return array<string, mixed>
     */
    private static function targetedActionSchema(array $speakerIds, string $action): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'speaker' => ['type' => 'string', 'enum' => $speakerIds],
                'after_line' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LINES],
                'action' => ['type' => 'string', 'enum' => [$action]],
                'arguments' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'target' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 160],
                    ],
                    'required' => ['target'],
                ],
            ],
            'required' => ['speaker', 'after_line', 'action', 'arguments'],
        ];
    }

    /**
     * Removes what only the server uses: the dispatch fields of each action and how each line is said.
     *
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public static function withoutStoredFields(array $plan): array
    {
        $actions = [];
        foreach (is_array($plan['actions'] ?? null) ? $plan['actions'] : [] as $action) {
            if (is_array($action)) {
                unset($action[self::STORED_FIELDS]);
            }
            $actions[] = $action;
        }
        $plan['actions'] = $actions;
        foreach (is_array($plan['lines'] ?? null) ? array_keys($plan['lines']) : [] as $index) {
            unset($plan['lines'][$index][DirectorScenePerformance::DELIVERY]);
        }

        return $plan;
    }

    /**
     * Maps one target through ActionResolver::fieldsFor onto the existing dialogue.action fields.
     *
     * Null means the target is not one of this actor's frozen rows. The published
     * fields are FollowActorAction::result() or InspectAction::result(), not the
     * resolver's internal action_target.
     *
     * @param array{target: string} $arguments
     * @param list<array<string, mixed>> $candidates
     * @return array<string, mixed>|null
     */
    public static function boundFields(string $action, array $arguments, array $candidates): ?array
    {
        $declaration = ActionRegistry::find($action);
        $target = $arguments['target'] ?? null;
        if ($declaration === null || !is_string($target) || $candidates === []) {
            return null;
        }
        $resolved = ActionResolver::fieldsFor(
            ['action' => $action, 'target' => $target, 'item' => '', 'amount' => 0],
            [$action => $declaration->promptRow],
            [],
            $action === InspectAction::ACTION ? $candidates : [],
            followActors: $action === FollowActorAction::ACTION ? $candidates : [],
        );
        if (($resolved['action'] ?? '') !== $action) {
            return null;
        }
        if ($action === FollowActorAction::ACTION) {
            $selected = FollowActorAction::selection(['target' => $target], $candidates);

            return $selected === null ? null : FollowActorAction::result($selected);
        }
        if ($action === InspectAction::ACTION) {
            $matched = InspectAction::match($target, $candidates);
            if ($matched === null || ($resolved['action_target'] ?? null) !== $matched['rid']) {
                return null;
            }

            return InspectAction::result($matched);
        }

        return null;
    }

    /**
     * Checks the arguments object and returns the normalized fields.
     *
     * @param list<array<string, mixed>> $candidates
     * @return array<string, mixed>
     */
    private static function argumentsFor(mixed $arguments, string $name, array $candidates): array
    {
        if (!is_array($arguments) || array_is_list($arguments)) {
            throw new InvalidArgumentException('A Director scene action has an argument of the wrong type.');
        }
        $declared = self::declaredArgumentKeys($name);
        if ($declared !== ['target']) {
            throw new InvalidArgumentException('The action is not one this actor can take.');
        }
        foreach (array_keys($arguments) as $key) {
            if (!in_array($key, $declared, true)) {
                throw new InvalidArgumentException('A Director scene action has an argument it cannot take.');
            }
        }
        if (!array_key_exists('target', $arguments)) {
            throw new InvalidArgumentException('A Director scene action is missing its target.');
        }
        if (!is_string($arguments['target'])) {
            throw new InvalidArgumentException('A Director scene action has an argument of the wrong type.');
        }
        $target = trim($arguments['target']);
        if ($target === '' || mb_strlen($target) > 160 || preg_match('/\p{Cc}/u', $target) === 1) {
            throw new InvalidArgumentException('A Director scene action is missing its target.');
        }
        $fields = self::boundFields($name, ['target' => $target], $candidates);
        if ($fields === null) {
            throw new InvalidArgumentException('The action target is not one this actor can use.');
        }

        return $fields;
    }

    /**
     * @return list<string>
     */
    private static function declaredArgumentKeys(string $name): array
    {
        $arguments = ActionRegistry::find($name)?->promptRow['arguments'] ?? null;
        if (!is_array($arguments)) {
            return [];
        }
        $keys = [];
        foreach ($arguments as $key => $description) {
            if (is_string($key) && is_string($description)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }
}
