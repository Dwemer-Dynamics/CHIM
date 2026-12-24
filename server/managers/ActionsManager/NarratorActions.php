<?php

/**
 * Typed narrator actions: on a private narrator reply to the player, the narrator may grant one bounded effect.
 *
 * narrator_spawn_item gives the player items from a closed catalog of vanilla Skyrim.esm forms, narrator_give_gold
 * gives a capped amount of gold, and narrator_teleport moves the player to a game location of the location catalog
 * whose map marker the game confirms the player has discovered. They replace the main uses of Cheat Mode console
 * commands with checked, confirmed actions. narrator_teleport_npc brings one registered NPC the player named to the
 * player, and narrator_spawn_npc brings a new character made by the Create Character draft generator; their rules,
 * caps and the spawn route live in NarratorNpcActions. All five ship disabled (catalog metadata enabled false).
 *
 * The Actions page decides first: an action is offered only while its metadata enables it, within its cap. Then the
 * speaking narrator's own settings may take them away: narrator_actions_enabled false (Narrators page, Behaviour)
 * keeps every narrator-scoped action from that narrator; absent counts as on, so the Actions page alone decides.
 *
 * The game offers them on the narrator checkpoint generate that answers the player's own line (no trigger, book,
 * book summary, Smart Wait or commentary) by sending the list narrator_actions, only while health
 * reports narrator_actions. After that reply is committed and announced, afterReply() builds the options of the
 * offered and enabled actions from the player's line alone and asks the decision lane for one closed choice, with
 * the narrator's reply as context. The model never writes a form, count, amount, place or console text. A chosen
 * option is published as one narrator.action message marked with action_receipt: 1. The game shows the exact effect
 * in a confirmation, runs it only on Allow and reports the outcome to the shared action-receipt route. Cancel runs
 * nothing and asks for no reply. Receipts of these actions carry no character (owner_rid is the player, 00000014).
 *
 * The narrator is named in prompts and messages by its configured name; "narrator" is only the internal scope.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Core\Entities\System\Location;
use Chim\Lib\Logger;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\MessageHandler\MessageHandler;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class NarratorActions
{
    public const SPAWN_ITEM = 'narrator_spawn_item';
    public const GIVE_GOLD = 'narrator_give_gold';
    public const TELEPORT = 'narrator_teleport';
    public const TELEPORT_NPC = 'narrator_teleport_npc';
    public const SPAWN_NPC = 'narrator_spawn_npc';

    /** Every narrator action, in prompt and catalog order. */
    public const ACTIONS = [self::SPAWN_ITEM, self::GIVE_GOLD, self::TELEPORT, self::TELEPORT_NPC, self::SPAWN_NPC];

    /** The generate field the game offers them in, and the health capability. */
    public const CAPABILITY = 'narrator_actions';

    /**
     * The NPC actions, and the health capability that tells the game this server reads them in that field. An older
     * server refuses an offer list with a name it does not know, so the game lists them only after this key.
     */
    public const NPC_ACTIONS = [self::TELEPORT_NPC, self::SPAWN_NPC];
    public const NPC_CAPABILITY = 'narrator_npc_actions';

    /** The queue message type, its scope prefix (followed by the playthrough) and the result kind. */
    public const MESSAGE_TYPE = 'narrator.action';
    public const SCOPE_PREFIX = 'narrator_action:';
    public const RESULT_KIND = 'narrator_action';

    /** The receipt owner of every narrator action: the player, who receives the effect. */
    public const PLAYER_RID = '00000014';

    /** The only offer scope of these actions. */
    public const SCOPES = ['narrator'];

    /** The narrator setting that turns every narrator-scoped action off for that one narrator. Absent counts as on. */
    public const NARRATOR_SWITCH = 'narrator_actions_enabled';

    /** Metadata cap fields and their defaults and hard limits. */
    public const COUNT_FIELD = 'max_count';
    public const DEFAULT_MAX_COUNT = 5;
    public const MAX_COUNT = 100;
    public const AMOUNT_FIELD = 'max_amount';
    public const DEFAULT_MAX_AMOUNT = 500;
    public const MAX_AMOUNT = 10000;

    /**
     * The integer cap fields of each action: field => [default, minimum, maximum]. policy() returns each one's
     * effective value, and the first one also as cap.
     *
     * @var array<string, array<string, array{int, int, int}>>
     */
    public const CAP_FIELDS = [
        self::SPAWN_ITEM => [self::COUNT_FIELD => [self::DEFAULT_MAX_COUNT, 1, self::MAX_COUNT]],
        self::GIVE_GOLD => [self::AMOUNT_FIELD => [self::DEFAULT_MAX_AMOUNT, 1, self::MAX_AMOUNT]],
        self::TELEPORT => [],
        self::TELEPORT_NPC => [
            NarratorNpcActions::PER_PLAYTHROUGH_FIELD => [20, 1, 500],
            NarratorNpcActions::COOLDOWN_FIELD => [10, 0, 1440],
        ],
        self::SPAWN_NPC => [
            NarratorNpcActions::PER_PLAYTHROUGH_FIELD => [10, 1, 100],
            NarratorNpcActions::PER_HOUR_FIELD => [2, 1, 20],
            NarratorNpcActions::ACTIVE_FIELD => [3, 1, 10],
        ],
    ];

    /** At most this many items and places reach one choice. */
    public const MAX_ITEM_OPTIONS = 8;
    public const MAX_PLACE_OPTIONS = 8;

    /** How long a published action stays fetchable, in seconds. The game asks within this. */
    private const MESSAGE_LIFETIME_SECONDS = 300;

    /**
     * The closed spawn catalog: vanilla Skyrim.esm base forms (plugin + local FormID, checked with xEdit), each
     * with its own count cap. The metadata cap can only lower it.
     *
     * @var list<array{name: string, plugin: string, id: string, cap: int}>
     */
    public const ITEM_CATALOG = [
        ['name' => 'Potion of Minor Healing', 'plugin' => 'skyrim.esm', 'id' => '0003EADD', 'cap' => 10],
        ['name' => 'Potion of Healing', 'plugin' => 'skyrim.esm', 'id' => '0003EADE', 'cap' => 5],
        ['name' => 'Potion of Plentiful Healing', 'plugin' => 'skyrim.esm', 'id' => '0003EADF', 'cap' => 3],
        ['name' => 'Potion of Minor Magicka', 'plugin' => 'skyrim.esm', 'id' => '0003EAE0', 'cap' => 10],
        ['name' => 'Potion of Magicka', 'plugin' => 'skyrim.esm', 'id' => '0003EAE1', 'cap' => 5],
        ['name' => 'Potion of Plentiful Magicka', 'plugin' => 'skyrim.esm', 'id' => '0003EAE2', 'cap' => 3],
        ['name' => 'Potion of Minor Stamina', 'plugin' => 'skyrim.esm', 'id' => '0003EAE5', 'cap' => 10],
        ['name' => 'Potion of Stamina', 'plugin' => 'skyrim.esm', 'id' => '00039BE8', 'cap' => 5],
        ['name' => 'Potion of Plentiful Stamina', 'plugin' => 'skyrim.esm', 'id' => '0003EAE7', 'cap' => 3],
        ['name' => 'Lockpick', 'plugin' => 'skyrim.esm', 'id' => '0000000A', 'cap' => 25],
        ['name' => 'Torch', 'plugin' => 'skyrim.esm', 'id' => '0001D4EC', 'cap' => 5],
        ['name' => 'Iron Arrow', 'plugin' => 'skyrim.esm', 'id' => '0001397D', 'cap' => 100],
        ['name' => 'Steel Arrow', 'plugin' => 'skyrim.esm', 'id' => '0001397F', 'cap' => 50],
        ['name' => 'Elven Arrow', 'plugin' => 'skyrim.esm', 'id' => '000139BD', 'cap' => 25],
        ['name' => 'Bread', 'plugin' => 'skyrim.esm', 'id' => '00065C97', 'cap' => 10],
        ['name' => 'Red Apple', 'plugin' => 'skyrim.esm', 'id' => '00064B2E', 'cap' => 10],
        ['name' => 'Cooked Beef', 'plugin' => 'skyrim.esm', 'id' => '000721E8', 'cap' => 10],
        ['name' => 'Nord Mead', 'plugin' => 'skyrim.esm', 'id' => '00034C5D', 'cap' => 5],
        ['name' => 'Petty Soul Gem', 'plugin' => 'skyrim.esm', 'id' => '0002E4E2', 'cap' => 5],
        ['name' => 'Lesser Soul Gem', 'plugin' => 'skyrim.esm', 'id' => '0002E4E4', 'cap' => 5],
        ['name' => 'Common Soul Gem', 'plugin' => 'skyrim.esm', 'id' => '0002E4E6', 'cap' => 3],
        ['name' => 'Greater Soul Gem', 'plugin' => 'skyrim.esm', 'id' => '0002E4F4', 'cap' => 2],
        ['name' => 'Grand Soul Gem', 'plugin' => 'skyrim.esm', 'id' => '0002E4FC', 'cap' => 1],
        ['name' => 'Iron Ingot', 'plugin' => 'skyrim.esm', 'id' => '0005ACE4', 'cap' => 10],
        ['name' => 'Steel Ingot', 'plugin' => 'skyrim.esm', 'id' => '0005ACE5', 'cap' => 10],
        ['name' => 'Leather', 'plugin' => 'skyrim.esm', 'id' => '000DB5D2', 'cap' => 10],
        ['name' => 'Leather Strips', 'plugin' => 'skyrim.esm', 'id' => '000800E4', 'cap' => 20],
        ['name' => 'Firewood', 'plugin' => 'skyrim.esm', 'id' => '0006F993', 'cap' => 10],
    ];

    /** Words that never pick an item or a place on their own. */
    private const STOP_WORDS = [
        'the', 'and', 'for', 'with', 'some', 'any', 'few', 'more', 'please', 'give', 'gimme', 'want', 'need', 'can',
        'could', 'would', 'you', 'your', 'take', 'send', 'bring', 'teleport', 'move', 'put', 'get', 'grant', 'spawn',
        'make', 'let', 'have', 'from', 'into', 'onto', 'that', 'this', 'there', 'here', 'now', 'just', 'one', 'two',
        'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'gold', 'septim', 'septims', 'coin', 'coins',
        'narrator', 'player', 'of', 'to', 'me', 'my', 'a', 'an', 'in', 'on', 'at', 'go',
    ];

    /** Number words a count may be written as. */
    private const NUMBER_WORDS = [
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8,
        'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'dozen' => 12, 'twenty' => 20, 'fifty' => 50,
    ];

    /**
     * The prompt and catalog rows. The text names "the narrator", never a configured name.
     *
     * @return list<array{name: string, summary: string, description: string}>
     */
    public static function actions(): array
    {
        return [
            [
                'name' => self::SPAWN_ITEM,
                'summary' => 'Give the player common items (potions, arrows, lockpicks, food) from a list.',
                'description' => 'On a private narrator reply only: the narrator gives the player a small count of one common item'
                    . ' from a fixed list of vanilla items, after the player confirms it in the game.',
            ],
            [
                'name' => self::GIVE_GOLD,
                'summary' => 'Give the player the amount of gold they asked for, up to a cap.',
                'description' => 'On a private narrator reply only: the narrator gives the player the gold amount the player named,'
                    . ' never more than the cap, after the player confirms it in the game.',
            ],
            [
                'name' => self::TELEPORT,
                'summary' => 'Move the player to a named place whose map marker they have already discovered.',
                'description' => 'On a private narrator reply only: the narrator moves the player to a place of the location catalog'
                    . ' that the player named and whose map marker they have discovered, after the player confirms it in the game.',
            ],
            [
                'name' => self::TELEPORT_NPC,
                'summary' => 'Bring one NPC the player named to the side of the player.',
                'description' => 'On a private narrator reply only: the narrator moves one registered NPC the player named next to the'
                    . ' player, after the player confirms it in the game. Never an essential or protected NPC, one in combat, in a scene,'
                    . ' asleep, dead or in another worldspace.',
            ],
            [
                'name' => self::SPAWN_NPC,
                'summary' => 'Bring a new character, made like Create Character makes one, near the player.',
                'description' => 'On a private narrator reply only: when the player asks for someone new, the narrator drafts a character'
                    . ' from that idea with the Create Character generator and places it near the player as a normal CHIM NPC, after'
                    . ' the player confirms it in the game. Never in combat, a scene or a place that forbids travel.',
            ],
        ];
    }

    /**
     * The one prompt and catalog row of a narrator action, for its ActionDefinitions entry.
     *
     * @return list<array{name: string, summary: string, description: string}>
     */
    public static function rowsFor(string $action): array
    {
        return array_values(array_filter(self::actions(), static fn (array $row): bool => $row['name'] === $action));
    }

    /**
     * The receipt shape of the ActionDefinitions entry: exactly one well-formed result of this narrator action.
     *
     * @param array<string, mixed> $fields
     */
    public static function coversReceipt(array $fields, string $action): bool
    {
        return self::published(['kind' => self::RESULT_KIND, 'action' => $action, 'owner_rid' => self::PLAYER_RID] + $fields);
    }

    /**
     * The offered narrator actions of a generate request, or [] when it offers none or may not offer any.
     *
     * Only the narrator's reply to the player's own line may: no trigger, book reading, book summary, Smart Wait
     * or commentary. The field must be a list of 1 to 5 distinct known names; anything else offers none.
     *
     * @param array<string, mixed> $input
     * @return list<string>
     */
    public static function offered(array $input): array
    {
        foreach (['trigger', 'book', 'book_summary', 'smart_wait'] as $field) {
            if (array_key_exists($field, $input)) {
                return [];
            }
        }
        if (($input['commentary'] ?? false) !== false || ($input['action'] ?? null) !== 'generate') {
            return [];
        }
        $raw = $input[self::CAPABILITY] ?? null;
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > count(self::ACTIONS)) {
            return [];
        }
        $names = [];
        foreach ($raw as $name) {
            if (!is_string($name) || !in_array($name, self::ACTIONS, true) || in_array($name, $names, true)) {
                return [];
            }
            $names[] = $name;
        }

        return $names;
    }

    /**
     * The effective metadata of one narrator action, or null when it is off, unknown or cannot be read.
     *
     * @return array<string, int>|null cap, plus each cap field of CAP_FIELDS by name.
     */
    public static function policy(string $action): ?array
    {
        $definition = ActionMetadata::definition(ActionMetadata::OWNER, $action);
        if ($definition === null) {
            return null;
        }
        try {
            $row = ActionMetadataDAO::readOverride(ActionMetadata::OWNER, $action);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'NarratorActions', 'Action metadata could not be read (' . $exception::class . ')');

            return null;
        }

        return self::policyFor($action, $row === null ? [] : $row['overrides']);
    }

    /**
     * Maps one stored override onto the effective policy: null when disabled or not applicable.
     *
     * cap is the first cap field's value (0 for an action without one); every cap field is also returned by name.
     * A stored problem on enabled or on any cap field turns the action off rather than guessing a limit.
     *
     * @return array<string, int>|null
     */
    public static function policyFor(string $action, mixed $stored): ?array
    {
        $definition = ActionMetadata::definition(ActionMetadata::OWNER, $action);
        if ($definition === null || !is_array($stored) || ($stored !== [] && array_is_list($stored))) {
            return null;
        }
        $capFields = array_keys(self::CAP_FIELDS[$action] ?? []);
        $problems = ActionMetadata::problems($definition, $stored);
        foreach ($capFields === [] ? [''] : $capFields as $capField) {
            if (ActionMetadata::blockedByProblems($problems, $capField)) {
                return null;
            }
        }
        $projected = ActionMetadata::project($definition, 0, $stored);
        if (($projected['fields']['enabled']['effective'] ?? null) !== true) {
            return null;
        }
        $policy = ['cap' => 0];
        foreach ($capFields as $index => $capField) {
            $value = $projected['fields'][$capField]['effective'] ?? null;
            if (!is_int($value) || $value < 0) {
                return null;
            }
            $policy[$capField] = $value;
            if ($index === 0) {
                $policy['cap'] = $value;
            }
        }

        return $policy;
    }

    /**
     * Builds the closed options from the player's line. Pure: the policies and destinations are passed in.
     *
     * Each option is {id, description, action, fields}. A spawn option names one catalog item whose name words the
     * line mentions, with the one count the line writes (else 1) held to the item's and the metadata's cap. A gold
     * option is the one gold amount the line writes, held to the cap; no amount, no option. A place option is a
     * destination whose every name word the line mentions.
     *
     * @param list<string> $offered
     * @param array<string, array<string, int>> $policies Only the enabled, offered actions.
     * @param list<array{name: string, location_plugin: string, location_id: string, marker_plugin: string, marker_id: string}> $destinations
     * @return list<array{id: string, description: string, action: string, fields: array<string, mixed>}>
     */
    public static function options(array $offered, string $playerLine, array $policies, array $destinations): array
    {
        $words = self::words($playerLine);
        $options = [];
        if (in_array(self::SPAWN_ITEM, $offered, true) && isset($policies[self::SPAWN_ITEM]) && $policies[self::SPAWN_ITEM]['cap'] >= 1) {
            $asked = self::count($playerLine) ?? 1;
            foreach (self::rankedItems($words) as $index => $item) {
                $count = max(1, min($asked, $item['cap'], $policies[self::SPAWN_ITEM]['cap'], self::MAX_COUNT));
                $options[] = [
                    'id' => 'item_' . ($index + 1),
                    'description' => "Give the player {$count} x {$item['name']}.",
                    'action' => self::SPAWN_ITEM,
                    'fields' => [self::SPAWN_ITEM => [
                        'base_plugin' => $item['plugin'],
                        'base_id' => $item['id'],
                        'name' => $item['name'],
                        'count' => $count,
                    ]],
                ];
            }
        }
        if (in_array(self::GIVE_GOLD, $offered, true) && isset($policies[self::GIVE_GOLD])) {
            $amount = self::goldAmount($playerLine);
            $cap = min($policies[self::GIVE_GOLD]['cap'], self::MAX_AMOUNT);
            if ($amount !== null && $cap >= 1) {
                $amount = min($amount, $cap);
                $options[] = [
                    'id' => 'gold',
                    'description' => "Give the player {$amount} gold.",
                    'action' => self::GIVE_GOLD,
                    'fields' => [self::GIVE_GOLD => ['amount' => $amount]],
                ];
            }
        }
        if (in_array(self::TELEPORT, $offered, true) && isset($policies[self::TELEPORT])) {
            foreach (self::matchingPlaces($words, $destinations) as $index => $place) {
                $options[] = [
                    'id' => 'place_' . ($index + 1),
                    'description' => "Move the player to {$place['name']}.",
                    'action' => self::TELEPORT,
                    'fields' => [self::TELEPORT => $place],
                ];
            }
        }

        return $options;
    }

    /**
     * Runs after the narrator's reply was committed and announced. Publishes at most one narrator.action.
     *
     * Every failure is logged and swallowed: the reply already reached the game and stays as it is.
     *
     * @param array<string, mixed> $input The generate request.
     * @param array<string, mixed> $answer What NarratorCheckpoints::handle() returned for it.
     */
    public static function afterReply(array $input, array $answer, MessageHandler $messages, ?ActionResolver $resolver = null): void
    {
        try {
            $offered = self::offered($input);
            $narrator = $answer['narrator_id'] ?? null;
            $reply = $answer['reply'] ?? null;
            if ($offered === [] || !is_string($narrator) || !is_string($reply) || isset($answer['addressed_id'])
                || ($answer['selected'] ?? null) !== $narrator) {
                return;
            }
            $playerLine = self::playerLine(is_array($answer['history'] ?? null) ? $answer['history'] : []);
            if ($playerLine === null) {
                return;
            }
            // The Actions page decides first; the speaking narrator's own switch can then only take actions away, so an
            // action that narrator has off never reaches the decision model.
            $policies = [];
            foreach ($offered as $action) {
                $policy = self::policy($action);
                if ($policy !== null && self::narratorAllows($answer, $narrator, $action)) {
                    $policies[$action] = $policy;
                }
            }
            if ($policies === []) {
                return;
            }
            $destinations = isset($policies[self::TELEPORT]) ? Location::teleportDestinations() : [];
            $options = [
                ...self::options($offered, $playerLine, $policies, $destinations),
                ...NarratorNpcActions::options($offered, $playerLine, $policies, (string) $input['playthrough_id']),
            ];
            if ($options === []) {
                return;
            }
            $name = self::narratorName($answer, $narrator);
            $chosen = self::choose($options, $playerLine, $reply, $name, $input, $resolver ?? ActionResolver::forDecisions());
            if ($chosen === null) {
                return;
            }
            if (!self::narratorAllows($answer, $narrator, $chosen['action'])) {
                Logger::log(Logger::INFO, 'NarratorActions', "Operation {$input['operation_id']}: {$chosen['action']} not sent: off for this narrator");

                return;
            }
            if ($chosen['action'] === self::SPAWN_NPC) {
                // The character is drafted only once the narrator granted it: one bounded call, or nothing is sent.
                $chosen = NarratorNpcActions::drafted($chosen, $input);
                if ($chosen === null) {
                    return;
                }
            }
            self::publish($messages, $input, $narrator, $name, $chosen);
        } catch (Throwable $failure) {
            Logger::log(Logger::ERROR, 'NarratorActions', 'Narrator action not chosen: ' . $failure::class);
        }
    }

    /**
     * False when the action is narrator-scoped and the narrator's own settings hold narrator_actions_enabled false.
     *
     * Any action registered with the narrator scope is covered, so a new narrator action needs no change here. The
     * settings are those of the applied checkpoint (the answer's narrators), as the narrator's name is.
     *
     * @param array<string, mixed> $answer What NarratorCheckpoints::handle() returned.
     */
    public static function narratorAllows(array $answer, string $narrator, string $action): bool
    {
        $definition = ActionDefinitions::forAction($action);
        if ($definition === null || array_intersect($definition->scopes, self::SCOPES) === []) {
            return true;
        }

        return (self::narratorSettings($answer, $narrator)[self::NARRATOR_SWITCH] ?? true) !== false;
    }

    /**
     * Asks the decision lane for one option or none; null when nothing was chosen.
     *
     * @param list<array{id: string, description: string, action: string, fields: array<string, mixed>}> $options
     * @param array<string, mixed> $input
     * @return array{id: string, description: string, action: string, fields: array<string, mixed>}|null
     */
    public static function choose(array $options, string $playerLine, string $reply, string $narratorName, array $input, ActionResolver $resolver): ?array
    {
        $question = new ChoiceQuestion(
            purpose: 'narrator.action',
            instruction: 'The narrator has just answered the player privately. Choose the one option that does exactly what the'
                . ' narrator\'s reply grants the player now. Choose none when the reply refuses, delays, jokes, asks a question or only talks,'
                . ' or when no option matches what was granted.',
            context: ['narrator_name' => $narratorName, 'player_line' => $playerLine, 'narrator_reply' => $reply],
            options: array_map(static fn (array $option): array => ['id' => $option['id'], 'description' => $option['description']], $options),
            fallback: ChoiceQuestion::NONE,
            allowNone: true,
            timeoutMs: 8000,
            meta: ['request_id' => is_string($input['operation_id'] ?? null) ? $input['operation_id'] : ''],
            maxOptions: ChoiceQuestion::EXTENDED_MAX_OPTIONS,
            noneDescription: 'The narrator\'s reply grants none of these right now: it refuses, delays, jokes, asks a question or only talks.',
        );
        $result = $resolver->chooseClosed($question);
        if ($result === null || !$result->isFromModel() || $result->reason !== null || $result->chosen === ChoiceQuestion::NONE) {
            return null;
        }
        foreach ($options as $option) {
            if ($option['id'] === $result->chosen) {
                return $option;
            }
        }

        return null;
    }

    /**
     * Builds the narrator.action payload.
     *
     * @param array<string, mixed> $input
     * @param array{action: string, fields: array<string, mixed>} $chosen
     * @return array<string, mixed>
     */
    public static function payload(array $input, string $requestId, string $narratorId, string $narratorName, array $chosen): array
    {
        return [
            'type' => self::MESSAGE_TYPE,
            ActionReceipt::MESSAGE_FIELD => 1,
            'origin_request_id' => $requestId,
            'chain_id' => $input['operation_id'],
            'session_id' => $input['session_id'],
            'narrator_id' => $narratorId,
            'narrator_name' => $narratorName,
            'result' => [
                'kind' => self::RESULT_KIND,
                'action' => $chosen['action'],
                'owner_rid' => self::PLAYER_RID,
            ] + $chosen['fields'],
        ];
    }

    /**
     * True when a stored narrator.action result is exactly one well-formed, bounded narrator action.
     */
    public static function published(mixed $result): bool
    {
        if (!is_array($result) || ($result['kind'] ?? null) !== self::RESULT_KIND || ($result['owner_rid'] ?? null) !== self::PLAYER_RID) {
            return false;
        }
        $action = $result['action'] ?? null;
        if (!is_string($action) || !in_array($action, self::ACTIONS, true)
            || array_keys($result) !== ['kind', 'action', 'owner_rid', $action]) {
            return false;
        }
        $fields = $result[$action];
        if (!is_array($fields)) {
            return false;
        }

        return match ($action) {
            self::TELEPORT_NPC, self::SPAWN_NPC => NarratorNpcActions::publishedFields($action, $fields),
            self::SPAWN_ITEM => array_keys($fields) === ['base_plugin', 'base_id', 'name', 'count']
                && self::catalogItem($fields['base_plugin'], $fields['base_id']) !== null
                && is_string($fields['name']) && $fields['name'] !== ''
                && is_int($fields['count']) && $fields['count'] >= 1 && $fields['count'] <= self::MAX_COUNT,
            self::GIVE_GOLD => array_keys($fields) === ['amount']
                && is_int($fields['amount']) && $fields['amount'] >= 1 && $fields['amount'] <= self::MAX_AMOUNT,
            self::TELEPORT => array_keys($fields) === ['name', 'location_plugin', 'location_id', 'marker_plugin', 'marker_id']
                && is_string($fields['name']) && $fields['name'] !== ''
                && self::form($fields['location_plugin'], $fields['location_id'])
                && self::form($fields['marker_plugin'], $fields['marker_id']),
            default => false,
        };
    }

    /**
     * Enqueues and completes the narrator.action message for the chosen option.
     *
     * A spawn's draft goes into the request, which only the server reads; the game sees the published fields.
     *
     * @param array<string, mixed> $input
     * @param array{action: string, fields: array<string, mixed>, request?: array<string, mixed>} $chosen
     */
    private static function publish(MessageHandler $messages, array $input, string $narratorId, string $narratorName, array $chosen): void
    {
        $request = $messages->createRequest(self::SCOPE_PREFIX . $input['playthrough_id'], [
            'type' => 'narrator.generate',
            'playthrough_id' => $input['playthrough_id'],
            'session_id' => $input['session_id'],
            'operation_id' => $input['operation_id'],
            self::CAPABILITY => self::offered($input),
        ] + ($chosen['request'] ?? []));
        $expires = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+' . self::MESSAGE_LIFETIME_SECONDS . ' seconds');
        $messageId = $messages->enqueue($request, self::MESSAGE_TYPE, $expires)->id;
        $payload = self::payload($input, $request->requestId, $narratorId, $narratorName, $chosen);
        if (!self::published($payload['result'])) {
            $messages->cancel($messageId);
            Logger::log(Logger::ERROR, 'NarratorActions', "Operation {$input['operation_id']}: {$chosen['action']} not sent: malformed result");

            return;
        }
        $messages->complete($messageId, $payload);
        Logger::log(Logger::INFO, 'NarratorActions', "Operation {$input['operation_id']}: {$chosen['action']} sent as message #{$messageId}");
    }

    /**
     * The player's line the narrator answered: the last player entry before the narrator's newest line.
     *
     * @param list<mixed> $history
     */
    private static function playerLine(array $history): ?string
    {
        $last = $history === [] ? null : $history[array_key_last($history)];
        if (!is_array($last) || ($last['role'] ?? null) !== 'narrator') {
            return null;
        }
        for ($index = count($history) - 2; $index >= 0; $index--) {
            $entry = $history[$index] ?? null;
            if (is_array($entry) && ($entry['role'] ?? null) === 'player' && is_string($entry['body'] ?? null) && trim($entry['body']) !== '') {
                return $entry['body'];
            }
            if (is_array($entry) && ($entry['role'] ?? null) === 'narrator') {
                return null;
            }
        }

        return null;
    }

    /**
     * The configured name of the speaking narrator, or the plain word "narrator" when it has none.
     *
     * @param array<string, mixed> $answer
     */
    private static function narratorName(array $answer, string $narrator): string
    {
        $name = self::narratorSettings($answer, $narrator)['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || preg_match('/\p{C}/u', $name) === 1) {
            return 'narrator';
        }

        return mb_substr(trim($name), 0, 80, 'UTF-8');
    }

    /**
     * The speaking narrator's settings in the checkpoint answer, or [] when it has none.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private static function narratorSettings(array $answer, string $narrator): array
    {
        $narrators = $answer['narrators'] ?? null;
        $entry = is_object($narrators) ? ($narrators->{$narrator} ?? null) : (is_array($narrators) ? ($narrators[$narrator] ?? null) : null);
        $settings = is_array($entry) ? ($entry['settings'] ?? null) : null;

        return is_array($settings) ? $settings : [];
    }

    /**
     * Lower-case words of a text, without stop words, each plural also as its singular. NarratorNpcActions matches
     * NPC names with it too.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        preg_match_all('/[\p{L}\']+/u', mb_strtolower($text, 'UTF-8'), $matches);
        $words = [];
        foreach ($matches[0] as $word) {
            $word = trim($word, "'");
            if (str_ends_with($word, "'s")) {
                $word = substr($word, 0, -2);
            }
            if (mb_strlen($word, 'UTF-8') >= 3 && !in_array($word, self::STOP_WORDS, true)) {
                $words[] = $word;
                // A plural names its singular too: "arrows", "potions", "lockpicks".
                if (str_ends_with($word, 's') && mb_strlen($word, 'UTF-8') > 3) {
                    $words[] = substr($word, 0, -1);
                }
            }
        }

        return array_values(array_unique($words));
    }

    /**
     * Catalog items sharing the most name words with the line (at least one), shortest name first, at most MAX_ITEM_OPTIONS.
     *
     * @param list<string> $words
     * @return list<array{name: string, plugin: string, id: string, cap: int}>
     */
    private static function rankedItems(array $words): array
    {
        if ($words === []) {
            return [];
        }
        $scored = [];
        foreach (self::ITEM_CATALOG as $order => $item) {
            $itemWords = self::words($item['name']);
            $hits = count(array_intersect($itemWords, $words));
            if ($hits > 0) {
                // Most words matched first, then the shortest name, then catalog order.
                $scored[] = ['item' => $item, 'key' => [-$hits, count($itemWords), $order]];
            }
        }
        usort($scored, static fn (array $left, array $right): int => $left['key'] <=> $right['key']);
        // Only the items matching as many words as the best one: "healing potions" keeps the healing potions.
        $best = $scored === [] ? 0 : $scored[0]['key'][0];
        $scored = array_values(array_filter($scored, static fn (array $row): bool => $row['key'][0] === $best));

        return array_map(static fn (array $row): array => $row['item'], array_slice($scored, 0, self::MAX_ITEM_OPTIONS));
    }

    /**
     * Destinations whose every name word is in the line, at most MAX_PLACE_OPTIONS, with duplicate names dropped.
     *
     * @param list<string> $words
     * @param list<array{name: string, location_plugin: string, location_id: string, marker_plugin: string, marker_id: string}> $destinations
     * @return list<array{name: string, location_plugin: string, location_id: string, marker_plugin: string, marker_id: string}>
     */
    private static function matchingPlaces(array $words, array $destinations): array
    {
        $byName = [];
        $ambiguous = [];
        foreach ($destinations as $place) {
            $placeWords = self::words($place['name']);
            if ($placeWords === [] || array_diff($placeWords, $words) !== []) {
                continue;
            }
            $key = mb_strtolower($place['name'], 'UTF-8');
            if (isset($byName[$key])) {
                // Two places of one name cannot be told apart on the confirmation, so neither is offered.
                $ambiguous[$key] = true;
                continue;
            }
            $byName[$key] = [
                'name' => $place['name'],
                'location_plugin' => $place['location_plugin'],
                'location_id' => $place['location_id'],
                'marker_plugin' => $place['marker_plugin'],
                'marker_id' => $place['marker_id'],
            ];
        }

        return array_slice(array_values(array_diff_key($byName, $ambiguous)), 0, self::MAX_PLACE_OPTIONS);
    }

    /**
     * The one count the line writes, as digits (1-999) or a number word; null when none or more than one.
     */
    private static function count(string $text): ?int
    {
        $found = [];
        preg_match_all('/(?<![\d.,])(\d{1,3})(?![\d.,])/u', $text, $digits);
        foreach ($digits[1] as $value) {
            $found[] = (int) $value;
        }
        foreach (preg_split('/[^\p{L}]+/u', mb_strtolower($text, 'UTF-8')) ?: [] as $word) {
            if (isset(self::NUMBER_WORDS[$word])) {
                $found[] = self::NUMBER_WORDS[$word];
            }
        }
        $found = array_values(array_unique(array_filter($found, static fn (int $value): bool => $value >= 1)));

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * The one gold amount the line writes ("250 gold", "100 septims", "50 coins"); null when none or several.
     */
    private static function goldAmount(string $text): ?int
    {
        if (preg_match_all('/(?<![\p{L}\d.,-])([1-9][0-9]{0,5})[ \t]*(?:gold|septims?|coins?|drakes?)\b/iu', $text, $matches) < 1) {
            return null;
        }
        $unique = array_values(array_unique($matches[1]));

        return count($unique) === 1 ? (int) $unique[0] : null;
    }

    /**
     * The catalog item of a published form, or null when the form is not in the closed list.
     *
     * @return array{name: string, plugin: string, id: string, cap: int}|null
     */
    private static function catalogItem(mixed $plugin, mixed $id): ?array
    {
        foreach (self::ITEM_CATALOG as $item) {
            if ($item['plugin'] === $plugin && $item['id'] === $id) {
                return $item;
            }
        }

        return null;
    }

    /**
     * True for a lower-case plugin file name and a local FormID written as 00 plus six upper-case hex digits.
     */
    private static function form(mixed $plugin, mixed $id): bool
    {
        return is_string($plugin) && $plugin !== '' && $plugin === strtolower(trim($plugin)) && strlen($plugin) <= 255
            && preg_match('/[\x00-\x1F\/\\\\]/', $plugin) !== 1
            && is_string($id) && preg_match('/\A00[0-9A-F]{6}\z/', $id) === 1;
    }
}
