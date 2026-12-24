<?php

/**
 * Hire carriage: a listed driver the player speaks to directly may take them to one vanilla destination.
 *
 * Donor name HireCarriage. The seed offers it to NPCs and followers, not the narrator, and
 * is_activated is true. The parameter list requires one target, an enum of the nineteen display
 * names below. The editor fields are cost_gold, an integer whose default is 20 and whose minimum
 * is 1, and allowed_npc_names, one NPC name per line. The donor names no cost maximum. This
 * server will not use a fare above ConfirmedTrading::MAX_PRICE. The seed's follow-up prompt is
 * disabled. The game owns the carriage, the gold, and the destination marker.
 *
 * The model writes hire_carriage and one destination. It does not write the fare. The fare is
 * cost_gold from the action's metadata. A name is admitted only by an exact case-insensitive
 * match after outer spaces are removed. A stored roster that is not one valid name per line
 * leaves the action unlisted. The dialogue route binds the client offer and publishes the quote.
 *
 * HireFerryAction extends this class and supplies its own action name, destinations, roster,
 * default fare and the ride named in the prompt. The methods read those from the class that was
 * called, so a call on HireCarriageAction still means a carriage.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Lib\Logger;
use Throwable;

class HireCarriageAction
{
    /** The action name the model writes. */
    public const ACTION = 'hire_carriage';

    public const CAPABILITY = self::ACTION;
    public const DESTINATIONS_FIELD = 'carriage_destinations';
    public const RESULT_FIELD = 'carriage_offer';

    /** Donor function name. Hire_Carriage is the seed label and is not a second action. */
    public const DONOR_NAME = 'HireCarriage';

    /** Single-step reply field. Two-step mode fills it from target. */
    public const TARGET_FIELD = 'action_target';

    /** The metadata field that holds the fare. The model does not write it. */
    public const COST_FIELD = 'cost_gold';

    /** The metadata field that holds the driver allowlist, one display name per line. */
    public const ROSTER_FIELD = 'allowed_npc_names';

    /** Donor editor default, in gold. The metadata declaration must use this same default. */
    public const DEFAULT_COST_GOLD = 20;

    /** Most names one allowlist may hold. */
    public const MAX_ROSTER_NAMES = 32;

    /** Longest one display name, in characters. */
    public const MAX_NAME_CHARS = 80;

    /** Longest allowlist text, in characters, after line breaks are normalized. */
    public const MAX_ROSTER_CHARS = 1024;

    /**
     * The ride named in the prompt and in the fare sentence. HireFerryAction names a ferry.
     */
    protected const PROMPT_RIDE = 'carriage';

    /**
     * Donor default, one name per line. The metadata declaration must use this same text.
     */
    public const DEFAULT_ROSTER = "Bjorlam\nAlfarinn\nKibell\nSigaar\nThaer\nEngar\nGunjar\nMarkus";

    /**
     * Canonical destination display names. Letter case and outer spaces may vary. The spelling may not.
     *
     * @var list<string>
     */
    public const DESTINATIONS = [
        'Whiterun',
        'Solitude',
        'Markarth',
        'Riften',
        'Windhelm',
        'Morthal',
        'Dawnstar',
        'Falkreath',
        'Winterhold',
        'Darkwater Crossing',
        'Dragon Bridge',
        'Ivarstead',
        'Karthwasten',
        'Kynesgrove',
        'Old Hroldan',
        'Riverwood',
        'Rorikstead',
        "Shor's Stone",
        'Stonehills',
    ];

    /**
     * Where this action may be offered. NPC dialogue only, which is also how a follower is offered.
     *
     * @var list<string>
     */
    public const SCOPES = ['npc'];

    /**
     * Returns the action for the prompt. The argument list is the destination only.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function actions(): array
    {
        return [static::row(static::DEFAULT_COST_GOLD)];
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
     * True when the captured binding is still this request's dialogue origin.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $bound The origin captured from the original line.
     */
    public static function currentRequest(array $input, ?array $bound): bool
    {
        return $bound !== null && static::origin($input) === $bound;
    }

    /**
     * Returns the canonical destination, or null when the text is not one of the listed names.
     *
     * Outer spaces are removed and letter case is ignored. Internal spaces and punctuation stay
     * significant, so a shorter or nearby name does not match.
     */
    public static function destination(mixed $value): ?string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/\p{C}/u', $value) === 1) {
            return null;
        }
        $key = mb_strtolower(trim($value), 'UTF-8');

        return static::destinationKeys()[$key] ?? null;
    }

    /** @return list<string> The exact destination names attested by this client line. */
    public static function destinationsFromRequest(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > count(static::DESTINATIONS)) {
            return [];
        }
        $names = [];
        foreach ($raw as $name) {
            if (!is_string($name) || !in_array($name, static::DESTINATIONS, true) || isset($names[$name])) {
                return [];
            }
            $names[$name] = true;
        }

        return array_keys($names);
    }

    /**
     * Returns one canonical destination from the reply, or null.
     *
     * The reply action must be the called class's action name. The target is required, and target
     * and action_target may not name two destinations. An item, a mode, a cost, or an amount is a
     * fare or an extra argument from the model, so the reply is not a hire.
     *
     * @param array<string, mixed> $reply
     */
    public static function destinationOf(array $reply): ?string
    {
        if (($reply['action'] ?? null) !== static::ACTION || static::hasRejectedField($reply)) {
            return null;
        }
        $target = static::paired($reply, static::TARGET_FIELD, 'target');
        if (!is_string($target)) {
            return null;
        }

        return static::destination($target);
    }

    /**
     * Parses one allowlist. Null means the value is malformed and must not be used.
     *
     * The text is one display name per line. Outer spaces on each line are removed. A blank line,
     * a comma-separated line, a control character, a duplicate, or a name outside the length bound
     * rejects the whole value. Matching later is case-insensitive and exact.
     *
     * @return list<string>|null
     */
    public static function roster(mixed $value): ?array
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $value = str_replace("\r\n", "\n", $value);
        $withoutBreaks = str_replace("\n", '', $value);
        if (preg_match('/\p{C}/u', $withoutBreaks) === 1) {
            return null;
        }
        $text = trim($value);
        if ($text === '' || mb_strlen($value, 'UTF-8') > static::MAX_ROSTER_CHARS) {
            return null;
        }
        $lines = explode("\n", $text);
        if (count($lines) > static::MAX_ROSTER_NAMES) {
            return null;
        }
        $names = [];
        $seen = [];
        foreach ($lines as $line) {
            $name = trim($line);
            $key = static::nameKey($name);
            if ($key === null || isset($seen[$key])) {
                return null;
            }
            $seen[$key] = true;
            $names[] = $name;
        }

        return $names;
    }

    /**
     * True when the display name is one roster entry after the same normalization.
     *
     * A roster that does not parse is not a match. A partial or reordered name is not a match.
     *
     * @param list<string> $roster
     */
    public static function admits(string $npcName, array $roster): bool
    {
        if (!array_is_list($roster)) {
            return false;
        }
        $lines = [];
        foreach ($roster as $name) {
            if (!is_string($name)) {
                return false;
            }
            $lines[] = $name;
        }
        $parsed = static::roster(implode("\n", $lines));
        $key = static::nameKey($npcName);
        if ($parsed === null || $key === null) {
            return false;
        }
        foreach ($parsed as $name) {
            if (static::nameKey($name) === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads the effective policy once.
     *
     * The ActionMetadata declaration supplies the defaults. With no stored override, the action
     * is enabled at its default fare and roster. A database error, a stored
     * override that is not an object, or an enabled flag, fare, or roster the declaration or
     * roster() rejects, returns null. Invalid summary or description text falls back to the row.
     *
     * @return array{enabled: bool, summary: string, description: string, cost_gold: int, allowed_npc_names: list<string>}|null
     */
    public static function readPolicy(): ?array
    {
        if (!static::declarationReady()) {
            return null;
        }
        try {
            $row = ActionMetadataDAO::readOverride(ActionMetadata::OWNER, static::ACTION);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionsManager', static::ACTION . ': action metadata could not be read (' . $exception::class . ')');

            return null;
        }
        $policy = static::policyFor($row === null ? [] : $row['overrides'], $row !== null);
        if ($row !== null && $policy === null) {
            Logger::log(Logger::ERROR, 'ActionsManager', static::ACTION . ': overrides cannot be applied');
        }

        return $policy;
    }

    /**
     * Maps one stored override onto the effective policy. $present is false when no row is stored.
     *
     * @return array{enabled: bool, summary: string, description: string, cost_gold: int, allowed_npc_names: list<string>}|null
     */
    public static function policyFor(mixed $stored, bool $present): ?array
    {
        $definition = static::declaredDefinition();
        if ($definition === null) {
            return null;
        }
        if (!$present) {
            $stored = [];
        } elseif (!is_array($stored) || ($stored !== [] && array_is_list($stored))) {
            return null;
        }
        $problems = ActionMetadata::problems($definition, $stored);
        if (ActionMetadata::blockedByProblems($problems, static::COST_FIELD) || static::rosterBlocked($problems)) {
            return null;
        }
        $roster = static::roster(
            $present && array_key_exists(static::ROSTER_FIELD, $stored) ? $stored[static::ROSTER_FIELD] : static::DEFAULT_ROSTER
        );
        $projected = ActionMetadata::project($definition, 0, $stored);
        $enabled = $projected['fields']['enabled']['effective'] ?? null;
        $summary = $projected['fields']['summary']['effective'] ?? null;
        $description = $projected['fields']['description']['effective'] ?? null;
        $cost = $projected['fields'][static::COST_FIELD]['effective'] ?? null;
        if ($roster === null || !is_bool($enabled) || !is_string($summary) || $summary === ''
            || !is_string($description) || $description === ''
            || !is_int($cost) || $cost < 1 || $cost > ConfirmedTrading::MAX_PRICE) {
            return null;
        }

        return [
            'enabled' => $enabled,
            'summary' => $summary,
            'description' => $description,
            static::COST_FIELD => $cost,
            static::ROSTER_FIELD => $roster,
        ];
    }

    /**
     * Keeps the fare and roster for this turn, or returns null when the action cannot be offered.
     *
     * @param array{enabled: bool, summary: string, description: string, cost_gold: int, allowed_npc_names: list<string>} $policy
     * @return array{cost_gold: int, allowed_npc_names: list<string>}|null
     */
    public static function freeze(array $policy): ?array
    {
        $cost = $policy[static::COST_FIELD] ?? null;
        $roster = $policy[static::ROSTER_FIELD] ?? null;
        if (($policy['enabled'] ?? null) !== true || !is_int($cost) || $cost < 1 || $cost > ConfirmedTrading::MAX_PRICE
            || !is_array($roster) || static::roster(static::rosterText($roster)) !== $roster) {
            return null;
        }

        return [static::COST_FIELD => $cost, static::ROSTER_FIELD => $roster];
    }

    /**
     * Reads the policy again and keeps the frozen fare and roster only when both are unchanged.
     *
     * @param list<string> $frozenRoster
     * @return array{cost_gold: int, allowed_npc_names: list<string>}|null
     */
    public static function stillOffered(int $frozenFee, array $frozenRoster): ?array
    {
        if ($frozenFee < 1 || $frozenFee > ConfirmedTrading::MAX_PRICE || static::roster(static::rosterText($frozenRoster)) !== $frozenRoster) {
            return null;
        }
        $policy = static::readPolicy();
        if ($policy === null || $policy['enabled'] !== true || $policy[static::COST_FIELD] !== $frozenFee
            || $policy[static::ROSTER_FIELD] !== $frozenRoster) {
            return null;
        }

        return [static::COST_FIELD => $frozenFee, static::ROSTER_FIELD => $frozenRoster];
    }

    /**
     * Returns the prompt row when this NPC is on the frozen roster.
     *
     * The row names one destination argument and the metadata fare. It does not list a fee argument.
     *
     * @param array{enabled: bool, summary: string, description: string, cost_gold: int, allowed_npc_names: list<string>} $policy
     * @return array<string, mixed>|null
     */
    public static function offeredTo(array $policy, string $npcName): ?array
    {
        $frozen = static::freeze($policy);
        if ($frozen === null || !static::admits($npcName, $frozen[static::ROSTER_FIELD])) {
            return null;
        }

        return static::withPolicy(static::row(static::DEFAULT_COST_GOLD), $policy);
    }

    /**
     * Copies the offered action with the effective summary, description and fare.
     *
     * The argument list stays the one destination. The action name stays the called class's action name.
     *
     * @param array<string, mixed> $action
     * @param array{enabled: bool, summary: string, description: string, cost_gold: int, allowed_npc_names: list<string>} $policy
     * @return array<string, mixed>
     */
    public static function withPolicy(array $action, array $policy): array
    {
        $builtin = static::row(static::DEFAULT_COST_GOLD);
        $cost = $policy[static::COST_FIELD];
        $priced = is_int($cost) && $cost !== static::DEFAULT_COST_GOLD && $cost >= 1 && $cost <= ConfirmedTrading::MAX_PRICE
            ? static::row($cost)
            : null;
        $fareInstruction = ' The current ' . static::PROMPT_RIDE . ' fare is ' . $cost . ' gold. Use that fare if you mention a price.';
        if (($policy['summary'] ?? null) !== $builtin['summary']) {
            $action['summary'] = $policy['summary'] . $fareInstruction;
        } elseif ($priced !== null) {
            $action['summary'] = $priced['summary'];
        }
        if (($policy['description'] ?? null) !== $builtin['description']) {
            $action['description'] = $policy['description'] . $fareInstruction;
        } elseif ($priced !== null) {
            $action['description'] = $priced['description'];
        }

        return $action;
    }

    /** Lists only the destinations captured for this driver and line. */
    public static function withDestinations(array $action, array $destinations): array
    {
        $instruction = 'Choose one exact destination: ' . implode(', ', $destinations) . '.';
        $action['description'] .= ' ' . $instruction;
        $action['arguments']['target'] = $instruction;

        return $action;
    }

    /**
     * Builds the prompt row for this ride and one fare. The model still writes only the destination.
     *
     * @return array{name: string, summary: string, description: string, arguments: array{target: string}, fields: array{target: string}}
     */
    private static function row(int $cost): array
    {
        $price = $cost . ' gold';
        $ride = static::PROMPT_RIDE;

        return [
            'name' => static::ACTION,
            'summary' => 'Take the player by ' . $ride . ' to one destination for ' . $price . '.',
            'description' => 'Accept ' . $price . ' and take the player by ' . $ride . ' to one destination. '
                . 'Put the offered destination in the target. '
                . 'Leave the amount blank. Do not write a price. '
                . 'Reply with one short acceptance and do not ask a question.',
            'arguments' => [
                'target' => 'One destination, using its display name from the list in the description.',
            ],
            'fields' => [
                'target' => static::TARGET_FIELD,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function destinationKeys(): array
    {
        $keys = [];
        foreach (static::DESTINATIONS as $name) {
            $keys[mb_strtolower($name, 'UTF-8')] = $name;
        }

        return $keys;
    }

    /**
     * @return array{owner: string, id: string, protocol_name: string, scopes: list<string>, fields: array<string, array<string, mixed>>}|null
     */
    private static function declaredDefinition(): ?array
    {
        $definition = ActionMetadata::definition(ActionMetadata::OWNER, static::ACTION);
        if ($definition === null) {
            return null;
        }
        $cost = $definition['fields'][static::COST_FIELD] ?? null;
        $roster = $definition['fields'][static::ROSTER_FIELD] ?? null;
        $enabled = $definition['fields']['enabled']['default'] ?? null;
        if (!is_array($cost) || ($cost['default'] ?? null) !== static::DEFAULT_COST_GOLD
            || ($cost['minimum'] ?? null) !== 1 || ($cost['maximum'] ?? null) !== ConfirmedTrading::MAX_PRICE
            || !is_array($roster) || ($roster['type'] ?? null) !== 'string' || ($roster['default'] ?? null) !== static::DEFAULT_ROSTER
            || $enabled !== true) {
            return null;
        }

        return $definition;
    }

    private static function declarationReady(): bool
    {
        return static::declaredDefinition() !== null;
    }

    /**
     * @param list<array{code: string, reason: string, field?: string}> $problems
     */
    private static function rosterBlocked(array $problems): bool
    {
        foreach ($problems as $problem) {
            if (($problem['field'] ?? '') === static::ROSTER_FIELD) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $reply
     */
    private static function hasRejectedField(array $reply): bool
    {
        if (array_key_exists(static::COST_FIELD, $reply)) {
            return true;
        }
        foreach (['mode', 'item', 'action_item', 'cost'] as $field) {
            if (!array_key_exists($field, $reply)) {
                continue;
            }
            $value = $reply[$field];
            if (is_string($value)) {
                if (trim($value) !== '') {
                    return true;
                }
                continue;
            }
            if ($value !== null) {
                return true;
            }
        }
        if (!array_key_exists('amount', $reply)) {
            return false;
        }
        $amount = $reply['amount'];

        return $amount !== null && $amount !== '' && $amount !== 0 && $amount !== 0.0 && $amount !== '0';
    }

    /**
     * Returns the one supplied target, null when both are blank, or false when they are different destinations.
     *
     * @param array<string, mixed> $reply
     */
    private static function paired(array $reply, string $primary, string $donor): mixed
    {
        $values = [];
        foreach ([$primary, $donor] as $key) {
            if (!array_key_exists($key, $reply)) {
                continue;
            }
            $value = $reply[$key];
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }
            $values[] = $value;
        }
        if ($values === []) {
            return null;
        }
        $canonical = [];
        foreach ($values as $value) {
            $destination = static::destination($value);
            if ($destination === null) {
                return false;
            }
            $canonical[] = $destination;
        }
        if (count($canonical) === 2 && $canonical[0] !== $canonical[1]) {
            return false;
        }

        return $canonical[0];
    }

    /** The lookup key for one display name, or null when that name cannot be listed. */
    private static function nameKey(string $name): ?string
    {
        if (!mb_check_encoding($name, 'UTF-8') || preg_match('/\p{C}/u', $name) === 1) {
            return null;
        }
        $name = trim($name);
        $length = mb_strlen($name, 'UTF-8');
        if ($length < 1 || $length > static::MAX_NAME_CHARS || preg_match('/\p{L}/u', $name) !== 1 || preg_match('/[,;|]/u', $name) === 1) {
            return null;
        }

        return mb_strtolower($name, 'UTF-8');
    }

    /**
     * @param array<mixed> $roster
     */
    private static function rosterText(array $roster): string
    {
        if (!array_is_list($roster)) {
            return '';
        }
        $lines = [];
        foreach ($roster as $name) {
            if (!is_string($name)) {
                return '';
            }
            $lines[] = $name;
        }

        return implode("\n", $lines);
    }
}
