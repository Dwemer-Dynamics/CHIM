<?php

/**
 * The actions one dialogue turn actually offers, fixed before plugin filters can rewrite them.
 *
 * Built-in rows come from the turn's gates. A plugin action is added only when its own provider
 * offers a description for this turn. Reply filters may clear a chosen action. They cannot grant a
 * different one, or change the arguments the server already checked.
 * An opted-in action also admits the owner and policy revision that produced the row. That binding
 * stays beside the list: the rows themselves stay the ones the model and the client already see.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class TurnActionSet
{
    /** @var list<array{name: string, description: ?string, arguments: ?array<string, string>, owner: ?string, revision: ?int, action_args: array<string, string>}> */
    private static array $records = [];

    /**
     * Owner and policy revision for opted-in rows actually placed on the last authoritative list.
     *
     * Cleared at the start of the next offer so one request cannot reuse another's admission.
     * The dialogue request copies this during authoritative() and keeps that copy with the turn.
     *
     * @var array<string, array{owner: string, revision: int}>
     */
    private static array $admitted = [];

    /** True only between beginOffers() and authoritative(), so a hook test does not leave an offer behind. */
    private static bool $accepting = false;

    /**
     * Forgets the previous turn's plugin offers so this turn starts from the built-in rows alone.
     */
    public static function beginOffers(): void
    {
        self::$records = [];
        self::$admitted = [];
        self::$accepting = true;
    }

    /**
     * Returns the built-in rows for a dialogue turn's gates.
     *
     * @param list<array<string, mixed>>|null $bookRows Book controls from the turn's ActionsManager. Null uses the built-in ones.
     * @param list<string> $withheldOrders Held companion orders left off this turn. Follow and Wait are separate.
     * @param bool $rentRoom Whether this direct line may offer rent_room. The registry leaves that family off;
     *     this gate adds the row only then. False leaves every other row as the registry returned it.
     * @param bool $hireCarriage Whether this direct line may offer hire_carriage. The registry leaves that
     *     family off; this gate adds the row only then. The destination list is applied by the dialogue route.
     * @param bool $hireFerry Whether this direct line may offer hire_ferry.
     * @param bool $makeFollower Whether this direct line may offer make_follower. The registry leaves
     *     that family off; this gate adds the row only then. False leaves every other row as it was.
     * @return list<array<string, mixed>>
     */
    public static function builtinRows(
        bool $offersActions,
        bool $orders,
        bool $seats,
        bool $trade,
        bool $inspect,
        ?array $bookRows = null,
        bool $inspectSurroundings = false,
        bool $checkInventory = false,
        bool $endConversation = false,
        bool $sheatheWeapon = false,
        bool $comeCloser = false,
        bool $equipGear = false,
        bool $toast = false,
        array $withheldOrders = [],
        bool $forgiveCrime = false,
        bool $openInventory = false,
        bool $acceptGift = false,
        bool $addBounty = false,
        bool $payBounty = false,
        bool $training = false,
        bool $arrestPlayer = false,
        bool $consume = false,
        bool $giveGoldTo = false,
        bool $giveItemTo = false,
        bool $useSoulGaze = false,
        bool $followActor = false,
        bool $takeGoldFromPlayer = false,
        bool $rentRoom = false,
        bool $hireCarriage = false,
        bool $hireFerry = false,
        bool $makeFollower = false,
        bool $returnBackHome = false,
        bool $sleep = false,
        bool $castKnownSpell = false,
        bool $removeGear = false
    ): array {
        return self::offeredRows($offersActions, [
            'companion_orders' => $orders,
            'seat' => $seats,
            'sleep' => $sleep,
            'trading' => $trade,
            'inspect' => $inspect,
            'inspect_surroundings' => $inspectSurroundings,
            'check_inventory' => $checkInventory,
            'end_conversation' => $endConversation,
            'sheathe_weapon' => $sheatheWeapon,
            'come_closer' => $comeCloser,
            'equip_gear' => $equipGear,
            'remove_gear' => $removeGear,
            'toast' => $toast,
            'forgive_crime' => $forgiveCrime,
            'open_inventory' => $openInventory,
            'accept_gift' => $acceptGift,
            'add_bounty' => $addBounty,
            'pay_bounty' => $payBounty,
            'training' => $training,
            'arrest_player' => $arrestPlayer,
            'consume' => $consume,
            'give_gold_to' => $giveGoldTo,
            'give_item_to' => $giveItemTo,
            'use_soulgaze' => $useSoulGaze,
            'follow_actor' => $followActor,
            'take_gold_from_player' => $takeGoldFromPlayer,
            'rent_room' => $rentRoom,
            'hire_carriage' => $hireCarriage,
            'hire_ferry' => $hireFerry,
            'make_follower' => $makeFollower,
            'return_back_home' => $returnBackHome,
            'cast_known_spell' => $castKnownSpell,
        ], $bookRows, $withheldOrders);
    }

    /**
     * Returns the built-in rows for a dialogue turn's offer map.
     *
     * $gates is keyed by each ActionDefinitions gate key, plus "seat" and "sleep". A missing key is false.
     * The registry rows come first. Each opt-in family whose own gate is true is then appended, in table order.
     * Every gate is one the dialogue route already bound to this exact line; no gate is granted here.
     *
     * @param array<string, bool> $gates
     * @param list<array<string, mixed>>|null $bookRows Book controls from the turn's ActionsManager. Null uses the built-in ones.
     * @param list<string> $withheldOrders Held companion orders left off this turn.
     * @return list<array<string, mixed>>
     */
    public static function offeredRows(bool $offersActions, array $gates, ?array $bookRows = null, array $withheldOrders = []): array
    {
        $rows = ActionRegistry::rows($offersActions, $gates, $bookRows, $withheldOrders);
        // Rentals, rides, party join and return home stay off until their own gate. Each true gate appends
        // that family's rows. Follow and the other registry rows stay as rows() returned them.
        if (!$offersActions) {
            return $rows;
        }
        foreach (ActionDefinitions::registered() as $definition) {
            $gate = $definition->gateKey();
            if (!$definition->optIn || $gate === null || ($gates[$gate] ?? false) !== true) {
                continue;
            }
            foreach ($definition->promptRows() as $row) {
                $name = $row['name'] ?? null;
                if (!is_string($name) || $name === '' || in_array($name, array_column($rows, 'name'), true)) {
                    continue;
                }
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Returns the companion orders Director may choose from.
     *
     * Go To Sleep is included only when $sleep says this instruction negotiated it.
     *
     * @param list<string> $withheldOrders Held orders left out. Follow and Wait are named apart.
     * @return list<array<string, mixed>>
     */
    public static function directorRows(bool $seats, array $withheldOrders = [], bool $sleep = false): array
    {
        return ActionRegistry::directorRows($seats, $withheldOrders, $sleep);
    }

    /**
     * Notes what a plugin provider decided while the context filters ran.
     *
     * A null description means the action was considered and is not offered. $arguments is the target and
     * item text the second call may fill; null keeps a legacy action, which has no declared map.
     * $owner and $revision are the opted-in policy that admitted this row. Both stay null for a built-in,
     * a legacy provider, and a versioned action that did not opt in. They are not written onto the row.
     * $typedArguments are the lines of the typed arguments the model writes in action_args, as name => line.
     * The note is kept only after beginOffers(), until authoritative() closes the turn.
     *
     * @param array<string, string>|null $arguments
     * @param array<string, string> $typedArguments
     */
    public static function recordPlugin(
        string $name,
        ?string $description,
        ?array $arguments = null,
        ?string $owner = null,
        ?int $revision = null,
        array $typedArguments = [],
    ): void {
        if (!self::$accepting) {
            return;
        }
        self::$records[] = [
            'name' => $name,
            'description' => $description,
            'arguments' => $arguments,
            'owner' => $owner,
            'revision' => $revision,
            'action_args' => $typedArguments,
        ];
    }

    /**
     * Keeps the built-in rows and appends only the plugin actions their providers offered.
     *
     * A context filter cannot remove a built-in row, rewrite its text, or insert an action no provider offered.
     *
     * @param list<mixed> $builtins The action rows captured before dialogue.context.sections ran.
     * @return list<array<string, mixed>>
     */
    public static function authoritative(array $builtins): array
    {
        self::$accepting = false;
        self::$admitted = [];
        $rows = [];
        $names = [];
        foreach ($builtins as $row) {
            if (!is_array($row) || !is_string($row['name'] ?? null) || $row['name'] === '' || isset($names[$row['name']])) {
                continue;
            }
            $names[$row['name']] = true;
            $rows[] = $row;
        }
        foreach (self::$records as $record) {
            $description = $record['description'];
            if (!is_string($description) || $description === '' || isset($names[$record['name']])) {
                continue;
            }
            $names[$record['name']] = true;
            $row = ['name' => $record['name'], 'description' => $description];
            $arguments = [];
            foreach ($record['arguments'] ?? [] as $argument => $instruction) {
                if (is_string($argument) && is_string($instruction) && $argument !== '' && $instruction !== '') {
                    $arguments[$argument] = $instruction;
                }
            }
            if ($record['arguments'] !== null) {
                $row['arguments'] = $arguments;
            }
            if ($record['action_args'] !== []) {
                $row['action_args'] = $record['action_args'];
            }
            $rows[] = $row;
            $owner = $record['owner'];
            $revision = $record['revision'];
            if (is_string($owner) && $owner !== '' && is_int($revision)) {
                self::$admitted[$record['name']] = ['owner' => $owner, 'revision' => $revision];
            }
        }

        return $rows;
    }

    /**
     * Returns the opted-in admissions for rows still on $offered, keyed by wire name.
     *
     * The caller keeps this copy with the turn. A later offer replaces the static map and does not
     * change the copy. Names that were not admitted, including built-ins and older providers, are absent.
     *
     * @param list<array<string, mixed>> $offered
     * @return array<string, array{owner: string, revision: int}>
     */
    public static function admittedFor(array $offered): array
    {
        $kept = [];
        foreach ($offered as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = $row['name'] ?? null;
            if (!is_string($name) || $name === '' || isset($kept[$name]) || !isset(self::$admitted[$name])) {
                continue;
            }
            $kept[$name] = self::$admitted[$name];
        }

        return $kept;
    }

    /**
     * Keeps only the offered action the model chose and the arguments it chose with it.
     *
     * @param list<array<string, mixed>> $offered
     * @param array<string, mixed> $model
     * @param array<string, mixed> $reply
     * @return array<string, mixed>
     */
    public static function reconcileReply(array $offered, array $model, array $reply): array
    {
        $name = $model['action'] ?? null;
        if (!is_string($name) || $name === '' || ($reply['action'] ?? null) !== $name ||
            !in_array($name, array_column($offered, 'name'), true)) {
            $reply['action'] = '';
            return $reply;
        }

        $fields = ActionRegistry::find($name)?->replyFields() ?? ['mode', 'action_target', 'action_item', 'amount', 'action_args'];
        foreach ($fields as $field) {
            if (($model[$field] ?? null) !== ($reply[$field] ?? null)) {
                $reply['action'] = '';
                break;
            }
        }

        return $reply;
    }
}
