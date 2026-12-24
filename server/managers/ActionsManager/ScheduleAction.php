<?php

/** Translate a confirmed commitment into the same revision-checked writes as the editor. */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ScheduleManager\ScheduleManager;

final class ScheduleAction
{
    public const ACTIONS = ScheduleManager::ACTIONS;

    /** Bind the schedule flag before any plugin can change the speaker. */
    public static function origin(array $input): ?array {
        return DialogueActions::origin($input);
    }

    /** Keep the resolver choices separate so each action has its own turn gate. */
    public static function definitions(): array {
        $definitions = [];
        foreach (self::ACTIONS as $name => $summary) {
            $first = $name === 'create_schedule';
            $definitions[] = new ActionDefinition(
                family: $name, label: ucfirst(str_replace('_', ' ', $name)), owner: self::class,
                rows: static fn (): array => [['name' => $name, 'summary' => $summary, 'description' => $summary]],
                scopes: ['npc'], requestFlag: $first ? 'npc_schedules' : null,
                binding: $first ? ActionDefinition::BINDING_LINE : ActionDefinition::BINDING_CUSTOM,
                resolution: 'npc_task', receipt: [self::class, 'coversReceipt'], receiptField: $name,
                capability: $first ? 'npc_schedules' : null,
            );
        }
        return $definitions;
    }

    /** Ask for one compact argument on the existing dialogue reply, with no second free-form generation. */
    public const RULES = 'Use daily, once:today, once:tomorrow, once:YYYY-MM-DD, weekly:mon,wed,fri, monthly:1,15 '
        . 'or every:3:YYYY-MM-DD (every N days starting on that date). Substitute actual days and Skyrim dates. '
        . 'Use once for a single appointment. Omit RULE on edits to preserve frequency. ';

    /**
     * The only schedule rules a dialogue reply gets, as the action_item field's text. Agreeing to a change is an action, so
     * a promise with an empty action is lost. It replaced three overlapping blocks; the PR that merged them maps each
     * earlier sentence to its place here.
     */
    public const INSTRUCTION = 'Agreeing to a schedule change is an action: give action and action_item once, before message; '
        . 'never promise a change with an empty action. create_schedule: new|stay|PLACE|HH:MM|MINUTES|PURPOSE|RULE '
        . '(visit or stay, exact place, 24-hour time, minutes, PURPOSE a short activity name without times or place). '
        . 'To meet the player use meet (you wait for them, once only) with MINUTES the longest wait and a once RULE. '
        . self::RULES . 'update_schedule: the full revised plan with its listed R number instead of new. '
        . 'cancel_schedule or resume_schedule: only that R number, such as R1. Status questions need no action. '
        . 'Use only the timetable, even if an earlier promise differs. Never change locked routines. Ask if ambiguous. '
        . 'For every N days, say the interval and start date, not weekdays. '
        . 'Mon Morndas, Tue Tirdas, Wed Middas, Thu Turdas, Fri Fredas, Sat Loredas, Sun Sundas.';

    /**
     * Returns the answer fields with the schedule rules taken back out of action_item when none of the offered rows is a
     * schedule action (ScheduleManager allowed one, then a user switch or rule withheld them all).
     *
     * @param array<string, string> $extraFields
     * @param array<int, mixed> $offeredRows
     * @return array<string, string>
     */
    public static function withoutUnofferedRules(array $extraFields, array $offeredRows): array {
        $item = $extraFields['action_item'] ?? null;
        $names = array_column(array_filter($offeredRows, 'is_array'), 'name');
        if (!is_string($item) || !str_starts_with($item, self::INSTRUCTION) || array_intersect(array_keys(self::ACTIONS), $names) !== []) {
            return $extraFields;
        }
        $others = trim(substr($item, strlen(self::INSTRUCTION)));
        if ($others === '') {
            unset($extraFields['action_item']);
        } else {
            $extraFields['action_item'] = $others;
        }

        return $extraFields;
    }

    /** Only a validated proposal travels with the task receipt. */
    public static function result(string $action, ?string $item, array $offer, string $play, int $npc, ConfigManager $config): ?array {
        $proposal = ScheduleManager::propose($action, $item, $offer, $play);
        if ($proposal === null) {
            return null;
        }
        $text = str_replace('_', ' ', $action) . ' ' . $proposal['fields']['name'];
        $task = NpcTaskAction::createResult($text)[NpcTaskAction::CREATE] ?? null;

        return !$task ? null : [$action => $task + ['notify' => $config->isOn(ConfigManager::SCHEDULE_NOTIFY, $npc),
            'proposal' => $proposal]];
    }

    /** Only the server-published proposal may be confirmed, never arguments supplied by a receipt. */
    public static function coversReceipt(array $fields, string $action): bool {
        $task = $fields[$action] ?? null;
        return count($fields) === 1 && is_array($task) && count($task) === 4 && is_bool($task['notify'] ?? null)
            && is_array($task['proposal']['fields'] ?? null)
            && NpcTaskAction::published('create_task', ['create_task' => ['task_id' => $task['task_id'] ?? null, 'text' => $task['text'] ?? null]]);
    }

    /** Called inside the first receipt transaction with the current playthrough and session locked. */
    public static function confirm(array $receipt, array $result): void {
        $action = $receipt['action'];
        if (!isset(self::ACTIONS[$action]) || $receipt['outcome'] !== 'applied' || $receipt['reason'] !== 'task_confirmed'
            || !self::coversReceipt([$action => $result[$action] ?? null], $action)) {
            return;
        }
        ScheduleManager::apply($receipt['playthrough_id'], $receipt['character_id'], $result[$action]['proposal'],
            'dialogue', new ConfigManager());
    }
}
