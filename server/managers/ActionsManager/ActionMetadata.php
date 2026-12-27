<?php

/**
 * Owner-declared editable metadata for actions, and the sparse override rules for those fields.
 *
 * The owner, the stable ID and the protocol name (the wire name the model writes) are not fields.
 * An owner names the fields it accepts, their types and their bounds. A stored override keeps only
 * the values that differ from those defaults, including an explicit false or zero. Scopes are
 * chosen from the scopes the action already offers, and they are not stored. Dialogue reads the
 * offer policy of the actions declared here; who may be offered an action stays with that action.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\ActionContract;
use Chim\Managers\PluginManager\Api\ActionMetadataOptIn;
use Chim\Managers\PluginManager\Api\ActionMetadataValue;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class ActionMetadata
{
    public const OWNER = 'core';

    /** Scopes metadata may name, and only when that action's own declaration already has them. */
    private const OFFER_SCOPES = ['npc', 'director'];

    public const LABEL_MAX = 80;
    public const SUMMARY_MAX = 240;
    public const DESCRIPTION_MAX = 500;
    public const RETURN_MESSAGE_MAX = 240;

    /** The confirmation value that makes the game ask Allow or Cancel before the action runs. */
    public const CONFIRM_ASK = 'ask';
    /** The editable switch of a plugin content action that replaces built-ins: off keeps the built-ins offered. */
    public const REPLACE_FIELD = 'replace_builtins';

    /** Action categories, in the order the catalog shows them. Each action has one; the user may change it. */
    public const CATEGORIES = [
        'movement', 'companion', 'combat', 'magic', 'trade', 'items', 'social', 'services', 'crime', 'plans', 'books_music',
        'narrator', 'other', 'custom',
    ];

    /**
     * Built-ins whose owner class reads its own metadata, with computed suffixes such as fees, fares and targets.
     * applyToRows() leaves their rows alone; every other built-in row takes its text and enablement from here.
     */
    public const SELF_MANAGED = [
        ConfirmedTrading::ACTION, CompanionOrders::ACTION, CompanionOrders::SLEEP_ACTION, TakeGoldFromPlayerAction::ACTION,
        RentRoomAction::ACTION, HireCarriageAction::ACTION, HireFerryAction::ACTION, CastKnownSpellAction::ACTION,
        CombatAction::ATTACK, CombatAction::BRAWL, CombatAction::SURRENDER, VampireFeedAction::ACTION,
        NarratorActions::SPAWN_ITEM, NarratorActions::GIVE_GOLD, NarratorActions::TELEPORT,
        NarratorActions::TELEPORT_NPC, NarratorActions::SPAWN_NPC,
    ];

    /** Keys a client must not send as editable values. */
    private const IMMUTABLE = ['id', 'name', 'protocol_name'];

    /** Typed-value names that would overwrite the fixed fields or the standard text fields. */
    private const RESERVED_VALUE_NAMES = [
        'id', 'name', 'protocol_name', 'owner', 'enabled', 'label', 'description', 'summary',
    ];

    /** Largest inclusive integer span one declared value may cover. */
    private const MAX_INTEGER_SPAN = 1000000;

    /** Manifest ids are this long. See ManifestReader::MAX_ID_LENGTH. */
    private const MANIFEST_ID_LENGTH = 64;

    /**
     * Accepted opt-ins, keyed by owner and wire name. Only publishAccepted() writes this.
     *
     * @var array<string, ActionContract>
     */
    private static array $registered = [];

    /**
     * One shared read of every override row for the current offer or invoke.
     *
     * Null means the read has not been taken yet. An empty array means it was taken and no row matched.
     *
     * @var array<string, array{owner: string, id: string, revision: int, overrides: mixed}>|null
     */
    private static ?array $rows = null;

    /** True when the shared read failed after the database was already booted. */
    private static bool $unreadable = false;

    /**
     * Returns the definitions this server can edit: the self-managed core actions (offer_sale, wait_here,
     * go_to_sleep, take_gold_from_player, rent_room, hire_carriage, hire_ferry, cast_known_spell, the attack,
     * brawl and surrender switches and the three narrator actions), every other built-in in catalog order,
     * the plugin content actions in plugin load order, then each accepted plugin opt-in in owner and wire-name order.
     *
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        $definitions = [];
        $ids = [...self::SELF_MANAGED, ...array_diff(ActionEligibility::actionIds(), self::SELF_MANAGED)];
        foreach (array_unique($ids) as $id) {
            $definition = self::definition(self::OWNER, $id);
            if ($definition !== null) {
                $definitions[] = $definition;
            }
        }
        foreach (ContentActions::all() as $content) {
            $definitions[] = self::contentDefinition($content);
        }

        $extra = [];
        foreach (self::$registered as $contract) {
            $definition = self::fromRegistered($contract);
            if ($definition !== null) {
                $extra[] = $definition;
            }
        }
        usort($extra, static fn (array $left, array $right): int => [$left['owner'], $left['id']] <=> [$right['owner'], $right['id']]);

        return array_merge($definitions, $extra);
    }

    /**
     * Returns the owner's declaration for one action, or null when this server does not edit it.
     *
     * Text defaults are the strings the owning action already shows the model. The display label
     * default is the catalog's plain reading of the ID. offer_sale also declares max_price, which
     * stops at ConfirmedTrading::MAX_PRICE; zero is a real cap, not "unset". wait_here does not.
     * go_to_sleep declares the same enablement, label, summary and description as wait_here.
     * Its enabled default is true. No stored row keeps that default. It has no price cap.
     * Its scopes are the npc and director scopes the action already has. They are not editable.
     * take_gold_from_player declares the same text fields and max_amount. Its enabled default is
     * false, the donor seed's is_activated value. max_amount uses the same typed zero as max_price:
     * a stored 0 is a real cap and seals no quote, not an unset cap. The selectable amount is still
     * a whole number from 1 to that cap, and the cap stops at ConfirmedTrading::MAX_PRICE.
     * rent_room declares the same text fields and cost_gold. Its enabled default is true. cost_gold
     * is an integer from 1 through ConfirmedTrading::MAX_PRICE, and 10 is the default. The effective
     * fee is that metadata value. It is not a model argument and it is not a bed id. A stored value
     * outside those bounds is rejected the same way an invalid max_amount is rejected.
     * hire_carriage declares the same text fields, cost_gold and allowed_npc_names. Its enabled
     * default is true. cost_gold is an integer from 1 through ConfirmedTrading::MAX_PRICE, and
     * HireCarriageAction::DEFAULT_COST_GOLD is the default. allowed_npc_names is one driver name
     * per line. Its default is HireCarriageAction::DEFAULT_ROSTER. The stored roster stays the
     * original text. LF and CRLF are allowed in that field only. A bare CR and every other control
     * character are rejected, as is a whitespace-only roster. Other text fields still reject CR and
     * LF. A stored enabled flag, fare or roster the declaration rejects blocks the action.
     * protocol_name is the wire name the model writes. scopes are the action's own npc and director
     * scopes, and only those; they are not editable. Take gold is npc only. Rent room is npc only:
     * followers use that same dialogue scope. Hire carriage is npc only, and followers use that
     * same dialogue scope.
     *
     * @return array{owner: string, id: string, protocol_name: string, scopes: list<string>, fields: array<string, array<string, mixed>>}|null
     */
    public static function definition(string $owner, string $id): ?array
    {
        if ($owner !== self::OWNER) {
            $contract = self::$registered[$owner . "\0" . $id] ?? null;
            if ($contract !== null && $contract->pluginId === $owner && $contract->wireName === $id) {
                return self::fromRegistered($contract);
            }
            $content = ContentActions::find($id);

            return $content !== null && $content['owner'] === $owner ? self::contentDefinition($content) : null;
        }
        $definition = self::shippedDefinition($id);
        $base = $definition === null ? null : ActionBase::defaults($id);
        if ($base === null) {
            return $definition;
        }
        // core_action is the source of truth for the shipped values; a value the field no longer accepts keeps the code's.
        foreach ($definition['fields'] as $name => $field) {
            if (array_key_exists($name, $base) && self::accepts($field, $base[$name])) {
                $definition['fields'][$name]['default'] = $base[$name];
            }
        }

        return $definition;
    }

    /**
     * Returns one built-in's declaration with the defaults its code ships, or null when it is not a built-in.
     * ActionBase::sync() stores these defaults in core_action; definition() reads them back from there.
     *
     * @return array{owner: string, id: string, protocol_name: string, scopes: list<string>, fields: array<string, array<string, mixed>>}|null
     */
    public static function shippedDefinition(string $id): ?array
    {
        $fields = match ($id) {
            ConfirmedTrading::ACTION => self::saleFields(),
            CompanionOrders::ACTION => self::waitFields(),
            CompanionOrders::SLEEP_ACTION => self::sleepFields(),
            TakeGoldFromPlayerAction::ACTION => self::goldFields(),
            RentRoomAction::ACTION => self::rentFields(),
            HireCarriageAction::ACTION => self::rideFields(HireCarriageAction::class),
            HireFerryAction::ACTION => self::rideFields(HireFerryAction::class),
            CastKnownSpellAction::ACTION => self::castFields(),
            CombatAction::ATTACK, CombatAction::BRAWL, CombatAction::SURRENDER => self::combatFields($id),
            VampireFeedAction::ACTION => self::vampireFeedFields(),
            NarratorActions::SPAWN_ITEM, NarratorActions::GIVE_GOLD, NarratorActions::TELEPORT, NarratorActions::TELEPORT_NPC,
            NarratorActions::SPAWN_NPC => self::narratorFields($id),
            default => self::builtinFields($id),
        };
        if ($fields === null) {
            return null;
        }
        if (isset($fields['label'])) {
            $fields['label']['default'] = self::defaultLabel($id);
        }
        $fields += self::sharedFields($id, '', self::defaultCategory($id), self::confirmable($id) ? 'none' : null);
        // The follow-up turn after an applied receipt (ActionFollowUp), on the built-ins that support it.
        $fields += ActionFollowUp::fields($id);

        return [
            'owner' => self::OWNER,
            'id' => $id,
            'protocol_name' => $id,
            'scopes' => self::selectedScopes($id),
            'fields' => $fields,
        ];
    }

    /**
     * Builds the read model: defaults, supplied overrides, and the effective value of each field.
     *
     * supplied is null when that field is not overridden. A stored false or zero is kept.
     * A stored value the declaration no longer accepts is left out of supplied and effective
     * (effective falls back to the default) and named in problems. The revision is the row's
     * revision, or 0 when nothing is stored.
     *
     * @param array{owner: string, id: string, protocol_name: string, scopes?: list<string>, fields: array<string, array<string, mixed>>} $definition
     * @return array<string, mixed>
     */
    public static function project(array $definition, int $revision, mixed $stored): array
    {
        $valid = self::validOverrides($definition, $stored);
        $problems = self::problems($definition, $stored);
        $fields = [];
        foreach ($definition['fields'] as $name => $field) {
            $entry = [
                'type' => $field['type'],
                'default' => $field['default'],
                'supplied' => array_key_exists($name, $valid) ? $valid[$name] : null,
                'effective' => array_key_exists($name, $valid) ? $valid[$name] : $field['default'],
            ];
            if ($field['type'] === 'string' && isset($field['options'])) {
                $entry['options'] = $field['options'];
            } elseif ($field['type'] === 'string') {
                $entry['min_length'] = $field['min_length'];
                $entry['max_length'] = $field['max_length'];
            }
            if ($field['type'] === 'integer' || $field['type'] === 'number') {
                $entry['minimum'] = $field['minimum'];
                $entry['maximum'] = $field['maximum'];
            }
            // A plugin content action's own setting carries the plugin's label and note for the editor.
            if (($field['setting'] ?? false) === true) {
                $entry['setting'] = true;
                $entry['label'] = $field['label'];
                $entry['note'] = $field['note'];
                if (($field['optional'] ?? false) === true) {
                    $entry['optional'] = true;
                }
            }
            $fields[$name] = $entry;
        }

        $projected = [
            'owner' => $definition['owner'],
            'id' => $definition['id'],
            'protocol_name' => $definition['protocol_name'],
            'revision' => $revision,
            'immutable' => ['id', 'protocol_name'],
            'scopes' => array_values(is_array($definition['scopes'] ?? null) ? $definition['scopes'] : []),
            'problems' => $problems,
            'has_overrides' => $valid !== [] || $problems !== [],
        ];
        if ($definition['owner'] === self::OWNER && isset($definition['fields']['max_price'])) {
            $projected['sale_blocked_by_invalid_override'] = self::saleBlockedByProblems($problems);
        }
        // max_amount is not the sale price cap. The catalog page treats max_price and
        // sale_blocked_by_invalid_override as offer_sale only, and it would label this row a sale.
        // It already reads blocked_by_invalid_override for every other action. Its notice then says
        // the saved enabled value cannot be applied. An invalid max_amount is still one of the
        // projection's problems, and dialogue fails closed
        // on this flag and does not fall back to the default cap.
        if ($definition['owner'] === self::OWNER && isset($definition['fields']['max_amount'])) {
            $projected['blocked_by_invalid_override'] = self::blockedByProblems($problems, 'max_amount');
        }
        // cost_gold is the room fee or the carriage fare, not the sale price and not the take-gold
        // cap. The same flag tells the catalog and runtime to block the action when a stored fee
        // is invalid. hire_carriage also blocks when the stored driver roster is invalid.
        if ($definition['owner'] === self::OWNER && isset($definition['fields'][RentRoomAction::COST_FIELD])) {
            $blocked = self::blockedByProblems($problems, RentRoomAction::COST_FIELD);
            if (isset($definition['fields'][HireCarriageAction::ROSTER_FIELD])) {
                $blocked = $blocked || self::blockedByProblems($problems, HireCarriageAction::ROSTER_FIELD);
            }
            $projected['blocked_by_invalid_override'] = $blocked;
        }
        // A plugin content action is edited with the same fields as a built-in; the page needs to know which it is.
        if (($definition['content'] ?? false) === true) {
            $projected['content'] = true;
        }
        $guards = $definition['guards'] ?? null;
        if (is_array($guards) && $guards !== []) {
            $blocked = false;
            foreach ($guards as $guard) {
                if (is_string($guard) && self::blockedByProblems($problems, $guard)) {
                    $blocked = true;
                    break;
                }
            }
            $projected['blocked_by_invalid_override'] = $blocked;
        }
        $projected['fields'] = $fields;

        return $projected;
    }

    /**
     * Returns the sparse overrides after applying a field edit to the stored object.
     *
     * Values equal to the default are omitted. Reset removes a field even when the stored
     * value was invalid. Set and reset must not name the same field.
     *
     * @param array{fields: array<string, array<string, mixed>>} $definition
     * @param array<string, mixed> $set
     * @param list<string> $reset
     * @return array<string, mixed>
     * @throws InvalidArgumentException When a field, a type or a bound is not one this action allows.
     */
    public static function nextOverrides(array $definition, mixed $stored, array $set, array $reset): array
    {
        self::checkEdit($definition, $set, $reset);
        $next = self::isObject($stored) ? $stored : [];
        foreach ($reset as $name) {
            unset($next[$name]);
        }
        foreach ($set as $name => $value) {
            if ($value === $definition['fields'][$name]['default']) {
                unset($next[$name]);
                continue;
            }
            $next[$name] = $value;
        }
        return $next;
    }

    /**
     * Returns the stored values that still match the declaration, in field order.
     *
     * @param array{fields: array<string, array<string, mixed>>} $definition
     * @return array<string, mixed>
     */
    public static function validOverrides(array $definition, mixed $stored): array
    {
        if (!self::isObject($stored)) {
            return [];
        }
        $valid = [];
        foreach ($definition['fields'] as $name => $field) {
            if (!array_key_exists($name, $stored) || !self::accepts($field, $stored[$name])) {
                continue;
            }
            $valid[$name] = $stored[$name];
        }

        return $valid;
    }

    /**
     * Names stored values the declaration does not accept. An empty object has no problems.
     *
     * @param array{fields: array<string, array<string, mixed>>} $definition
     * @return list<array{code: string, reason: string, field?: string}>
     */
    public static function problems(array $definition, mixed $stored): array
    {
        if ($stored === []) {
            return [];
        }
        if (!self::isObject($stored)) {
            return [['code' => 'incompatible', 'reason' => 'Stored overrides must be an object.']];
        }
        $problems = [];
        foreach ($definition['fields'] as $name => $field) {
            if (!array_key_exists($name, $stored) || self::accepts($field, $stored[$name])) {
                continue;
            }
            $problems[] = [
                'code' => 'incompatible',
                'field' => $name,
                'reason' => self::incompatibleReason($name, $field),
            ];
        }
        $extra = array_diff(array_keys($stored), array_keys($definition['fields']));
        sort($extra);
        foreach ($extra as $name) {
            $problem = ['code' => 'incompatible', 'reason' => 'Stored overrides contain an undeclared field.'];
            if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) === 1) {
                $problem['field'] = $name;
                $problem['reason'] = 'Stored field ' . $name . ' is not declared for this action.';
            }
            $problems[] = $problem;
        }

        return $problems;
    }

    /**
     * Sale restrictions fail closed when their stored values cannot be applied.
     *
     * @param list<array{code: string, reason: string, field?: string}> $problems
     */
    public static function saleBlockedByProblems(array $problems): bool
    {
        return self::blockedByProblems($problems, 'max_price');
    }

    /**
     * Fail closed when the stored object, the enabled flag, or one named cap cannot be applied.
     *
     * A stored label, summary, description, or any other field is not a reason to block. The empty
     * field is the non-object store. offer_sale names max_price. take_gold_from_player names max_amount.
     * rent_room names cost_gold. hire_carriage names cost_gold, and the caller also passes
     * allowed_npc_names. A stored 0 is inside the take-gold cap and outside the room fee and the
     * carriage fare.
     *
     * @param list<array{code: string, reason: string, field?: string}> $problems
     */
    public static function blockedByProblems(array $problems, string $capField): bool
    {
        foreach ($problems as $problem) {
            if (in_array($problem['field'] ?? '', ['', 'enabled', $capField], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Describes one stored row whose owner and action are not in the registry. The override values are not copied.
     *
     * @return array{owner: string, id: string, revision: int, problems: list<array{code: string, reason: string}>}
     */
    public static function unowned(string $owner, string $id, int $revision): array
    {
        return [
            'owner' => $owner,
            'id' => $id,
            'revision' => $revision,
            'problems' => [[
                'code' => 'missing_owner',
                'reason' => 'No loaded action definition owns this override.',
            ]],
        ];
    }

    /**
     * Adds each declared action's projection onto built-in catalog entries when the table can be read.
     *
     * A missing table or a database that is not connected leaves the entries as they were. That is
     * the catalog's display only. A dialogue offer still fails closed through the action's own
     * readPolicy(). The effective label is display-only. The instruction and summary become the
     * effective description and summary. Enabled false stays listed. max_price, max_amount and
     * cost_gold are not copied into the instruction; the effective number stays on the projection.
     * The page draws enabled, label, summary and description for every declared action, and
     * max_price only for a sale. The editor displays the maximum amount for a gold request. The
     * room fee stays on the projection for the editor that draws cost_gold. The carriage roster
     * stays on the projection as the original text. It is not copied into the instruction.
     *
     * @param list<array<string, mixed>> $builtins
     * @return list<array<string, mixed>>
     */
    public static function annotateBuiltins(array $builtins): array
    {
        try {
            $rows = ActionMetadataDAO::readRows();
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionCatalog', 'Action metadata could not be read (' . $exception::class . ')');

            return $builtins;
        }
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[$row['owner'] . "\0" . $row['id']] = $row;
        }
        foreach ($builtins as $index => $action) {
            if (($action['source'] ?? null) !== 'builtin') {
                continue;
            }
            $definition = self::definition(self::OWNER, (string) ($action['id'] ?? ''));
            if ($definition === null) {
                continue;
            }
            $row = $byKey[self::OWNER . "\0" . $definition['id']] ?? null;
            $metadata = self::project(
                $definition,
                is_array($row) ? $row['revision'] : 0,
                is_array($row) ? $row['overrides'] : []
            );
            $builtins[$index]['metadata'] = $metadata;
            $builtins[$index]['label'] = $metadata['fields']['label']['effective'];
            $builtins[$index]['instruction'] = $metadata['fields']['description']['effective'];
            $builtins[$index]['summary'] = $metadata['fields']['summary']['effective'];
        }

        return $builtins;
    }

    /**
     * Checks a field edit against the declaration.
     *
     * @param array{fields: array<string, array<string, mixed>>} $definition
     * @param array<string, mixed> $set
     * @param list<string> $reset
     * @throws InvalidArgumentException When a field, a type or a bound is not one this action allows.
     */
    public static function checkEdit(array $definition, array $set, array $reset): void
    {
        if ($set === [] && $reset === []) {
            throw new InvalidArgumentException('Name at least one field to set or reset.');
        }
        foreach (array_keys($set) as $name) {
            if (in_array($name, self::IMMUTABLE, true)) {
                throw new InvalidArgumentException('The stable ID and protocol name cannot be changed.');
            }
            if (!isset($definition['fields'][$name])) {
                throw new InvalidArgumentException('A field in set is not editable on this action.');
            }
        }
        foreach ($reset as $name) {
            if (in_array($name, self::IMMUTABLE, true)) {
                throw new InvalidArgumentException('The stable ID and protocol name cannot be changed.');
            }
            if (!is_string($name) || !isset($definition['fields'][$name])) {
                throw new InvalidArgumentException('A field in reset is not editable on this action.');
            }
        }
        if (array_intersect(array_keys($set), $reset) !== []) {
            throw new InvalidArgumentException('A field cannot be set and reset in the same change.');
        }
        foreach ($set as $name => $value) {
            if (!self::accepts($definition['fields'][$name], $value)) {
                throw new InvalidArgumentException(self::rejection($name, $definition['fields'][$name]));
            }
        }
    }

    /**
     * Tells whether a stored owner can be kept.
     *
     * Core rows use the original 32-character lowercase form, including underscores.
     * A plugin owner uses the manifest id: lowercase words joined by hyphens, at most 64 characters.
     * A hyphen is not rewritten as an underscore, so rumor-desk and rumor_desk stay different owners.
     */
    public static function acceptsOwner(string $owner): bool
    {
        return preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $owner) === 1
            || (strlen($owner) <= self::MANIFEST_ID_LENGTH && preg_match('/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/', $owner) === 1);
    }

    /**
     * Tells whether a stored action id can be kept.
     *
     * The wire name is stored as registered. Capitals stay capitals, so TellSecret and tellsecret are different ids.
     */
    public static function acceptsActionId(string $id): bool
    {
        return preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,63}\z/', $id) === 1;
    }

    /**
     * Tells whether any accepted provider opted into metadata. Offer and invoke share one read only then.
     */
    public static function hasRegisteredOptIn(): bool
    {
        return self::$registered !== [];
    }

    /**
     * Remembers one declaration after the host has accepted it.
     *
     * The owner and wire name come from that contract. A declaration that did not opt in,
     * or whose values the handler cannot receive, is not published.
     *
     * @throws InvalidArgumentException When the contract is not an accepted opt-in the table can store.
     */
    public static function publishAccepted(ActionContract $contract): void
    {
        if ($contract->metadata === null || $contract->pluginId === ''
            || self::optInProblems($contract) !== []
            || !self::acceptsOwner($contract->pluginId)
            || !self::acceptsActionId($contract->wireName)) {
            throw new InvalidArgumentException('Only an accepted versioned action can publish metadata.');
        }
        self::$registered[$contract->pluginId . "\0" . $contract->wireName] = $contract;
    }

    /**
     * Forgets one published declaration when registration releases that action.
     */
    public static function releaseRegistered(string $owner, string $id): void
    {
        unset(self::$registered[$owner . "\0" . $id]);
    }

    /**
     * Forgets every published declaration and the shared override read.
     *
     * Tests call this between cases. A request does not: the process ends with the request.
     */
    public static function clearRegisteredCatalog(): void
    {
        self::$registered = [];
        self::$rows = null;
        self::$unreadable = false;
        ActionBase::forget();
    }

    /**
     * Names why an opt-in cannot be edited or passed to the handler. An empty list may be published.
     *
     * @return list<string>
     */
    public static function optInProblems(ActionContract $contract): array
    {
        $metadata = $contract->metadata;
        if ($metadata === null) {
            return [];
        }
        $problems = [];
        if (!self::acceptsText($metadata->summary, 1, self::SUMMARY_MAX)) {
            $problems[] = 'The metadata summary must be from 1 to ' . self::SUMMARY_MAX . ' characters.';
        }
        if (!self::acceptsText($metadata->description, 1, self::DESCRIPTION_MAX)) {
            $problems[] = 'The metadata description must be from 1 to ' . self::DESCRIPTION_MAX . ' characters.';
        }
        if (count($metadata->values()) > ActionMetadataOptIn::MAX_VALUES) {
            $problems[] = 'An action can declare at most ' . ActionMetadataOptIn::MAX_VALUES . ' typed metadata values.';
        }
        $seen = [];
        foreach ($metadata->values() as $value) {
            if (!$value instanceof ActionMetadataValue) {
                $problems[] = 'A metadata value must be an ActionMetadataValue.';
                continue;
            }
            if (isset($seen[$value->name])) {
                $problems[] = "Metadata value '{$value->name}' is declared more than once.";
                continue;
            }
            $seen[$value->name] = true;
            $problem = self::valueProblem($value);
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /**
     * Reads every override once so each offered action can share the same rows.
     *
     * A database that was never booted leaves the defaults in place, which is how tests
     * run a provider that has not stored an override. A failed read after boot blocks
     * every opted-in action until the next read.
     */
    public static function beginRead(): void
    {
        self::$rows = [];
        self::$unreadable = false;
        try {
            foreach (ActionMetadataDAO::readRows() as $row) {
                self::$rows[$row['owner'] . "\0" . $row['id']] = $row;
            }
        } catch (LogicException) {
            self::$rows = [];
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionMetadata', 'Plugin action metadata could not be read (' . $exception::class . ')');
            self::$unreadable = true;
            self::$rows = [];
        }
    }

    /**
     * Returns how one opted-in action is offered and run, or null when it did not opt in.
     *
     * runnable is false when the action is disabled, a guarded stored value cannot be applied,
     * or the shared read failed. settings contains only the declared typed values.
     *
     * revision is the policy that produced this state, or null when the read cannot name one.
     * It is compared with the revision admitted at offer time. It is not a model or wire field.
     *
     * @return array{runnable: bool, description: string, settings: array<string, bool|int|string>, revision: int|null}|null
     */
    public static function offerState(ActionContract $contract): ?array
    {
        if ($contract->metadata === null || $contract->pluginId === '') {
            return null;
        }
        if (self::$rows === null) {
            self::beginRead();
        }
        $empty = ['runnable' => false, 'description' => '', 'settings' => [], 'revision' => null];
        if (self::$unreadable) {
            return $empty;
        }
        $definition = self::definition($contract->pluginId, $contract->wireName);
        if ($definition === null) {
            return $empty;
        }
        $row = self::$rows[$contract->pluginId . "\0" . $contract->wireName] ?? null;
        $stored = is_array($row) ? $row['overrides'] : [];
        $revision = is_array($row) ? $row['revision'] : 0;
        $projected = self::project($definition, $revision, $stored);
        if (!is_int($projected['revision'] ?? null)) {
            return $empty;
        }
        $state = $empty;
        $state['revision'] = $projected['revision'];
        if (($projected['blocked_by_invalid_override'] ?? false) === true
            || ($projected['fields']['enabled']['effective'] ?? null) !== true) {
            return $state;
        }
        $settings = [];
        foreach ($contract->metadata->values() as $value) {
            $effective = $projected['fields'][$value->name]['effective'] ?? null;
            if (($value->type === 'boolean' && !is_bool($effective))
                || ($value->type === 'integer' && !is_int($effective))
                || ($value->type === 'string' && !is_string($effective))) {
                return $state;
            }
            $settings[$value->name] = $effective;
        }
        $description = $projected['fields']['description']['effective'] ?? '';
        $state['description'] = is_string($description) ? $description : '';
        $state['settings'] = $settings;
        $state['runnable'] = $state['description'] !== '';

        return $state;
    }

    /**
     * Builds the editable definition for one accepted opt-in. The id is the wire name, unchanged.
     *
     * @return array{owner: string, id: string, protocol_name: string, scopes: list<string>, fields: array<string, array<string, mixed>>, guards: list<string>}|null
     */
    private static function fromRegistered(ActionContract $contract): ?array
    {
        $metadata = $contract->metadata;
        if ($metadata === null || self::optInProblems($contract) !== []) {
            return null;
        }
        $fields = self::textFields($contract->wireName, [
            'summary' => $metadata->summary,
            'description' => $metadata->description,
        ], $metadata->enabled);
        $guards = ['enabled'];
        foreach ($metadata->values() as $value) {
            $fields[$value->name] = self::valueField($value);
            $guards[] = $value->name;
        }

        return [
            'owner' => $contract->pluginId,
            'id' => $contract->wireName,
            'protocol_name' => $contract->wireName,
            'scopes' => [],
            'guards' => $guards,
            'fields' => $fields,
        ];
    }

    /**
     * Returns the field declaration for one typed value the handler receives.
     *
     * @return array<string, mixed>
     */
    private static function valueField(ActionMetadataValue $value): array
    {
        if ($value->type === 'boolean') {
            return ['type' => 'boolean', 'default' => $value->default];
        }
        if ($value->type === 'integer') {
            return [
                'type' => 'integer',
                'default' => $value->default,
                'minimum' => $value->minimum,
                'maximum' => $value->maximum,
            ];
        }

        return [
            'type' => 'string',
            'default' => $value->default,
            'min_length' => $value->minLength,
            'max_length' => $value->maxLength,
        ];
    }

    /**
     * Returns why one typed value cannot be stored and passed to the handler.
     */
    private static function valueProblem(ActionMetadataValue $value): ?string
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $value->name) !== 1
            || in_array($value->name, self::RESERVED_VALUE_NAMES, true)) {
            return "Metadata value '{$value->name}' is not an editable typed value.";
        }
        if ($value->type === 'boolean') {
            return is_bool($value->default) && $value->minimum === null && $value->maximum === null
                && $value->minLength === null && $value->maxLength === null
                ? null
                : "Metadata value '{$value->name}' must be a boolean.";
        }
        if ($value->type === 'integer') {
            if (!is_int($value->default) || !is_int($value->minimum) || !is_int($value->maximum)
                || $value->minimum > $value->maximum
                || ($value->maximum - $value->minimum) > self::MAX_INTEGER_SPAN
                || $value->default < $value->minimum || $value->default > $value->maximum) {
                return "Metadata value '{$value->name}' must be an integer inside its declared bounds.";
            }

            return null;
        }
        if ($value->type === 'string') {
            if (!is_int($value->minLength) || !is_int($value->maxLength) || $value->minLength < 1
                || $value->maxLength > self::DESCRIPTION_MAX || $value->minLength > $value->maxLength
                || !self::acceptsText($value->default, $value->minLength, $value->maxLength)) {
                return "Metadata value '{$value->name}' must be text inside its declared length.";
            }

            return null;
        }

        return "Metadata value '{$value->name}' has type '{$value->type}', which the handler is not given.";
    }

    /**
     * Tells whether text can be stored in a metadata string field.
     */
    private static function acceptsText(mixed $value, int $minLength, int $maxLength): bool
    {
        if (!is_string($value) || trim($value) === '' || preg_match('/\p{C}/u', $value) === 1) {
            return false;
        }
        $length = mb_strlen($value, 'UTF-8');

        return $length >= $minLength && $length <= $maxLength;
    }

    /**
     * Returns offer_sale's declared fields. The price cap is part of the sale, not of every action.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function saleFields(): array
    {
        $text = self::suppliedText(ConfirmedTrading::actions(), ConfirmedTrading::ACTION, 'offer_sale');

        return self::textFields(ConfirmedTrading::ACTION, $text) + [
            'max_price' => [
                'type' => 'integer',
                'default' => ConfirmedTrading::MAX_PRICE,
                'minimum' => 0,
                'maximum' => ConfirmedTrading::MAX_PRICE,
            ],
        ];
    }

    /**
     * Returns wait_here's declared fields: enablement, the catalog label, and the prompt's two texts.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function waitFields(): array
    {
        return self::textFields(
            CompanionOrders::ACTION,
            self::suppliedText(CompanionOrders::actions(), CompanionOrders::ACTION, 'wait_here')
        );
    }

    /**
     * Returns go_to_sleep's declared fields: enablement, the catalog label, and the prompt's two texts.
     *
     * The defaults are the row CompanionOrders already shows. Enabled starts on. The wire name is not a field.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function sleepFields(): array
    {
        return self::textFields(
            CompanionOrders::SLEEP_ACTION,
            self::suppliedText(CompanionOrders::actions(false, true), CompanionOrders::SLEEP_ACTION, 'go_to_sleep')
        );
    }

    /**
     * Returns cast_known_spell's declared fields: enablement, the catalog label, and the prompt's two texts.
     *
     * The defaults are the row CastKnownSpellAction already shows. Enabled starts on. The wire name is not a field.
     * Spell and target lists are captured with the line. They are not metadata.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function castFields(): array
    {
        return self::textFields(
            CastKnownSpellAction::ACTION,
            self::suppliedText(CastKnownSpellAction::actions(), CastKnownSpellAction::ACTION, 'cast_known_spell')
        );
    }

    /**
     * Returns one combat action's declared fields: enabled, label, summary and description.
     *
     * Enabled defaults to false. Attack, brawl and surrender are hostile and change game state, so the
     * owner turns each one on. There is no price, cap or roster.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function combatFields(string $id): array
    {
        return self::textFields($id, self::suppliedText(CombatAction::actions(), $id, $id), false);
    }

    /**
     * Returns vampire_feed's declared fields: enabled, label, summary and description.
     *
     * Enabled defaults to true: the game offers it only to a vampire with a helpless victim in reach, and the
     * feeding does not kill. There is no price, cap or roster.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function vampireFeedFields(): array
    {
        return self::textFields(
            VampireFeedAction::ACTION,
            self::suppliedText(VampireFeedAction::actions(), VampireFeedAction::ACTION, VampireFeedAction::ACTION)
        );
    }

    /**
     * Returns take_gold_from_player's declared fields.
     *
     * Enabled defaults to false because the donor seed's is_activated is false. max_amount defaults
     * to the sale ceiling. Its minimum is 0 for the same reason max_price's minimum is 0: a stored
     * 0 is a real cap and seals no quote. The amount inside a quote is still from 1 to that cap.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function goldFields(): array
    {
        $text = self::suppliedText(
            TakeGoldFromPlayerAction::actions(),
            TakeGoldFromPlayerAction::ACTION,
            'take_gold_from_player'
        );

        return self::textFields(TakeGoldFromPlayerAction::ACTION, $text, false) + [
            'max_amount' => [
                'type' => 'integer',
                'default' => ConfirmedTrading::MAX_PRICE,
                'minimum' => 0,
                'maximum' => ConfirmedTrading::MAX_PRICE,
            ],
        ];
    }

    /**
     * Returns rent_room's declared fields.
     *
     * Enabled defaults to true. cost_gold uses RentRoomAction::DEFAULT_COST_GOLD and the name
     * RentRoomAction::COST_FIELD. The bounds are 1 through ConfirmedTrading::MAX_PRICE. The model
     * does not write this fee. Label, description and summary are the texts actions() already shows.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function rentFields(): array
    {
        $text = self::suppliedText(
            RentRoomAction::actions(),
            RentRoomAction::ACTION,
            RentRoomAction::ACTION
        );

        return self::textFields(RentRoomAction::ACTION, $text) + [
            RentRoomAction::COST_FIELD => [
                'type' => 'integer',
                'default' => RentRoomAction::DEFAULT_COST_GOLD,
                'minimum' => 1,
                'maximum' => ConfirmedTrading::MAX_PRICE,
            ],
        ];
    }

    /**
     * Uses the ride's prompt and declared defaults for the editable fare and driver roster.
     *
     * @param class-string<HireCarriageAction|HireFerryAction> $ride
     * @return array<string, array<string, mixed>>
     */
    private static function rideFields(string $ride): array
    {
        $text = self::suppliedText(
            $ride::actions(),
            $ride::ACTION,
            $ride::ACTION
        );

        return self::textFields($ride::ACTION, $text) + [
            $ride::COST_FIELD => [
                'type' => 'integer',
                'default' => $ride::DEFAULT_COST_GOLD,
                'minimum' => 1,
                'maximum' => ConfirmedTrading::MAX_PRICE,
            ],
            $ride::ROSTER_FIELD => [
                'type' => 'string',
                'format' => 'driver_roster',
                'default' => $ride::DEFAULT_ROSTER,
                'min_length' => 1,
                'max_length' => $ride::MAX_ROSTER_CHARS,
            ],
        ];
    }

    /**
     * Returns the fields of one typed narrator action. All five ship disabled. Each adds its integer caps from
     * NarratorActions::CAP_FIELDS: spawn item max_count, give gold max_amount, teleport NPC max_per_playthrough and
     * cooldown_minutes, spawn NPC max_per_playthrough, max_per_hour and max_active; teleport has no cap.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function narratorFields(string $id): array
    {
        $fields = self::textFields($id, self::suppliedText(NarratorActions::actions(), $id, $id), false);
        $fields['label']['default'] = str_replace(' npc', ' NPC', $fields['label']['default']);
        foreach (NarratorActions::CAP_FIELDS[$id] ?? [] as $field => [$default, $minimum, $maximum]) {
            $fields[$field] = ['type' => 'integer', 'default' => $default, 'minimum' => $minimum, 'maximum' => $maximum];
        }

        return $fields;
    }

    /**
     * Returns the text fields of a built-in that has no fields of its own, or null when it is not a built-in.
     *
     * The defaults are the prompt row the action already shows. A default longer than DESCRIPTION_MAX keeps
     * its length as the editing limit, so the shipped text stays valid.
     *
     * @return array<string, array<string, mixed>>|null
     */
    private static function builtinFields(string $id): ?array
    {
        if (!in_array($id, ActionEligibility::actionIds(), true)) {
            return null;
        }
        $rows = $id === TakeHeldItemAction::ACTION ? TakeHeldItemAction::actions() : (ActionDefinitions::forAction($id)?->promptRows() ?? []);
        foreach ($rows as $row) {
            if (($row['name'] ?? null) !== $id || !is_string($row['description'] ?? null)) {
                continue;
            }
            $description = trim(preg_replace('/\s+/u', ' ', $row['description']) ?? '');
            $summary = mb_substr(DialogueActions::summaryOf(['description' => $description] + $row), 0, self::SUMMARY_MAX, 'UTF-8');
            $fields = self::textFields($id, ['summary' => $summary, 'description' => $description]);
            $fields['description']['max_length'] = max(self::DESCRIPTION_MAX, mb_strlen($description, 'UTF-8'));

            return $fields;
        }

        return null;
    }

    /**
     * Returns the fields every action shares beyond its text: the return message, the category and, when the
     * action can be asked about, the confirmation.
     *
     * $confirmation is the default ("none" or "ask"), or null when Ask is not offered for this action.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function sharedFields(string $id, string $returnMessage, string $category, ?string $confirmation): array
    {
        $fields = [
            'return_message' => [
                'type' => 'string',
                'default' => $returnMessage,
                'optional' => true,
                'min_length' => 0,
                'max_length' => self::RETURN_MESSAGE_MAX,
            ],
            'category' => ['type' => 'string', 'default' => $category, 'options' => self::CATEGORIES],
        ];
        if ($confirmation !== null) {
            $fields['confirmation'] = ['type' => 'string', 'default' => $confirmation, 'options' => ['none', self::CONFIRM_ASK]];
        }

        return $fields;
    }

    /**
     * Tells whether the generic Ask can be offered for a built-in: it has no confirmation of its own, and the game
     * receives it as a dialogue.action it reports a receipt for, so a cancel is reported like any other outcome.
     */
    public static function confirmable(string $id): bool
    {
        $definition = ActionDefinitions::forAction($id);

        return $definition !== null && $definition->confirmation === ActionDefinition::CONFIRM_NONE
            && !in_array($id, self::SELF_MANAGED, true)
            && in_array($id, ActionDefinitions::receiptActions(), true);
    }

    /**
     * Returns the category a built-in ships in.
     */
    public static function defaultCategory(string $id): string
    {
        return match (true) {
            in_array($id, ['travel_to', 'go_through', 'move_to', 'set_pace', 'follow_actor', 'return_back_home', 'come_closer'], true) => 'movement',
            in_array($id, ['follow_player', 'wait_here', 'end_order', 'take_seat', 'go_to_sleep', 'make_follower'], true) => 'companion',
            in_array($id, ['attack', 'brawl', 'surrender', 'sheathe_weapon', 'vampire_feed'], true) => 'combat',
            in_array($id, ['cast_known_spell', 'use_soulgaze'], true) => 'magic',
            in_array($id, ['offer_sale', 'take_gold_from_player', 'give_gold_to', 'give_item_to'], true) => 'trade',
            in_array($id, ['open_inventory', 'accept_gift', 'equip_gear', 'remove_gear', 'consume', 'pick_up_item', 'take_held_item', 'check_inventory'], true) => 'items',
            in_array($id, ['toast', 'end_conversation'], true) => 'social',
            in_array($id, ['rent_room', 'hire_carriage', 'hire_ferry', 'training'], true) => 'services',
            in_array($id, ['forgive_crime', 'add_bounty', 'pay_bounty', 'arrest_player'], true) => 'crime',
            in_array($id, [...array_keys(ScheduleAction::ACTIONS), NpcTaskAction::CREATE, NpcTaskAction::RESOLVE], true) => 'plans',
            in_array($id, ['perform_song', 'read_book', 'resume_reading', 'stop_reading'], true) => 'books_music',
            in_array($id, NarratorActions::ACTIONS, true) => 'narrator',
            // Inspect, inspect surroundings and any built-in added later without a category of its own.
            default => 'other',
        };
    }

    /**
     * Returns a built-in's shipped label: the label its ActionDefinitions family declares when the family is that one
     * action, otherwise a plain reading of the ID. A family label such as "Companion orders" names several actions.
     */
    public static function defaultLabel(string $id): string
    {
        $definition = ActionDefinitions::forAction($id);

        return $definition !== null && $definition->family === $id ? $definition->label : ucfirst(str_replace('_', ' ', $id));
    }

    /**
     * Builds the editable definition of one plugin content action from the plugin's own values: the shared text and
     * behaviour fields, then the plugin's settings.
     *
     * @param array<string, mixed> $content One ContentActions::all() entry.
     * @return array{owner: string, id: string, protocol_name: string, scopes: list<string>, fields: array<string, array<string, mixed>>, content: true}
     */
    private static function contentDefinition(array $content): array
    {
        $fields = self::textFields($content['id'], [
            'summary' => $content['summary'],
            'description' => $content['description'],
        ], $content['enabled']);
        $fields['label']['default'] = $content['label'];

        // A plugin action that replaces built-ins gets a switch to keep them offered, shown with its settings.
        $replace = ($content['replaces'] ?? []) === [] ? [] : [self::REPLACE_FIELD => [
            'type' => 'boolean',
            'default' => true,
            'label' => 'Replace built-in actions',
            'note' => 'While this action is offered, hide: ' . implode(', ', $content['replaces']) . '. Off keeps them offered.',
            'setting' => true,
        ]];

        return [
            'owner' => $content['owner'],
            'id' => $content['id'],
            'protocol_name' => $content['id'],
            'scopes' => ['npc'],
            'content' => true,
            'fields' => $fields + self::sharedFields(
                $content['id'],
                $content['return_message'],
                $content['category'],
                $content['confirmation']
            ) + $content['settings'] + $replace,
        ];
    }

    /**
     * Returns the effective values of one action's editable fields, from the shared read, or null when it has none.
     *
     * blocked is true when the action must not be offered: disabled, a guarded stored value is invalid, or (for an
     * plugin content action) the overrides could not be read. A failed read leaves a built-in at its defaults, as the
     * offer policies do.
     *
     * @return array{blocked: bool, values: array<string, mixed>, supplied: array<string, mixed>}|null
     */
    public static function effective(string $owner, string $id): ?array
    {
        $definition = self::definition($owner, $id);
        if ($definition === null) {
            return null;
        }
        if (self::$rows === null) {
            self::beginRead();
        }
        $row = self::$rows[$owner . "\0" . $id] ?? null;
        $projected = self::project($definition, is_array($row) ? $row['revision'] : 0, is_array($row) ? $row['overrides'] : []);
        $values = [];
        $supplied = [];
        foreach ($projected['fields'] as $name => $field) {
            $values[$name] = $field['effective'];
            if ($field['supplied'] !== null) {
                $supplied[$name] = $field['supplied'];
            }
        }
        $blocked = ($projected['blocked_by_invalid_override'] ?? false) === true
            || self::blockedByProblems($projected['problems'], 'enabled')
            || $values['enabled'] !== true
            || ($owner !== self::OWNER && self::$unreadable);

        return ['blocked' => $blocked, 'values' => $values, 'supplied' => $supplied];
    }

    /**
     * Applies the user's enablement and text to the offered built-in rows that do not read their own metadata.
     *
     * A disabled action leaves the list and is named in withheld with the reason "disabled". An edited summary or
     * description replaces the row's text; an untouched one keeps the row as its owner wrote it, including any
     * list the server added for this line. Self-managed and plugin rows are left as they are.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{rows: list<array<string, mixed>>, withheld: list<array{id: string, reason: string}>}
     */
    public static function applyToRows(array $rows): array
    {
        $kept = [];
        $withheld = [];
        foreach ($rows as $row) {
            $name = is_array($row) ? ($row['name'] ?? null) : null;
            if (!is_string($name) || in_array($name, self::SELF_MANAGED, true) || ActionEligibility::ownerOf($name) !== self::OWNER) {
                $kept[] = $row;
                continue;
            }
            $effective = self::effective(self::OWNER, $name);
            if ($effective !== null && $effective['values']['enabled'] !== true) {
                $withheld[] = ['id' => $name, 'reason' => 'disabled'];
                continue;
            }
            foreach (['description', 'summary'] as $field) {
                if (isset($effective['supplied'][$field]) && (isset($row[$field]) || $field === 'description')) {
                    // A row that adds a list for this line (targets, fees) after the default text keeps that list.
                    $default = self::definition(self::OWNER, $name)['fields'][$field]['default'] ?? '';
                    $offered = is_string($row[$field] ?? null) ? trim(preg_replace('/\s+/u', ' ', $row[$field]) ?? '') : '';
                    $suffix = is_string($default) && $default !== '' && str_starts_with($offered, $default)
                        ? substr($offered, strlen($default)) : '';
                    $row[$field] = $effective['supplied'][$field] . $suffix;
                }
            }
            $kept[] = $row;
        }

        return ['rows' => $kept, 'withheld' => $withheld];
    }

    /**
     * Returns the effective return-message template of one action, or '' when the standard wording applies.
     */
    public static function returnMessage(string $owner, string $id): string
    {
        $template = self::effective($owner, $id)['values']['return_message'] ?? '';

        return is_string($template) ? $template : '';
    }

    /**
     * Tells whether the user asked the game to confirm this action before it runs.
     */
    public static function asksFirst(string $owner, string $id): bool
    {
        return (self::effective($owner, $id)['values']['confirmation'] ?? null) === self::CONFIRM_ASK;
    }

    /**
     * Returns the enabled flag, display label, description and summary shared by declared actions.
     *
     * $enabled is true for the actions that ship on. Take gold passes false.
     *
     * @param array{summary: string, description: string} $text
     * @return array<string, array<string, mixed>>
     */
    private static function textFields(string $id, array $text, bool $enabled = true): array
    {
        return [
            'enabled' => ['type' => 'boolean', 'default' => $enabled],
            'label' => [
                'type' => 'string',
                'default' => ucfirst(str_replace('_', ' ', $id)),
                'min_length' => 1,
                'max_length' => self::LABEL_MAX,
            ],
            'description' => [
                'type' => 'string',
                'default' => $text['description'],
                'min_length' => 1,
                'max_length' => self::DESCRIPTION_MAX,
            ],
            'summary' => [
                'type' => 'string',
                'default' => $text['summary'],
                'min_length' => 1,
                'max_length' => self::SUMMARY_MAX,
            ],
        ];
    }

    /**
     * Returns the scopes this action already offers that metadata is allowed to name.
     *
     * Director is selected only for an action whose declaration already lists it. A sale stays npc.
     * Take gold is not in the registry yet, so its own NPC-only scope is used until a declaration
     * lists one. A later registry row replaces that fallback.
     *
     * @return list<string>
     */
    private static function selectedScopes(string $id): array
    {
        $available = ActionRegistry::find($id)?->scopes
            ?? ($id === TakeGoldFromPlayerAction::ACTION ? TakeGoldFromPlayerAction::SCOPES : []);
        $selected = [];
        // The narrator scope is only ever a built-in narrator action's; plugins cannot claim it.
        foreach ([...self::OFFER_SCOPES, ...NarratorActions::SCOPES] as $scope) {
            if (in_array($scope, $available, true)) {
                $selected[] = $scope;
            }
        }

        return $selected;
    }

    /**
     * Returns the summary and description the owning action already shows the model.
     *
     * @param list<array<string, mixed>> $actions
     * @return array{summary: string, description: string}
     */
    private static function suppliedText(array $actions, string $name, string $label): array
    {
        foreach ($actions as $action) {
            if (($action['name'] ?? null) === $name
                && is_string($action['summary'] ?? null) && is_string($action['description'] ?? null)) {
                return ['summary' => $action['summary'], 'description' => $action['description']];
            }
        }

        throw new LogicException($label . ' has no supplied summary and description.');
    }

    /**
     * Tells whether a decoded JSON value is an object rather than a list.
     *
     * An empty array represents a stored reset with no overrides.
     */
    private static function isObject(mixed $stored): bool
    {
        return is_array($stored) && ($stored === [] || !array_is_list($stored));
    }

    /**
     * Tells whether one stored or submitted value matches the field declaration.
     *
     * @param array<string, mixed> $field
     */
    private static function accepts(array $field, mixed $value): bool
    {
        if ($field['type'] === 'boolean') {
            return is_bool($value);
        }
        if ($field['type'] === 'integer') {
            return is_int($value) && $value >= $field['minimum'] && $value <= $field['maximum'];
        }
        if ($field['type'] === 'number') {
            return (is_int($value) || is_float($value)) && $value >= $field['minimum'] && $value <= $field['maximum'];
        }
        if (($field['format'] ?? null) === 'driver_roster') {
            return HireCarriageAction::roster($value) !== null;
        }
        if (isset($field['options'])) {
            return in_array($value, $field['options'], true);
        }
        if (($field['optional'] ?? false) === true && $value === '') {
            return true;
        }
        if (!is_string($value) || trim($value) === '' || preg_match('/\p{C}/u', $value) === 1) {
            return false;
        }
        $length = mb_strlen($value, 'UTF-8');

        return $length >= $field['min_length'] && $length <= $field['max_length'];
    }

    /**
     * Returns the fixed refusal for a submitted value.
     *
     * @param array<string, mixed> $field
     */
    private static function rejection(string $name, array $field): string
    {
        if ($field['type'] === 'boolean') {
            return $name . ' must be a boolean.';
        }
        if ($field['type'] === 'integer') {
            return $name . ' must be an integer from ' . $field['minimum'] . ' to ' . $field['maximum'] . '.';
        }
        if ($field['type'] === 'number') {
            return $name . ' must be a number from ' . $field['minimum'] . ' to ' . $field['maximum'] . '.';
        }
        if (($field['format'] ?? null) === 'driver_roster') {
            return $name . ' must contain one unique driver name per line, up to ' . $field['max_length'] . ' characters total.';
        }
        if (isset($field['options'])) {
            return $name . ' must be one of: ' . implode(', ', $field['options']) . '.';
        }

        return $name . ' must be from ' . $field['min_length'] . ' to ' . $field['max_length'] . ' characters.';
    }

    /**
     * Returns the fixed reason for one stored value the declaration rejects.
     *
     * @param array<string, mixed> $field
     */
    private static function incompatibleReason(string $name, array $field): string
    {
        if ($field['type'] === 'boolean') {
            return 'Stored ' . $name . ' is not a boolean.';
        }
        if ($field['type'] === 'integer' || $field['type'] === 'number') {
            return 'Stored ' . $name . ' is outside the declared bounds.';
        }

        return 'Stored ' . $name . ' is not valid text for this field.';
    }
}
