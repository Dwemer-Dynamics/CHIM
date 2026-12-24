<?php

/**
 * Every built-in action family, in the order a dialogue prompt lists them (F39).
 *
 * This table is the one place a new action is declared. The registry rows, the turn's opt-in rows, the receipt
 * action list and receipt marking, the plain line bindings in the dialogue route, the catalog and the /health
 * capabilities of new actions are all read from it. The owner classes keep their words and their logic.
 *
 * The game still gates every action per line. Nothing here offers an action on its own.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use InvalidArgumentException;

final class ActionDefinitions
{
    /** The longest built-in summary, one clause. Content actions keep ActionMetadata::SUMMARY_MAX for their authors. */
    public const SUMMARY_MAX = 80;

    /** @var list<ActionDefinition>|null */
    private static ?array $all = null;

    /** @var array<string, ActionDefinition>|null Keyed by wire name. */
    private static ?array $byName = null;

    /**
     * Returns every definition in prompt order, including the actions wired by hand.
     *
     * @return list<ActionDefinition>
     */
    public static function all(): array
    {
        if (self::$all === null) {
            self::$all = self::build();
            self::$byName = null;
        }

        return self::$all;
    }

    /**
     * Returns the definitions the action registry turns into prompt rows.
     *
     * @return list<ActionDefinition>
     */
    public static function registered(): array
    {
        return array_values(array_filter(self::all(), static fn (ActionDefinition $definition): bool => $definition->registered));
    }

    /**
     * Returns the definition that owns this wire name, or null.
     */
    public static function forAction(string $name): ?ActionDefinition
    {
        if (self::$byName === null) {
            self::$byName = [];
            foreach (self::all() as $definition) {
                foreach ($definition->names() as $wireName) {
                    self::$byName[$wireName] ??= $definition;
                }
            }
        }

        return self::$byName[$name] ?? null;
    }

    /**
     * Returns the wire names a receipt may report. This list replaces the old database CHECK.
     *
     * @return list<string>
     */
    public static function receiptActions(): array
    {
        $names = [];
        foreach (self::all() as $definition) {
            if ($definition->receipt === null) {
                continue;
            }
            foreach ($definition->names() as $name) {
                $names[$name] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * True when a receipt may name this action.
     */
    public static function acceptsReceipt(mixed $action): bool
    {
        return is_string($action) && in_array($action, self::receiptActions(), true);
    }

    /**
     * Returns the families whose request flag binds the plain way.
     *
     * @return list<ActionDefinition>
     */
    public static function lineBound(): array
    {
        return array_values(array_filter(self::all(), static fn (ActionDefinition $definition): bool => $definition->bindsOnLine()));
    }

    /**
     * True when the decoded request names any plain line-bound flag.
     */
    public static function requestNamesLineFlag(object $decoded): bool
    {
        foreach (self::lineBound() as $definition) {
            if (property_exists($decoded, (string) $definition->requestFlag)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Binds every plain line-bound flag on the game's original direct line and removes it from the decoded body.
     *
     * Only the integer 1 binds. The flag is removed whether or not it bound, so plugins never see it.
     *
     * @param array<string, mixed>|null $original The body as the game sent it.
     * @return array<string, array<string, mixed>|null> The bound origin per wire name. Unbound names are absent.
     */
    public static function bindLineFlags(object $decoded, ?array $original): array
    {
        $bindings = [];
        foreach (self::lineBound() as $definition) {
            $flag = (string) $definition->requestFlag;
            if (!property_exists($decoded, $flag)) {
                continue;
            }
            if (is_array($original) && ($original[$flag] ?? null) === 1) {
                $origin = ($definition->owner)::origin($original);
                if ($origin === null && $definition->binding === ActionDefinition::BINDING_LINE_OR_FOLLOW_UP) {
                    $origin = BountyFollowUp::capabilityOrigin($original);
                }
                foreach ($definition->names() as $name) {
                    $bindings[$name] = $origin;
                }
            }
            unset($decoded->{$flag});
        }

        return $bindings;
    }

    /**
     * Re-checks each plain binding against the request after the filter and removes the flags from it.
     *
     * @param array<string, array<string, mixed>|null> $bindings What bindLineFlags() returned.
     * @param array<string, mixed> $input The request after the filter. The flags are removed from it.
     * @param array<string, mixed>|null $followUpLine The bounty follow-up line, when this request is one.
     * @return array<string, array<string, mixed>|null> The origin per wire name, null where it no longer binds.
     */
    public static function lineOrigins(array $bindings, array &$input, ?array $followUpLine): array
    {
        $origins = [];
        foreach (self::lineBound() as $definition) {
            unset($input[(string) $definition->requestFlag]);
            foreach ($definition->names() as $name) {
                $binding = $bindings[$name] ?? null;
                $origins[$name] = $definition->boundOrigin(is_array($binding) ? $binding : null, $input, $followUpLine);
            }
        }

        return $origins;
    }

    /**
     * Returns /health capability keys declared by definitions. ServerBuild adds the ones it does not list itself.
     *
     * @return array<string, bool>
     */
    public static function capabilities(): array
    {
        $capabilities = [];
        foreach (self::all() as $definition) {
            if ($definition->capability !== null) {
                $capabilities[$definition->capability] = true;
            }
        }

        return $capabilities;
    }

    /**
     * Checks that the table is consistent: unique wire names, known scopes, a field for every flag receipt, and a
     * built-in summary of one clause of at most SUMMARY_MAX characters.
     *
     * @throws InvalidArgumentException When a definition is malformed.
     */
    public static function assertValid(): void
    {
        $seen = [];
        foreach (self::all() as $definition) {
            foreach ($definition->scopes as $scope) {
                if (!in_array($scope, ['npc', 'director', 'rechat', 'follower', 'narrator'], true)) {
                    throw new InvalidArgumentException("Unknown scope {$scope} on {$definition->family}.");
                }
            }
            if ($definition->receipt === ActionDefinition::RECEIPT_FLAG && $definition->receiptField === null) {
                throw new InvalidArgumentException("The flag receipt of {$definition->family} names no field.");
            }
            if ($definition->bindsOnLine() && !method_exists($definition->owner, 'origin')) {
                throw new InvalidArgumentException("{$definition->owner} has no origin() for its line binding.");
            }
            foreach ($definition->names() as $name) {
                if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1 || isset($seen[$name])) {
                    throw new InvalidArgumentException("The action name {$name} is invalid or declared twice.");
                }
                $seen[$name] = true;
            }
            // Every chat-model action line carries its summary, so a built-in one stays one short clause.
            foreach ($definition->direct ? [] : $definition->promptRows() as $row) {
                $summary = $row['summary'] ?? null;
                if (is_string($summary) && (mb_strlen($summary, 'UTF-8') > self::SUMMARY_MAX
                    || preg_match('/[.!?;]\s+\S/u', $summary) === 1)) {
                    throw new InvalidArgumentException("The summary of {$row['name']} is longer than one clause of "
                        . self::SUMMARY_MAX . ' characters.');
                }
            }
        }
    }

    /**
     * The table. Order is prompt order. Opt-in families are appended by their own turn gate after the others.
     *
     * @return list<ActionDefinition>
     */
    private static function build(): array
    {
        $line = ActionDefinition::BINDING_LINE;
        $lineOrFollowUp = ActionDefinition::BINDING_LINE_OR_FOLLOW_UP;
        $flag = ActionDefinition::RECEIPT_FLAG;
        $text = ['enabled', 'label', 'summary', 'description'];

        return [
            new ActionDefinition(
                family: 'books',
                label: 'Books',
                owner: ActionsManager::class,
                rows: static fn (): array => ActionsManager::definitions(),
                scopes: ['npc'],
                direct: true,
            ),
            new ActionDefinition(
                family: 'companion_orders',
                label: 'Companion orders',
                owner: CompanionOrders::class,
                rows: static fn (): array => CompanionOrders::actions(true, true),
                scopes: ['npc', 'director'],
                requestFlag: CompanionOrders::CAPABILITY,
                rowRequires: [CompanionOrders::SEAT_ACTION => 'seat', CompanionOrders::SLEEP_ACTION => 'sleep'],
                receipt: ActionDefinition::RECEIPT_COMPANION_ORDER,
                receiptField: CompanionOrders::RESULT_FIELD,
                cooldown: [
                    CompanionOrders::FOLLOW_ACTION => ['seconds' => CompanionOrders::FOLLOW_COOLDOWN_SECONDS, 'ledger' => 'companion order hold'],
                    CompanionOrders::WAIT_ACTION => ['seconds' => CompanionOrders::WAIT_COOLDOWN_SECONDS, 'ledger' => 'companion order hold'],
                ],
                metadata: $text,
            ),
            new ActionDefinition(
                family: 'trading',
                label: 'Trading',
                owner: ConfirmedTrading::class,
                rows: static fn (): array => ConfirmedTrading::actions(),
                scopes: ['npc'],
                requestFlag: ConfirmedTrading::CAPABILITY,
                resolution: 'sale',
                confirmation: ActionDefinition::CONFIRM_PRISMA_PURCHASE,
                metadata: [...$text, 'max_price'],
            ),
            new ActionDefinition(
                family: 'take_gold_from_player',
                label: 'Take gold',
                owner: TakeGoldFromPlayerAction::class,
                rows: static fn (): array => TakeGoldFromPlayerAction::actions(),
                scopes: TakeGoldFromPlayerAction::SCOPES,
                requestFlag: TakeGoldFromPlayerAction::CAPABILITY,
                resolution: 'take_gold',
                confirmation: ActionDefinition::CONFIRM_PRISMA_PAYMENT,
                metadata: [...$text, 'max_amount'],
            ),
            new ActionDefinition(
                family: 'inspect',
                label: 'Inspect',
                owner: InspectAction::class,
                rows: static fn (): array => InspectAction::actions(),
                scopes: ['npc'],
                resolution: 'actor',
                receipt: [ActionReceiptShapes::class, 'inspect'],
                receiptField: InspectAction::RESULT_FIELD,
                sceneAdmission: ActionDeclaration::SCENE_TYPED_TARGET,
                sceneCapability: InspectAction::ACTION,
                sceneAdmissionOrder: 2,
            ),
            new ActionDefinition(
                family: 'inspect_surroundings',
                label: 'Inspect surroundings',
                owner: InspectSurroundingsAction::class,
                rows: static fn (): array => InspectSurroundingsAction::actions(),
                scopes: ['npc'],
                requestFlag: InspectSurroundingsAction::CAPABILITY,
                binding: $line,
                resolution: 'surroundings',
                receipt: $flag,
                receiptField: InspectSurroundingsAction::RESULT_FIELD,
                sceneAdmission: ActionDeclaration::SCENE_ARGUMENT_FREE,
                sceneCapability: InspectSurroundingsAction::CAPABILITY,
                sceneAdmissionOrder: 1,
            ),
            new ActionDefinition(
                family: 'check_inventory',
                label: 'Check inventory',
                owner: CheckInventoryAction::class,
                rows: static fn (): array => CheckInventoryAction::actions(),
                scopes: ['npc'],
                requestFlag: CheckInventoryAction::CAPABILITY,
                binding: $line,
                resolution: 'inventory',
                receipt: $flag,
                receiptField: CheckInventoryAction::RESULT_FIELD,
                sceneAdmission: ActionDeclaration::SCENE_ARGUMENT_FREE,
                sceneCapability: CheckInventoryAction::CAPABILITY,
                sceneAdmissionOrder: 2,
            ),
            new ActionDefinition(
                family: 'end_conversation',
                label: 'End conversation',
                owner: EndConversationAction::class,
                rows: static fn (): array => EndConversationAction::actions(),
                scopes: ['npc'],
                requestFlag: EndConversationAction::CAPABILITY,
                binding: $line,
                resolution: 'conversation',
                receipt: $flag,
                receiptField: EndConversationAction::RESULT_FIELD,
            ),
            new ActionDefinition(
                family: 'sheathe_weapon',
                label: 'Sheathe weapon',
                owner: SheatheWeaponAction::class,
                rows: static fn (): array => SheatheWeaponAction::actions(),
                scopes: ['npc'],
                requestFlag: SheatheWeaponAction::CAPABILITY,
                binding: $line,
                resolution: 'weapon',
                receipt: $flag,
                receiptField: SheatheWeaponAction::RESULT_FIELD,
                sceneAdmission: ActionDeclaration::SCENE_ARGUMENT_FREE,
                sceneCapability: SheatheWeaponAction::CAPABILITY,
                sceneAdmissionOrder: 3,
            ),
            new ActionDefinition(
                family: 'come_closer',
                label: 'Come closer',
                owner: ComeCloserAction::class,
                rows: static fn (): array => ComeCloserAction::actions(),
                scopes: ['npc'],
                requestFlag: ComeCloserAction::CAPABILITY,
                binding: $line,
                resolution: 'approach',
                receipt: $flag,
                receiptField: ComeCloserAction::RESULT_FIELD,
                cooldown: ['seconds' => ComeCloserAction::DONOR_COOLDOWN_SECONDS, 'ledger' => 'core_come_closer_issued'],
                sceneAdmission: ActionDeclaration::SCENE_ARGUMENT_FREE,
                sceneCapability: ComeCloserAction::CAPABILITY,
                sceneAdmissionOrder: 4,
            ),
            new ActionDefinition(
                family: 'equip_gear',
                label: 'Equip gear',
                owner: EquipGearAction::class,
                rows: static fn (): array => EquipGearAction::actions(),
                scopes: ['npc'],
                requestFlag: EquipGearAction::CAPABILITY,
                candidates: ['listener_inventory'],
                resolution: 'gear',
                receipt: [ActionReceiptShapes::class, 'equipGear'],
                receiptField: EquipGearAction::RESULT_FIELD,
            ),
            new ActionDefinition(
                family: 'remove_gear',
                label: 'Remove gear',
                owner: RemoveGearAction::class,
                rows: static fn (): array => RemoveGearAction::actions(),
                scopes: ['npc'],
                requestFlag: RemoveGearAction::CAPABILITY,
                candidates: ['listener_inventory'],
                resolution: 'ungear',
                receipt: [ActionReceiptShapes::class, 'removeGear'],
                receiptField: RemoveGearAction::RESULT_FIELD,
            ),
            new ActionDefinition(
                family: PerformSongAction::ACTION,
                label: 'Perform song',
                owner: PerformSongAction::class,
                rows: static fn (): array => PerformSongAction::actions(),
                scopes: ['npc'],
                resolution: PerformSongAction::ACTION,
            ),
            new ActionDefinition(
                family: 'toast',
                label: 'Toast',
                owner: ToastAction::class,
                rows: static fn (): array => ToastAction::actions(),
                scopes: ['npc'],
                requestFlag: ToastAction::CAPABILITY,
                resolution: 'toast',
                // A direct toast is marked here; a Rechat toast is marked by ToastAction::finishRechatToast().
                receipt: $flag,
                receiptField: ToastAction::RESULT_FIELD,
                cooldown: ['seconds' => ToastAction::DONOR_COOLDOWN_SECONDS, 'ledger' => 'toast issued'],
                sceneAdmission: ActionDeclaration::SCENE_ARGUMENT_FREE,
                sceneCapability: ToastAction::CAPABILITY,
                sceneAdmissionOrder: 5,
            ),
            new ActionDefinition(
                family: 'use_soulgaze',
                label: 'Use Soul Gaze',
                owner: UseSoulGazeAction::class,
                rows: static fn (): array => UseSoulGazeAction::actions(),
                scopes: ['npc'],
                requestFlag: UseSoulGazeAction::CAPABILITY,
                binding: $line,
                resolution: 'soulgaze',
                receipt: $flag,
                receiptField: UseSoulGazeAction::RESULT_FIELD,
                cooldown: ['seconds' => UseSoulGazeAction::COOLDOWN_SECONDS, 'ledger' => 'soul gaze issued'],
            ),
            new ActionDefinition(
                family: 'forgive_crime',
                label: 'Forgive crime',
                owner: ForgiveCrimeAction::class,
                rows: static fn (): array => ForgiveCrimeAction::actions(),
                scopes: ['npc'],
                requestFlag: ForgiveCrimeAction::CAPABILITY,
                binding: $lineOrFollowUp,
                resolution: 'bounty',
                receipt: [ActionReceiptShapes::class, 'forgiveCrime'],
                receiptField: ForgiveCrimeAction::RESULT_FIELD,
            ),
            new ActionDefinition(
                family: 'open_inventory',
                label: 'Open inventory',
                owner: OpenInventoryAction::class,
                rows: static fn (): array => OpenInventoryAction::actions(),
                scopes: ['npc'],
                requestFlag: OpenInventoryAction::CAPABILITY,
                binding: $line,
                resolution: 'inventory_open',
                receipt: $flag,
                receiptField: OpenInventoryAction::RESULT_FIELD,
                cooldown: ['seconds' => OpenInventoryAction::COOLDOWN_SECONDS, 'ledger' => 'inventory menu issued'],
                sceneAdmission: ActionDeclaration::SCENE_ARGUMENT_FREE,
                sceneCapability: OpenInventoryAction::CAPABILITY,
                sceneAdmissionOrder: 6,
            ),
            new ActionDefinition(
                family: 'accept_gift',
                label: 'Accept gift',
                owner: AcceptGiftAction::class,
                rows: static fn (): array => AcceptGiftAction::actions(),
                scopes: ['npc'],
                requestFlag: AcceptGiftAction::CAPABILITY,
                binding: $line,
                resolution: 'gift_menu',
                receipt: $flag,
                receiptField: AcceptGiftAction::RESULT_FIELD,
                cooldown: ['seconds' => OpenInventoryAction::COOLDOWN_SECONDS, 'ledger' => 'inventory menu issued'],
                sceneAdmission: ActionDeclaration::SCENE_ARGUMENT_FREE,
                sceneCapability: AcceptGiftAction::CAPABILITY,
                sceneAdmissionOrder: 7,
            ),
            new ActionDefinition(
                family: 'training',
                label: 'Training',
                owner: TrainingAction::class,
                rows: static fn (): array => TrainingAction::actions(),
                scopes: ['npc'],
                requestFlag: TrainingAction::CAPABILITY,
                binding: $line,
                resolution: 'training_menu',
                receipt: $flag,
                receiptField: TrainingAction::RESULT_FIELD,
                sceneAdmission: ActionDeclaration::SCENE_ARGUMENT_FREE,
                sceneCapability: TrainingAction::CAPABILITY,
                sceneAdmissionOrder: 8,
            ),
            new ActionDefinition(
                family: 'consume',
                label: 'Consume',
                owner: ConsumeAction::class,
                rows: static fn (): array => ConsumeAction::actions(),
                scopes: ['npc'],
                requestFlag: ConsumeAction::CAPABILITY,
                candidates: ['listener_inventory'],
                resolution: 'consume',
                receipt: [ActionReceiptShapes::class, 'consume'],
                receiptField: ConsumeAction::RESULT_FIELD,
            ),
            new ActionDefinition(
                family: 'give_gold_to',
                label: 'Give gold',
                owner: GiveGoldToAction::class,
                rows: static fn (): array => GiveGoldToAction::actions(),
                scopes: ['npc'],
                requestFlag: GiveGoldToAction::CAPABILITY,
                candidates: [GiveGoldToAction::RECIPIENTS],
                resolution: 'give_gold_to',
                receipt: [ActionReceiptShapes::class, 'giveGold'],
                receiptField: GiveGoldToAction::RESULT_FIELD,
                confirmation: ActionDefinition::CONFIRM_MESSAGE_BOX,
            ),
            new ActionDefinition(
                family: 'give_item_to',
                label: 'Give item',
                owner: GiveItemToAction::class,
                rows: static fn (): array => GiveItemToAction::actions(),
                scopes: ['npc'],
                requestFlag: GiveItemToAction::CAPABILITY,
                candidates: [GiveItemToAction::RECIPIENTS, GiveItemToAction::STACKS],
                resolution: 'give_item_to',
                receipt: [ActionReceiptShapes::class, 'giveItem'],
                receiptField: GiveItemToAction::RESULT_FIELD,
            ),
            new ActionDefinition(
                family: 'follow_actor',
                label: 'Follow actor',
                owner: FollowActorAction::class,
                rows: static fn (): array => FollowActorAction::actions(),
                scopes: ['npc'],
                requestFlag: FollowActorAction::CAPABILITY,
                candidates: [FollowActorAction::TARGETS],
                resolution: 'follow_actor',
                receipt: [ActionReceiptShapes::class, 'followActor'],
                receiptField: FollowActorAction::RESULT_FIELD,
                cooldown: ['seconds' => FollowActorAction::COOLDOWN_SECONDS, 'ledger' => 'companion order hold'],
                sceneAdmission: ActionDeclaration::SCENE_TYPED_TARGET,
                sceneCapability: FollowActorAction::CAPABILITY,
                sceneAdmissionOrder: 1,
            ),
            ...ScheduleAction::definitions(),
            new ActionDefinition(
                family: NpcTaskAction::CREATE,
                label: 'Create task',
                owner: NpcTaskAction::class,
                rows: static fn (): array => NpcTaskAction::actions(true, false),
                scopes: ['npc'],
                // One flag for both task actions. It binds here; resolve_task reuses this origin.
                requestFlag: NpcTaskAction::CAPABILITY,
                binding: ActionDefinition::BINDING_LINE,
                resolution: 'npc_task',
                receipt: [NpcTaskAction::class, 'coversReceipt'],
                receiptField: NpcTaskAction::CREATE,
                capability: NpcTaskAction::CAPABILITY,
            ),
            new ActionDefinition(
                family: NpcTaskAction::RESOLVE,
                label: 'Resolve task',
                owner: NpcTaskAction::class,
                rows: static fn (): array => NpcTaskAction::actions(false, true),
                scopes: ['npc'],
                resolution: 'npc_task',
                receipt: [NpcTaskAction::class, 'coversReceipt'],
                receiptField: NpcTaskAction::RESOLVE,
            ),
            new ActionDefinition(
                family: 'add_bounty',
                label: 'Add bounty',
                owner: AddBountyAction::class,
                rows: static fn (): array => AddBountyAction::actions(),
                scopes: ['npc'],
                requestFlag: AddBountyAction::CAPABILITY,
                binding: $lineOrFollowUp,
                resolution: 'add_bounty',
                receipt: [ActionReceiptShapes::class, 'addBounty'],
                receiptField: AddBountyAction::RESULT_FIELD,
            ),
            new ActionDefinition(
                family: 'pay_bounty',
                label: 'Pay bounty',
                owner: PayBountyAction::class,
                rows: static fn (): array => PayBountyAction::actions(),
                scopes: ['npc'],
                requestFlag: PayBountyAction::CAPABILITY,
                binding: $lineOrFollowUp,
                resolution: 'bounty',
                receipt: [ActionReceiptShapes::class, 'payBounty'],
                receiptField: PayBountyAction::RESULT_FIELD,
            ),
            new ActionDefinition(
                family: 'arrest_player',
                label: 'Arrest player',
                owner: ArrestPlayerAction::class,
                rows: static fn (): array => ArrestPlayerAction::actions(),
                scopes: ['npc'],
                requestFlag: ArrestPlayerAction::CAPABILITY,
                binding: $lineOrFollowUp,
                resolution: 'arrest',
                receipt: [ActionReceiptShapes::class, 'arrest'],
                receiptField: ArrestPlayerAction::RESULT_FIELD,
                confirmation: ActionDefinition::CONFIRM_PRISMA_ARREST,
            ),
            new ActionDefinition(
                family: 'rent_room',
                label: 'Rent room',
                owner: RentRoomAction::class,
                rows: static fn (): array => RentRoomAction::actions(),
                scopes: RentRoomAction::SCOPES,
                requestFlag: RentRoomAction::CAPABILITY,
                optIn: true,
                receipt: [ActionReceiptShapes::class, 'rentRoom'],
                receiptField: RentRoomAction::RESULT_FIELD,
                confirmation: ActionDefinition::CONFIRM_PRISMA_PAYMENT,
                metadata: [...$text, RentRoomAction::COST_FIELD],
                sceneAdmission: ActionDeclaration::SCENE_CONFIRMATION,
                sceneCapability: RentRoomAction::CAPABILITY,
                sceneAdmissionOrder: 1,
            ),
            new ActionDefinition(
                family: 'hire_carriage',
                label: 'Hire carriage',
                owner: HireCarriageAction::class,
                rows: static fn (): array => HireCarriageAction::actions(),
                scopes: HireCarriageAction::SCOPES,
                requestFlag: HireCarriageAction::CAPABILITY,
                candidates: [HireCarriageAction::DESTINATIONS_FIELD],
                optIn: true,
                receipt: [ActionReceiptShapes::class, 'paidRide'],
                receiptField: HireCarriageAction::RESULT_FIELD,
                confirmation: ActionDefinition::CONFIRM_PRISMA_PAYMENT,
                metadata: [...$text, HireCarriageAction::COST_FIELD, HireCarriageAction::ROSTER_FIELD],
            ),
            new ActionDefinition(
                family: 'hire_ferry',
                label: 'Hire ferry',
                owner: HireFerryAction::class,
                rows: static fn (): array => HireFerryAction::actions(),
                scopes: HireFerryAction::SCOPES,
                requestFlag: HireFerryAction::CAPABILITY,
                candidates: [HireFerryAction::DESTINATIONS_FIELD],
                optIn: true,
                receipt: [ActionReceiptShapes::class, 'paidRide'],
                receiptField: HireFerryAction::RESULT_FIELD,
                confirmation: ActionDefinition::CONFIRM_PRISMA_PAYMENT,
                metadata: [...$text, HireFerryAction::COST_FIELD, HireFerryAction::ROSTER_FIELD],
            ),
            new ActionDefinition(
                family: 'make_follower',
                label: 'Make follower',
                owner: MakeFollowerAction::class,
                rows: static fn (): array => MakeFollowerAction::actions(),
                scopes: MakeFollowerAction::SCOPES,
                requestFlag: MakeFollowerAction::CAPABILITY,
                optIn: true,
                // The blank-argument check of a conversation end.
                resolution: 'conversation',
                receipt: [ActionReceiptShapes::class, 'makeFollower'],
                receiptField: MakeFollowerAction::RESULT_FIELD,
            ),
            new ActionDefinition(
                family: ReturnBackHomeAction::ACTION,
                label: 'Return home',
                owner: ReturnBackHomeAction::class,
                rows: static fn (): array => ReturnBackHomeAction::actions(),
                scopes: ReturnBackHomeAction::SCOPES,
                requestFlag: ReturnBackHomeAction::ACTION,
                optIn: true,
                resolution: 'conversation',
                cooldown: ['seconds' => ReturnBackHomeAction::DONOR_COOLDOWN_SECONDS, 'ledger' => 'Background Life history'],
            ),
            new ActionDefinition(
                family: CastKnownSpellAction::ACTION,
                label: 'Cast spell',
                owner: CastKnownSpellAction::class,
                rows: static fn (): array => CastKnownSpellAction::actions(),
                scopes: ['npc'],
                requestFlag: CastKnownSpellAction::CAPABILITY,
                candidates: [CastKnownSpellAction::FIELD, CastKnownSpellAction::EXECUTOR],
                resolution: CastKnownSpellAction::ACTION,
                receipt: [ActionReceiptShapes::class, 'castKnownSpell'],
                receiptField: CastKnownSpellAction::RESULT_FIELD,
                metadata: $text,
            ),
            // Closed choices frozen per line (ActionChoices). Each binds by hand, because its candidate list is frozen
            // with the flag, and request.php adds the row with the labels it still accepts (optIn).
            new ActionDefinition(
                family: TravelToAction::ACTION,
                label: 'Travel to',
                owner: TravelToAction::class,
                rows: static fn (): array => TravelToAction::actions(),
                scopes: TravelToAction::SCOPES,
                requestFlag: TravelToAction::CAPABILITY,
                candidates: [TravelToAction::DESTINATIONS],
                optIn: true,
                resolution: ActionChoices::KEY,
                cooldown: ['seconds' => ReturnBackHomeAction::DONOR_COOLDOWN_SECONDS, 'ledger' => 'Background Life history'],
                capability: TravelToAction::CAPABILITY,
            ),
            new ActionDefinition(
                family: MoveToAction::ACTION,
                label: 'Move to',
                owner: MoveToAction::class,
                rows: static fn (): array => MoveToAction::actions(),
                scopes: ['npc'],
                requestFlag: MoveToAction::CAPABILITY,
                candidates: [MoveToAction::TARGETS],
                optIn: true,
                resolution: ActionChoices::KEY,
                receipt: [MoveToAction::class, 'coversReceipt'],
                receiptField: MoveToAction::RESULT_FIELD,
                capability: MoveToAction::CAPABILITY,
            ),
            new ActionDefinition(
                family: SetPaceAction::ACTION,
                label: 'Set pace',
                owner: SetPaceAction::class,
                rows: static fn (): array => SetPaceAction::actions(),
                scopes: ['npc'],
                requestFlag: SetPaceAction::CAPABILITY,
                candidates: [SetPaceAction::OPTIONS],
                optIn: true,
                resolution: ActionChoices::KEY,
                receipt: [SetPaceAction::class, 'coversReceipt'],
                receiptField: SetPaceAction::RESULT_FIELD,
                capability: SetPaceAction::CAPABILITY,
            ),
            new ActionDefinition(
                family: PickUpItemAction::ACTION,
                label: 'Pick up item',
                owner: PickUpItemAction::class,
                rows: static fn (): array => PickUpItemAction::actions(),
                scopes: ['npc'],
                requestFlag: PickUpItemAction::CAPABILITY,
                candidates: [PickUpItemAction::TARGETS],
                optIn: true,
                resolution: ActionChoices::KEY,
                receipt: [PickUpItemAction::class, 'coversReceipt'],
                receiptField: PickUpItemAction::RESULT_FIELD,
                capability: PickUpItemAction::CAPABILITY,
            ),
            new ActionDefinition(
                family: GoThroughAction::ACTION,
                label: 'Go through',
                owner: GoThroughAction::class,
                rows: static fn (): array => GoThroughAction::actions(),
                scopes: ['npc'],
                requestFlag: GoThroughAction::CAPABILITY,
                candidates: [GoThroughAction::TARGETS],
                optIn: true,
                resolution: ActionChoices::KEY,
                receipt: [GoThroughAction::class, 'coversReceipt'],
                receiptField: GoThroughAction::RESULT_FIELD,
                capability: GoThroughAction::CAPABILITY,
            ),
            // Attack, brawl and surrender: off by default behind their own metadata switch, bound by hand on one line
            // (CombatAction::offer), and appended by request.php with the target names it still accepts (optIn).
            new ActionDefinition(
                family: CombatAction::ATTACK,
                label: 'Attack',
                owner: CombatAction::class,
                rows: static fn (): array => CombatAction::rowsFor(CombatAction::ATTACK),
                scopes: ['npc'],
                requestFlag: CombatAction::ATTACK,
                candidates: [CombatAction::TARGETS],
                optIn: true,
                resolution: CombatAction::RESOLUTION_TARGET,
                receipt: [CombatAction::class, 'coversReceipt'],
                receiptField: CombatAction::ATTACK,
                confirmation: ActionDefinition::CONFIRM_PRISMA_ACTION,
                metadata: $text,
                capability: CombatAction::HEALTH_CAPABILITY,
            ),
            new ActionDefinition(
                family: CombatAction::BRAWL,
                label: 'Brawl',
                owner: CombatAction::class,
                rows: static fn (): array => CombatAction::rowsFor(CombatAction::BRAWL),
                scopes: ['npc'],
                requestFlag: CombatAction::BRAWL,
                optIn: true,
                resolution: CombatAction::RESOLUTION_PLAYER,
                receipt: [CombatAction::class, 'coversReceipt'],
                receiptField: CombatAction::BRAWL,
                confirmation: ActionDefinition::CONFIRM_PRISMA_ACTION,
                metadata: $text,
            ),
            new ActionDefinition(
                family: CombatAction::SURRENDER,
                label: 'Surrender',
                owner: CombatAction::class,
                rows: static fn (): array => CombatAction::rowsFor(CombatAction::SURRENDER),
                scopes: ['npc'],
                requestFlag: CombatAction::SURRENDER,
                optIn: true,
                resolution: CombatAction::RESOLUTION_PLAYER,
                receipt: [CombatAction::class, 'coversReceipt'],
                receiptField: CombatAction::SURRENDER,
                confirmation: ActionDefinition::CONFIRM_PRISMA_ACTION,
                metadata: $text,
            ),
            // Vampire feed: a vampire NPC drinks from one frozen helpless victim. Bound by hand on one line
            // (VampireFeedAction::offer) and appended by request.php with the victims it still accepts (optIn).
            new ActionDefinition(
                family: VampireFeedAction::ACTION,
                label: 'Vampire feed',
                owner: VampireFeedAction::class,
                rows: static fn (): array => VampireFeedAction::actions(),
                scopes: ['npc'],
                requestFlag: VampireFeedAction::CAPABILITY,
                candidates: [VampireFeedAction::TARGETS],
                optIn: true,
                resolution: VampireFeedAction::RESOLUTION,
                receipt: [VampireFeedAction::class, 'coversReceipt'],
                receiptField: VampireFeedAction::ACTION,
                metadata: $text,
                capability: VampireFeedAction::CAPABILITY,
            ),
            // Typed narrator actions: scope narrator only, offered on a private narrator reply by its own generate field
            // (NarratorActions), never by a dialogue line, so no row is ever listed on an NPC or Director turn.
            ...array_map(static fn (string $action): ActionDefinition => new ActionDefinition(
                family: $action,
                label: match ($action) {
                    NarratorActions::SPAWN_ITEM => 'Grant item',
                    NarratorActions::GIVE_GOLD => 'Grant gold',
                    NarratorActions::TELEPORT_NPC => 'Teleport NPC',
                    NarratorActions::SPAWN_NPC => 'Spawn NPC',
                    default => 'Teleport player',
                },
                owner: NarratorActions::class,
                rows: static fn (): array => NarratorActions::rowsFor($action),
                scopes: NarratorActions::SCOPES,
                requestFlag: NarratorActions::CAPABILITY,
                receipt: [NarratorActions::class, 'coversReceipt'],
                receiptField: $action,
                confirmation: ActionDefinition::CONFIRM_PRISMA_NARRATOR,
                metadata: [...$text, ...array_keys(NarratorActions::CAP_FIELDS[$action])],
                // The two NPC actions have their own health key, so a plugin lists them only to a server that reads them.
                capability: in_array($action, NarratorActions::NPC_ACTIONS, true) ? NarratorActions::NPC_CAPABILITY : NarratorActions::CAPABILITY,
            ), NarratorActions::ACTIONS),
            // Wired by hand in the dialogue route. They have no registry row, but the catalog and receipts read them.
            new ActionDefinition(
                family: 'take_held_item',
                label: 'Take held item',
                owner: TakeHeldItemAction::class,
                rows: null,
                scopes: ['npc'],
                requestFlag: TakeHeldItemAction::CAPABILITY,
                candidates: [TakeHeldItemAction::FIELD],
                receipt: [TakeHeldItemAction::class, 'coversReceipt'],
                receiptField: TakeHeldItemAction::RESULT_FIELD,
                registered: false,
                name: TakeHeldItemAction::ACTION,
            ),
        ];
    }
}
