<?php

/**
 * The built-in actions, in the order a dialogue prompt lists them.
 *
 * Companion orders, sales, inspection and the book controls keep the text their own classes
 * already show the model. This registry is the one list those classes, the prompt and the catalog share.
 * Donor mode groups live in ActionGroups. donorActionGroups() is the same table.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class ActionRegistry
{
    /** @var list<ActionDeclaration>|null */
    private static ?array $declarations = null;

    /** @var array<string, ActionDeclaration>|null */
    private static ?array $byName = null;

    /**
     * Returns every built-in action in prompt order, including Sit and Sleep.
     *
     * @return list<ActionDeclaration>
     */
    public static function declarations(): array
    {
        if (self::$declarations === null) {
            self::$declarations = self::compile();
            self::$byName = [];
            foreach (self::$declarations as $declaration) {
                self::$byName[$declaration->name] = $declaration;
            }
        }

        return self::$declarations;
    }

    /**
     * Returns the built-in action of this name, or null when the name is not one of them.
     */
    public static function find(string $name): ?ActionDeclaration
    {
        self::declarations();

        return self::$byName[$name] ?? null;
    }

    /**
     * Returns the nine donor groups, including modes this server has no leaf for.
     *
     * The resolver reads the same rows. A mode is offered only after its leaf has been checked
     * for the line. A missing leaf stays in this list and is not turned into an action.
     *
     * @return list<array{code: string, selector: string, modes: array<string, string|null>}>
     */
    public static function donorActionGroups(): array
    {
        return ActionGroups::definitions();
    }

    /**
     * True for the book controls, which the first call of two-step mode still writes by name.
     */
    public static function isDirect(string $name): bool
    {
        return self::find($name)?->direct === true;
    }

    /**
     * Returns the built-in rows a dialogue turn offers for these gates.
     *
     * The gates are the same ones the dialogue route already decided: whether the line offers any
     * actions, and which game capabilities apply. An empty list is what a turn with no actions shows.
     *
     * @param list<array<string, mixed>>|null $bookRows Book controls from the turn's ActionsManager. Null uses the built-in ones.
     * @param list<string> $withheldOrders Held companion orders left off this turn. Follow and Wait are separate.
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
        bool $sleep = false,
        bool $castKnownSpell = false,
        bool $removeGear = false
    ): array {
        return self::rows($offersActions, [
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
            'cast_known_spell' => $castKnownSpell,
        ], $bookRows, $withheldOrders);
    }

    /**
     * Returns the built-in rows a dialogue turn offers for this offer map.
     *
     * $gates is keyed by each definition's gate key (its family unless it names another), plus "seat" and
     * "sleep" for the companion orders that need them. A missing key is false. Opt-in families stay off here:
     * TurnActionSet appends them after these rows when their own gate is true. read_book needs no gate; the
     * paused-reading controls are left off here and added by the dialogue route only while a reading is paused.
     *
     * @param array<string, bool> $gates
     * @param list<array<string, mixed>>|null $bookRows Book controls from the turn's ActionsManager. Null uses the built-in ones.
     * @param list<string> $withheldOrders Held companion orders left off this turn. Follow and Wait are separate.
     * @return list<array<string, mixed>>
     */
    public static function rows(bool $offersActions, array $gates, ?array $bookRows = null, array $withheldOrders = []): array
    {
        if (!$offersActions) {
            return [];
        }
        $rows = [];
        if ($bookRows === null) {
            foreach (self::declarations() as $declaration) {
                if ($declaration->family === 'books' && !in_array($declaration->name, ActionsManager::PAUSED_READING_CONTROLS, true)) {
                    $rows[] = $declaration->promptRow;
                }
            }
        } else {
            $rows = $bookRows;
        }
        foreach (self::declarations() as $declaration) {
            if ($declaration->family === 'books' || !in_array('npc', $declaration->scopes, true)) {
                continue;
            }
            $definition = ActionDefinitions::forAction($declaration->name);
            if ($definition === null || $definition->optIn) {
                // Registered for the catalog. A later request gate turns the offer on.
                continue;
            }
            $gate = $definition->gateKey();
            $include = $gate !== null && ($gates[$gate] ?? false) === true
                && (!$declaration->requiresSeat || ($gates['seat'] ?? false) === true)
                && (!$declaration->requiresSleep || ($gates['sleep'] ?? false) === true)
                && !in_array($declaration->name, $withheldOrders, true);
            if ($include) {
                $rows[] = $declaration->promptRow;
            }
        }

        return $rows;
    }

    /**
     * Returns the companion orders Director may resolve, Sit only when the game can carry it out.
     * Go To Sleep is included only when this instruction negotiated it. A name in $withheldOrders
     * is left out. Follow and Wait are withheld apart from each other.
     *
     * @param list<string> $withheldOrders
     * @return list<array<string, mixed>>
     */
    public static function directorRows(bool $seats, array $withheldOrders = [], bool $sleep = false): array
    {
        $rows = [];
        foreach (self::declarations() as $declaration) {
            if (!in_array('director', $declaration->scopes, true)) {
                continue;
            }
            if ($declaration->requiresSeat && !$seats) {
                continue;
            }
            // An instruction that did not negotiate sleep keeps the older Director list.
            if ($declaration->requiresSleep && !$sleep) {
                continue;
            }
            // Each held order is omitted on its own. Release and Sit stay unless named here.
            if (in_array($declaration->name, $withheldOrders, true)) {
                continue;
            }
            $rows[] = $declaration->promptRow;
        }

        return $rows;
    }

    /**
     * Builds the declarations from ActionDefinitions. The owner classes still own each action's words.
     *
     * @return list<ActionDeclaration>
     */
    private static function compile(): array
    {
        $declarations = [];
        foreach (ActionDefinitions::registered() as $definition) {
            $owner = (new \ReflectionClass($definition->owner))->getShortName();
            $rowsMethod = $definition->family === 'books' ? 'definitions' : 'actions';
            foreach ($definition->promptRows() as $row) {
                $name = is_string($row['name'] ?? null) ? $row['name'] : '';
                $requires = $definition->rowRequires[$name] ?? null;
                $declarations[] = self::declaration(
                    $row,
                    $definition->family,
                    $definition->label,
                    $definition->family === 'books' ? 'ActionsManager::actionsFor()' : "{$owner}::{$rowsMethod}()",
                    'managers/ActionsManager/' . $owner . '.php',
                    direct: $definition->direct,
                    serverOwned: true,
                    resolution: $definition->resolution,
                    requiresSeat: $requires === 'seat',
                    scopes: $definition->scopes,
                    requiresSleep: $requires === 'sleep',
                    sceneAdmission: $definition->sceneAdmission,
                    sceneCapability: $definition->sceneCapability,
                    sceneAdmissionOrder: $definition->sceneAdmissionOrder,
                );
            }
        }

        return $declarations;
    }

    /**
     * Wraps one prompt row. The row itself is left as the owning class wrote it.
     *
     * @param array<string, mixed> $row
     * @param list<string> $scopes
     */
    private static function declaration(
        array $row,
        string $family,
        string $familyLabel,
        string $owner,
        string $file,
        bool $direct,
        bool $serverOwned,
        string $resolution,
        bool $requiresSeat,
        array $scopes,
        bool $requiresSleep = false,
        string $sceneAdmission = ActionDeclaration::SCENE_NONE,
        string $sceneCapability = '',
        int $sceneAdmissionOrder = 0,
    ): ActionDeclaration {
        return new ActionDeclaration(
            is_string($row['name'] ?? null) ? $row['name'] : '',
            $family,
            $familyLabel,
            $owner,
            $file,
            $row,
            $direct,
            $serverOwned,
            $resolution,
            $requiresSeat,
            $scopes,
            $requiresSleep,
            $sceneAdmission,
            $sceneCapability,
            $sceneAdmissionOrder,
        );
    }
}
