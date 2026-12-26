<?php

/**
 * Read-only Action Catalog for the configuration UI: every action chim can describe to the model, who owns it,
 * and why a given dialogue turn may or may not offer it.
 *
 * Built-in definitions are read from the classes that write them into the prompt, so the catalog never keeps its
 * own copy of an ID, an instruction or an argument. Plugin actions come from the "actions" object of each
 * installed plugin's manifest. The catalog never starts the plugin host, never calls a plugin, a hook or
 * a provider, and never decides what any NPC may do on a turn: that is settled per dialogue request.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\BglManager\BglDrive;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\PluginManager;
use Chim\Managers\PluginManager\PluginState;
use Closure;
use Throwable;

final class ActionCatalog
{
    /** The client source whose handling of two-step sale offers was checked (src/features/dialogue/DialogueActions.cpp). */
    public const CLIENT_CHECKED = 'CHIM unstable f44b6e9';

    /**
     * The hook HostRegistrar::action() needs in a manifest before it accepts an action.
     */
    private const ACTION_HOOKS = [Hooks::DIALOGUE_CONTEXT_SECTIONS];

    /** Plain names of the places an action is offered (ActionDefinition scopes). */
    private const SCOPE_LABELS = ['npc' => 'NPC dialogue', 'director' => 'Director scenes', 'narrator' => 'Narrator replies'];

    /** Plain names of the confirmations the game shows (ActionDefinition::CONFIRM_*). */
    private const CONFIRMATION_LABELS = [
        ActionDefinition::CONFIRM_NONE => 'None of its own',
        ActionDefinition::CONFIRM_PRISMA_PURCHASE => 'In-game purchase prompt',
        ActionDefinition::CONFIRM_PRISMA_PAYMENT => 'In-game payment prompt',
        ActionDefinition::CONFIRM_PRISMA_ARREST => 'In-game arrest prompt',
        ActionDefinition::CONFIRM_MESSAGE_BOX => 'In-game message box',
        ActionDefinition::CONFIRM_PRISMA_ACTION => 'In-game Allow or Cancel prompt',
        ActionDefinition::CONFIRM_PRISMA_NARRATOR => 'In-game narrator prompt',
    ];

    /** Readable names of the plugin states, as stored in core_plugins.state. */
    private const STATE_LABELS = [
        'enabled' => 'Enabled',
        'disabled' => 'Disabled',
        'auto_disabled' => 'Switched off after failures',
        'needs_upgrade' => 'Needs upgrade',
        'invalid' => 'Invalid',
        'incompatible' => 'Incompatible',
        'missing' => 'Folder missing',
    ];

    /**
     * Creates a catalog over installed plugins; without a manager the plugin inventory reads as unavailable.
     *
     * @param (Closure(): list<array{id: string, name: string, version: string, state: string}>)|null $installed
     *        The installed plugin rows; defaults to the manager's rows.
     */
    public function __construct(
        private readonly ?PluginManager $plugins = null,
        private readonly ?Closure $installed = null,
    ) {
    }

    /**
     * Returns the catalog of this installation: the project's plugins folder and the core_plugins rows.
     */
    public static function forInstallation(): self
    {
        $manager = PluginManager::createDefault();

        // Only rows are read here; scan() and rebuildRegistry() are never called.
        return new self($manager, static function () use ($manager): array {
            Database::boot();

            return self::rowsOf($manager);
        });
    }

    /**
     * Reads the whole catalog: built-in definitions, plugin declarations, plugin content actions, and IDs claimed more than once.
     *
     * @return array{builtins: list<array<string, mixed>>, plugins: array<string, mixed>, content: list<array<string, mixed>>, claims: array<string, list<string>>}
     */
    public function read(): array
    {
        $builtins = self::builtins();
        $plugins = $this->pluginInventory();

        // Group every owner by action ID, so a shared ID is shown on each entry that uses it.
        $owners = [];
        foreach ($builtins as $action) {
            $owners[$action['id']][] = [
                'key' => 'builtin',
                'family' => $action['family'],
                'has_arguments' => $action['two_step_arguments'] !== [],
                'text' => 'Built-in · ' . $action['family_label'],
            ];
        }
        foreach ($plugins['declarations'] as $declaration) {
            $owners[$declaration['id']][] = [
                'key' => 'plugin:' . $declaration['plugin_id'],
                // What the row and the folder manifest show; whether the action is registered is not known here.
                'text' => 'Plugin · ' . $declaration['plugin_id'] . ' (' . strtolower($declaration['registration_label']) . ')',
            ];
        }
        $shared = array_filter($owners, static fn (array $list): bool => count($list) > 1);
        ksort($shared);

        foreach ($builtins as $index => $action) {
            $builtins[$index]['claims'] = self::claimNotes('builtin', $shared[$action['id']] ?? []);
        }
        foreach ($plugins['declarations'] as $index => $declaration) {
            $plugins['declarations'][$index]['claims'] = self::claimNotes(
                'plugin:' . $declaration['plugin_id'],
                $shared[$declaration['id']] ?? []
            );
        }
        $claims = array_map(static fn (array $list): array => array_column($list, 'text'), $shared);
        // Editable metadata for actions that declare it. The editor shows supplied and effective values.
        $builtins = ActionMetadata::annotateBuiltins($builtins);
        // Who may be offered each built-in and its cooldown. The page edits these through /edit/action-policy.
        $builtins = ActionEligibility::annotateBuiltins($builtins);
        // Plugin content actions that hide a built-in while they are offered ("replaces" in content.actions).
        $replacedBy = ContentActions::replacedBy();
        $config = new ConfigManager();
        foreach ($builtins as $index => $action) {
            $builtins[$index]['replaced_by'] = $replacedBy[$action['id']] ?? [];
            $builtins[$index]['owner_label'] = self::plainOwner($action);
            $builtins[$index]['needs'] = self::needs((string) $action['id'], $config);
        }

        return [
            'builtins' => $builtins,
            'plugins' => $plugins,
            'content' => self::content(),
            'claims' => $claims,
            'choosing' => self::choosing($config),
        ];
    }

    /**
     * Tells whether a dialogue action can be chosen at all, from the settings ActionResolver::forDecisions() reads.
     *
     * ready is false with reason no_connector when neither a decision connector nor an action chat fallback is
     * usable, and false with reason switched_off when decisions.enabled is off. It is null when the settings cannot
     * be read. Only stored settings and connector rows are read; no connector is called.
     *
     * @return array{ready: ?bool, reason: string}
     */
    public static function choosing(ConfigManager $config): array
    {
        try {
            [$connectorId, $fallbackId] = ActionResolver::decisionConnectors($config);
            if ($connectorId === null && $fallbackId === null) {
                return ['ready' => false, 'reason' => 'no_connector'];
            }

            return $config->get(ConfigManager::DECISIONS_ENABLED) === true
                ? ['ready' => true, 'reason' => '']
                : ['ready' => false, 'reason' => 'switched_off'];
        } catch (Throwable) {
            return ['ready' => null, 'reason' => 'unreadable'];
        }
    }

    /**
     * Returns the settings outside this page that an action also needs before it is offered.
     *
     * Each check is the action's own gate. ready is false while a global setting is off and true once it is set. It
     * is null when the setting is kept per NPC, or cannot be read, so it is not checked here. href is relative to the UI base.
     *
     * @return list<array{text: string, href: string, link: string, ready: ?bool}>
     */
    public static function needs(string $id, ConfigManager $config): array
    {
        $settings = static fn (string $tab, string $key): string => '/configuration?'
            . http_build_query(['tab' => 'settings', 'settings_tab' => $tab]) . '#setting-global-' . preg_replace('/[^a-z0-9]+/i', '-', $key);
        $read = static function (Closure $check): ?bool {
            try {
                return $check();
            } catch (Throwable) {
                return null;
            }
        };
        // ReturnBackHomeAction::available() accepts only the NPC's own value (bgl.dialogue_return_home). No page has a
        // switch for it yet, so the text names the permission instead of a setting label the reader could not find.
        // TravelToAction needs only a managed NPC, so it lists no requirement.
        $perNpc = static fn (string $what): array => [
            'text' => 'Background Life on for the NPC, and that NPC allowed to ' . $what . '. That permission is off by default and is not yet set on any page.',
            'href' => null,
            'link' => '',
            'ready' => null,
        ];

        return match ($id) {
            UseSoulGazeAction::ACTION => [[
                'text' => 'Allow Soulgaze turned on, and a vision model for the NPC.',
                'href' => $settings('world', ConfigManager::USE_SOULGAZE_AUTHORIZED),
                'link' => 'Settings → World',
                'ready' => $read(static fn (): bool => UseSoulGazeAction::authorized()),
            ]],
            PerformSongAction::ACTION => [[
                'text' => 'A bard music service. Only bards, or NPCs allowed to perform, sing.',
                'href' => $settings('global-connectors', ConfigManager::MUSIC_CONNECTOR_ID),
                'link' => 'Settings → Models',
                'ready' => $read(static fn (): bool => PerformSongAction::hasMusicConnector($config)),
            ]],
            ReturnBackHomeAction::ACTION => [$perNpc('return home during dialogue')],
            default => [],
        };
    }

    /**
     * Names who supplies a built-in in plain words: Narrator, NPC Plans, Companion orders or Core.
     *
     * @param array<string, mixed> $action
     */
    private static function plainOwner(array $action): string
    {
        $id = (string) $action['id'];

        return match (true) {
            in_array($id, NarratorActions::ACTIONS, true) => 'Narrator',
            array_key_exists($id, ScheduleAction::ACTIONS) => 'NPC Plans',
            $action['family'] === 'companion_orders' => 'Companion orders',
            default => 'Core',
        };
    }

    /**
     * Lists the plugin content actions (content.actions) with their editable metadata and offer policy.
     *
     * A failed read of the stored edits lists them at the plugin's defaults.
     *
     * @return list<array<string, mixed>>
     */
    private static function content(): array
    {
        $policies = [];
        try {
            foreach (ActionMetadataDAO::readPolicies() as $row) {
                $policies[$row['owner'] . "\0" . $row['id']] = $row;
            }
        } catch (Throwable) {
            $policies = [];
        }
        $rows = [];
        try {
            foreach (ActionMetadataDAO::readRows() as $row) {
                $rows[$row['owner'] . "\0" . $row['id']] = $row;
            }
        } catch (Throwable) {
            $rows = [];
        }
        $actions = [];
        foreach (ContentActions::all() as $action) {
            $key = $action['owner'] . "\0" . $action['id'];
            $definition = ActionMetadata::definition($action['owner'], $action['id']);
            if ($definition === null) {
                continue;
            }
            $metadata = ActionMetadata::project($definition, $rows[$key]['revision'] ?? 0, $rows[$key]['overrides'] ?? []);
            $policy = $policies[$key] ?? null;
            $actions[] = $action + [
                'source' => 'content',
                'metadata' => $metadata,
                'effective_label' => $metadata['fields']['label']['effective'],
                'effective_summary' => $metadata['fields']['summary']['effective'],
                'policy' => ActionEligibility::project(
                    $action['id'],
                    $policy['revision'] ?? ($rows[$key]['revision'] ?? 0),
                    is_array($policy) && $policy['policy'] !== [] ? $policy['policy'] : $action['rules']
                ),
            ];
        }

        return $actions;
    }

    /**
     * Lists the built-in actions in prompt order, each with its supplied text and the conditions of its turn.
     *
     * @return list<array<string, mixed>>
     */
    private static function builtins(): array
    {
        $actions = [];
        foreach (ActionRegistry::declarations() as $declaration) {
            $definition = $declaration->promptRow;
            $actions[] = match ($declaration->family) {
                'books' => self::bookAction($definition),
                'companion_orders' => self::orderAction($definition, $declaration->requiresSeat, $declaration->requiresSleep),
                'trading' => self::tradeAction($definition),
                'inspect' => self::inspectAction($definition),
                'inspect_surroundings' => self::surroundingsAction($definition),
                'check_inventory' => self::inventoryAction($definition),
                'end_conversation' => self::endConversationAction($definition),
                'sheathe_weapon' => self::sheatheWeaponAction($definition),
                'come_closer' => self::comeCloserAction($definition),
                'equip_gear' => self::equipGearAction($definition),
                'remove_gear' => self::removeGearAction($definition),
                'toast' => self::toastAction($definition),
                'use_soulgaze' => self::useSoulGazeAction($definition),
                'forgive_crime' => self::forgiveCrimeAction($definition),
                'open_inventory' => self::openInventoryAction($definition),
                'accept_gift' => self::acceptGiftAction($definition),
                'training' => self::trainingAction($definition),
                'consume' => self::consumeAction($definition),
                'give_gold_to' => self::giveGoldToAction($definition),
                'give_item_to' => self::giveItemToAction($definition),
                'follow_actor' => self::followActorAction($definition),
                CombatAction::ATTACK, CombatAction::BRAWL, CombatAction::SURRENDER => self::combatAction($definition),
                VampireFeedAction::ACTION => self::vampireFeedAction($definition),
                'cast_known_spell' => self::castKnownSpellAction($definition),
                'add_bounty' => self::addBountyAction($definition),
                'pay_bounty' => self::payBountyAction($definition),
                'arrest_player' => self::arrestPlayerAction($definition),
                'take_gold_from_player' => self::takeGoldFromPlayerAction($definition),
                'rent_room' => self::rentRoomAction($definition),
                'hire_carriage' => self::paidRideAction($definition, HireCarriageAction::class, 'Hire carriage'),
                'hire_ferry' => self::paidRideAction($definition, HireFerryAction::class, 'Hire ferry'),
                'make_follower' => self::makeFollowerAction($definition),
                ReturnBackHomeAction::ACTION => self::returnBackHomeAction($definition),
                NpcTaskAction::CREATE, NpcTaskAction::RESOLVE => self::npcTaskAction($definition),
                TravelToAction::ACTION => self::travelToAction($definition),
                MoveToAction::ACTION => self::moveToAction($definition),
                SetPaceAction::ACTION => self::setPaceAction($definition),
                NarratorActions::SPAWN_ITEM, NarratorActions::GIVE_GOLD, NarratorActions::TELEPORT, NarratorActions::TELEPORT_NPC,
                NarratorActions::SPAWN_NPC => self::narratorAction($definition),
                // A family added after F39 is described from its ActionDefinitions entry alone.
                default => self::definedAction($definition, $declaration),
            };
        }
        // Wired by hand outside the registry, but listed so it can be switched off and edited like the others.
        foreach ([[TakeHeldItemAction::actions()[0], 'Take held item', TakeHeldItemAction::class, 'managers/ActionsManager/TakeHeldItemAction.php',
            'Listed only on the exact direct line the game offered it on, while the player holds an item out. On a line that also offered action receipts the game reports the outcome, so the saved cooldown and Ask first apply.']] as [$row, $familyLabel, $owner, $file, $gate]) {
            $actions[] = self::entry($row, (string) $row['name'], $familyLabel, $owner, $file) + [
                'inputs' => [],
                'inputs_note' => 'Nothing beyond the action name.',
                'two_step' => 'The resolver names the action; the game captured what it needs.',
                'gates' => [$gate],
            ];
        }
        foreach ($actions as $index => $action) {
            $actions[$index]['definition'] = self::definitionFacts((string) $action['id']);
        }
        foreach ($actions as $index => $action) {
            // A narrator reply never reads the journal path, so that gate does not apply to it.
            if (in_array($action['id'], NarratorActions::ACTIONS, true)) {
                continue;
            }
            $actions[$index]['gates'][] = 'Not carried out when the reply answers from the player\'s journal: the server clears the action after the reply hooks run.';
        }

        return $actions;
    }

    /**
     * Describes one book control: listed for any resolved NPC, carried out only for a direct player request.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function bookAction(array $definition): array
    {
        $isRead = $definition['name'] === 'read_book';

        return self::entry($definition, 'books', 'Books', 'ActionsManager::actionsFor()', 'managers/ActionsManager/ActionsManager.php') + [
            'inputs' => $isRead
                ? [['field' => 'action_item', 'text' => '0xXXXXXXXX:BookTitle when that exact form is already known; otherwise only the title. Asked for as a reply field when the line can start a reading. No id is invented, and inventory is not added to the prompt.']]
                : [],
            'inputs_note' => $isRead ? '' : 'Nothing beyond the action name.',
            'two_step' => 'Written directly by the first call by its exact name, as in single-step mode.',
            'gates' => [
                $isRead
                    ? 'Listed for a registered NPC when its prompt answers a dialogue line; not on observation turns or Rechat follow-ups, and not when MiniMe marks the line as needing no action. No game flag is needed to list it.'
                    : 'Listed only while this NPC has a paused reading for the player, on a line the player says to it, even when MiniMe marks the line as needing no action.',
                'Carried out only for a typed or spoken line from the player to a listener the game named, never for Rechat follow-ups or observations.',
                $isRead
                    ? 'The game checks the reader and player inventories for the requested book.'
                    : 'The paused reading is reading state the server keeps for this NPC, not a game flag.',
                'A book control the model did not write is never added, and the action and action_item stay as the model wrote them.',
            ],
            'limitation' => '',
            'tech' => [
                ['Handled by', 'CompanionReading in dialogue handling'],
            ],
        ];
    }

    /**
     * Describes Go To Sleep. The donor lists it for NPCs and followers, not the narrator.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function sleepOrderAction(array $definition): array
    {
        return self::entry($definition, 'companion_orders', 'Companion orders', 'CompanionOrders::actions()', 'managers/ActionsManager/CompanionOrders.php') + [
            'inputs' => [],
            'inputs_note' => 'The model never names a bed, an actor or a place.',
            'two_step' => 'Single-step and two-step both leave one ' . DialogueActions::MESSAGE_TYPE
                . ' message marked ' . ActionReceipt::MESSAGE_FIELD . ': 1. The spoken line does not also carry the order. The second call, when the line is two-step, chooses it with no arguments.',
            'gates' => [
                'Offered only on a typed or spoken direct player line to the registered NPC that answers it, and only when that original line sent "' . CompanionOrders::CAPABILITY . '": 1, "' . DialogueActions::CAPABILITY . '": 1, "' . ActionReceipt::CAPABILITY . '": 1 and "' . CompanionOrders::SLEEP_CAPABILITY . '": 1. Any other value, a missing flag, or a line rewritten after the request filters is not an offer.',
                'An admitted dialogue.rechat lists it only for the responder acceptRechat already checked, and only when that continuation sends integer "' . CompanionOrders::SLEEP_CAPABILITY . '": 1 and integer "' . ActionReceipt::CAPABILITY . '": 1 and the responder profile has dialogue.rechat.allow_actions on. Any other present value refuses the continuation. Both flags are required for this action. An independently negotiated Toast may also appear. The continuation can choose one of its offered actions. Not offered on an observation, a book turn, a narrator turn, group speech, instruction, cheatmode or welcome. A single-actor Director instruction lists it only when that same request sends "' . CompanionOrders::SLEEP_CAPABILITY . '": 1 and "' . ActionReceipt::CAPABILITY . '": 1. Any other value for either flag is refused. Omitting either flag leaves Follow, Wait, Release and Sit unchanged and does not list go_to_sleep. An older client that omits "' . CompanionOrders::SLEEP_CAPABILITY . '" never sees go_to_sleep and never receives the verb sleep.',
                'A published Rechat sleep is one receipt-marked dialogue.action on that continuation. result.rechat_parent_request_id is the admitted parent_request_id. Chain, session, actor and character are the continuation fields. A failed policy, permission or actor recheck cancels only that action message. This slice has no multi-actor Director scene and does not open other request modes.',
                'Director publishes exactly one receipt-marked dialogue.action, or director_no_action with no receipt when the sleep policy fails at publication. The request, playthrough and listener are checked again first. A listener that no longer matches publishes nothing. The model names go_to_sleep and no arguments. This slice has no multi-actor scene.',
                'Donor ' . CompanionOrders::SLEEP_DONOR_NAME . ' is available to NPCs and followers, not the narrator, with no cooldown. It is excluded while the actor is dead, unconscious, sleeping, in combat or attacking. Those checks stay with the game that sends the flag.',
                'The model names go_to_sleep and nothing else. A bed, actor, place, fee, metadata or other argument drops the action. The game chooses the bed.',
                'The reply and the model must both name go_to_sleep. A changed action, a second recognized action, or a binding that is no longer this actor, line and load publishes nothing.',
                'Both resolution modes publish exactly one receipt-marked dialogue.action. The spoken line does not also carry companion_order.',
                'Enabled defaults to true. No stored row keeps go_to_sleep listed when the game negotiated it. A metadata read that fails, or a stored enabled value the declaration rejects, leaves only this action unlisted. Summary and description replace the offered row for the single-step prompt and for both two-step calls. The action name stays go_to_sleep. The same row is read again before the receipt is published. The label is catalog text. An undeclared stored field does not change the action.',
            ],
            'limitation' => 'Donor GoToSleep can also be offered on instruction, cheatmode, welcome and group speech (ginputtext). This path handles a direct line, a single-actor Director instruction, and an admitted Rechat continuation when dialogue.rechat.allow_actions is on. It does not handle those other channels or a multi-actor Director scene. Narrator requests do not offer it in the donor catalog.',
            'tech' => [
                ['Game flag', CompanionOrders::CAPABILITY . ': 1, ' . DialogueActions::CAPABILITY . ': 1, ' . ActionReceipt::CAPABILITY . ': 1, ' . CompanionOrders::SLEEP_CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.' . CompanionOrders::RESULT_FIELD],
                ['Verb the game applies', 'sleep'],
                ['Bound by the server', 'chain_id, owner_rid, character_id, and the line session that stands for this load'],
                ['Donor', CompanionOrders::SLEEP_DONOR_NAME . ', no cooldown, NPCs and followers, not the narrator'],
                ['Receipt', 'Exactly one ' . ActionReceipt::MESSAGE_FIELD . ': 1 on that dialogue.action'],
                ['Metadata', 'core go_to_sleep enabled, label, summary and description through the existing action-metadata editor. Scopes are npc and director.'],
            ],
        ];
    }

    /**
     * Describes one companion order; $needsSeats marks Sit, which also needs the game's seat flag.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function orderAction(array $definition, bool $needsSeats, bool $needsSleep = false): array
    {
        if ($needsSleep) {
            return self::sleepOrderAction($definition);
        }
        $flag = CompanionOrders::CAPABILITY . ': 1' . ($needsSeats ? ', ' . CompanionOrders::SEAT_CAPABILITY . ': 1' : '');
        $gates = [
            'Offered only on a typed or spoken player line that the game sent with "' . CompanionOrders::CAPABILITY . '": 1, to the registered NPC that answers it; never for Rechat follow-ups, observations or book readings.',
        ];
        if ($needsSeats) {
            $gates[] = 'Also needs "' . CompanionOrders::SEAT_CAPABILITY . '": 1, which the game sends only when it can carry out Sit. The game picks the seat.';
        }
        array_push(
            $gates,
            'Not offered when MiniMe marks the line as needing no action.',
            'The server turns the name into an allowlisted verb bound to that line, NPC and character. If the action changes to another verb or to none before the reply is sent, the order is dropped, so an order can be removed but never added or changed. The game checks everything again before it acts.'
        );
        $holdSeconds = ActionEligibility::defaultCooldown($definition['name']);
        $holdDonor = CompanionOrders::donorName($definition['name']);
        if ($holdSeconds !== null && $holdDonor !== null) {
            $gates[] = 'This order alone is withheld for ' . $holdSeconds
                . ' in-game seconds after it is published for this playthrough and character. Donor '
                . $holdDonor . ' sets cooldown_seconds ' . $holdSeconds
                . '. Follow and Wait never block each other. Release and Sit are not withheld. The hold starts when the order is published, under the playthrough dialogue lock. A failed or missing publication, a cancelled line, a direction-only line and a result with no order do not start it. A receipt does not start it. A save or load drops later issues.';
        }

        $tech = [
            ['Game flag', $flag],
            ['Result field', 'dialogue.result.' . CompanionOrders::RESULT_FIELD],
            ['Verb the game applies', (string) CompanionOrders::verbFor($definition['name'], true)],
            ['Bound by the server', 'chain_id, owner_rid, character_id'],
        ];
        if ($holdSeconds !== null && $holdDonor !== null) {
            $tech[] = ['Donor cooldown', $holdDonor . ' cooldown_seconds ' . $holdSeconds . ', for this playthrough and character'];
        }

        return self::entry($definition, 'companion_orders', 'Companion orders', 'CompanionOrders::actions()', 'managers/ActionsManager/CompanionOrders.php') + [
            'inputs' => [],
            'inputs_note' => 'The model never names the actor or a place.',
            'two_step' => 'The first call sees the summary; the second call chooses it with no arguments, and the order leaves in a ' . DialogueActions::MESSAGE_TYPE . ' message.',
            'gates' => $gates,
            'limitation' => '',
            'tech' => $tech,
        ];
    }

    /**
     * Describes the confirmed sale, with its reply fields and the known two-step client gap.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function tradeAction(array $definition): array
    {
        $inputs = [];
        foreach (ConfirmedTrading::fields() as $field => $instruction) {
            $inputs[] = ['field' => $field, 'text' => $instruction];
        }

        return self::entry($definition, 'trading', 'Trading', 'ConfirmedTrading::actions()', 'managers/ActionsManager/ConfirmedTrading.php') + [
            'inputs' => $inputs,
            'inputs_note' => 'The model never chooses an actor, a form or a count. The count is always one.',
            'two_step' => 'The first call sees the summary; the second call fills these arguments, which the server maps to the reply fields:',
            'gates' => [
                'Offered in single-step mode only on a typed or spoken player line that the game sent with "' . ConfirmedTrading::CAPABILITY . '": 1 and the inventory it read for that NPC, to the registered NPC that answers it; never for Rechat, observations or book readings.',
                'Offered in two-step mode only when that same kind of line was sent with "' . ConfirmedTrading::TWO_STEP_CAPABILITY . '": 1. "' . ConfirmedTrading::CAPABILITY . '" alone never lists a two-step sale.',
                'Not offered when MiniMe marks the line as needing no action.',
                'The server checks the price and requires exactly one matching unequipped item in the NPC\'s complete inventory for that line.',
                'The offer is dropped if the action, item or price the model gave (in two-step mode, the ones the second call resolved) changes before the reply is sent.',
                'The game asks the player to confirm before it moves the item and the gold. In single-step mode the offer is on the reply; in two-step mode it is on the action message.',
            ],
            'limitation' => 'Two-step sales require a game client that supports the bound two-step confirmation path.',
            'tech' => [
                ['Game flag, single-step', ConfirmedTrading::CAPABILITY . ': 1'],
                ['Game flag, two-step', ConfirmedTrading::TWO_STEP_CAPABILITY . ': 1'],
                ['Result field', 'dialogue.result.' . ConfirmedTrading::RESULT_FIELD . ', or ' . DialogueActions::MESSAGE_TYPE . '.' . ConfirmedTrading::RESULT_FIELD],
                ['Built-in price range', 'Whole number from 1 to ' . ConfirmedTrading::MAX_PRICE . '. The effective cap is in Edit metadata.'],
                ['Item name', 'Up to ' . ConfirmedTrading::MAX_ITEM_BYTES . ' UTF-8 bytes'],
                ['Bound by the server', 'chain_id, owner_rid, character_id'],
            ],
        ];
    }

    /**
     * Describes Inspect. Single-step and two-step both publish the same dialogue.action target.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function inspectAction(array $definition): array
    {
        return self::entry($definition, 'inspect', 'Inspect', 'InspectAction::actions()', 'managers/ActionsManager/InspectAction.php') + [
            'inputs' => [[
                'field' => 'action_target',
                'text' => 'Single-step mode only: the exact runtime ID, or the one unambiguous name, of an actor the server captured for this line.',
            ]],
            'inputs_note' => 'Single-step mode writes inspect and that target on the reply. A mode, item, amount or second target drops it. Two-step mode leaves the reply\'s action as free text; the second call names the target.',
            'two_step' => 'In two-step mode the first call sees the summary and the second call fills the target. In single-step mode the reply names inspect and one captured actor. Either way the action leaves in a ' . DialogueActions::MESSAGE_TYPE . ' message, and the later observation stays bound to that message.',
            'gates' => [
                'Offered on a typed or spoken direct player line that the game sent with "' . DialogueActions::CAPABILITY . '": 1, to the registered NPC that answers it, whether that NPC resolves actions in one call or two.',
                'Not offered on Rechat, an observation or a book turn, or when MiniMe marks the line as needing no action. A game that does not send "' . DialogueActions::CAPABILITY . '": 1 is never offered it.',
                'The server matches the target against the actors it captured for the line: the player when the player spoke, the actors listed as present, and nearby creatures. Never the NPC itself. Single-step mode keeps the choice only when that match is one exact runtime ID or one unambiguous name.',
                'The inspection is dropped if the action or the target changes before the reply is sent. Single-step mode also drops it when the reply adds a mode, item or amount.',
                'The game walks the NPC there and reports what is visible; the NPC then comments on it.',
            ],
            'limitation' => '',
            'tech' => [
                ['Game flag', DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.' . InspectAction::RESULT_FIELD . ' (target_rid, target_name)'],
                ['Observation', 'input_mode ' . InspectAction::INPUT_MODE . ', bound by ' . InspectAction::MESSAGE_FIELD],
                ['Observation limits', 'Up to ' . InspectAction::MAX_OBSERVATION_BYTES . ' bytes, accepted for ' . InspectAction::OBSERVATION_LIFETIME . ' seconds after the action'],
            ],
        ];
    }

    /**
     * Describes Inspect Surroundings. It takes no model field in either resolution mode.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function surroundingsAction(array $definition): array
    {
        return self::entry($definition, 'inspect_surroundings', 'Inspect surroundings', 'InspectSurroundingsAction::actions()', 'managers/ActionsManager/InspectSurroundingsAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The model names nobody and nothing. A supplied target, item, mode or amount drops the action. The spoken reply gains no field for it.',
            'two_step' => 'In two-step mode the first call sees the summary and the second call chooses the name with every argument empty. In single-step mode the reply writes the name. Either way the action leaves in a ' . DialogueActions::MESSAGE_TYPE . ' message, not on the spoken reply.',
            'gates' => [
                'Offered on a typed or spoken player line that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . InspectSurroundingsAction::CAPABILITY . '": 1, to the registered NPC that answers it, whether that NPC resolves actions in one call or two.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation or book turn.',
                'The look around is dropped if the action changes before the reply is sent.',
                'The game looks around from where the NPC stands and reports what it saw. The NPC then comments on that report, with no further action.',
            ],
            'limitation' => 'An older game sends no ' . InspectSurroundingsAction::CAPABILITY . ' flag, so this action is never listed. Targeted inspect is unchanged.',
            'tech' => [
                ['Game flag', InspectSurroundingsAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . InspectSurroundingsAction::RESULT_FIELD . ' = true'],
                ['Observation', 'input_mode ' . InspectAction::INPUT_MODE . ', bound by ' . InspectAction::MESSAGE_FIELD . '. One report per message. An action receipt is not required first.'],
                ['Observation limits', 'Up to ' . InspectAction::MAX_OBSERVATION_BYTES . ' bytes, accepted for ' . InspectAction::OBSERVATION_LIFETIME . ' seconds after the action, for the same session, owner, playthrough and chain'],
            ],
        ];
    }

    /**
     * Describes Check Inventory. ListInventory is the donor alias and is not a second action.
     *
     * The native command reads the answering NPC's inventory fresh, with counts and equipped state.
     * It ignores the optional item name, so this action takes no model field and moves nothing.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function inventoryAction(array $definition): array
    {
        return self::entry($definition, 'check_inventory', 'Check inventory', 'CheckInventoryAction::actions()', 'managers/ActionsManager/CheckInventoryAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The model names no item and no one. A supplied target, item, mode or amount drops the action. The spoken reply gains no field for it. The donor target, an optional item name, is ignored by the game.',
            'two_step' => 'In two-step mode the first call sees the summary and the second call chooses the name with every argument empty. In single-step mode the reply writes the name. Either way the action leaves in a ' . DialogueActions::MESSAGE_TYPE . ' message, not on the spoken reply.',
            'gates' => [
                'Offered on a typed or spoken player line that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . CheckInventoryAction::CAPABILITY . '": 1, to the registered NPC that answers it, whether that NPC resolves actions in one call or two.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation or book turn.',
                'The inventory read is dropped if the action changes before the reply is sent.',
                'The game reads that NPC\'s inventory fresh and reports each count and which items are equipped. The NPC then comments on that report, with no further action. Nothing is transferred, dropped, equipped or traded.',
            ],
            'limitation' => 'An older game sends no ' . CheckInventoryAction::CAPABILITY . ' flag, so this action is never listed. Targeted inspect and inspect surroundings are unchanged. ' . CheckInventoryAction::DONOR_ALIAS . ' is an alias of ' . CheckInventoryAction::DONOR_NAME . ' and is not offered on its own.',
            'tech' => [
                ['Game flag', CheckInventoryAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . CheckInventoryAction::RESULT_FIELD . ' = true'],
                ['Observation', 'input_mode ' . InspectAction::INPUT_MODE . ', bound by ' . InspectAction::MESSAGE_FIELD . '. One report per message. An action receipt is not required first.'],
                ['Observation limits', 'Up to ' . InspectAction::MAX_OBSERVATION_BYTES . ' bytes, accepted for ' . InspectAction::OBSERVATION_LIFETIME . ' seconds after the action, for the same session, owner, playthrough and chain'],
                ['Structured result', 'Optional dialogue.inventory_observation when health advertises check_inventory_detail. At most ' . CheckInventoryDetail::MAX_ITEMS . ' stacks and ' . CheckInventoryDetail::MAX_JSON_BYTES . ' compact bytes. Used once under the same follow-up after the bound check. An older game sends none.'],
                ['Native command', 'CHIM Commands.cpp CheckInventory reads the answering NPC and ignores the optional name'],
            ],
        ];
    }

    /**
     * Describes End Conversation. The donor command ends the NPC's exchange and starts a short unavailability.
     *
     * This server publishes no target. The game applies the result after the closing line of that chain.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function endConversationAction(array $definition): array
    {
        return self::entry($definition, 'end_conversation', 'End conversation', 'EndConversationAction::actions()', 'managers/ActionsManager/EndConversationAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The model names nobody. A supplied target, item or amount drops the action. The donor target stays blank.',
            'two_step' => 'Single-step replies write the exact name. Two-step replies resolve it from intent. Neither mode takes arguments.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . EndConversationAction::CAPABILITY . '": 1, to the registered NPC that answers it.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation or book turn.',
                'The ending is dropped if the action changes before the reply is sent.',
                'After the closing spoken line the game ends that NPC\'s part of the conversation: its remaining lines stop, it gets no Rechat turn, it stops facing the player and walks again, and its own AI package resumes, so it may walk away. No walk is ordered. It leaves a group conversation and the others go on; a one-to-one exchange ends. It is not chosen as a listener again for a short time. Nothing is saved.',
                'A scene, combat or quest package keeps the NPC\'s AI as it is. The receipt then says ended_scene, ended_combat or ended_quest_package instead of conversation_ended.',
            ],
            'limitation' => 'An older game sends no ' . EndConversationAction::CAPABILITY . ' flag, so this action is never listed. The donor Papyrus package reset and scene or quest restart are not done: companion orders, Background Life and scripted packages are never cleared. A cancelled or unspoken closing line ends nothing.',
            'tech' => [
                ['Game flag', EndConversationAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . EndConversationAction::RESULT_FIELD . ' = true'],
                ['Donor command', EndConversationAction::DONOR_NAME . ' at CHIM 3764eea9, after the reply lines of that chain'],
            ],
        ];
    }

    /**
     * Describes Sheathe Weapon. The donor command puts away the follower's drawn weapon.
     *
     * This server publishes no target and no closing message. The game checks the actor again
     * before it sheathes. Drawn, awake and follower state are not read here.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function sheatheWeaponAction(array $definition): array
    {
        return self::entry($definition, 'sheathe_weapon', 'Sheathe weapon', 'SheatheWeaponAction::actions()', 'managers/ActionsManager/SheatheWeaponAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The model names nobody and no amount. A supplied target, item or amount drops the action. The donor target stays blank. The result has no closing message id.',
            'two_step' => 'Single-step replies write the exact name. Two-step replies resolve it from intent. Neither mode takes arguments.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . SheatheWeaponAction::CAPABILITY . '": 1, to the registered NPC that answers it.',
                'The donor seed offers it to followers only, and only while a fresh read shows a drawn weapon and the actor is not dead, unconscious or sleeping. This server does not check those facts. The native peer sends the flag and checks them again before it sheathes.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation, book, Director or ambient turn.',
                'The sheath is dropped if the action changes before the reply is sent.',
                'The game sheathes that NPC\'s drawn weapon. It does not unequip the weapon, and it does not ask for an observation.',
            ],
            'limitation' => 'An older game sends no ' . SheatheWeaponAction::CAPABILITY . ' flag, so this action is never listed. A malformed, rewritten or non-integer flag is ignored. The server does not decide whether the weapon is still drawn.',
            'tech' => [
                ['Game flag', SheatheWeaponAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . SheatheWeaponAction::RESULT_FIELD . ' = true'],
                ['Donor command', SheatheWeaponAction::DONOR_NAME . ' at HerikaServer 015c076e, followers only, blank target, no follow-up prompt'],
            ],
        ];
    }

    /**
     * Describes Come Closer. The donor command walks the NPC nearer to the player.
     *
     * This server publishes no target, no cooldown field and no closing message. The game
     * treats the player as the approach target. The donor hold is applied from publication.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function comeCloserAction(array $definition): array
    {
        return self::entry($definition, 'come_closer', 'Come closer', 'ComeCloserAction::actions()', 'managers/ActionsManager/ComeCloserAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The model names nobody and no amount. A supplied target, item or amount drops the action. The player is the target by the client contract. The result has no closing message id and no cooldown.',
            'two_step' => 'Single-step replies write the exact name. Two-step replies resolve it from intent. Neither mode takes arguments.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . ComeCloserAction::CAPABILITY . '": 1, to the registered NPC that answers it.',
                'The donor seed offers it to ordinary NPCs and followers, not the narrator, with empty parameters and cooldown_seconds ' . ComeCloserAction::DONOR_COOLDOWN_SECONDS . '. This server does not check that role. It does apply the in-game hold for this playthrough and character, from the published line, and uses the donor duration. The native peer sends the flag and walks toward the player.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation, book, Director or ambient turn.',
                'The approach is dropped if the action changes before the reply is sent.',
                'The game walks that NPC toward the player. It does not ask for an observation.',
            ],
            'limitation' => 'An older game sends no ' . ComeCloserAction::CAPABILITY . ' flag, so this action is never listed. A malformed, rewritten or non-integer flag is ignored. Dialogue timing and the donor package are not applied here. The hold is not a receipt and is not sent on the result. This is not full donor parity.',
            'tech' => [
                ['Game flag', ComeCloserAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . ComeCloserAction::RESULT_FIELD . ' = true'],
                ['Donor command', ComeCloserAction::DONOR_NAME . ' in the HerikaServer seed, NPC and follower, empty parameters, cooldown_seconds ' . ComeCloserAction::DONOR_COOLDOWN_SECONDS . ', no follow-up prompt'],
            ],
        ];
    }

    /**
     * Describes Use Soul Gaze. The client captures one frame after the delivered action.
     *
     * This server publishes no target and no closing message. The vision call is separate
     * and can yield one bound scene response. The hold is 300 in-game seconds from publication.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function useSoulGazeAction(array $definition): array
    {
        return self::entry($definition, 'use_soulgaze', 'Use Soul Gaze', 'UseSoulGazeAction::actions()', 'managers/ActionsManager/UseSoulGazeAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The model names nobody and no amount. A supplied target, item or amount drops the action. The result has no closing message id and no cooldown. The returned description may be submitted once as a bound scene.',
            'two_step' => 'Single-step replies write the exact name. Two-step replies resolve it from intent. Neither mode takes arguments.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . UseSoulGazeAction::CAPABILITY . '": 1, to the registered NPC that answers it.',
                'The listener must already have a vision connector, and actions.use_soulgaze.authorized must be on. That switch is off by default. The in-game hold is ' . UseSoulGazeAction::COOLDOWN_SECONDS . ' seconds for this playthrough and character, from the published line.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation, book, Director or ambient turn.',
                'The action is dropped if the action changes before the reply is sent.',
                'The game captures one JPEG for the delivered message. The server describes it only when that message is claimed once. The returned description can be submitted once for an NPC scene response.',
            ],
            'limitation' => 'An older game sends no ' . UseSoulGazeAction::CAPABILITY . ' flag, so this action is never listed. A malformed, rewritten or non-integer flag is ignored. While the server switch is off, or the listener has no vision connector, the action is not listed and the provider is not called. The hold is not a receipt and is not sent on the result.',
            'tech' => [
                ['Game flag', UseSoulGazeAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . UseSoulGazeAction::RESULT_FIELD . ' = true'],
                ['Vision mode', UseSoulGazeAction::VISION_MODE . ' on POST /api/v1/vision/describe, after the delivered queue message'],
                ['Server switch', ConfigManager::USE_SOULGAZE_AUTHORIZED . ', default false'],
            ],
        ];
    }

    /**
     * Describes the carried base form the answering NPC can equip.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function equipGearAction(array $definition): array
    {
        return self::entry($definition, 'equip_gear', 'Equip gear', 'EquipGearAction::actions()', 'managers/ActionsManager/EquipGearAction.php') + [
            'inputs' => [
                ['field' => 'action_item', 'text' => 'Single-step: the exact base FormID, as 0x and eight hex digits or eight hex digits.'],
                ['field' => 'item', 'text' => 'Two-step: the same FormID. It becomes action_item after the check.'],
            ],
            'inputs_note' => 'The form must be one unique typed base_rid still on the fenced listener inventory. The plugin is taken from that row. A name, a target, an amount, or a second form drops the action.',
            'two_step' => 'Single-step replies write the exact FormID in action_item. Two-step replies resolve the form from the intent into item.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . EquipGearAction::CAPABILITY . '": 1, to the registered NPC that answers it, and only while that NPC\'s fenced inventory has at least one unique typed base form.',
                'The offer is bound to the original request, its playthrough, and that listener. A plugin that rewrites the line drops it. An item a plugin adds or edits loses its base form and cannot be equipped.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation, book, Director or ambient turn.',
                'The equip is dropped if the action or the form changes before the reply is sent.',
                'The game equips that form on the same actor and does not create an item. prevent removal stays true on the native call. This server does not equip anything itself.',
            ],
            'limitation' => 'An older game sends no ' . EquipGearAction::CAPABILITY . ' flag, so this action is never listed. A form shorter or longer than eight hex digits is refused, including the donor example 0x12345. Not verified with a live model or in game.',
            'tech' => [
                ['Game flag', EquipGearAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . EquipGearAction::RESULT_FIELD . ' = {base_rid, base_plugin}'],
                ['Donor command', EquipGearAction::DONOR_NAME . ' at HerikaServer 015c076e, EquipItem on the answering NPC, prevent removal true, blank target'],
            ],
        ];
    }

    /** Show the worn inventory boundary and the limits of a successful receipt. */
    private static function removeGearAction(array $definition): array
    {
        return self::entry($definition, 'remove_gear', 'Remove gear', 'RemoveGearAction::actions()', 'managers/ActionsManager/RemoveGearAction.php') + [
            'inputs' => [
                ['field' => 'action_item', 'text' => 'One to ten offered worn base FormIDs, separated by commas.'],
                ['field' => 'item', 'text' => 'Two-step resolves exact worn names to the same IDs.'],
            ],
            'inputs_note' => 'Armor and clothing stay in your inventory.',
            'two_step' => 'Name the worn pieces in the reply. The resolver checks their base forms.',
            'gates' => ['Direct player line outside combat with remove_gear: 1 and worn armor or clothing.'],
            'limitation' => 'The NPC may put the item back on after the game confirms removal.',
            'tech' => [
                ['Game flag', 'remove_gear: 1 with dialogue_actions: 1'],
                ['Result field', 'dialogue.action.result.remove_gear = {base_rid, base_plugin, also?}'],
            ],
        ];
    }

    /**
     * Describes the donor Toast action and its cooldown.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function toastAction(array $definition): array
    {
        return self::entry($definition, 'toast', 'Toast', 'ToastAction::actions()', 'managers/ActionsManager/ToastAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The model names nobody and no amount. A supplied target, item or amount drops the action. The result has no closing message id, no cooldown and no completion field.',
            'two_step' => 'Single-step replies write the exact name. Two-step replies resolve it from intent. Neither mode takes arguments.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . ToastAction::CAPABILITY . '": 1, to the registered NPC that answers it.',
                'The donor seed at HerikaServer 015c076e offers it to ordinary NPCs and followers, not the narrator, with a blank target and cooldown_seconds ' . ToastAction::DONOR_COOLDOWN_SECONDS . '. This server does not check that role. It does apply the in-game hold for this playthrough and character, from the published line, and uses the donor duration. The native peer sends the flag when the actor is standing and awake, and checks that again before the idle.',
                'Direct Toast is withheld when MiniMe marks the line as needing no action or when a reply handler changes the action. Observation, book and ambient turns offer no Toast.',
                'An admitted Rechat continuation can offer Toast with its own integer toast and action_receipts flags and the responder’s Rechat action permission. Its action receipt reports what the game observed.',
                'A direct Toast on a line that offered "' . ActionReceipt::CAPABILITY . '": 1 is receipt-marked too, so Ask first can run and a cancelled question gives the hold back. A Director scene Toast is not marked.',
            ],
            'limitation' => 'Older clients omit the Toast flag and receive no offer. The game checks actor eligibility and owns the animation. The server starts the cooldown when it publishes the action.',
            'tech' => [
                ['Game flag', ToastAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . ToastAction::RESULT_FIELD . ' = true'],
                ['Donor command', ToastAction::DONOR_NAME . ' at HerikaServer 015c076e, NPC and follower, blank target, cooldown_seconds ' . ToastAction::DONOR_COOLDOWN_SECONDS . ', no follow-up prompt'],
            ],
        ];
    }

    /**
     * Describes Forgive Crime. The donor command clears one guard jurisdiction's bounty.
     *
     * The prompt names no faction. The published plugin keeps the observation's wire case, and the
     * runtime id is the folded native form.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function forgiveCrimeAction(array $definition): array
    {
        return self::entry($definition, 'forgive_crime', 'Forgive crime', 'ForgiveCrimeAction::actions()', 'managers/ActionsManager/ForgiveCrimeAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The model names nobody, no item, no amount and no mode. A supplied target, item, amount or mode drops the action. The faction is copied from the original guard bounty observation and is not a prompt field.',
            'two_step' => 'Single-step replies write the exact name. Two-step replies resolve it from intent. Neither mode takes arguments.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . ForgiveCrimeAction::CAPABILITY . '": 1, to the registered NPC that answers it.',
                'The original line must still hold the fenced guard bounty for that same actor, chain and load, with a known bounty above zero and a faction the active load order owns.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, Director, background, observation or book turn.',
                'The forgiveness is dropped if the action changes before the reply is sent.',
                'The game clears that faction\'s violent and nonviolent player bounty with synchronous TESFaction setters for the same guard, then reads both components and keeps the change only when both are zero. It does not add a crime, arrest the player, or take gold.',
            ],
            'limitation' => 'An older game sends no ' . ForgiveCrimeAction::CAPABILITY . ' flag, so this action is never listed. A zero or unknown bounty, a rewritten line, or a faction the manifest does not own publishes nothing. The server does not choose a different jurisdiction.',
            'tech' => [
                ['Game flag', ForgiveCrimeAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . ForgiveCrimeAction::RESULT_FIELD . ' = {faction_rid, faction_plugin}'],
                ['Donor command', ForgiveCrimeAction::DONOR_NAME . ' at HerikaServer 015c076e, guard only, blank target; native CHIM 3764eea9 clears both crime-gold pools'],
            ],
        ];
    }

    /**
     * Describes Open Inventory. The donor command opens the exchange menu for this NPC.
     *
     * This server publishes no target and no closing message. The native peer chooses the menu.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function openInventoryAction(array $definition): array
    {
        return self::entry($definition, 'open_inventory', 'Open inventory', 'OpenInventoryAction::actions()', 'managers/ActionsManager/OpenInventoryAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The model names nobody and no amount. A supplied target, item or nonzero amount drops the action. The donor target stays blank. The result has no closing message id.',
            'two_step' => 'Single-step replies write the exact name. Two-step replies resolve it from intent. Neither mode takes arguments.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . OpenInventoryAction::CAPABILITY . '": 1, to the registered NPC that answers it.',
                'The donor command is ' . OpenInventoryAction::DONOR_NAME . '. This server does not choose ContainerMenu or BarterMenu, read distance, or move an item. The native peer sends the flag and opens the menu.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation, book, Director or ambient turn.',
                'The menu is dropped if the action changes before the reply is sent.',
                'Not offered while this NPC is inside the hold it shares with accept_gift: ' . OpenInventoryAction::COOLDOWN_SECONDS
                    . ' in-game seconds by default, from the last of the two menus published in this playthrough. Publication checks it again.',
                'The game opens that NPC\'s inventory menu. It does not transfer an item, and it does not ask for an observation. A sale stays offer_sale.',
            ],
            'limitation' => 'An older game sends no ' . OpenInventoryAction::CAPABILITY . ' flag, so this action is never listed. A malformed, rewritten or non-integer flag is ignored. The server does not decide whether the menu opened.',
            'tech' => [
                ['Game flag', OpenInventoryAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . OpenInventoryAction::RESULT_FIELD . ' = true'],
                ['Donor command', OpenInventoryAction::DONOR_NAME . ', seed action Trade_Items, blank target, plugin_command'],
                ['Receipt reasons', implode(', ', OpenInventoryAction::RECEIPT_REASONS)],
            ],
        ];
    }

    /**
     * Describes Accept Gift. The donor command opens the gift menu for this NPC.
     *
     * This server publishes no target and no closing message. The native peer opens GiftMenu.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function acceptGiftAction(array $definition): array
    {
        return self::entry($definition, 'accept_gift', 'Accept gift', 'AcceptGiftAction::actions()', 'managers/ActionsManager/AcceptGiftAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The model names nobody and no amount. A supplied target, item or nonzero amount drops the action. The donor target stays blank. The result has no closing message id.',
            'two_step' => 'Single-step replies write the exact name. Two-step replies resolve it from intent. Neither mode takes arguments.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . AcceptGiftAction::CAPABILITY . '": 1, to the registered NPC that answers it.',
                'The donor command is ' . AcceptGiftAction::DONOR_NAME . '. This server does not open GiftMenu, read distance, or take an item. The native peer sends the flag and opens the menu.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation, book, Director or ambient turn.',
                'The menu is dropped if the action changes before the reply is sent.',
                'Not offered while this NPC is inside the hold it shares with open_inventory: ' . OpenInventoryAction::COOLDOWN_SECONDS
                    . ' in-game seconds by default, from the last of the two menus published in this playthrough. Publication checks it again.',
                'The game opens that NPC\'s gift menu. It does not transfer an item, and it does not ask for an observation. It is not open_inventory.',
            ],
            'limitation' => 'An older game sends no ' . AcceptGiftAction::CAPABILITY . ' flag, so this action is never listed. A malformed, rewritten or non-integer flag is ignored. The server does not decide whether the menu opened.',
            'tech' => [
                ['Game flag', AcceptGiftAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . AcceptGiftAction::RESULT_FIELD . ' = true'],
                ['Donor command', AcceptGiftAction::DONOR_NAME . ', seed action Accept_Gift, blank target, plugin_command'],
                ['Receipt reasons', implode(', ', AcceptGiftAction::RECEIPT_REASONS)],
            ],
        ];
    }

    /**
     * Describes Training. The donor command opens the stock training menu for this NPC.
     *
     * This server publishes no target, skill or fee. The native peer opens TrainingMenu.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function trainingAction(array $definition): array
    {
        return self::entry($definition, 'training', 'Training', 'TrainingAction::actions()', 'managers/ActionsManager/TrainingAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The model names nobody, no skill and no amount. A supplied target, item or nonzero amount drops the action. The donor target stays blank. The result has no closing message id and no other action field.',
            'two_step' => 'Single-step replies write the exact name. Two-step replies resolve it from intent. Neither mode takes arguments.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . TrainingAction::CAPABILITY . '": 1, to the registered NPC that answers it.',
                'The game sends that integer only after it has verified this managed trainer. This server does not read the actor class, a distance or a cooldown.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation, book, Director or ambient turn.',
                'The menu is dropped if the action changes before the reply is sent.',
                'The game opens TrainingMenu for that NPC. It owns the skill change and the fee. This server does not report either.',
            ],
            'limitation' => 'An older game sends no ' . TrainingAction::CAPABILITY . ' flag, so this action is never listed. A malformed, rewritten or non-integer flag is ignored. The server does not decide whether the menu opened.',
            'tech' => [
                ['Game flag', TrainingAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Health capability', 'server.capabilities.' . TrainingAction::CAPABILITY . ' = true'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . TrainingAction::RESULT_FIELD . ' = true'],
                ['Donor command', TrainingAction::DONOR_NAME . ' at HerikaServer 2bdde717 line 65; action_catalog.php 1189 and 1854; functions.php 3164-3175; native CHIM 3764eea9 Papyrus.cpp 1329-1357 and Commands.cpp 2092-2135'],
                ['Receipt reasons', implode(', ', TrainingAction::RECEIPT_REASONS)],
            ],
        ];
    }

    /**
     * Describes Consume. The donor command drinks one food, drink, or potion this NPC already carries.
     *
     * The model names one offered base FormID. The native peer resolves the current stack and calls DrinkPotion once.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function consumeAction(array $definition): array
    {
        return self::entry($definition, 'consume', 'Consume', 'ConsumeAction::actions()', 'managers/ActionsManager/ConsumeAction.php') + [
            'inputs' => [
                ['field' => 'action_item', 'text' => 'Single-step: the exact base FormID, as 0x and eight hex digits or eight hex digits.'],
                ['field' => 'item', 'text' => 'Two-step: the same FormID. It becomes action_item after the check.'],
            ],
            'inputs_note' => 'The form must be one unique food, drink, or potion still marked on the fenced listener inventory. The plugin, the kind, and the snapshot label are taken from that row. A name, a count, a stack, a target, an amount, or a second form drops the action.',
            'two_step' => 'Single-step replies write the exact FormID in action_item. Two-step replies resolve the form from the intent into item. Both modes use the same check.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . ConsumeAction::CAPABILITY . '": 1, to the registered NPC that answers it, and only while that NPC\'s fenced inventory has at least one unique food, drink, or potion.',
                'The offer is bound to the original request, its playthrough, its chain, and that listener. A plugin that rewrites the line drops it. An item a plugin adds or edits loses its base form and its kind and cannot be consumed.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation, book, Director, role, or ambient turn.',
                'The consume is dropped if the action or the form changes before the reply is sent.',
                'The game resolves that form on the same actor, keeps the stack extra data, and calls DrinkPotion once. It reports applied only after that call and one exact inventory decrement. This server does not consume anything itself.',
                'Magnitude, duration, and resistance are not read back. The native receipt records item_consumed for an observed single-item decrement. An unknown or partial result is not retried.',
            ],
            'limitation' => 'An older game sends no ' . ConsumeAction::CAPABILITY . ' flag, so this action is never listed. A form that is poison, quest-owned, missing, ambiguous, or not food, drink, or a potion is not offered. The Drink idle, poison application, and the player Interact consume are separate and are not published here. Not verified with a live model or in game.',
            'tech' => [
                ['Game flag', ConsumeAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Health capability', 'server.capabilities.' . ConsumeAction::CAPABILITY . ' = true'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . ConsumeAction::RESULT_FIELD . ' = {base_rid, base_plugin}'],
                ['Donor command', ConsumeAction::DONOR_NAME . ' at HerikaServer 2bdde717 core_action_seed.sql; native CHIM 3764eea9 Commands.cpp 3791-4029 calls DrinkPotion once, then ConsumeItemFeedback and RefreshAIAgentInventory'],
                ['Unobserved effects', implode(', ', ConsumeAction::UNOBSERVED_EFFECTS)],
                ['Receipt reasons', implode(', ', ConsumeAction::RECEIPT_REASONS)],
            ],
        ];
    }

    /**
     * Describes Give Gold. The donor command pays the player or one nearby actor from the NPC's gold.
     *
     * The model names one frozen recipient and one positive amount. The published amount is that
     * request clamped to the fenced listener gold. This server does not transfer gold.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function giveGoldToAction(array $definition): array
    {
        return self::entry($definition, 'give_gold_to', 'Give gold', 'GiveGoldToAction::actions()', 'managers/ActionsManager/GiveGoldToAction.php') + [
            'inputs' => [
                ['field' => 'action_target', 'text' => 'Single-step: the exact offered name, player for the player, or one exposed runtime id.'],
                ['field' => 'target', 'text' => 'Two-step: the same recipient. It becomes action_target after the check.'],
                ['field' => 'amount', 'text' => 'A positive whole number. Single-step sends digits. Two-step sends an integer. The published amount is clamped to the fenced gold.'],
            ],
            'inputs_note' => 'The recipient must be the player or one living NPC inside 2048 units on the frozen exposure. A FormID that was not exposed, a creature, a body, the giver, a missing distance, an ambiguous name, an item, and a non-integer or overflowing amount drop the action. Zero and unknown gold are not offered.',
            'two_step' => 'Single-step replies write the recipient in action_target and the digits in amount. Two-step replies resolve target and amount. Both modes use the same raw check and the same frozen rows.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . GiveGoldToAction::CAPABILITY . '": 1, to the registered NPC that answers it, and only while that NPC\'s fenced gold is a positive integer and at least one recipient remains.',
                'The offer is bound to the original request, its playthrough, its chain, its speaker and that listener. A plugin that rewrites the line drops it. A plugin cannot add a recipient or replace the fenced gold.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation, book, Director, role, or ambient turn.',
                'The transfer is dropped if the action, the recipient, or the amount changes before the reply is sent.',
                'The game rechecks the captured giver and recipient, the active load and chain, actor state, distance and plain Gold001. Within 512 units an NPC recipient can transfer once without a prompt. A farther NPC reuses the existing owner-arbitrated movement package, with a bounded wait, fresh reach and ownership checks, and cleanup, and does not replace another active movement order. A player recipient uses the game Yes/No message box, including its focus, busy, epoch and token checks. The captured amount is used again on approval. Gold001 is counted from inventory. Applied requires both the giver\'s decrease and the receiver\'s increase for that amount. A partial or unreadable result stays unknown and is not retried.',
            ],
            'limitation' => 'An older game sends no ' . GiveGoldToAction::CAPABILITY . ' flag, so this action is never listed. Accept Gift is a different action. Not verified with a live model or in game.',
            'tech' => [
                ['Game flag', GiveGoldToAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Health capability', 'server.capabilities.' . GiveGoldToAction::CAPABILITY . ' = true'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . GiveGoldToAction::RESULT_FIELD . ' = {recipient_rid, amount}'],
                ['Candidate range', (string) GiveGoldToAction::CANDIDATE_RANGE],
                ['Close range', (string) GiveGoldToAction::CLOSE_RANGE],
                ['Gold form', GiveGoldToAction::GOLD_FORM],
                ['Donor command', GiveGoldToAction::DONOR_NAME . ' at HerikaServer 2bdde717 core_action_seed.sql line 34.'],
                ['Receipt reasons', implode(', ', GiveGoldToAction::RECEIPT_REASONS)],
            ],
        ];
    }

    /**
     * Describes Give Item. The donor command hands one carried stack to the player or one nearby actor.
     *
     * The model names one frozen recipient and one exact base FormID or unique exact name. An omitted
     * amount is one. The published amount is that request clamped to the frozen stack. Gold is never
     * a choice. This server does not transfer the item. The existing metadata editor is unchanged.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function giveItemToAction(array $definition): array
    {
        return self::entry($definition, 'give_item_to', 'Give item', 'GiveItemToAction::actions()', 'managers/ActionsManager/GiveItemToAction.php') + [
            'inputs' => [
                ['field' => 'action_target', 'text' => 'Single-step: the exact offered name, player for the player, or one exposed runtime id.'],
                ['field' => 'target', 'text' => 'Two-step: the same recipient. It becomes action_target after the check.'],
                ['field' => 'action_item', 'text' => 'Single-step: the exact base FormID, or one unique exact offered name. Never gold.'],
                ['field' => 'item', 'text' => 'Two-step: the same stack. It becomes action_item after the check.'],
                ['field' => 'amount', 'text' => 'Optional. Omitted, empty, or zero gives one. A positive whole number is clamped to the frozen stack count.'],
            ],
            'inputs_note' => 'The recipient must be the player or one living NPC inside 2048 units on the frozen exposure. The stack must be one exact give_item_stacks row, with a positive int32 count, and must not be Gold001. A repeated base, an ambiguous name, a FormID that was not exposed, and an amount that is not a positive int32 drop the action.',
            'two_step' => 'Single-step replies write the recipient in action_target, the stack in action_item, and the optional digits in amount. Two-step replies resolve target, item and amount. Both modes use the same frozen rows. Zero in the second call means one.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . GiveItemToAction::CAPABILITY . '": 1, to the registered NPC that answers it, and only while at least one frozen recipient and one frozen stack remain.',
                'The offer is bound to the original request, its playthrough, its chain, its speaker and that listener. A plugin that rewrites the line drops it. give_item_recipients and give_item_stacks are stripped before plugins run and are not stored. A plugin cannot add a recipient or a stack.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation, book, Director, role, or ambient turn.',
                'The transfer is dropped if the action, the recipient, the stack, or the amount changes before the reply is sent.',
                'The exact frozen choices are sent only to the provider, after the prompt hook, and only while that load is still current. The same gate used by give gold applies. Stored prompts and payload logs do not keep the sidecar.',
                'The existing metadata editor is unchanged. It still edits only the actions it already declares. This action does not add a field to that editor.',
                'The game rechecks the captured giver, recipient, base form and count. Applied uses item_transferred only after the transfer is observed. A partial or unreadable result stays unknown and is not retried. The other receipt codes are the existing common fail and unknown codes.',
            ],
            'limitation' => 'An older game sends no ' . GiveItemToAction::CAPABILITY . ' flag, so this action is never listed. Accept Gift and GiveGoldTo are different actions. Gold001 is never selected. Not verified with a live model or in game.',
            'tech' => [
                ['Game flag', GiveItemToAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Health capability', 'server.capabilities.' . GiveItemToAction::CAPABILITY . ' = true'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . GiveItemToAction::RESULT_FIELD . ' = {recipient_rid, base_rid, amount}'],
                ['Recipients', GiveItemToAction::RECIPIENTS . ' uses the give_gold_recipients schema'],
                ['Stacks', GiveItemToAction::STACKS . ' = [{base_rid, name, count}]'],
                ['Gold form', GiveGoldToAction::GOLD_FORM . ' is never a stack'],
                ['Donor command', GiveItemToAction::DONOR_NAME],
                ['Receipt reasons', implode(', ', GiveItemToAction::RECEIPT_REASONS)],
            ],
        ];
    }

    /**
     * Describes a captured known-spell cast. The spell and the target come from the frozen offer.
     *
     * Direct and two-step both use that offer. The prompt stays off until the client sends the
     * executor flag with action receipts. Director and Rechat are not registered here.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function castKnownSpellAction(array $definition): array
    {
        return self::entry($definition, 'cast_known_spell', 'Cast spell', 'CastKnownSpellAction::actions()', 'managers/ActionsManager/CastKnownSpellAction.php') + [
            'inputs' => [
                ['field' => 'action_item', 'text' => 'Single-step: the exact offered spell name, or one exposed eight-digit form.'],
                ['field' => 'item', 'text' => 'Two-step: the same spell. It becomes action_item after the check.'],
                ['field' => 'action_target', 'text' => 'Single-step: one exact offered person, player, or self. Leave it out when the spell is on the caster.'],
                ['field' => 'target', 'text' => 'Two-step: the same person or self. It becomes action_target after the check.'],
            ],
            'inputs_note' => 'The spell and the person must be rows in the frozen cast_spell_offer. An exact form wins. A name shared by two rows matches nothing. A spell on the caster takes no target. A location spell uses self or one of the first 31 offered people. In a single-step reply, me is not the player. On the player line, me names the player after on, at, onto, upon, against, toward, or towards, and for me does not. listener_spells is not this offer.',
            'two_step' => 'Single-step replies write the spell in action_item and any person in action_target. Two-step replies resolve item and target only for a pair the player line names exactly. Both modes use the same frozen offer. Neither mode takes an amount or a mode.',
            'gates' => [
                'Listed in both resolution modes only on a direct typed or spoken player line outside Rechat and Director, when the game sent "' . DialogueActions::CAPABILITY . '": 1, "' . CastKnownSpellAction::CAPABILITY . '": 1, "' . CastKnownSpellAction::EXECUTOR . '": 1 and "' . ActionReceipt::CAPABILITY . '": 1 for the registered NPC that answers it, and only while the frozen offer lists a fire-and-forget spell.',
                'The answering NPC is the listener the server resolved for that line. The offer is kept only when its owner, playthrough, session, chain and clocks are that same turn. cast_spell, cast_spell_executor and cast_spell_offer are stripped before plugins run and are not stored. Without the executor integer, the offer is kept and the action is not listed.',
                'Not offered when the cast_known_spell metadata is disabled or cannot be read, when MiniMe marks the line as needing no action, or on a Rechat, observation, book, Director, role, or ambient turn.',
                'The cast is dropped if the action, the spell, or the target changes before the reply is sent.',
                'A cast is published only when result.cast_known_spell is the one shape a receipt can mark. An empty, extra, or incomplete field publishes nothing. Other actions keep the shared fallback.',
                'The exact frozen names are sent only to the provider, after the prompt hook, and only while that load is still current. Stored prompts and payload logs do not keep the sidecar. Runtime ids are not sent in that text.',
                'Metadata edits the same enablement, label, summary and description as go_to_sleep. Scopes stay npc. The per-turn spell and target lists are not editor fields.',
            ],
            'limitation' => 'An older game sends no ' . CastKnownSpellAction::CAPABILITY . ' flag, so this action is never listed. A client without the executor sends no ' . CastKnownSpellAction::EXECUTOR . ' flag, so the action stays unlisted until that client can execute the published cast. Director and Rechat are not part of this slice. A hostile flag does not by itself accept or refuse a pair. Not verified with a live model or in game.',
            'tech' => [
                ['Game flag', CastKnownSpellAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Executor flag', CastKnownSpellAction::EXECUTOR . ': 1, with ' . ActionReceipt::CAPABILITY . ': 1, before the action is listed'],
                ['Health capability', 'server.capabilities.' . CastKnownSpellAction::CAPABILITY . ' = true means the offer is stripped. It does not mean the client can cast.'],
                ['Offer', CastKnownSpellAction::FIELD],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . CastKnownSpellAction::RESULT_FIELD . ' = {spell_rid, target_kind, target_rid?, anchor_kind?}'],
                ['Receipt', 'POST /api/v1/dialogue/action-receipt repeats that result and one closed outcome. No new receipt columns.'],
                ['Receipt outcomes', 'refused, cancelled, expired, failed, unknown, or applied. Location has no applied. Self applied uses cast_witnessed. Actor applied uses effect_witnessed. Failed stays dispatch_not_run. Unknown stays dispatch_confirmed. Cancelled is superseded, before Spell.Cast is accepted. Expired is lifetime. An unwitnessed dispatch reports unknown. A load is discarded and is not a receipt.'],
                ['Receipt reasons', 'refused: ' . implode(', ', CastKnownSpellAction::RECEIPT_REASONS['refused']) . '; failed: ' . implode(', ', CastKnownSpellAction::RECEIPT_REASONS['failed']) . '; unknown: ' . implode(', ', CastKnownSpellAction::RECEIPT_REASONS['unknown']) . '; applied: ' . implode(', ', CastKnownSpellAction::RECEIPT_REASONS['applied']) . '; cancelled: ' . implode(', ', CastKnownSpellAction::RECEIPT_REASONS['cancelled']) . '; expired: ' . implode(', ', CastKnownSpellAction::RECEIPT_REASONS['expired'])],
                ['Donor command', CastKnownSpellAction::DONOR_NAME],
                ['Still open', 'Director, Rechat, and non-fire-and-forget spells.'],
            ],
        ];
    }

    /**
     * Describes the exact actor selection, existing player route and separate issue cooldown.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function followActorAction(array $definition): array
    {
        return self::entry($definition, 'follow_actor', 'Follow actor', 'FollowActorAction::actions()', 'managers/ActionsManager/FollowActorAction.php') + [
            'inputs' => [
                ['field' => 'action_target', 'text' => 'Single-step: one exact offered name or exposed runtime ID.'],
                ['field' => 'target', 'text' => 'Two-step: the same actor. It becomes action_target after the check.'],
            ],
            'inputs_note' => 'The actor must be one frozen nearby row within 1024 units of the giver. An explicitly selected player uses the existing player follow package. A repeated runtime id, an ambiguous name, an item, and a nonzero amount drop the action.',
            'two_step' => 'Single-step replies write the actor in action_target. Two-step replies resolve target. Both modes use the same frozen rows. Neither mode takes an item or an amount.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . FollowActorAction::CAPABILITY . '": 1, to the registered NPC that answers it, and only while at least one eligible actor remains.',
                'The offer is bound to the original request, its playthrough, its chain, its speaker and that listener. A plugin that rewrites the line drops it. follow_actor and follow_actor_targets are stripped before plugins run and are not stored. A plugin cannot add a target.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, observation, book, Director, role, or ambient turn. A cancelled or stale line publishes nothing.',
                'The follow is dropped if the action or the target changes before the reply is sent.',
                'The exact frozen names are sent only to the provider, after the prompt hook, and only while that load is still current. Stored prompts and payload logs do not keep the sidecar.',
                'Follow Player is a different action. The donor explicit player target uses stayAtPlace(npc, 1), the existing companion order follow_player execution, with the Targeted Follow issue cooldown. The existing metadata editor is unchanged.',
                'The game rechecks the captured giver and target. A marked receipt uses the standard outcome report. Applied is not inferred here.',
            ],
            'limitation' => 'An older game sends no ' . FollowActorAction::CAPABILITY . ' flag, so this action is never listed. The donor 60-second cooldown applies to this action. Follow Player has a separate cooldown. Eligibility comes from the game\'s frozen list. Not verified with a live model or in game.',
            'tech' => [
                ['Game flag', FollowActorAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Health capability', 'server.capabilities.' . FollowActorAction::CAPABILITY . ' = true'],
                ['Targets', FollowActorAction::TARGETS . ' = [{rid, name, player, distance}]'],
                ['Candidate range', (string) FollowActorAction::CANDIDATE_RANGE],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . FollowActorAction::RESULT_FIELD . ' = {target_rid}'],
                ['Player target', 'Selecting the player publishes runtime ID 00000014 and uses the native Follow Player execution.'],
                ['Donor command', FollowActorAction::DONOR_NAME],
            ],
        ];
    }

    /**
     * Describes one combat action: attack, brawl or surrender. Each is off by default and confirmed by the player.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function combatAction(array $definition): array
    {
        $name = (string) $definition['name'];
        $isAttack = $name === CombatAction::ATTACK;
        $game = [
            CombatAction::ATTACK => 'The game starts combat between the NPC and the confirmed target. Real damage, and a crime if the game counts it as one. Nothing is restored afterwards.',
            CombatAction::BRAWL => 'The game starts a non-lethal fist fight with the player: weapons sheathed, no bounty, and the fight ends when either side yields or after a time limit. Relationship, aggression and faction changes made for the brawl are put back afterwards.',
            CombatAction::SURRENDER => 'The game stops the NPC\'s combat and keeps it from re-engaging for a short time. Every actor value and faction change it makes is put back when that time ends, on a cell change, or on load.',
        ][$name] ?? '';

        return self::entry($definition, $name, ucfirst($name), 'CombatAction::rowsFor()', 'managers/ActionsManager/CombatAction.php') + [
            'inputs' => $isAttack
                ? [
                    ['field' => 'target', 'text' => 'Two-step: one exact offered name, or player when offered. It becomes action_target after the check.'],
                ]
                : [],
            'inputs_note' => $isAttack
                ? 'The target must be one frozen ' . CombatAction::TARGETS . ' row within ' . CombatAction::CANDIDATE_RANGE . ' units of the NPC, or within ' . CombatAction::HOSTILE_RANGE . ' units for an actor hostile to the NPC or the player. The NPC itself, a repeated runtime id, an ambiguous name, an item and a nonzero amount drop the action.'
                : 'Nothing beyond the action name. The opponent is always the player. A target, item or amount drops the action.',
            'two_step' => 'Resolver lines only. The reply names an intent and the closed choice picks one option built from the frozen offer.',
            'gates' => [
                'Off by default. Turn it on with this action\'s enabled switch in action metadata.',
                'Offered only on a direct typed or spoken player line that the game sent with "' . DialogueActions::CAPABILITY . '": 1, "' . ActionReceipt::CAPABILITY . '": 1 and "' . $name . '": 1, to the registered NPC that answers it' . ($isAttack ? ', and only while at least one eligible target remains.' : '.'),
                'The offer is bound to the original request, its playthrough, its chain, its speaker and that listener. ' . $name . ($isAttack ? ' and ' . CombatAction::TARGETS : '') . ' are stripped before plugins run and are not stored. A plugin cannot add the offer or a target.',
                'Not offered on Cheat Mode, Rechat follow-up, observation, book, Director or ambient turns, or when MiniMe marks the line as needing no action. A cancelled or stale line publishes nothing.',
                'The player confirms in a Prisma prompt before anything happens. Cancelling hard-cancels the action: a cancelled receipt is posted and no reply is made.',
                $game,
            ],
            'limitation' => 'An older game sends no ' . $name . ' flag, so this action is never listed. Not verified with a live model or in game.',
            'tech' => [
                ['Game flag', $name . ': 1, with ' . DialogueActions::CAPABILITY . ': 1 and ' . ActionReceipt::CAPABILITY . ': 1'],
                ['Health capability', 'server.capabilities.' . CombatAction::HEALTH_CAPABILITY . ' = true'],
                ...($isAttack ? [['Targets', CombatAction::TARGETS . ' = [{rid, name, player, distance}]']] : []),
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . $name . ' = {target_rid}' . ($isAttack ? '' : ' (always 00000014)')],
                ['Confirmation', 'Prisma confirm in the game; cancel reports cancelled / player_declined'],
                ['Enabled default', 'false'],
                ['Receipt', 'Declared in ActionDefinitions; CombatAction::coversReceipt checks result.' . $name . ' = {target_rid}'],
            ],
        ];
    }

    /**
     * Describes Vampire feed: a vampire NPC drinks from one frozen helpless victim with the paired vanilla animation.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function vampireFeedAction(array $definition): array
    {
        return self::entry($definition, VampireFeedAction::ACTION, 'Vampire feed', 'VampireFeedAction::actions()', 'managers/ActionsManager/VampireFeedAction.php') + [
            'inputs' => [
                ['field' => 'target', 'text' => 'Two-step: one exact offered name. It becomes action_target after the check.'],
            ],
            'inputs_note' => 'The target must be one frozen ' . VampireFeedAction::TARGETS . ' row within ' . VampireFeedAction::CANDIDATE_RANGE . ' units of the NPC; the game refuses one that is not helpless (bleeding out, restrained, unconscious, asleep or tied up). The player, the NPC itself, a repeated runtime id, an ambiguous name, an item and a nonzero amount drop the action.',
            'two_step' => 'Resolver lines only. The reply names an intent and the closed choice picks one victim from the frozen list.',
            'gates' => [
                'On by default. Turn it off with this action\'s enabled switch in action metadata.',
                'Offered only on a direct typed or spoken player line that the game sent with "' . DialogueActions::CAPABILITY . '": 1, "' . ActionReceipt::CAPABILITY . '": 1 and "' . VampireFeedAction::CAPABILITY . '": 1, to the registered NPC that answers it, and only while at least one eligible victim remains.',
                'The game offers it only while the NPC has the Vampire keyword, is awake, out of combat, not mounted and not a Vampire Lord. There is no wait between feeds. Victims are humanoid adults that are not the player and are bleeding out or asleep.',
                'The offer is bound to the original request, its playthrough, its chain, its speaker and that listener. ' . VampireFeedAction::CAPABILITY . ' and ' . VampireFeedAction::TARGETS . ' are stripped before plugins run and are not stored. A plugin cannot add the offer or a victim.',
                'Not offered on Cheat Mode, Rechat follow-up, observation, book, Director or ambient turns, or when MiniMe marks the line as needing no action. A cancelled or stale line publishes nothing.',
                'The game walks the NPC to the victim and plays the paired vanilla feeding idle: the bed or bedroll feed for a sleeper, the Dawnguard standing feed for someone bleeding out. The feeder is healed and the victim survives. Nearby NPCs get the act as an npc.action event. No bounty is added, since the game only gives bounties to the player.',
            ],
            'limitation' => 'An older game sends no ' . VampireFeedAction::CAPABILITY . ' flag, so this action is never listed. Not verified with a live model or in game.',
            'tech' => [
                ['Game flag', VampireFeedAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1 and ' . ActionReceipt::CAPABILITY . ': 1'],
                ['Health capability', 'server.capabilities.' . VampireFeedAction::CAPABILITY . ' = true'],
                ['Targets', VampireFeedAction::TARGETS . ' = [{rid, name, state, distance}], state from VampireFeedAction::STATES'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . VampireFeedAction::ACTION . ' = {target_rid}'],
                ['Enabled default', 'true'],
                ['Receipt', 'Declared in ActionDefinitions; VampireFeedAction::coversReceipt checks result.' . VampireFeedAction::ACTION . ' = {target_rid}'],
                ['Receipt reasons', 'applied: fed; refused: ' . implode(', ', VampireFeedAction::RECEIPT_REASONS['refused']) . '; failed: ' . implode(', ', VampireFeedAction::RECEIPT_REASONS['failed'])],
            ],
        ];
    }

    /**
     * Describes Add Bounty. The donor command adds one crime's gold in the guard's jurisdiction.
     *
     * The prompt names no faction. The published plugin keeps the observation's wire case, and the
     * runtime id is the folded native form.
     *
     * The existing metadata editor is not used. It edits label, summary, description, and a sale's
     * price cap. A stored description could state a different gold amount than the fixed policy, and
     * the editor has no crime enum or locked amount. This entry still uses the ordinary catalog row.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function addBountyAction(array $definition): array
    {
        return self::entry($definition, 'add_bounty', 'Add bounty', 'AddBountyAction::actions()', 'managers/ActionsManager/AddBountyAction.php') + [
            'inputs' => [
                ['field' => 'action_target', 'text' => 'Single-step: the exact crime, assault, murder, theft, pickpocketing, trespassing, jailbreak, or custom.'],
                ['field' => 'target', 'text' => 'Two-step: the same crime. It becomes action_target after the check.'],
                ['field' => 'action_item', 'text' => 'Single-step custom amount: a canonical positive whole number of gold, or empty for 40. Empty for every fixed crime.'],
                ['field' => 'item', 'text' => 'Two-step: the same custom amount. It becomes action_item after the check.'],
            ],
            'inputs_note' => 'The faction is copied from the original guard bounty observation and is not a prompt field. A nonzero amount, a mode, or any other bounty field drops the action. The existing action metadata editor is not used, because it could change the instruction without changing the fixed gold policy.',
            'two_step' => 'Single-step replies write the exact name, the crime in action_target, and the custom amount in action_item. Two-step replies resolve those from target and item. The shared schemas stay a string crime and a string amount; the selection then requires the transport literal and a canonical int32.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . AddBountyAction::CAPABILITY . '": 1, to the registered NPC that answers it.',
                'The original line must still hold the fenced guard bounty for that same actor, chain and load. A known total of zero is eligible. An unknown total, or a faction the active load order does not own, publishes nothing.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, Director, background, observation or book turn.',
                'The bounty is dropped if the action, the crime, or the custom amount changes before the reply is sent.',
                'The game adds the published gold on the game thread to the selected faction pool, preflights the pool and the sum in wide arithmetic, and reports applied only when both the violent and nonviolent deltas match. It does not write a compensating correction or retry a mismatch.',
            ],
            'limitation' => 'An older game sends no ' . AddBountyAction::CAPABILITY . ' flag, so this action is never listed. An unrecognized crime is not turned into a bounty. A partial numeric custom amount is refused. Pay Bounty and Arrest are not this action. The metadata editor is left unused so a stored description cannot disagree with the fixed prices.',
            'tech' => [
                ['Game flag', AddBountyAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . AddBountyAction::RESULT_FIELD . ' = {faction_rid, faction_plugin, crime_type, amount, violent}'],
                ['Donor command', AddBountyAction::DONOR_NAME . ' at HerikaServer 015c076e line 18; native CHIM 3764eea9 Commands.cpp 642-676 and 2241-2282; AIAgentAIMind.psc 3219-3266'],
                ['Receipt reasons', implode(', ', AddBountyAction::SHARED_RECEIPT_REASONS) . '; ' . implode(', ', AddBountyAction::RECEIPT_REASONS)],
            ],
        ];
    }

    /**
     * Describes Pay Bounty. The donor command takes the player's current debt in one jurisdiction.
     *
     * The prompt names no faction and no amount. The published plugin keeps the observation's wire
     * case, the runtime id is the folded native form, and the amount is that known positive total.
     * The closing message id is the same last NPC reply End Conversation uses.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function payBountyAction(array $definition): array
    {
        return self::entry($definition, 'pay_bounty', 'Pay bounty', 'PayBountyAction::actions()', 'managers/ActionsManager/PayBountyAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The model names nobody, no item, no amount and no mode. A supplied target, item, amount or mode drops the action. The faction and the gold quote are copied from the original guard bounty observation and are not prompt fields. The result also carries the last NPC reply id.',
            'two_step' => 'Single-step replies write the exact name. Two-step replies resolve it from intent. Neither mode takes arguments.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . PayBountyAction::CAPABILITY . '": 1, to the registered NPC that answers it.',
                'The original line must still hold the fenced guard bounty for that same actor, chain and load, with a known bounty above zero and a faction the active load order owns.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, Director, background, observation or book turn.',
                'The payment is dropped if the action changes before the reply is sent.',
                'The published message is dropped when that reply has no bound last NPC line. The game waits for completed playback of that line, or for ' . PayBountyAction::SPEECH_WAIT_SECONDS . ' seconds, and does not pay when playback, the chain, or the load was explicitly cancelled or is stale.',
                'On the game thread the native peer checks the same guard, the exact faction, the same load, connection and player, the same positive debt, current Gold001 at least equal to the quote, and no int32 overflow. It then calls PlayerPayCrimeGold once with confiscation on and jail off. It reports applied only when both debt pools read zero and the player gold fell by the quote. Confiscation is requested by that call. A partial or unread result is not retried and is not corrected.',
            ],
            'limitation' => 'An older game sends no ' . PayBountyAction::CAPABILITY . ' flag, so this action is never listed. A zero or unknown bounty, a rewritten line, or a faction the manifest does not own publishes nothing. This server does not read Gold001 and does not open a sale. The seed follow-up line is not spoken by this action.',
            'tech' => [
                ['Game flag', PayBountyAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . PayBountyAction::RESULT_FIELD . ' = {faction_rid, faction_plugin, amount}, plus result.closing_message_id'],
                ['Donor command', PayBountyAction::DONOR_NAME . ' at HerikaServer 2bdde717 line 48; native CHIM 3764eea9 Commands.cpp 2283-2311; AIAgentAIMind.psc 3268-3310'],
                ['Receipt reasons', implode(', ', PayBountyAction::SHARED_RECEIPT_REASONS) . '; ' . implode(', ', PayBountyAction::RECEIPT_REASONS)],
            ],
        ];
    }

    /**
     * Describes Arrest Player. The donor command offers submit or resist in one jurisdiction.
     *
     * The prompt names no faction, no amount and no answer. The published plugin keeps the
     * observation's original text and the runtime id is the folded native form. A known total of
     * zero still publishes that faction. The closing message id is the same last NPC reply Pay
     * Bounty uses.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function arrestPlayerAction(array $definition): array
    {
        return self::entry($definition, 'arrest_player', 'Arrest player', 'ArrestPlayerAction::actions()', 'managers/ActionsManager/ArrestPlayerAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The model names nobody, no item, no amount, no faction and no answer. A supplied target, item, amount or mode drops the action. The faction is copied from the original guard bounty observation and is not a prompt field. The result also carries the last NPC reply id.',
            'two_step' => 'Single-step replies write the exact name. Two-step replies resolve it from intent. Neither mode takes arguments.',
            'gates' => [
                'Offered in both resolution modes, on a direct typed or spoken player line that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . ArrestPlayerAction::CAPABILITY . '": 1, to the registered NPC that answers it.',
                'The game sends that integer only after it has verified this managed guard and the exact live jurisdiction. The original line must still hold the fenced guard bounty for that same actor, chain and load. A known total of zero is eligible. An unknown total is not. The active load order must own the faction.',
                'Not offered when MiniMe marks the line as needing no action, or on a Rechat, Director, background, observation or book turn.',
                'The arrest is dropped if the action changes before the reply is sent.',
                'The published message is dropped when that reply has no bound last NPC line. The game waits for completed playback of that line, or for ' . ArrestPlayerAction::SPEECH_WAIT_SECONDS . ' seconds. An explicit interrupt, a cancelled chain, or a stale load does not open the confirmation. Reaching the ceiling without that interrupt still opens it.',
                'The confirmation is ConfirmationView::openArrest with a one-shot token. The answers are submit, resist and dismiss. A false open, a missing view, dismiss, cancellation, or an expired or stale callback neither sends the player to jail nor starts combat. A false open is reported as helper_unavailable.',
                'Immediately before either change, the native peer checks the original guard, the load, the connection, the exact faction and that one-shot token. Submit then calls SendPlayerToJail(' . (ArrestPlayerAction::REMOVE_STOLEN_ITEMS ? 'true' : 'false') . ', ' . (ArrestPlayerAction::SEND_TO_JAIL ? 'true' : 'false') . ') once. Resist then marks the player an enemy of that faction and starts combat between that guard and the player. A Papyrus handoff, when one is used, is an owned one-shot claim.',
                'applied with player_jailed requires a witnessed jail entry. A jail call that was only queued is unknown, reason jail_queued, and is not repeated or compensated. applied with arrest_resisted requires the faction to be hostile to the player and that guard to be in combat with the player. A dispatch without both reads is unknown, reason combat_dispatched, and is not repeated. An unreadable result is unknown. The jail call asks the engine to remove stolen items. That request is not proof the items were removed.',
            ],
            'limitation' => 'An older game sends no ' . ArrestPlayerAction::CAPABILITY . ' flag, so this action is never listed. An unknown bounty, a rewritten line, or a faction the manifest does not own publishes nothing. A known zero bounty still can. The model cannot choose the faction, the amount or submit versus resist. This server does not call the engine. The seed follow-up line is not spoken by this action. Inventory confiscation is not reported as observed.',
            'tech' => [
                ['Game flag', ArrestPlayerAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . ArrestPlayerAction::RESULT_FIELD . ' = {faction_rid, faction_plugin}, plus result.closing_message_id'],
                ['Donor command', ArrestPlayerAction::DONOR_NAME . ' at HerikaServer 2bdde717 line 19; native CHIM 3764eea9 Commands.cpp 2312-2345; Papyrus.cpp 2585-2633; AIAgentAIMind.psc 3311-3355'],
                ['Confirmation', 'ConfirmationView::openArrest(token, epoch, message, ArrestAnswerHandler); ArrestAnswer is SUBMIT, RESIST or DISMISS; isAnswerable and close already exist'],
                ['Receipt reasons', implode(', ', ArrestPlayerAction::SHARED_RECEIPT_REASONS) . '; ' . implode(', ', ArrestPlayerAction::RECEIPT_REASONS)],
            ],
        ];
    }

    /**
     * Describes Take Gold From Player. The donor command asks the player for one amount of gold.
     *
     * The model names that amount and no item or target. The sealed quote is gold_request. The
     * catalog exposes activation, text and the maximum gold amount. A stored zero is a
     * real cap and seals no quote.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function takeGoldFromPlayerAction(array $definition): array
    {
        $inputs = [];
        foreach (TakeGoldFromPlayerAction::fields() as $field => $instruction) {
            $inputs[] = ['field' => $field, 'text' => $instruction];
        }

        return self::entry(
            $definition,
            'take_gold_from_player',
            'Take gold',
            'TakeGoldFromPlayerAction::actions()',
            'managers/ActionsManager/TakeGoldFromPlayerAction.php'
        ) + [
            'inputs' => $inputs,
            'inputs_note' => 'The model names one positive whole number of gold and nothing else. A target, an item, or a second source drops the quote. The player is the only source.',
            'two_step' => 'The first call sees the summary. The second call fills amount, and no target or item. The server maps amount to ' . TakeGoldFromPlayerAction::AMOUNT_FIELD . '.',
            'gates' => [
                'Defined for a direct typed or spoken player line to the NPC that answers it. The scope is NPC dialogue. Director and the narrator are not scopes.',
                'Not defined for a Rechat, observation, book, Director, role, or ambient turn.',
                'The model supplies one positive whole number. The sealed quote is ' . TakeGoldFromPlayerAction::RESULT_FIELD . ' and has exactly chain_id, owner_rid, character_id and amount. amount is that selected number, from 1 to the effective max_amount.',
                'Enabled defaults to false, the donor seed\'s is_activated value. No stored row keeps that default. A metadata read that fails, or a stored enabled value or max_amount the declaration rejects, seals nothing. A stored max_amount of 0 is a real cap, not an unset cap, and seals nothing.',
                'The game asks the player before gold moves. This catalog does not move gold or open that prompt. Give Gold and Pay Bounty are different actions.',
            ],
            'limitation' => 'The metadata page edits activation, text and the maximum gold amount. A stored 0 seals no quote. The selectable amount is a whole number from 1 to that cap, and the cap cannot exceed ' . ConfirmedTrading::MAX_PRICE . '.',
            'tech' => [
                ['Game flag', TakeGoldFromPlayerAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1, on a direct NPC line'],
                ['Health capability', 'server.capabilities.' . TakeGoldFromPlayerAction::CAPABILITY . ' = true'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . TakeGoldFromPlayerAction::RESULT_FIELD . ' = {chain_id, owner_rid, character_id, amount}'],
                ['Amount cap', 'Whole number from 1 to the effective max_amount. The ceiling is ' . ConfirmedTrading::MAX_PRICE . '. Stored 0 seals no quote and is not unset. The effective cap stays in metadata and is not copied into the instruction.'],
                ['Bound by the server', 'chain_id, owner_rid, character_id'],
                ['Donor command', TakeGoldFromPlayerAction::DONOR_NAME . ' in core_action_seed.sql. NPC and follower, not narrator, is_activated false. The donor target holds the amount. This action uses the amount argument and takes no target and no item.'],
            ],
        ];
    }

    /**
     * Describes one typed narrator action: offered only on a private narrator reply to the player, chosen by the
     * decision lane from options the server builds, confirmed by the player in the game. Disabled by default.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function narratorAction(array $definition): array
    {
        $id = (string) $definition['name'];
        $what = match ($id) {
            NarratorActions::SPAWN_ITEM => [
                'One option per catalog item whose name words the player\'s line mentions (at most ' . NarratorActions::MAX_ITEM_OPTIONS
                    . '). The count is the one number the line writes, else 1, held to the item\'s own cap and the metadata '
                    . NarratorActions::COUNT_FIELD . ' (default ' . NarratorActions::DEFAULT_MAX_COUNT . ', at most ' . NarratorActions::MAX_COUNT . ').',
                'The catalog is a fixed list of ' . count(NarratorActions::ITEM_CATALOG) . ' vanilla Skyrim.esm forms (potions, arrows, lockpicks, torches, food, soul gems, ingots, leather, firewood). No other form can be sent.',
                'result.' . $id . ' = {base_plugin, base_id, name, count}',
            ],
            NarratorActions::GIVE_GOLD => [
                'One option when the player\'s line writes exactly one gold amount; the amount is held to the metadata '
                    . NarratorActions::AMOUNT_FIELD . ' (default ' . NarratorActions::DEFAULT_MAX_AMOUNT . ', at most ' . NarratorActions::MAX_AMOUNT . '). No amount, no option.',
                'The game adds that much gold to the player.',
                'result.' . $id . ' = {amount}',
            ],
            NarratorActions::TELEPORT_NPC => [
                'One option per registered NPC (one actor link, not reported essential) that the player\'s line names by full or given name (at most '
                    . NarratorNpcActions::MAX_NPC_OPTIONS . '). Two NPCs of one name are both left out. Nothing is offered once '
                    . NarratorNpcActions::PER_PLAYTHROUGH_FIELD . ' moves were applied this playthrough, and an NPC moved within '
                    . NarratorNpcActions::COOLDOWN_FIELD . ' is left out.',
                'The game moves the NPC next to the player only when it is a loaded or resolvable CHIM NPC that is not essential, protected, dead, in combat, in a scene, asleep, commanded or in another worldspace, and the player is not in combat. The NPC is told it was moved.',
                'result.' . $id . ' = {name, character_id, plugin, refid}',
            ],
            NarratorActions::SPAWN_NPC => [
                'One option when the player\'s line asks for someone (a creation verb and a person word), while '
                    . NarratorNpcActions::PER_PLAYTHROUGH_FIELD . ', ' . NarratorNpcActions::PER_HOUR_FIELD . ' and '
                    . NarratorNpcActions::ACTIVE_FIELD . ' leave room. Once chosen, the Create Character generator drafts the character from the line in one call to the background large model connector; a failed call or a refused draft (protected, hostile, a fixed place, a used name) sends nothing.',
                'On Allow the game posts ' . NarratorNpcActions::SPAWN_ROUTE_ACTION . ' to the checkpoint route; the server imports the profile, records which narrator made it from which idea, and places it at the player through the Create Character placement. Not in combat, a scene, dialogue or a place that forbids travel.',
                'result.' . $id . ' = {name, occupation, race, sex, idea}',
            ],
            NarratorActions::TELEPORT => [
                'One option per game location of the location catalog with an enabled outdoor map marker, not hidden from prompts, whose every name word the player\'s line mentions (at most '
                    . NarratorActions::MAX_PLACE_OPTIONS . '). Two places of one name are both left out.',
                'The game moves the player only when that map marker is one the player has discovered and can travel to, and not in combat.',
                'result.' . $id . ' = {name, location_plugin, location_id, marker_plugin, marker_id}',
            ],
            default => ['', '', ''],
        };

        return self::entry(
            $definition,
            $id,
            ucfirst(str_replace('_', ' ', $id)),
            'NarratorActions::actions()',
            'managers/ActionsManager/NarratorActions.php'
        ) + [
            'inputs' => [],
            'inputs_note' => 'The model writes no arguments. The server builds every option from the player\'s own line and the closed lists; the decision lane picks one or none, reading the narrator\'s reply.',
            'two_step' => 'Not a dialogue action. After the narrator reply is committed and announced, one closed choice (the decision model, then the action chat fallback) picks an option or none.',
            'gates' => [
                'Scope: narrator only. Offered on a private narrator checkpoint generate that answers the player\'s own line, never on a trigger, book reading, book summary, Smart Wait, scene commentary, NPC dialogue, Rechat or Director.',
                'The game lists it in ' . NarratorActions::CAPABILITY . ' on that generate. The narrator is named by its configured name.',
                'Enabled defaults to false. A metadata read that fails, or a stored value the declaration rejects, offers nothing.',
                $what[0],
                $what[1],
                'The game shows the exact effect in a confirmation (Allow / Cancel). Cancel, a new line, push-to-talk, a cancelled reply, a load or no answer in time runs nothing and asks for no reply.',
            ],
            'limitation' => 'Typed replacement for the common Cheat Mode console uses. Anything outside these closed lists stays with Cheat Mode.',
            'tech' => [
                ['Game flag', NarratorActions::CAPABILITY . ': ["' . implode('", "', NarratorActions::ACTIONS) . '"] (the allowed subset) on the narrator generate'],
                ['Health capability', 'server.capabilities.' . (in_array($id, NarratorActions::NPC_ACTIONS, true)
                    ? NarratorActions::NPC_CAPABILITY : NarratorActions::CAPABILITY) . ' = true'],
                ['Message', NarratorActions::MESSAGE_TYPE . ' in scope ' . NarratorActions::SCOPE_PREFIX . '<playthrough>, marked ' . ActionReceipt::MESSAGE_FIELD . ': 1, chain_id = the generate operation_id'],
                ['Result field', $what[2]],
                ['Receipt', 'owner_rid ' . NarratorActions::PLAYER_RID . ', character_id null'],
            ],
        ];
    }

    /**
     * Describes Rent Room. The model supplies no arguments. The fee is metadata.
     *
     * The prompt row is RentRoomAction's own row, so this entry does not keep a second price or a
     * bed id. cost_gold stays on the metadata projection. An exact transfer waits for one native
     * bed, a working action reply, and the player's own confirmation.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function rentRoomAction(array $definition): array
    {
        return self::entry(
            $definition,
            'rent_room',
            'Rent room',
            'RentRoomAction::actions()',
            'managers/ActionsManager/RentRoomAction.php'
        ) + [
            'inputs' => [],
            'inputs_note' => 'The model selects the action without arguments. The quote uses the saved ' . RentRoomAction::COST_FIELD . ' value.',
            'two_step' => 'The resolver selects Rent room without arguments. Both decision modes send one quote tied to the original line and innkeeper.',
            'gates' => [
                'Registered for the NPC the player speaks to directly. Scopes are ' . implode(', ', RentRoomAction::SCOPES) . '. Followers use that scope. Director and the narrator are not scopes.',
                'The prompt arguments list is empty. A bed id is not a server argument. The model does not write the fee.',
                'Enabled defaults to true. ' . RentRoomAction::COST_FIELD . ' defaults to ' . RentRoomAction::DEFAULT_COST_GOLD . ' and is an integer from 1 to ' . ConfirmedTrading::MAX_PRICE . '. The effective fee is that metadata value. A stored enabled value or ' . RentRoomAction::COST_FIELD . ' the declaration rejects sets blocked_by_invalid_override. The effective fee is not replaced with another hardcoded price.',
                'The turn lists Rent room when the game advertises it for the managed innkeeper the player addresses directly and the saved fee is valid.',
                'acceptsReply() is the working reply: this action and no filled target, item, mode or amount. quoteFor() then seals ' . RentRoomAction::RESULT_FIELD . ' as chain_id, owner_rid, character_id and ' . RentRoomAction::COST_FIELD . '. That object names no bed.',
                'An exact transfer still waits until the native side has one exact bed, that working reply is in hand, and the player has confirmed. This catalog does not move gold and does not name the bed.',
            ],
            'limitation' => 'Edit the room fee in this action\'s metadata. If the saved fee changes before the quote is sent, the player can request a new quote.',
            'tech' => [
                ['Action', RentRoomAction::ACTION],
                ['Scope', implode(', ', RentRoomAction::SCOPES) . '. Followers use that scope.'],
                ['Game flag', RentRoomAction::CAPABILITY . ': 1 on the original direct player line.'],
                ['Health capability', 'server.capabilities.' . RentRoomAction::CAPABILITY . ' = true'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . RentRoomAction::RESULT_FIELD . ' = {chain_id, owner_rid, character_id, ' . RentRoomAction::COST_FIELD . '}. No bed id.'],
                ['Metadata field', RentRoomAction::COST_FIELD . ', integer, default ' . RentRoomAction::DEFAULT_COST_GOLD . ', minimum 1, maximum ' . ConfirmedTrading::MAX_PRICE . '. Effective value only.'],
                ['Turn list', 'TurnActionSet adds rent_room after the direct-line and fee checks.'],
                ['Before transfer', 'The game checks the exact bed and obtains the player\'s confirmation.'],
                ['Donor command', RentRoomAction::DONOR_NAME . '. NPCs and followers, not the narrator, is_activated true. The donor target stays blank. The editor field ' . RentRoomAction::COST_FIELD . ' defaults to ' . RentRoomAction::DEFAULT_COST_GOLD . ' with minimum 1.'],
            ],
        ];
    }

    /**
     * Describes create_task and resolve_task: NPC commitments stored as the NPC's own task reminders.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function npcTaskAction(array $definition): array
    {
        $create = ($definition['name'] ?? null) === NpcTaskAction::CREATE;

        return self::entry($definition, 'npc_tasks', 'NPC tasks',
            'NpcTaskAction::definitions()', 'managers/ActionsManager/NpcTaskAction.php') + [
            'inputs' => $create
                ? [['field' => 'action_item', 'text' => 'The commitment itself, one plain sentence of at most ' . NpcTaskAction::TEXT_MAX_LENGTH . ' characters, written by the dialogue reply. It is stored as a reminder and never run.']]
                : [],
            'inputs_note' => $create ? '' : 'The model writes no task ID. The closed choice offers one option per open reminder of this NPC and outcome (done or dropped).',
            'two_step' => 'Resolver path only. The dialogue reply names an intent, and the closed choice picks the action' . ($create ? '.' : ', the reminder and the outcome.'),
            'gates' => [
                'Offered on the player\'s ordinary direct line to a registered placed NPC that the game sent with "' . NpcTaskAction::CAPABILITY . '": 1, "' . DialogueActions::CAPABILITY . '": 1 and "' . ActionReceipt::CAPABILITY . '": 1. Not in Rechat, Director or Cheat Mode lines.',
                $create
                    ? 'Listed only while the NPC holds fewer than ' . \Chim\Core\DbManager\Dao\NpcTaskDAO::MAX_ASSIGNED_PER_CHARACTER . ' assigned tasks and the playthrough fewer than ' . \Chim\Core\DbManager\Dao\NpcTaskDAO::MAX_ASSIGNED_PER_PLAYTHROUGH . '.'
                    : 'Listed only while the NPC has an open reminder. Destinations, withdrawn or completed tasks and other NPCs\' tasks are never offered.',
                'Nothing is written when the reply is chosen. The task is written only after the game confirms the published action with applied / ' . NpcTaskAction::REASON_CONFIRMED . ' while that line is still current, so a cancelled reply or a newer line writes nothing.',
                'Profile locking does not block the write: tasks are their own rows.',
            ],
            'limitation' => 'An older game sends no ' . NpcTaskAction::CAPABILITY . ' flag, so neither action is listed. A task limit reached between the offer and the confirmation leaves the commitment unwritten (logged).',
            'tech' => [
                ['Game flag', NpcTaskAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1 and ' . ActionReceipt::CAPABILITY . ': 1'],
                ['Health capability', 'server.capabilities.' . NpcTaskAction::CAPABILITY . ' = true'],
                ['Result field', $create
                    ? DialogueActions::MESSAGE_TYPE . '.result.' . NpcTaskAction::CREATE . ' = {task_id, text}'
                    : DialogueActions::MESSAGE_TYPE . '.result.' . NpcTaskAction::RESOLVE . ' = {task_id, revision, outcome, text}'],
                ['Write', $create ? 'NpcTaskDAO::assign() (reminder, format 1)' : 'NpcTaskDAO::complete() for done, NpcTaskDAO::cancel() for dropped'],
                ['Receipt', 'applied / task_confirmed writes the task. The receipt actions come from the ActionDefinitions entries.'],
            ],
        ];
    }

    /** Describes the speaker-owned, no-argument home trip and its Background Life permissions. */
    private static function returnBackHomeAction(array $definition): array
    {
        return self::entry($definition, ReturnBackHomeAction::ACTION, 'Return home',
            'ReturnBackHomeAction::actions()', 'managers/ActionsManager/ReturnBackHomeAction.php') + [
            'inputs' => [],
            'gates' => [
                'This NPC must explicitly allow Return Home in dialogue and have Background Life drive enabled.',
                'Background Life resolves the home or the origin of the current trip.',
            ],
            'limitation' => 'Dialogue transport must be available for the current load.',
            'tech' => [['Donor action', ReturnBackHomeAction::DONOR_NAME]],
        ];
    }

    /**
     * Describes Travel to: a Background Life dialogue drive to one place the game attested on the line.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function travelToAction(array $definition): array
    {
        return self::entry($definition, TravelToAction::ACTION, 'Travel to',
            'TravelToAction::actions()', 'managers/ActionsManager/TravelToAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The resolver chooses one place from the line\'s closed list. A place the game did not attest, an item or an amount publishes nothing.',
            'gates' => [
                'Offered on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . TravelToAction::CAPABILITY . '": 1, to the registered NPC that answers it.',
                'The game attests at most ' . TravelToAction::MAX_DESTINATIONS . ' discovered places in ' . TravelToAction::DESTINATIONS . '. Only those that are game locations of the location catalog, not hidden and not where the NPC already is, are offered, each by its catalog name.',
                'The NPC needs no Background Life setting; it must not be on its way home. One dialogue drive per in-game minute, shared with Return home.',
                'Nothing is published as a dialogue.action. The chosen place becomes a Background Life dialogue drive bound to the closing line, carried out with bgl.drive.for_dialogue once that line has played.',
            ],
            'limitation' => 'The trip replaces whatever the NPC was doing by order (sit, wait, sleep, follow), also for a player follower, who follows again after arriving. The outcome is the drive\'s history row, not an action receipt. Not verified in game.',
            'tech' => [
                ['Game flag', TravelToAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Health capability', 'server.capabilities.' . TravelToAction::CAPABILITY . ' = true'],
                ['Destinations', TravelToAction::DESTINATIONS . ' = [{rid, name, distance}]'],
                ['Game call', BglDrive::DIALOGUE_DRIVE_METHOD],
                ['Donor commands', implode(', ', TravelToAction::DONOR_NAMES)],
            ],
        ];
    }

    /**
     * Describes Move to: walk over to one frozen nearby actor through the shared approach slot.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function moveToAction(array $definition): array
    {
        return self::entry($definition, MoveToAction::ACTION, 'Move to',
            'MoveToAction::actions()', 'managers/ActionsManager/MoveToAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The resolver chooses one person from the line\'s closed list of uniquely named nearby actors. The player is never listed.',
            'gates' => [
                'Offered on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . MoveToAction::CAPABILITY . '": 1, to the registered NPC that answers it, while at least one eligible actor remains.',
                'The published field is ' . DialogueActions::MESSAGE_TYPE . '.result.' . MoveToAction::RESULT_FIELD . ' = {target_rid}, marked for an action receipt.',
                'Receipt reasons: ' . implode(', ', MoveToAction::RECEIPT_REASONS) . '. Applied is arrived only.',
            ],
            'limitation' => 'An older game sends no ' . MoveToAction::CAPABILITY . ' flag, so this action is never listed. Not verified with a live model or in game.',
            'tech' => [
                ['Game flag', MoveToAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Health capability', 'server.capabilities.' . MoveToAction::CAPABILITY . ' = true'],
                ['Targets', MoveToAction::TARGETS . ' = [{rid, name, player, distance}]'],
                ['Candidate range', (string) MoveToAction::CANDIDATE_RANGE],
                ['Donor command', MoveToAction::DONOR_NAME],
            ],
        ];
    }

    /**
     * Describes Set pace: the speed of this NPC's own follow order package.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function setPaceAction(array $definition): array
    {
        return self::entry($definition, SetPaceAction::ACTION, 'Set pace',
            'SetPaceAction::actions()', 'managers/ActionsManager/SetPaceAction.php') + [
            'inputs' => [],
            'inputs_note' => 'The resolver chooses one pace the game offered: ' . implode(', ', SetPaceAction::PACES) . '.',
            'gates' => [
                'Offered on a direct typed or spoken player line outside Rechat that the game sent with "' . DialogueActions::CAPABILITY . '": 1 and "' . SetPaceAction::CAPABILITY . '": 1, which the game sends only while the NPC holds a Follow or Follow actor order.',
                'The published field is ' . DialogueActions::MESSAGE_TYPE . '.result.' . SetPaceAction::RESULT_FIELD . ' = {pace}, marked for an action receipt.',
                'The game changes only the follow package of that NPC\'s own order slot, never a shared package, and resets it when the order ends or the game loads.',
                'Receipt reasons: ' . implode(', ', SetPaceAction::RECEIPT_REASONS) . '. Applied is pace_set only.',
            ],
            'limitation' => 'An active follower on its own follow package holds no CHIM order, so the game does not offer this action. Not verified in game.',
            'tech' => [
                ['Game flag', SetPaceAction::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1'],
                ['Health capability', 'server.capabilities.' . SetPaceAction::CAPABILITY . ' = true'],
                ['Options', SetPaceAction::OPTIONS . ' = ["walk" | "jog" | "run" | "default", ...]'],
                ['Donor commands', implode(', ', SetPaceAction::DONOR_NAMES)],
            ],
        ];
    }

    /**
     * Describes Make Follower. The speaking NPC joins the player's party. The model supplies no arguments.
     *
     * The prompt row is MakeFollowerAction's own row. Follow, Wait and Follow actor stay their own
     * actions. The result is the boolean make_follower field. This entry does not recruit the actor.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function makeFollowerAction(array $definition): array
    {
        return self::entry(
            $definition,
            'make_follower',
            'Make follower',
            'MakeFollowerAction::actions()',
            'managers/ActionsManager/MakeFollowerAction.php'
        ) + [
            'inputs' => [],
            'inputs_note' => 'The model names nobody. A blank target or item and a zero amount are unused. A nonblank target, item, mode, fee or amount drops the action. The donor target stays blank.',
            'two_step' => 'Single-step replies write the exact name. Two-step replies resolve it from intent. Neither mode takes arguments. MakeFollowerAction::acceptsReply() is the two-step check.',
            'gates' => [
                'Registered for the NPC the player speaks to directly. Scopes are ' . implode(', ', MakeFollowerAction::SCOPES) . '. Director, the narrator and the follower audience are outside this action.',
                'ActionRegistry::builtinRows leaves the family off. TurnActionSet adds ' . MakeFollowerAction::ACTION . ' only when offersActions is true and makeFollower is true. The default gate is false.',
                'The model writes ' . MakeFollowerAction::ACTION . ' when the NPC means to join the party and stay, or accepts a clear invitation to join. Temporary follow and wait stay on their own actions.',
                'acceptsReply() accepts this action with a blank target or item and a zero amount. It refuses a nonblank argument, a malformed value, and any fee, cost or cost_gold field.',
                'The published field is ' . DialogueActions::MESSAGE_TYPE . '.result.' . MakeFollowerAction::RESULT_FIELD . ' = true. The speaking NPC is the actor. No target, item, mode, fee or amount is sent.',
            ],
            'limitation' => 'A turn lists this only after the route opts in through the makeFollower gate. Follow, Wait and Follow actor stay listed on their own gates. This catalog does not add a faction or start a package.',
            'tech' => [
                ['Action', MakeFollowerAction::ACTION],
                ['Scope', implode(', ', MakeFollowerAction::SCOPES)],
                ['Game flag', MakeFollowerAction::CAPABILITY . ': 1, integer only, with ' . DialogueActions::CAPABILITY . ': 1, on a direct NPC line'],
                ['Health capability', 'server.capabilities.' . MakeFollowerAction::CAPABILITY . ' = true'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . MakeFollowerAction::RESULT_FIELD . ' = true'],
                ['Turn list', 'TurnActionSet::builtinRows() makeFollower defaults false. ActionRegistry::builtinRows keeps the family off.'],
                ['Reply check', 'MakeFollowerAction::acceptsReply(). Blank target and item, and amount null, empty, 0, 0.0 or "0", are unused. Resolution conversation also clears a single-step reply that fills an argument.'],
                ['Donor command', MakeFollowerAction::DONOR_NAME . ' at HerikaServer 2bdde717, data/core_action_seed.sql line 44. NPC only, not followers, not the narrator, is_activated true. The donor target stays blank. No follow-up prompt.'],
            ],
        ];
    }

    /**
     * Describes a paid ride. The model names one attested destination. The fare and the drivers are metadata.
     *
     * The prompt row is the ride's own row. The native peer fast-travels to that destination
     * and takes Gold001 only after arrival. closing_message_id stays on the outer result.
     *
     * @param array<string, mixed> $definition
     * @param class-string<HireCarriageAction|HireFerryAction> $ride
     * @return array<string, mixed>
     */
    private static function paidRideAction(array $definition, string $ride, string $heading): array
    {
        $class = substr($ride, strrpos($ride, '\\') + 1);
        $drivers = str_replace("\n", ', ', $ride::DEFAULT_ROSTER);

        return self::entry(
            $definition,
            $ride::ACTION,
            $heading,
            $class . '::actions()',
            'managers/ActionsManager/' . $class . '.php'
        ) + [
            'inputs' => [
                ['field' => 'action_target', 'text' => 'In single-step mode, choose one destination from this ride\'s available list.'],
                ['field' => 'target', 'text' => 'In two-step mode, choose one destination from that same list.'],
            ],
            'inputs_note' => 'The model selects the destination. The quote uses the saved fare.',
            'two_step' => 'Both modes send one quote tied to the original driver and closing reply.',
            'gates' => [
                'The player speaks directly to an allowed driver who has available destinations.',
                'The server checks the saved fare and driver roster before it sends the quote. A change while the reply is being generated cancels that quote.',
                'The game asks the player to confirm the fare. It takes payment after it verifies arrival at the quoted destination.',
            ],
            'limitation' => 'Available with a compatible game client that reports the stock destinations for that ride.',
            'tech' => [
                ['Action', $ride::ACTION],
                ['Scope', implode(', ', $ride::SCOPES) . '. Followers use that scope.'],
                ['Game flag', $ride::CAPABILITY . ': 1, with ' . DialogueActions::CAPABILITY . ': 1, and ' . $ride::DESTINATIONS_FIELD . ' as the attested English names.'],
                ['Health capability', 'server.capabilities.' . $ride::CAPABILITY . ' = true'],
                ['Result field', DialogueActions::MESSAGE_TYPE . '.result.' . $ride::RESULT_FIELD . ' = {chain_id, owner_rid, character_id, ' . $ride::COST_FIELD . ', destination}, plus result.closing_message_id'],
                ['Destination', 'One of ' . count($ride::DESTINATIONS) . ' exact English names. ' . $class . '::destination() must return that same spelling.'],
                ['Metadata fare', $ride::COST_FIELD . ', integer, default ' . $ride::DEFAULT_COST_GOLD . ', minimum 1, maximum ' . ConfirmedTrading::MAX_PRICE . '.'],
                ['Driver roster', $ride::ROSTER_FIELD . ', one name per line. Default: ' . $drivers . '.'],
                ['Travel then payment', 'Game.FastTravel after beginHireCarriageTravel. Gold001 (' . GiveGoldToAction::GOLD_FORM . ') after arrival.'],
                ['Donor command', $ride::DONOR_NAME . '. NPCs and followers, not the narrator, is_activated true. The editor fare defaults to ' . $ride::DEFAULT_COST_GOLD . '.'],
            ],
        ];
    }

    /**
     * Describes an action whose family has no hand-written catalog entry, from its declaration alone.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function definedAction(array $definition, ActionDeclaration $declaration): array
    {
        $entry = self::entry($definition, $declaration->family, $declaration->familyLabel, $declaration->owner, $declaration->file);
        $flag = ActionDefinitions::forAction((string) $definition['name'])?->requestFlag;
        $entry['gates'] = [
            $flag === null
                ? 'Listed only when the dialogue route offers it on this line.'
                : "Listed only when the game sends {$flag}: 1 on this exact direct line, still there after the request filter.",
        ];

        return $entry;
    }

    /**
     * Returns what the action's ActionDefinitions entry says, as catalog text.
     *
     * @return array{request_flag: ?string, scopes: list<string>, used_in: string, receipt: string, receipt_field: string, confirmation: string, confirmation_id: string, cooldown: string}|null
     */
    private static function definitionFacts(string $name): ?array
    {
        $definition = ActionDefinitions::forAction($name);
        if ($definition === null) {
            return null;
        }
        $receipt = match (true) {
            $definition->receipt === null => 'The game does not report the outcome',
            default => 'The game reports whether it happened',
        };
        $hold = $definition->cooldownFor($name);
        $cooldown = $hold === null ? '' : $hold['seconds'] . ' s (' . $hold['ledger'] . ')';

        return [
            'request_flag' => $definition->requestFlag,
            'scopes' => $definition->scopes,
            'used_in' => implode(', ', array_map(static fn (string $scope): string => self::SCOPE_LABELS[$scope] ?? $scope, $definition->scopes)),
            'receipt' => $receipt,
            'receipt_field' => $definition->receipt === null || $definition->receiptField === null ? '' : 'result.' . $definition->receiptField,
            'confirmation' => self::CONFIRMATION_LABELS[$definition->confirmation] ?? str_replace('_', ' ', $definition->confirmation),
            'confirmation_id' => $definition->confirmation,
            'cooldown' => $cooldown,
        ];
    }

    /**
     * Builds the fields every built-in entry shares from its supplied definition.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private static function entry(array $definition, string $family, string $familyLabel, string $owner, string $file): array
    {
        $id = (string) $definition['name'];
        $summary = is_string($definition['summary'] ?? null) ? $definition['summary'] : '';
        // What the second call of two-step mode writes, and the reply field each argument becomes.
        $arguments = [];
        foreach ((array) ($definition['arguments'] ?? []) as $argument => $instruction) {
            $field = $definition['fields'][$argument] ?? null;
            $arguments[] = ['field' => $argument . ($field === null ? '' : ' → ' . $field), 'text' => (string) $instruction];
        }

        return [
            'id' => $id,
            'source' => 'builtin',
            // The label the action declares, or a plain reading of the ID when it declares none.
            'label' => ActionMetadata::defaultLabel($id),
            'family' => $family,
            'family_label' => $familyLabel,
            'owner' => $owner,
            'file' => $file,
            'instruction' => (string) ($definition['description'] ?? ''),
            'summary' => $summary,
            'first_call' => ActionRegistry::isDirect($id) ? '' : DialogueActions::summaryOf($definition),
            'two_step_arguments' => $arguments,
        ];
    }

    /**
     * Reads the installed plugins and the actions their manifests declare, or reports why it could not.
     *
     * @return array{status: string, message: string, installed: int, declarations: list<array<string, mixed>>, unreadable: list<array<string, string>>}
     */
    private function pluginInventory(): array
    {
        $inventory = ['status' => 'ok', 'message' => '', 'installed' => 0, 'declarations' => [], 'unreadable' => []];
        if ($this->plugins === null) {
            return ['status' => 'unavailable', 'message' => 'The plugin inventory is not available on this page.'] + $inventory;
        }
        try {
            $rows = $this->installed === null ? self::rowsOf($this->plugins) : ($this->installed)();
            usort($rows, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
            $inventory['installed'] = count($rows);
            foreach ($rows as $row) {
                $manifest = $this->plugins->manifest($row['id']);
                if ($manifest === null) {
                    $inventory['unreadable'][] = ['plugin_id' => $row['id'], 'plugin_name' => $row['name'], 'state_label' => self::stateLabel($row['state'])];
                    continue;
                }
                foreach (array_values(array_unique($manifest->provides['actions'] ?? [])) as $action) {
                    $inventory['declarations'][] = self::declaration($action, $row, $manifest->name, $manifest->version, $manifest->hooks);
                }
            }
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionCatalog', 'Plugin inventory could not be read: ' . $exception->getMessage());

            return ['status' => 'unavailable', 'message' => 'The installed plugins could not be read. Built-in actions are still listed.'] + $inventory;
        }

        return $inventory;
    }

    /**
     * Returns the manager's plugin rows as plain arrays.
     *
     * @return list<array{id: string, name: string, version: string, state: string}>
     */
    private static function rowsOf(PluginManager $manager): array
    {
        $rows = [];
        foreach ($manager->all() as $row) {
            $rows[] = ['id' => $row->getId(), 'name' => $row->getName(), 'version' => $row->getVersion(), 'state' => $row->getState()];
        }

        return $rows;
    }

    /**
     * Describes one declared plugin action: what its installed row and folder manifest show, never whether it is registered.
     *
     * @param array{id: string, name: string, version: string, state: string} $row
     * @param list<string> $hooks
     * @return array<string, mixed>
     */
    private static function declaration(string $action, array $row, string $manifestName, string $manifestVersion, array $hooks): array
    {
        $missing = array_values(array_diff(self::ACTION_HOOKS, $hooks));
        $enabled = $row['state'] === PluginState::Enabled->value;
        if (!$enabled) {
            $registration = 'row_not_enabled';
            $registrationLabel = 'Installed row: ' . strtolower(self::stateLabel($row['state']));
        } elseif ($missing !== []) {
            $registration = 'hooks_missing';
            $registrationLabel = 'Manifest lacks a hook';
        } else {
            $registration = 'manifest_allows';
            $registrationLabel = 'Enabled, manifest allows';
        }
        $facts = ['The installed row is ' . strtolower(self::stateLabel($row['state'])) . '.'];
        $facts[] = $missing !== []
            ? 'This folder\'s manifest does not list ' . implode(' and ', $missing) . ' in "hooks". If the compiled entry lacks it too, HostRegistrar::action() throws, which stops the plugin\'s whole registration for that process.'
            : 'This folder\'s manifest lists the action and the hook HostRegistrar::action() needs.';
        if ($manifestVersion !== $row['version']) {
            $facts[] = 'The folder holds version ' . $manifestVersion . ' but the row says ' . $row['version'] . ', so this manifest may not be the one the host compiled.';
        }
        // The host never reads the folder or the row on a turn: it loads the compiled registry and runs the plugin's code.
        $facts[] = 'The host registers from its compiled registry (cache/plugins.php), which can be missing, stale or built from another manifest, and only if the plugin\'s own code calls action() for this ID. This catalog reads neither, so it cannot say whether the action is registered.';
        $registrationText = implode(' ', $facts);

        return [
            'id' => $action,
            'source' => 'plugin',
            'label' => ucfirst(str_replace('_', ' ', $action)),
            'plugin_id' => $row['id'],
            'plugin_name' => $manifestName,
            'installed_version' => $row['version'],
            'folder_version' => $manifestVersion,
            'state' => $row['state'],
            'state_label' => self::stateLabel($row['state']),
            'missing_hooks' => $missing,
            'registration' => $registration,
            'registration_label' => $registrationLabel,
            'registration_text' => $registrationText,
            'gates' => [
                'If registered, its prompt hook asks the provider for a description each time the server builds a dialogue prompt, except for Rechat follow-ups. That includes observation turns and lines MiniMe marks as needing no action. No description means no row for this ID on that prompt.',
                'The built-in conditions (game flags, MiniMe) do not apply to it; the provider decides.',
                'Its reply hook calls the provider only when this ID was offered on the turn and the model chose it, or the second call resolved it. A handler cannot grant it by writing the name. Rechat follow-ups skip the chain.',
                'Observation and journal replies clear the action before any provider callback can run.',
                // Book IDs keep the first call's ID only where the turn permits reading ($isBookAction in api/v1/dialogue/request.php); the second call cannot select them (DialogueActions::summarized/resolvable).
                ActionRegistry::isDirect($action)
                    ? 'In two-step mode the first call sees the full description. When the turn permits a book action, the first call writes this ID directly. Otherwise the server sends the intent to the second call, which cannot select book IDs. Each reply hook sees the current reply action.'
                    : 'In two-step mode the first call sees its first sentence, and the hook sees the action the second call resolved. The second call may fill an optional target and item.',
            ],
        ];
    }

    /**
     * Explains what a shared action ID means for one owner, without predicting which owner wins a turn.
     *
     * @param string $self The owner key of the entry being described: "builtin" or "plugin:<id>".
     * @param list<array{key: string, text: string, family?: string, has_arguments?: bool}> $owners Every owner of the ID; empty when it is not shared.
     * @return list<string>
     */
    private static function claimNotes(string $self, array $owners): array
    {
        if ($owners === []) {
            return [];
        }
        $others = array_column(array_filter($owners, static fn (array $owner): bool => $owner['key'] !== $self), 'text');
        $notes = ['Also claimed by: ' . implode(', ', $others) . '.'];
        $builtin = array_values(array_filter($owners, static fn (array $owner): bool => $owner['key'] === 'builtin'))[0] ?? null;
        $pluginCount = count($owners) - ($builtin === null ? 0 : 1);
        $notes[] = 'Whether any claiming plugin registered this ID is unknown here: the host loads its compiled registry and runs each plugin\'s own code, and the catalog reads neither.';
        if ($builtin !== null) {
            $notes[] = 'A plugin that tries to register this ID is refused. The built-in row stays, and the plugin\'s other registrations still run.';
            $notes[] = 'A reply filter may clear the built-in action. It cannot grant it, or change the arguments the server checked, when the model did not choose that action and those arguments.';
        }
        $notes[] = 'A reply hook runs the provider only when this ID was offered on the turn and the model, or the second call, chose it. Writing the name in an earlier handler does not grant it.';
        if ($pluginCount > 1) {
            $notes[] = 'Only the first plugin to register this ID keeps it. A later one is refused for this action and still registers its others.';
        }
        $notes[] = 'The catalog cannot tell which description the model sees on a turn.';

        return $notes;
    }

    /**
     * Returns the readable name of a plugin state, or the stored value when it is unknown.
     */
    private static function stateLabel(string $state): string
    {
        return self::STATE_LABELS[$state] ?? $state;
    }
}
