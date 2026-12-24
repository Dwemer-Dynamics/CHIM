<?php

/**
 * The actions one admitted Director-scene actor may be given, taken from the existing action list.
 *
 * The game freezes the offer with the same integer flags a direct line uses.
 * Which built-ins may appear is read from each owner's scene admission on
 * ActionDeclaration, through ActionRegistry and TurnActionSet. Argument-free
 * actions, typed targets and the sealed room confirmation keep that order.
 * Companion orders already offered to Director can be named. Go To Sleep is
 * named only when this actor also sends integer sleep_orders and action_receipts
 * with companion orders, and the effective sleep policy still allows it.
 * follow_actor and inspect are named only when that actor's own offer is the
 * integer 1 and the request includes grounded targets that the existing target
 * checks keep. rent_room is named only when that actor's own offer is the
 * integer 1 and RentRoomAction::freezeFee() kept a fee. A plugin action
 * stays out: its declaration runs on the server and is not a game command. A
 * sale stays on the single-actor dialogue line.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\PluginManager\Api\ActionContract;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class DirectorSceneCatalog
{

    /**
     * Returns the action ids this actor's flags allow, in prompt order.
     *
     * $withheldOrders and $waitPolicy are the companion-order reads the dialogue
     * route already uses. A flag this scene does not carry is refused.
     * follow_actor and inspect are accepted here and added later only when
     * their targets were kept. rent_room is accepted here and added by freeze()
     * only with a sealed fee. Go To Sleep is listed only when $sleepPolicy is
     * enabled and this actor sent companion orders with both sleep integers.
     * A server-only action is never offered.
     *
     * @param array<string, mixed> $offers
     * @param list<string> $withheldOrders
     * @param array{enabled: bool, summary: string, description: string}|null $waitPolicy
     * @param array{enabled: bool, summary: string, description: string}|null $sleepPolicy
     * @return list<string>
     */
    public static function namesFromOffers(
        array $offers,
        array $withheldOrders = [],
        ?array $waitPolicy = null,
        ?array $sleepPolicy = null,
    ): array {
        foreach ($offers as $flag => $value) {
            if (!is_string($flag) || $value !== 1) {
                throw new InvalidArgumentException('Each Director scene offer must be the integer 1.');
            }
        }
        $orders = ($offers[CompanionOrders::CAPABILITY] ?? null) === 1;
        $seats = ($offers[CompanionOrders::SEAT_CAPABILITY] ?? null) === 1;
        $sleepOffer = CompanionOrders::sceneSleepOffer($offers);
        if ($seats && !$orders) {
            throw new InvalidArgumentException('Seat orders require companion orders for that actor.');
        }
        if ($sleepOffer === null) {
            throw new InvalidArgumentException('Sleep orders require companion orders and action receipts for that actor.');
        }
        $argumentFree = self::flagsFor(ActionDeclaration::SCENE_ARGUMENT_FREE);
        $targeted = self::flagsFor(ActionDeclaration::SCENE_TYPED_TARGET);
        $confirmed = self::flagsFor(ActionDeclaration::SCENE_CONFIRMATION);
        foreach (array_keys($offers) as $flag) {
            if ($flag === CompanionOrders::CAPABILITY || $flag === CompanionOrders::SEAT_CAPABILITY) {
                continue;
            }
            if ($sleepOffer && ($flag === CompanionOrders::SLEEP_CAPABILITY || $flag === ActionReceipt::CAPABILITY)) {
                continue;
            }
            if (!isset($argumentFree[$flag]) && !isset($targeted[$flag]) && !isset($confirmed[$flag])) {
                throw new InvalidArgumentException('That action cannot be offered on a Director scene.');
            }
        }

        $names = [];
        $admitSleep = $sleepOffer && is_array($sleepPolicy) && ($sleepPolicy['enabled'] ?? null) === true;
        if ($orders) {
            $rows = CompanionOrders::rowsForOffer(
                TurnActionSet::directorRows($seats, $withheldOrders, $admitSleep),
                $waitPolicy
            );
            if ($admitSleep) {
                $rows = CompanionOrders::sleepRowsForOffer($rows, $sleepPolicy);
            }
            foreach ($rows as $row) {
                $name = $row['name'] ?? null;
                if (is_string($name) && $name !== '' && self::argumentFree($name)) {
                    $names[] = $name;
                }
            }
        }
        foreach ($argumentFree as $flag => $name) {
            if (($offers[$flag] ?? null) !== 1) {
                continue;
            }
            if (!self::argumentFree($name)) {
                throw new InvalidArgumentException('That action cannot be offered on a Director scene.');
            }
            $names[] = $name;
        }
        foreach ($confirmed as $flag => $name) {
            if (($offers[$flag] ?? null) !== 1) {
                continue;
            }
            $declaration = ActionRegistry::find($name);
            $arguments = $declaration?->promptRow['arguments'] ?? null;
            if ($declaration === null || !$declaration->serverOwned
                || $declaration->sceneAdmission !== ActionDeclaration::SCENE_CONFIRMATION
                || $arguments !== []) {
                throw new InvalidArgumentException('That action cannot be offered on a Director scene.');
            }
            $names[] = $name;
        }

        $unique = [];
        foreach ($names as $name) {
            if (!isset($unique[$name])) {
                $unique[$name] = $name;
            }
        }
        // An action the user switched off is not offered in a scene either.
        $enabled = ActionMetadata::applyToRows(array_map(static fn (string $name): array => ['name' => $name], array_values($unique)))['rows'];

        return array_column($enabled, 'name');
    }

    /**
     * Returns the action ids still allowed after the holds the dialogue route already checks.
     *
     * Come closer, a toast, Soul Gaze and the inventory and gift menus stay
     * listed only while their own availability says so. A flag for an action that is merely on hold is
     * omitted; it does not reject the scene.
     *
     * Targeted offers are appended only when $evidence still has their frozen rows
     * and, for follow_actor, the existing cooldown allows a new order.
     * rent_room is appended only when $rentFee is the integer freezeFee() kept
     * for this actor. The caller reads that policy. A missing fee leaves the
     * action off the list. $sleepPolicy is the caller's effective Go To Sleep
     * read. A missing or disabled policy leaves go_to_sleep off the list.
     *
     * @param array<string, mixed> $offers
     * @param array<string, list<array<string, mixed>>> $evidence
     * @param array{enabled: bool, summary: string, description: string}|null $sleepPolicy
     * @return list<string>
     */
    public static function freeze(
        string $playthroughId,
        int $characterId,
        int $gamets,
        array $offers,
        array $evidence = [],
        ?int $rentFee = null,
        ?array $sleepPolicy = null,
    ): array {
        $orders = ($offers[CompanionOrders::CAPABILITY] ?? null) === 1;
        $names = self::namesFromOffers(
            $offers,
            $orders ? CompanionOrders::withheld($playthroughId, $characterId, $gamets) : [],
            $orders ? CompanionOrders::readPolicy() : null,
            $sleepPolicy,
        );
        $ready = [];
        foreach ($names as $name) {
            if ($name === RentRoomAction::ACTION) {
                continue;
            }
            if ($name === ComeCloserAction::ACTION && !ComeCloserAction::available($playthroughId, $characterId, $gamets)) {
                continue;
            }
            if ($name === ToastAction::ACTION && !ToastAction::available($playthroughId, $characterId, $gamets)) {
                continue;
            }
            if (in_array($name, [OpenInventoryAction::ACTION, AcceptGiftAction::ACTION], true)
                && !OpenInventoryAction::available($playthroughId, $characterId, $gamets)) {
                continue;
            }
            $ready[] = $name;
        }
        foreach (self::flagsFor(ActionDeclaration::SCENE_TYPED_TARGET) as $flag => $name) {
            if (($offers[$flag] ?? null) !== 1 || ($evidence[$name] ?? []) === []) {
                continue;
            }
            if ($name === FollowActorAction::ACTION && !FollowActorAction::available($playthroughId, $characterId, $gamets)) {
                continue;
            }
            $ready[] = $name;
        }
        if (in_array(RentRoomAction::ACTION, $names, true)
            && ($offers[RentRoomAction::CAPABILITY] ?? null) === 1
            && is_int($rentFee) && $rentFee >= 1 && $rentFee <= ConfirmedTrading::MAX_PRICE) {
            $ready[] = RentRoomAction::ACTION;
        }

        return $ready;
    }

    /**
     * Returns the targets this actor may use, keyed by action id.
     *
     * Null targets mean the actor did not send any. An offer without a usable
     * row is left out, so the action is not advertised. A target family this
     * scene does not carry, or targets without that actor's offer, is refused.
     * follow_actor rows go through FollowActorAction::candidates(). inspect rows
     * use the same rid, name and dead shape InspectAction::match() reads.
     *
     * @param array<string, mixed> $offers
     * @param array<string, mixed>|null $targets
     * @return array<string, list<array<string, mixed>>>
     */
    public static function evidence(array $offers, ?array $targets, string $ownerRid): array
    {
        if ($targets === null || $targets === []) {
            return [];
        }
        if (array_is_list($targets)) {
            throw new InvalidArgumentException('Director scene targets must be an object.');
        }
        $ready = [];
        $targeted = self::flagsFor(ActionDeclaration::SCENE_TYPED_TARGET);
        foreach ($targets as $flag => $rows) {
            if (!is_string($flag) || !isset($targeted[$flag])) {
                throw new InvalidArgumentException('That action cannot take targets on a Director scene.');
            }
            if (($offers[$flag] ?? null) !== 1) {
                throw new InvalidArgumentException('Director scene targets require that actor\'s scene offer.');
            }
            $name = $targeted[$flag];
            if ($name === FollowActorAction::ACTION) {
                $candidates = self::followCandidates($rows, $ownerRid);
            } elseif ($name === InspectAction::ACTION) {
                $candidates = self::inspectCandidates($rows, $ownerRid);
            } else {
                throw new InvalidArgumentException('That action cannot take targets on a Director scene.');
            }
            if ($candidates !== []) {
                $ready[$name] = $candidates;
            }
        }

        return $ready;
    }

    /**
     * Returns the one-line summary the model sees for an offered action.
     */
    public static function summary(string $name): string
    {
        $row = ActionRegistry::find($name)?->promptRow ?? [];

        return DialogueActions::summaryOf($row);
    }

    /**
     * Returns one scene admission as offer flag to action id, in the owner's order.
     *
     * The registry is the list. This does not add an action the owner did not admit.
     *
     * @return array<string, string>
     */
    private static function flagsFor(string $admission): array
    {
        $rows = [];
        foreach (ActionRegistry::declarations() as $declaration) {
            if ($declaration->sceneAdmission !== $admission || $declaration->sceneCapability === '' || $declaration->name === '') {
                continue;
            }
            $rows[] = $declaration;
        }
        usort(
            $rows,
            static fn (ActionDeclaration $left, ActionDeclaration $right): int => $left->sceneAdmissionOrder <=> $right->sceneAdmissionOrder
        );
        $flags = [];
        foreach ($rows as $declaration) {
            $flags[$declaration->sceneCapability] = $declaration->name;
        }

        return $flags;
    }

    /**
     * True when this built-in action takes no model argument and does not run as a server plugin.
     *
     * Plugin declarations use ActionContract::EXECUTION_SERVER. They are not
     * in the built-in registry, and a registry row that is not server-owned
     * is left out as well.
     */
    private static function argumentFree(string $name): bool
    {
        $declaration = ActionRegistry::find($name);
        if ($declaration === null || !$declaration->serverOwned) {
            return false;
        }
        if ($declaration->forbidsModelArguments()) {
            return true;
        }

        // Companion orders are server-owned, take no argument map, and are already limited to Director.
        return $declaration->resolution === ''
            && !isset($declaration->promptRow['arguments'])
            && in_array('director', $declaration->scopes, true)
            && $declaration->family !== 'books';
    }

    /**
     * Names the execution this scene refuses. Present so the server-only boundary stays next to the filter above.
     */
    public static function refusedExecution(): string
    {
        return ActionContract::EXECUTION_SERVER;
    }

    /**
     * Returns the follow targets the existing snapshot check keeps.
     *
     * The list itself must be a list within the existing bound. Rows the
     * snapshot drops do not reject the scene; an empty result is not advertised.
     *
     * @return list<array{rid: string, name: string}>
     */
    private static function followCandidates(mixed $rows, string $ownerRid): array
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new InvalidArgumentException('Director scene follow targets must be a list.');
        }
        if (count($rows) > FollowActorAction::MAX_TARGETS) {
            throw new InvalidArgumentException('Director scene follow targets are too many.');
        }
        foreach ($rows as $row) {
            if (!is_array($row) || array_is_list($row)) {
                throw new InvalidArgumentException('Each Director scene follow target must be an object.');
            }
        }

        return FollowActorAction::candidates([FollowActorAction::TARGETS => $rows], $ownerRid);
    }

    /**
     * Returns inspect targets in the shape the existing name and rid match reads.
     *
     * The actor cannot inspect itself. A repeated rid is left out. A row that
     * is not exactly rid, name and dead is left out.
     *
     * @return list<array{rid: string, name: string, dead: bool}>
     */
    private static function inspectCandidates(mixed $rows, string $ownerRid): array
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new InvalidArgumentException('Director scene inspect targets must be a list.');
        }
        if (count($rows) > FollowActorAction::MAX_TARGETS) {
            throw new InvalidArgumentException('Director scene inspect targets are too many.');
        }
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || array_is_list($row)) {
                continue;
            }
            $keys = array_keys($row);
            sort($keys);
            $rid = RuntimeId::tryParse(is_string($row['rid'] ?? null) ? $row['rid'] : null);
            $name = is_string($row['name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $row['name']) ?? '') : '';
            if ($keys !== ['dead', 'name', 'rid'] || !is_bool($row['dead'] ?? null) || $rid === null || $name === ''
                || $name !== $row['name'] || strlen($name) > 160 || preg_match('/\p{Cc}/u', $name) === 1
                || $rid->value === '00000000' || $rid->value === $ownerRid) {
                continue;
            }
            if (isset($seen[$rid->value])) {
                $seen[$rid->value]['ambiguous'] = true;
                continue;
            }
            $seen[$rid->value] = ['rid' => $rid->value, 'name' => $name, 'dead' => $row['dead'], 'ambiguous' => false];
        }
        $candidates = [];
        foreach ($seen as $entry) {
            if ($entry['ambiguous'] === false) {
                $candidates[] = ['rid' => $entry['rid'], 'name' => $entry['name'], 'dead' => $entry['dead']];
            }
        }

        return $candidates;
    }
}
