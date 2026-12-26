<?php

/**
 * Who may be offered a built-in action, and how long its in-game hold lasts.
 *
 * The policy is a sparse object stored beside the action's metadata overrides, in
 * core_action_custom.policy, under owner core and the action's protocol ID. A missing row or an
 * empty object keeps every default: the built-in's shipped rules and hold in core_action (any NPC the
 * game offers it for, and the code's hold, until a release ships others).
 *
 * Fields, each optional:
 * - allow_npcs, deny_npcs: NPC names, matched whole and without case. A non-empty allow list
 *   offers the action to those NPCs only. A deny entry always wins.
 * - allow_knowledge_tags, deny_knowledge_tags: faction tags matched against the NPC's stored knowledge tags
 *   (the NPC page's Oghma knowledge tags). A non-empty allow list needs at least one shared tag.
 * - role_check: for guard, innkeeper and trainer actions only. When true, the server also checks
 *   the role from the stored NPC name and actor class, or role_names. The game's own flag still
 *   has to arrive: this is a second gate, never a replacement for it. Carriage and ferry rides
 *   already check their driver roster on the server, so they have no role_check field.
 * - role_names: extra names that pass the role check, such as modded guards.
 * - cooldown_seconds: for actions with an in-game hold, in in-game seconds from 0 (no hold) to
 *   MAX_COOLDOWN; the hold ledgers stay as they are, only the window changes. Every other built-in
 *   that reports a receipt, and every plugin content action, takes it too, in real seconds since that
 *   NPC's last applied receipt (built-in) or last run in game (plugin content).
 * - Context rules, for every built-in and plugin content action: available_to (npc, follower),
 *   require_state and forbid_state (in_combat, weapon_drawn, sitting, sleeping, sneaking of the
 *   answering NPC), location_type (interior or exterior), allow_locations and deny_locations (text
 *   found in the location name, without case), hours_from and hours_to (an in-game hour window,
 *   which may wrap past midnight), rechat (hide or only), require_actor_state and
 *   forbid_actor_state (keys "<plugin id>.<name>" a plugin set on the answering NPC with
 *   CHIM_API.SetActorState, see ActorStates), require_game_faction and forbid_game_faction (factions the
 *   answering NPC is in now, as "<game file>:<local form id>" from its scene_observation row), and
 *   require_player_state and forbid_player_state (the player's in_combat, weapon_drawn or sneaking, or
 *   a plugin key set on the player). An unknown NPC state, faction or player state fails a require rule
 *   and passes a forbid rule; an unknown location, location type or hour fails the rules that need it.
 *   Context rules are checked on dialogue and Rechat turns only.
 * - scene_moods: for plugin content actions and the built-ins in SceneMoodActions::BUILTINS. While the stored scene
 *   mood is one of these, a Rechat continuation offers the action even when the responder profile keeps Rechat
 *   speech-only, and the rechat rule does not hide it (see SceneMoodActions). It never restricts the action.
 *
 * These are restrictions on top of the game's offer. A policy read that fails is logged and the
 * defaults apply, as they do before the database is booted. The metadata gates of the declared
 * actions already fail closed on the same table.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Core\DbManager\Dao\ActionReceiptDAO;
use Chim\Core\DbManager\Dao\PluginGameDAO;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcActor;
use Chim\Lib\Logger;
use Chim\Lib\PronunciationDictionary;
use Chim\Managers\BglManager\BglNeeds;
use Chim\Managers\DecisionManager\SceneClassifier;
use Chim\Managers\PluginManager\ActorStates;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class ActionEligibility
{
    public const ROLE_GUARD = 'guard';
    public const ROLE_INNKEEPER = 'innkeeper';
    public const ROLE_TRAINER = 'trainer';
    public const ROLE_CARRIAGE_DRIVER = 'carriage_driver';
    public const ROLE_FERRYMAN = 'ferryman';

    public const MAX_COOLDOWN = 86400;
    public const MAX_NAMES = 32;
    public const MAX_NAME_CHARS = 64;

    public const ELIGIBLE = 'eligible';
    public const DENIED_NPC = 'denied_npc';
    public const NOT_ALLOWED_NPC = 'not_allowed_npc';
    public const DENIED_FACTION = 'denied_faction';
    public const NOT_ALLOWED_FACTION = 'not_allowed_faction';
    public const ROLE_MISSING = 'role_missing';
    public const NPC_UNKNOWN = 'npc_unknown';
    public const RULE_AUDIENCE = 'rule_audience';
    public const RULE_STATE = 'rule_state';
    public const RULE_LOCATION = 'rule_location';
    public const RULE_HOURS = 'rule_hours';
    public const RULE_RECHAT = 'rule_rechat';
    public const RULE_ACTOR_STATE = 'rule_actor_state';
    public const RULE_FACTION = 'rule_faction';
    public const RULE_PLAYER_STATE = 'rule_player_state';
    /** A built-in hidden because a plugin content action that replaces it is offered (ContentActions::replacements). */
    public const REPLACED = 'replaced';
    public const COOLDOWN = 'cooldown';

    /** NPC states a context rule may require or forbid, as the turn's listener state reports them. */
    public const STATES = ['in_combat', 'weapon_drawn', 'sitting', 'sleeping', 'sneaking'];

    /** Most plugin state keys one require_actor_state or forbid_actor_state list may name. */
    public const MAX_STATE_KEYS = 8;

    /** The player facts the game reports on every line (scene_observation.player), for the player state rules. */
    public const PLAYER_FLAGS = ['in_combat', 'weapon_drawn', 'sneaking'];

    /** A faction as "<game file>:<local form id>", such as Skyrim.esm:0005C84E; at most MAX_FACTIONS per list. */
    public const FACTION_PATTERN = '#\A[^\\/:*?"<>|\p{C}]{1,250}\.es[mpl]:[0-9A-Fa-f]{1,8}\z#u';
    public const MAX_FACTIONS = 16;

    /** Who a context rule may offer an action to. */
    public const AUDIENCES = ['npc', 'follower'];

    /** The context rule fields every built-in and plugin content action accepts. */
    public const CONTEXT_FIELDS = [
        'available_to', 'require_state', 'forbid_state', 'location_type', 'allow_locations', 'deny_locations',
        'hours_from', 'hours_to', 'rechat', 'require_actor_state', 'forbid_actor_state', 'require_game_faction', 'forbid_game_faction',
        'require_player_state', 'forbid_player_state',
    ];

    /**
     * The policy fields of a plugin content action: the name lists, the context rules and a generic cooldown. A content
     * action is offered on ordinary lines, and on Rechat turns only when it sets on_rechat, so it has no rechat rule.
     */
    public const CONTENT_FIELDS = [
        'allow_npcs', 'deny_npcs', 'allow_knowledge_tags', 'deny_knowledge_tags', 'available_to', 'require_state', 'forbid_state',
        'location_type', 'allow_locations', 'deny_locations', 'hours_from', 'hours_to', 'require_actor_state',
        'forbid_actor_state', 'require_game_faction', 'forbid_game_faction', 'require_player_state', 'forbid_player_state', 'cooldown_seconds',
        SceneMoodActions::FIELD,
    ];

    private const LIST_FIELDS = ['allow_npcs', 'deny_npcs', 'allow_knowledge_tags', 'deny_knowledge_tags'];

    /** The role each role-bound action needs. Rides check their driver roster in their own class. */
    private const ROLES = [
        AddBountyAction::ACTION => self::ROLE_GUARD,
        PayBountyAction::ACTION => self::ROLE_GUARD,
        ArrestPlayerAction::ACTION => self::ROLE_GUARD,
        ForgiveCrimeAction::ACTION => self::ROLE_GUARD,
        RentRoomAction::ACTION => self::ROLE_INNKEEPER,
        TrainingAction::ACTION => self::ROLE_TRAINER,
        HireCarriageAction::ACTION => self::ROLE_CARRIAGE_DRIVER,
        HireFerryAction::ACTION => self::ROLE_FERRYMAN,
    ];

    /** Vanilla innkeepers who rent rooms. role_names adds any other. */
    private const DEFAULT_INNKEEPERS = [
        'Hulda', 'Orgnar', 'Elda Early-Dawn', 'Keerava', 'Corpulus Vinius', 'Kleppr', 'Mralki',
        'Iddra', 'Faida', 'Haran', 'Dagur', 'Wilhelm', 'Hadring', 'Eydis', 'Jonna',
    ];

    /** @var array<int, array{name: string, actor_class: ?string, tags: list<string>}|null> */
    private static array $subjects = [];

    /**
     * The built-in ids, built once: the registry is code, so it does not change while a process runs.
     *
     * @var list<string>|null
     */
    private static ?array $actionIds = null;

    /**
     * Returns the built-in actions a policy can be saved for, in catalog order.
     *
     * @return list<string>
     */
    public static function actionIds(): array
    {
        if (self::$actionIds !== null) {
            return self::$actionIds;
        }
        $ids = [];
        foreach (ActionRegistry::declarations() as $declaration) {
            $ids[$declaration->name] = true;
        }
        // Opt-in families (rides, party join, return home, travel, move, pace) are offered by their own gate
        // and still pass through the same row filter.
        foreach (ActionDefinitions::all() as $definition) {
            if (!$definition->optIn || !$definition->registered) {
                continue;
            }
            foreach ($definition->names() as $name) {
                $ids[$name] = true;
            }
        }
        // Wired by hand outside the registry, but still editable built-ins.
        $ids[TakeHeldItemAction::ACTION] = true;
        self::$actionIds = array_keys($ids);

        return self::$actionIds;
    }

    /**
     * Returns the owner a policy of this action is stored under: core for a built-in, the plugin id for a plugin
     * content action, or null when no policy can be saved for it.
     */
    public static function ownerOf(string $id): ?string
    {
        if (in_array($id, self::actionIds(), true)) {
            return ActionMetadata::OWNER;
        }

        return ContentActions::find($id)['owner'] ?? null;
    }

    /** The holds whose window a saved cooldown_seconds changes: the owner class reads it on every check and claim. */
    private const EDITABLE_COOLDOWNS = [
        ComeCloserAction::ACTION, ToastAction::ACTION, CompanionOrders::FOLLOW_ACTION, CompanionOrders::WAIT_ACTION,
        FollowActorAction::ACTION, UseSoulGazeAction::ACTION, ReturnBackHomeAction::ACTION,
        OpenInventoryAction::ACTION,
    ];

    /**
     * Actions whose hold is another action's: travel_to waits on the same Background Life drive history as
     * return home, and the gift menu shares the inventory menu's hold.
     */
    private const SHARED_COOLDOWNS = [
        TravelToAction::ACTION => ReturnBackHomeAction::ACTION,
        AcceptGiftAction::ACTION => OpenInventoryAction::ACTION,
    ];

    /**
     * Returns the action whose saved cooldown governs this action's hold, or null when it has none.
     */
    public static function cooldownOwner(string $id): ?string
    {
        if (in_array($id, self::EDITABLE_COOLDOWNS, true)) {
            return $id;
        }

        return self::SHARED_COOLDOWNS[$id] ?? null;
    }

    /**
     * Returns the default hold of an action in in-game seconds, or null when it has none: the shipped value in
     * core_action, or the code's before that table is read.
     */
    public static function defaultCooldown(string $id): ?int
    {
        $base = ActionBase::defaults($id);
        if ($base !== null && self::cooldownOwner($id) !== null) {
            return is_int($base['cooldown_seconds']) ? $base['cooldown_seconds'] : self::shippedCooldown($id);
        }

        return self::shippedCooldown($id);
    }

    /**
     * Returns the hold an action's code ships, in in-game seconds, or null when it has none. ActionBase::sync()
     * stores it in core_action.
     */
    public static function shippedCooldown(string $id): ?int
    {
        // The F39 definition is the shared catalog value; the constants below are the owners' enforced defaults.
        $declared = ActionDefinitions::forAction($id)?->cooldownFor($id)['seconds'] ?? null;
        if (is_int($declared) && self::cooldownOwner($id) !== null) {
            return $declared;
        }

        return match ($id) {
            ComeCloserAction::ACTION => ComeCloserAction::DONOR_COOLDOWN_SECONDS,
            ToastAction::ACTION => ToastAction::DONOR_COOLDOWN_SECONDS,
            CompanionOrders::FOLLOW_ACTION => CompanionOrders::FOLLOW_COOLDOWN_SECONDS,
            CompanionOrders::WAIT_ACTION => CompanionOrders::WAIT_COOLDOWN_SECONDS,
            FollowActorAction::ACTION => FollowActorAction::COOLDOWN_SECONDS,
            UseSoulGazeAction::ACTION => UseSoulGazeAction::COOLDOWN_SECONDS,
            ReturnBackHomeAction::ACTION, TravelToAction::ACTION => ReturnBackHomeAction::DONOR_COOLDOWN_SECONDS,
            OpenInventoryAction::ACTION, AcceptGiftAction::ACTION => OpenInventoryAction::COOLDOWN_SECONDS,
            default => null,
        };
    }

    /**
     * Returns the role an action is bound to, or null.
     */
    public static function role(string $id): ?string
    {
        return self::ROLES[$id] ?? null;
    }

    /**
     * Returns the fields this action's policy accepts.
     *
     * @return list<string>|null Null when the action is not an editable built-in.
     */
    public static function fields(string $id): ?array
    {
        $owner = self::ownerOf($id);
        if ($owner === null) {
            return null;
        }
        if ($owner !== ActionMetadata::OWNER) {
            return self::CONTENT_FIELDS;
        }
        $fields = [...self::LIST_FIELDS, ...self::CONTEXT_FIELDS];
        $role = self::role($id);
        if ($role !== null && $role !== self::ROLE_CARRIAGE_DRIVER && $role !== self::ROLE_FERRYMAN) {
            $fields[] = 'role_check';
            $fields[] = 'role_names';
        }
        // A hold of its own, or the generic one: real seconds since the NPC's last applied receipt of it.
        if (in_array($id, self::EDITABLE_COOLDOWNS, true)
            || (self::cooldownOwner($id) === null && in_array($id, ActionDefinitions::receiptActions(), true))) {
            $fields[] = 'cooldown_seconds';
        }
        if (SceneMoodActions::accepts($id, false)) {
            $fields[] = SceneMoodActions::FIELD;
        }

        return $fields;
    }

    /**
     * Checks a submitted policy and returns it in its stored form: empty lists, a false role check
     * and a cooldown equal to the default are left out.
     *
     * $whole is false when validate() checks one stored field alone, so a pair is not refused for its other half.
     * $fields replaces the action's own field list; ContentActionFile passes CONTENT_FIELDS for an action not stored yet.
     *
     * @param list<string>|null $fields
     * @return array<string, mixed>
     * @throws InvalidArgumentException When a field, a type or a bound is not one this action allows.
     */
    public static function normalize(string $id, mixed $policy, bool $whole = true, ?array $fields = null): array
    {
        $fields ??= self::fields($id) ?? throw new InvalidArgumentException('The action has no editable policy.');
        if (!is_array($policy) || ($policy !== [] && array_is_list($policy))) {
            throw new InvalidArgumentException('policy must be an object.');
        }
        $stored = [];
        foreach ($policy as $name => $value) {
            if (!is_string($name) || !in_array($name, $fields, true)) {
                throw new InvalidArgumentException('policy field ' . (is_string($name) ? $name : '?') . ' is not editable on this action.');
            }
            if (in_array($name, self::LIST_FIELDS, true) || $name === 'role_names') {
                $list = self::nameList($value);
                if ($list === null) {
                    throw new InvalidArgumentException($name . ' must be a list of up to ' . self::MAX_NAMES
                        . ' different names of 1 to ' . self::MAX_NAME_CHARS . ' characters.');
                }
                if ($list !== []) {
                    $stored[$name] = $list;
                }
                continue;
            }
            if (in_array($name, self::CONTEXT_FIELDS, true)) {
                $checked = self::contextValue($name, $value);
                if ($checked !== null) {
                    $stored[$name] = $checked;
                }
                continue;
            }
            if ($name === SceneMoodActions::FIELD) {
                $moods = SceneMoodActions::normalize($value);
                if ($moods !== null) {
                    $stored[$name] = $moods;
                }
                continue;
            }
            if ($name === 'role_check') {
                if (!is_bool($value)) {
                    throw new InvalidArgumentException('role_check must be a boolean.');
                }
                if ($value) {
                    $stored[$name] = true;
                }
                continue;
            }
            if (!is_int($value) || $value < 0 || $value > self::MAX_COOLDOWN) {
                throw new InvalidArgumentException('cooldown_seconds must be a whole number from 0 to ' . self::MAX_COOLDOWN . '.');
            }
            if ($value !== (self::defaultCooldown($id) ?? 0)) {
                $stored[$name] = $value;
            }
        }
        if ($whole && array_key_exists('hours_from', $stored) !== array_key_exists('hours_to', $stored)) {
            throw new InvalidArgumentException('hours_from and hours_to are set together.');
        }
        if (array_intersect($stored['require_state'] ?? [], $stored['forbid_state'] ?? []) !== []) {
            throw new InvalidArgumentException('A state cannot be both required and forbidden.');
        }
        foreach (['actor_state' => 'A plugin state', 'faction' => 'A faction', 'player_state' => 'A player state'] as $rule => $words) {
            if (array_intersect($stored['require_' . $rule] ?? [], $stored['forbid_' . $rule] ?? []) !== []) {
                throw new InvalidArgumentException($words . ' cannot be both required and forbidden.');
            }
        }
        ksort($stored);

        return $stored;
    }

    /**
     * Checks one context rule value and returns its stored form, or null when it keeps the default.
     *
     * Lists are kept in the declared order, so the same rules always store the same object.
     *
     * @throws InvalidArgumentException When the value is not one the rule accepts.
     */
    private static function contextValue(string $name, mixed $value): mixed
    {
        if ($name === 'available_to' || $name === 'require_state' || $name === 'forbid_state') {
            $allowed = $name === 'available_to' ? self::AUDIENCES : self::STATES;
            if (!is_array($value) || !array_is_list($value) || array_diff($value, $allowed) !== []) {
                throw new InvalidArgumentException($name . ' must be a list of: ' . implode(', ', $allowed) . '.');
            }
            if ($name === 'available_to' && $value === []) {
                throw new InvalidArgumentException('available_to must name npc, follower or both.');
            }
            $list = array_values(array_intersect($allowed, $value));

            return $list === [] || ($name === 'available_to' && $list === self::AUDIENCES) ? null : $list;
        }
        if ($name === 'require_actor_state' || $name === 'forbid_actor_state') {
            // Plugin state keys, as CHIM_API.SetActorState takes them; sorted so the same rules store the same object.
            $valid = is_array($value) && array_is_list($value) && count($value) <= self::MAX_STATE_KEYS
                && count(array_unique($value, SORT_REGULAR)) === count($value);
            foreach ($valid ? $value : [] as $key) {
                $valid = $valid && is_string($key) && preg_match(ActorStates::KEY_PATTERN, $key) === 1;
            }
            if (!$valid) {
                throw new InvalidArgumentException($name . ' must be a list of up to ' . self::MAX_STATE_KEYS
                    . ' different plugin state keys such as my-mod.follower.');
            }
            sort($value);

            return $value === [] ? null : $value;
        }
        if ($name === 'require_game_faction' || $name === 'forbid_game_faction') {
            // Stored as "<game file>:<8 hex digits>", sorted without case, so the same factions store the same list.
            $valid = is_array($value) && array_is_list($value) && count($value) <= self::MAX_FACTIONS;
            $factions = [];
            foreach ($valid ? $value : [] as $faction) {
                $canonical = is_string($faction) ? self::faction($faction) : null;
                $valid = $valid && $canonical !== null && !isset($factions[strtolower($canonical)]);
                if ($canonical !== null) {
                    $factions[strtolower($canonical)] = $canonical;
                }
            }
            if (!$valid) {
                throw new InvalidArgumentException($name . ' must be a list of up to ' . self::MAX_FACTIONS
                    . ' different factions written as <game file>:<form id>, such as Skyrim.esm:0005C84E.');
            }
            ksort($factions);

            return $factions === [] ? null : array_values($factions);
        }
        if ($name === 'require_player_state' || $name === 'forbid_player_state') {
            $valid = is_array($value) && array_is_list($value) && count($value) <= self::MAX_STATE_KEYS
                && count(array_unique($value, SORT_REGULAR)) === count($value);
            foreach ($valid ? $value : [] as $fact) {
                $valid = $valid && is_string($fact)
                    && (in_array($fact, self::PLAYER_FLAGS, true) || preg_match(ActorStates::KEY_PATTERN, $fact) === 1);
            }
            if (!$valid) {
                throw new InvalidArgumentException($name . ' must be a list of up to ' . self::MAX_STATE_KEYS . ' different entries: '
                    . implode(', ', self::PLAYER_FLAGS) . ', or a plugin state key such as my-mod.hungry.');
            }
            sort($value);

            return $value === [] ? null : $value;
        }
        if ($name === 'allow_locations' || $name === 'deny_locations') {
            $list = self::nameList($value);
            if ($list === null) {
                throw new InvalidArgumentException($name . ' must be a list of up to ' . self::MAX_NAMES
                    . ' different names of 1 to ' . self::MAX_NAME_CHARS . ' characters.');
            }

            return $list === [] ? null : $list;
        }
        if ($name === 'location_type') {
            if (!in_array($value, ['any', 'interior', 'exterior'], true)) {
                throw new InvalidArgumentException('location_type must be any, interior or exterior.');
            }

            return $value === 'any' ? null : $value;
        }
        if ($name === 'rechat') {
            if (!in_array($value, ['allow', 'hide', 'only'], true)) {
                throw new InvalidArgumentException('rechat must be allow, hide or only.');
            }

            return $value === 'allow' ? null : $value;
        }
        if (!is_int($value) || $value < 0 || $value > 23) {
            throw new InvalidArgumentException($name . ' must be a whole hour from 0 to 23.');
        }

        return $value;
    }

    /**
     * Returns the stored values the action still accepts, and the names of those it does not.
     *
     * @return array{valid: array<string, mixed>, problems: list<string>}
     */
    public static function validate(string $id, mixed $stored): array
    {
        $fields = self::fields($id) ?? [];
        if (!is_array($stored) || ($stored !== [] && array_is_list($stored))) {
            return ['valid' => [], 'problems' => ['The stored policy is not an object.']];
        }
        $valid = [];
        $problems = [];
        foreach ($stored as $name => $value) {
            if (!is_string($name) || !in_array($name, $fields, true)) {
                $problems[] = 'Stored field ' . (is_string($name) ? $name : '?') . ' is not a policy field of this action.';
                continue;
            }
            try {
                $one = self::normalize($id, [$name => $value], false);
            } catch (InvalidArgumentException $exception) {
                $problems[] = $exception->getMessage();
                continue;
            }
            $valid += $one;
        }

        return ['valid' => $valid, 'problems' => $problems];
    }

    /**
     * Builds the read model the catalog page edits.
     *
     * @return array<string, mixed>
     */
    public static function project(string $id, int $revision, mixed $stored): array
    {
        $checked = self::validate($id, $stored);
        $role = self::role($id);
        $default = self::defaultCooldown($id);
        $owner = self::cooldownOwner($id);
        $effective = $checked['valid']['cooldown_seconds'] ?? $default;
        if ($default !== null && $owner !== null && $owner !== $id) {
            $effective = self::cooldownSeconds($owner, $default);
        }
        // Without a hold of its own, the cooldown is the generic one, in real seconds, and off by default.
        $generic = $default === null && in_array('cooldown_seconds', self::fields($id) ?? [], true);
        if ($generic) {
            $default = 0;
            $effective = $checked['valid']['cooldown_seconds'] ?? 0;
        }

        return [
            'owner' => self::ownerOf($id) ?? ActionMetadata::OWNER,
            'id' => $id,
            'revision' => $revision,
            'fields' => self::fields($id) ?? [],
            'policy' => (object) $checked['valid'],
            'restricted' => self::restricts($checked['valid']),
            'custom_cooldown' => array_key_exists('cooldown_seconds', $checked['valid']),
            'problems' => $checked['problems'],
            'role' => $role,
            'role_source' => self::roleSource($role),
            'scene_mood_choices' => in_array(SceneMoodActions::FIELD, self::fields($id) ?? [], true) ? SceneClassifier::genres() : [],
            'cooldown' => $default === null ? null : [
                'default' => $default,
                'effective' => $effective,
                'maximum' => self::MAX_COOLDOWN,
                'shared_with' => $owner !== null && $owner !== $id ? $owner : null,
                'unit' => $generic ? 'real' : 'game',
            ],
        ];
    }

    /**
     * Reads every stored policy, keyed by action ID, keeping only the values still accepted.
     *
     * Built-ins are stored under owner core and plugin content actions under their plugin id. A content
     * action whose user never saved a policy keeps the rules its plugin shipped.
     *
     * @return array{policies: array<string, array<string, mixed>>, revisions: array<string, int>, readable: bool}
     */
    public static function stored(): array
    {
        try {
            $rows = ActionMetadataDAO::readPolicies();
        } catch (LogicException) {
            return ['policies' => [], 'revisions' => [], 'readable' => true];
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionEligibility', 'Action policies could not be read (' . $exception::class . ').');

            return ['policies' => [], 'revisions' => [], 'readable' => false];
        }
        $policies = [];
        $revisions = [];
        $saved = [];
        foreach ($rows as $row) {
            if (self::ownerOf($row['id']) !== $row['owner']) {
                continue;
            }
            $revisions[$row['id']] = $row['revision'];
            $saved[$row['id']] = $row['policy'] !== [];
            $valid = self::validate($row['id'], $row['policy'])['valid'];
            if ($valid !== []) {
                $policies[$row['id']] = $valid;
            }
        }
        foreach (ContentActions::all() as $content) {
            if (($saved[$content['id']] ?? false) === false && $content['rules'] !== []) {
                $policies[$content['id']] = self::validate($content['id'], $content['rules'])['valid'];
            }
        }
        // A built-in the user never gave a policy keeps the rules it ships with.
        foreach (self::actionIds() as $id) {
            $shipped = ($saved[$id] ?? false) === false ? self::defaultPolicy($id) : [];
            if ($shipped !== []) {
                $policies[$id] = self::validate($id, $shipped)['valid'];
            }
        }

        return ['policies' => $policies, 'revisions' => $revisions, 'readable' => true];
    }

    /**
     * Adds each editable built-in's policy projection to the catalog entries, as `policy`.
     *
     * A read that fails leaves `policy_unreadable` true on those entries, so the page shows the
     * editor read-only rather than defaults that may not be the saved values.
     *
     * @param list<array<string, mixed>> $builtins
     * @return list<array<string, mixed>>
     */
    public static function annotateBuiltins(array $builtins): array
    {
        $rows = [];
        $readable = true;
        try {
            foreach (ActionMetadataDAO::readPolicies() as $row) {
                if ($row['owner'] === ActionMetadata::OWNER) {
                    $rows[$row['id']] = $row;
                }
            }
        } catch (LogicException) {
            $rows = [];
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionCatalog', 'Action policies could not be read (' . $exception::class . ').');
            $readable = false;
        }
        foreach ($builtins as $index => $action) {
            $id = $action['id'] ?? null;
            if (($action['source'] ?? null) !== 'builtin' || !is_string($id) || self::fields($id) === null) {
                continue;
            }
            $row = $rows[$id] ?? null;
            $policy = $row === null || $row['policy'] === [] ? self::defaultPolicy($id) : $row['policy'];
            $builtins[$index]['policy'] = self::project($id, $row['revision'] ?? 0, $policy);
            if (!$readable) {
                $builtins[$index]['policy_unreadable'] = true;
            }
        }

        return $builtins;
    }

    /**
     * Returns the offer rules a built-in ships with, from core_action: an empty object keeps every default.
     *
     * @return array<string, mixed>
     */
    public static function defaultPolicy(string $id): array
    {
        $policy = ActionBase::defaults($id)['policy'] ?? [];

        return is_array($policy) ? $policy : [];
    }

    /**
     * Returns the hold of one action in in-game seconds: the saved value, else the shipped one, else $default.
     *
     * Each hold check and each claim reads it, so the offer and the publication use the same window.
     */
    public static function cooldownSeconds(string $id, int $default): int
    {
        try {
            $row = ActionMetadataDAO::readPolicy(ActionMetadata::OWNER, $id);
        } catch (LogicException) {
            return $default;
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionEligibility', 'Action cooldown could not be read (' . $exception::class . ').');

            return $default;
        }
        $value = is_array($row) ? ($row['cooldown_seconds'] ?? null) : null;

        return is_int($value) && $value >= 0 && $value <= self::MAX_COOLDOWN ? $value : (self::defaultCooldown($id) ?? $default);
    }

    /**
     * Returns the stored name, actor class and knowledge tags of an NPC, or null when it is not stored.
     *
     * @return array{name: string, actor_class: ?string, tags: list<string>}|null
     */
    public static function subject(int $characterId): ?array
    {
        if (array_key_exists($characterId, self::$subjects)) {
            return self::$subjects[$characterId];
        }
        $subject = null;
        try {
            $npc = Npc::findByCharacterId($characterId);
            if ($npc !== null) {
                $class = null;
                foreach (NpcActor::findByCharacterId($characterId) as $actor) {
                    $class = $actor->getActorClass();
                    if (is_string($class) && $class !== '') {
                        break;
                    }
                }
                $subject = [
                    'name' => $npc->getCanonicalName(),
                    'actor_class' => is_string($class) && $class !== '' ? $class : null,
                    'tags' => PronunciationDictionary::knowledgeTagsFromStored($npc->getOghmaKnowledgeTags()),
                ];
            }
        } catch (LogicException) {
            $subject = null;
        }
        if (count(self::$subjects) > 256) {
            self::$subjects = [];
        }
        self::$subjects[$characterId] = $subject;

        return $subject;
    }

    /**
     * Forgets the NPC reads. Tests call this; a long-running worker calls it before each offer.
     */
    public static function forget(): void
    {
        self::$subjects = [];
    }

    /**
     * Decides whether a policy lets this NPC be offered the action.
     *
     * $turn describes the line being answered (see turnContext()); null skips the context rules, as
     * Director scenes and group orders do.
     *
     * @param array<string, mixed> $policy A validated policy.
     * @param array{name: string, actor_class: ?string, tags: list<string>}|null $subject
     * @param array<string, mixed>|null $turn
     * @return array{eligible: bool, reason: string, detail: string}
     */
    public static function evaluate(string $id, array $policy, ?array $subject, ?array $turn = null): array
    {
        if ($turn !== null) {
            $context = self::contextVerdict($policy, $turn);
            if ($context !== null) {
                return $context;
            }
        }
        if (array_intersect(array_keys($policy), [...self::LIST_FIELDS, 'role_check']) === []) {
            return self::verdict(true, self::ELIGIBLE, 'No NPC, faction or role restriction is saved.');
        }
        if ($subject === null) {
            // Deny lists name NPCs and tags it cannot have; an allow list or the role check needs a stored NPC.
            $needsSubject = ($policy['allow_npcs'] ?? []) !== [] || ($policy['allow_knowledge_tags'] ?? []) !== []
                || ($policy['role_check'] ?? false) === true;

            return $needsSubject
                ? self::verdict(false, self::NPC_UNKNOWN, 'The NPC is not stored, so its saved allow list or role check cannot pass.')
                : self::verdict(true, self::ELIGIBLE, 'The NPC is not stored, so no saved deny entry matches it.');
        }
        $name = self::fold($subject['name']);
        if (in_array($name, array_map(self::fold(...), $policy['deny_npcs'] ?? []), true)) {
            return self::verdict(false, self::DENIED_NPC, $subject['name'] . ' is on the deny list.');
        }
        $allowNpcs = array_map(self::fold(...), $policy['allow_npcs'] ?? []);
        if ($allowNpcs !== [] && !in_array($name, $allowNpcs, true)) {
            return self::verdict(false, self::NOT_ALLOWED_NPC, $subject['name'] . ' is not on the allow list.');
        }
        $tags = array_map(self::fold(...), $subject['tags']);
        $denied = array_values(array_intersect($tags, array_map(self::fold(...), $policy['deny_knowledge_tags'] ?? [])));
        if ($denied !== []) {
            return self::verdict(false, self::DENIED_FACTION, 'Tag ' . $denied[0] . ' is a denied faction.');
        }
        $allowFactions = array_map(self::fold(...), $policy['allow_knowledge_tags'] ?? []);
        if ($allowFactions !== [] && array_intersect($tags, $allowFactions) === []) {
            return self::verdict(false, self::NOT_ALLOWED_FACTION, 'The NPC has none of the allowed faction tags.');
        }
        if (($policy['role_check'] ?? false) === true) {
            $role = self::role($id);
            if ($role !== null && !self::hasRole($role, $subject, $policy['role_names'] ?? [])) {
                return self::verdict(false, self::ROLE_MISSING, 'The server does not recognise ' . $subject['name'] . ' as ' . (in_array($role[0], ['a', 'e', 'i', 'o', 'u'], true) ? 'an ' : 'a ') . str_replace('_', ' ', $role) . '.');
            }
        }

        return self::verdict(true, self::ELIGIBLE, 'The saved restrictions allow this NPC.');
    }

    /**
     * Describes the line being answered for the context rules.
     *
     * $speakerScene is the answering NPC's scene_observation speaker entry; null means its state was not
     * observed. $location is the turn's location object (name, interior). $companionRids are the player's
     * party members the game listed. $playthroughId scopes the generic cooldowns to this playthrough.
     * $actorStateKeys are the plugin state keys live on the answering NPC (ActorStates::keysOf); null means
     * they could not be read. $sceneMood is the stored scene mood that still holds (SceneMoodActions::currentMood).
     * $playerScene is scene_observation.player and $playerStateKeys the keys live on the
     * player; the player facts are the true flags of the first and the keys of the second, null when both are unknown.
     * The NPC's factions come from its speaker entry; null when the entry is missing.
     *
     * @param array<string, mixed>|null $speakerScene
     * @param array<string, mixed> $location
     * @param list<string> $companionRids
     * @param list<string>|null $actorStateKeys
     * @param array<string, mixed>|null $playerScene
     * @param list<string>|null $playerStateKeys
     * @return array{audience: string, state: array<string, bool>|null, interior: bool|null, location: string|null, hour: int|null, rechat: bool, playthrough: string|null, actor_states: list<string>|null, factions: list<string>|null, player_state: list<string>|null, scene_mood: string|null}
     */
    public static function turnContext(
        ?array $speakerScene,
        array $location,
        ?string $listenerRid,
        array $companionRids,
        ?int $gamets,
        bool $rechat,
        ?string $playthroughId = null,
        ?array $actorStateKeys = null,
        ?array $playerScene = null,
        ?array $playerStateKeys = null,
        ?string $sceneMood = null,
    ): array {
        $state = null;
        if (is_array($speakerScene)) {
            $observed = is_array($speakerScene['state'] ?? null) ? $speakerScene['state'] : [];
            $posture = $observed['posture'] ?? null;
            $state = [
                'in_combat' => ($observed['in_combat'] ?? false) === true,
                'weapon_drawn' => ($observed['weapon_drawn'] ?? false) === true,
                'sneaking' => ($observed['sneaking'] ?? false) === true,
                'sitting' => $posture === 'sitting',
                'sleeping' => $posture === 'sleeping',
            ];
        }
        $name = $location['name'] ?? null;
        $factions = null;
        if (is_array($speakerScene)) {
            $factions = [];
            foreach (is_array($speakerScene['factions'] ?? null) ? $speakerScene['factions'] : [] as $faction) {
                $canonical = is_string($faction) ? self::faction($faction) : null;
                if ($canonical !== null) {
                    $factions[] = strtolower($canonical);
                }
            }
        }
        $playerState = null;
        if ($playerScene !== null || $playerStateKeys !== null) {
            $flags = array_values(array_filter(self::PLAYER_FLAGS, static fn (string $flag): bool => ($playerScene[$flag] ?? null) === true));
            $playerState = [...$flags, ...($playerStateKeys ?? [])];
        }

        return [
            'audience' => $listenerRid !== null && in_array($listenerRid, $companionRids, true) ? 'follower' : 'npc',
            'state' => $state,
            'interior' => is_bool($location['interior'] ?? null) ? $location['interior'] : null,
            'location' => is_string($name) && trim($name) !== '' ? $name : null,
            'hour' => $gamets === null || $gamets <= 0 ? null : BglNeeds::hour($gamets),
            'rechat' => $rechat,
            'playthrough' => $playthroughId,
            'actor_states' => $actorStateKeys,
            'factions' => $factions,
            'player_state' => $playerState,
            'scene_mood' => $sceneMood,
        ];
    }

    /**
     * Returns the verdict of the first context rule this turn fails, or null when they all pass.
     *
     * Rules only remove an offer. A required state the turn did not observe fails; a forbidden one passes.
     *
     * @param array<string, mixed> $policy
     * @param array<string, mixed> $turn
     * @return array{eligible: bool, reason: string, detail: string}|null
     */
    private static function contextVerdict(array $policy, array $turn): ?array
    {
        $rechat = ($turn['rechat'] ?? false) === true;
        // The rechat rule does not hide an action pinned to the stored scene mood from a Rechat continuation.
        $pinned = SceneMoodActions::pins($policy, is_string($turn['scene_mood'] ?? null) ? $turn['scene_mood'] : null);
        if (($policy['rechat'] ?? null) === 'hide' && $rechat && !$pinned) {
            return self::verdict(false, self::RULE_RECHAT, 'Hidden in Rechat turns.');
        }
        if (($policy['rechat'] ?? null) === 'only' && !$rechat) {
            return self::verdict(false, self::RULE_RECHAT, 'Offered only in Rechat turns.');
        }
        $audience = $policy['available_to'] ?? self::AUDIENCES;
        if (!in_array($turn['audience'] ?? 'npc', $audience, true)) {
            return self::verdict(false, self::RULE_AUDIENCE, $audience === ['follower']
                ? 'Offered only to followers.' : 'Offered only to NPCs outside the party.');
        }
        $state = is_array($turn['state'] ?? null) ? $turn['state'] : null;
        foreach ($policy['require_state'] ?? [] as $flag) {
            if ($state === null || ($state[$flag] ?? false) !== true) {
                return self::verdict(false, self::RULE_STATE, 'Needs the NPC to be ' . self::stateWords($flag)
                    . ($state === null ? ', and its state was not observed.' : '.'));
            }
        }
        foreach ($policy['forbid_state'] ?? [] as $flag) {
            if ($state !== null && ($state[$flag] ?? false) === true) {
                return self::verdict(false, self::RULE_STATE, 'Hidden while the NPC is ' . self::stateWords($flag) . '.');
            }
        }
        // Plugin states follow the same rule: a key that is not live, or could not be read, fails require and passes forbid.
        $stateKeys = is_array($turn['actor_states'] ?? null) ? $turn['actor_states'] : null;
        foreach ($policy['require_actor_state'] ?? [] as $key) {
            if ($stateKeys === null || !in_array($key, $stateKeys, true)) {
                return self::verdict(false, self::RULE_ACTOR_STATE, 'Needs plugin state ' . $key . ' on the NPC'
                    . ($stateKeys === null ? ', and its plugin states could not be read.' : '.'));
            }
        }
        foreach ($policy['forbid_actor_state'] ?? [] as $key) {
            if ($stateKeys !== null && in_array($key, $stateKeys, true)) {
                return self::verdict(false, self::RULE_ACTOR_STATE, 'Hidden while the NPC has plugin state ' . $key . '.');
            }
        }
        $factions = is_array($turn['factions'] ?? null) ? $turn['factions'] : null;
        foreach ($policy['require_game_faction'] ?? [] as $faction) {
            if ($factions === null || !in_array(strtolower(self::faction($faction) ?? $faction), $factions, true)) {
                return self::verdict(false, self::RULE_FACTION, 'Needs the NPC to be in faction ' . $faction
                    . ($factions === null ? ', and its factions were not reported.' : '.'));
            }
        }
        foreach ($policy['forbid_game_faction'] ?? [] as $faction) {
            if ($factions !== null && in_array(strtolower(self::faction($faction) ?? $faction), $factions, true)) {
                return self::verdict(false, self::RULE_FACTION, 'Hidden while the NPC is in faction ' . $faction . '.');
            }
        }
        $playerState = is_array($turn['player_state'] ?? null) ? $turn['player_state'] : null;
        foreach ($policy['require_player_state'] ?? [] as $fact) {
            if ($playerState === null || !in_array($fact, $playerState, true)) {
                return self::verdict(false, self::RULE_PLAYER_STATE, 'Needs the player to have ' . $fact
                    . ($playerState === null ? ', and the player state was not reported.' : '.'));
            }
        }
        foreach ($policy['forbid_player_state'] ?? [] as $fact) {
            if ($playerState !== null && in_array($fact, $playerState, true)) {
                return self::verdict(false, self::RULE_PLAYER_STATE, 'Hidden while the player has ' . $fact . '.');
            }
        }
        $type = $policy['location_type'] ?? null;
        $interior = $turn['interior'] ?? null;
        if ($type !== null && (!is_bool($interior) || $interior !== ($type === 'interior'))) {
            return self::verdict(false, self::RULE_LOCATION, 'Offered only ' . ($type === 'interior' ? 'indoors' : 'outdoors')
                . (is_bool($interior) ? '.' : ', and the location type is unknown.'));
        }
        $location = is_string($turn['location'] ?? null) ? self::fold($turn['location']) : null;
        foreach ($policy['deny_locations'] ?? [] as $denied) {
            if ($location !== null && str_contains($location, self::fold($denied))) {
                return self::verdict(false, self::RULE_LOCATION, 'Hidden in ' . $denied . '.');
            }
        }
        $allowed = $policy['allow_locations'] ?? [];
        $matches = static fn (string $name): bool => $location !== null && str_contains($location, self::fold($name));
        if ($allowed !== [] && array_filter($allowed, $matches) === []) {
            return self::verdict(false, self::RULE_LOCATION, 'Offered only in ' . implode(', ', $allowed) . '.');
        }
        if (is_int($policy['hours_from'] ?? null) && is_int($policy['hours_to'] ?? null)) {
            $from = $policy['hours_from'];
            $to = $policy['hours_to'];
            $hour = $turn['hour'] ?? null;
            $inside = is_int($hour) && ($from <= $to ? $hour >= $from && $hour <= $to : $hour >= $from || $hour <= $to);
            if (!$inside) {
                return self::verdict(false, self::RULE_HOURS, sprintf('Offered only from %02d:00 to %02d:59 game time.', $from, $to));
            }
        }

        return null;
    }

    /**
     * Returns a faction written as "<game file>:<local form id>" with the id as 8 uppercase hex digits, or null.
     */
    private static function faction(string $text): ?string
    {
        if (preg_match(self::FACTION_PATTERN, $text) !== 1) {
            return null;
        }
        $colon = strrpos($text, ':');

        return substr($text, 0, $colon) . ':' . str_pad(strtoupper(substr($text, $colon + 1)), 8, '0', STR_PAD_LEFT);
    }

    /**
     * Returns the plain words for one NPC state.
     */
    private static function stateWords(string $flag): string
    {
        return match ($flag) {
            'in_combat' => 'in combat',
            'weapon_drawn' => 'holding a drawn weapon',
            default => $flag,
        };
    }

    /**
     * True when a validated policy limits who is offered the action. A cooldown alone does not.
     *
     * @param array<string, mixed> $policy
     */
    public static function restricts(array $policy): bool
    {
        return array_intersect(array_keys($policy), [...self::LIST_FIELDS, 'role_check', ...self::CONTEXT_FIELDS]) !== [];
    }

    /**
     * True when the stored NPC holds this role by its name, actor class or the extra names.
     *
     * @param array{name: string, actor_class: ?string, tags: list<string>} $subject
     * @param list<string> $extraNames
     */
    public static function hasRole(string $role, array $subject, array $extraNames): bool
    {
        $name = self::fold($subject['name']);
        if (in_array($name, array_map(self::fold(...), $extraNames), true)) {
            return true;
        }
        $class = self::fold($subject['actor_class'] ?? '');

        return match ($role) {
            self::ROLE_GUARD => preg_match('/\bguard\b/u', $name) === 1 || preg_match('/\bguard\b/u', $class) === 1,
            self::ROLE_INNKEEPER => str_contains($class, 'innkeeper')
                || in_array($name, array_map(self::fold(...), self::DEFAULT_INNKEEPERS), true),
            self::ROLE_TRAINER => str_contains($class, 'trainer'),
            default => false,
        };
    }

    /**
     * Drops the offered rows this NPC's saved policies do not allow.
     *
     * Rows that are not editable built-ins, such as plugin and plugin rows, are kept. The
     * withheld list names each dropped row and why, for the offer capture.
     *
     * $turn is the line's turnContext(): with it the context rules and the generic cooldowns apply
     * too. Director scenes and group orders pass null and keep the NPC, faction and role checks only.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed>|null $turn
     * @return array{rows: list<array<string, mixed>>, withheld: list<array{id: string, reason: string}>}
     */
    public static function filterRows(array $rows, ?int $characterId, ?array $turn = null): array
    {
        $policies = self::stored()['policies'];
        if ($policies === []) {
            return ['rows' => $rows, 'withheld' => []];
        }
        $subject = $characterId === null || $characterId < 1 ? null : self::subject($characterId);
        $kept = [];
        $withheld = [];
        foreach ($rows as $row) {
            $name = is_array($row) ? ($row['name'] ?? null) : null;
            if (!is_string($name) || !isset($policies[$name])) {
                $kept[] = $row;
                continue;
            }
            $verdict = self::restricts($policies[$name])
                ? self::evaluate($name, $policies[$name], $subject, $turn)
                : self::verdict(true, self::ELIGIBLE, '');
            if ($verdict['eligible'] && $turn !== null && $characterId !== null
                && self::genericCooldownHolding($name, $policies[$name], $characterId, $turn['playthrough'] ?? null)) {
                $verdict = self::verdict(false, self::COOLDOWN, 'The saved cooldown is still running for this NPC.');
            }
            if ($verdict['eligible']) {
                $kept[] = $row;
                continue;
            }
            $withheld[] = ['id' => $name, 'reason' => $verdict['reason'], 'detail' => $verdict['detail']];
        }

        return ['rows' => $kept, 'withheld' => $withheld];
    }

    /**
     * True while the generic cooldown of an action without a hold of its own still runs for this NPC.
     *
     * A built-in counts real seconds since the NPC's last applied receipt of it, a plugin content action since it
     * last succeeded or failed in game, both in $playthroughId when given. A question the player cancelled
     * therefore starts no cooldown. Actions with their own hold are checked by their owner class instead.
     *
     * @param array<string, mixed> $policy
     */
    public static function genericCooldownHolding(string $id, array $policy, int $characterId, ?string $playthroughId = null): bool
    {
        $seconds = $policy['cooldown_seconds'] ?? 0;
        if (!is_int($seconds) || $seconds <= 0 || self::cooldownOwner($id) !== null) {
            return false;
        }
        $owner = self::ownerOf($id);
        try {
            $last = $owner === ActionMetadata::OWNER
                ? ActionReceiptDAO::lastAppliedAt($characterId, $id, $playthroughId)
                : ($owner === null ? null : PluginGameDAO::lastActionAt($owner, $id, $characterId, $playthroughId, true));
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionEligibility', 'Action cooldown could not be read (' . $exception::class . ').');

            return false;
        }

        return $last !== null && $last->modify('+' . $seconds . ' seconds') > new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Describes how the role is recognised, for the catalog page.
     */
    private static function roleSource(?string $role): ?string
    {
        return match ($role) {
            self::ROLE_GUARD => 'The stored NPC name or actor class contains the word "guard", or the name is listed below.',
            self::ROLE_INNKEEPER => 'The actor class contains "innkeeper", the NPC is a vanilla innkeeper (' . implode(', ', self::DEFAULT_INNKEEPERS) . '), or the name is listed below.',
            self::ROLE_TRAINER => 'The actor class contains "trainer", or the name is listed below.',
            self::ROLE_CARRIAGE_DRIVER, self::ROLE_FERRYMAN => 'Always checked by the server: the NPC must be on the driver roster in Edit metadata.',
            default => null,
        };
    }

    /**
     * Returns a list of distinct trimmed names, or null when the value is not one.
     *
     * @return list<string>|null
     */
    private static function nameList(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_NAMES) {
            return null;
        }
        $names = [];
        $seen = [];
        foreach ($value as $entry) {
            if (!is_string($entry)) {
                return null;
            }
            $trimmed = trim($entry);
            if ($trimmed === '' || preg_match('/\p{C}/u', $trimmed) === 1 || mb_strlen($trimmed, 'UTF-8') > self::MAX_NAME_CHARS) {
                return null;
            }
            $key = self::fold($trimmed);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $names[] = $trimmed;
        }

        return $names;
    }

    private static function fold(string $text): string
    {
        return mb_strtolower(trim($text), 'UTF-8');
    }

    /**
     * @return array{eligible: bool, reason: string, detail: string}
     */
    private static function verdict(bool $eligible, string $reason, string $detail): array
    {
        return ['eligible' => $eligible, 'reason' => $reason, 'detail' => $detail];
    }
}
