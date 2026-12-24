<?php

/**
 * Tests donor labels on the multi-actor Director planning prompt, without a model or a database.
 *
 * The catalogs are the action ids a speaker was already offered. The test does not
 * admit a scene, call the decision model, or import donor rows.
 */
declare(strict_types=1);

namespace Chim\Tests\Dialogue;

use Chim\Managers\ActionsManager\AcceptGiftAction;
use Chim\Managers\ActionsManager\ActionGroups;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\DirectorSceneCatalog;
use Chim\Managers\ActionsManager\DirectorSceneScript;
use Chim\Managers\ActionsManager\FollowActorAction;
use Chim\Managers\ActionsManager\InspectAction;
use Chim\Managers\ActionsManager\InspectSurroundingsAction;
use Chim\Managers\ActionsManager\OpenInventoryAction;
use Chim\Managers\ActionsManager\SheatheWeaponAction;
use PHPUnit\Framework\TestCase;

final class DirectorScenePlannerTest extends TestCase
{
    /**
     * Rest and Exchange label only a speaker who has both modes. A missing sibling keeps the old line, and targeted Follow and Observe keep their target text.
     */
    public function testGroupsRestAndExchangePerSpeakerAndKeepsTargetEvidence(): void
    {
        $followRows = [
            ['rid' => '00013BAB', 'name' => 'Sigrid'],
            ['rid' => '0001A6B8', 'name' => 'Belethor'],
        ];
        $inspectRows = [
            ['rid' => 'FF000123', 'name' => 'Wolf', 'dead' => true],
            ['rid' => 'FF000124', 'name' => 'Bandit', 'dead' => false],
        ];
        $evidence = [
            FollowActorAction::ACTION => $followRows,
            InspectAction::ACTION => $inspectRows,
        ];
        $paired = [
            CompanionOrders::SEAT_ACTION,
            CompanionOrders::SLEEP_ACTION,
            OpenInventoryAction::ACTION,
            AcceptGiftAction::ACTION,
            FollowActorAction::ACTION,
            CompanionOrders::FOLLOW_ACTION,
            InspectAction::ACTION,
            InspectSurroundingsAction::ACTION,
            SheatheWeaponAction::ACTION,
        ];
        $alone = [
            CompanionOrders::SEAT_ACTION,
            OpenInventoryAction::ACTION,
            FollowActorAction::ACTION,
            InspectAction::ACTION,
        ];
        $sleepPolicy = [
            'enabled' => true,
            'summary' => 'Sleep in the rented bed.',
            'description' => 'Sleep in the rented bed tonight.',
        ];

        $pairedRows = $this->byAction(DirectorSceneScript::plannerActions($paired, $evidence, null, $sleepPolicy));
        $aloneRows = $this->byAction(DirectorSceneScript::plannerActions($alone, $evidence, null, null));
        $sceneUnion = ActionGroups::active([...$paired, ...$alone]);

        $this->assertSame($paired, array_column(array_values($pairedRows), 'action'));
        $this->assertSame($alone, array_column(array_values($aloneRows), 'action'));
        $this->assertArrayHasKey('GroupedRest', $sceneUnion);
        $this->assertArrayHasKey('GroupedExchange', $sceneUnion);
        $this->assertArrayHasKey('GroupedFollow', $sceneUnion);
        $this->assertArrayHasKey('GroupedObserve', $sceneUnion);
        $this->assertSame([], ActionGroups::active($alone));

        $seat = DirectorSceneCatalog::summary(CompanionOrders::SEAT_ACTION);
        $trade = DirectorSceneCatalog::summary(OpenInventoryAction::ACTION);
        $gift = DirectorSceneCatalog::summary(AcceptGiftAction::ACTION);
        $followEvidence = ' Name one of these targets exactly: Sigrid, Belethor.';
        $inspectEvidence = ' Name one of these targets exactly: Wolf, Bandit.';
        $follow = DirectorSceneCatalog::summary(FollowActorAction::ACTION) . $followEvidence;
        $inspect = DirectorSceneCatalog::summary(InspectAction::ACTION) . $inspectEvidence;
        $targetArgument = ['target' => 'One exact target name from this speaker\'s list.'];

        $this->assertSame('Rest; mode sit; ' . $seat, $pairedRows[CompanionOrders::SEAT_ACTION]['summary']);
        $this->assertSame('Rest; mode sleep; Sleep in the rented bed.', $pairedRows[CompanionOrders::SLEEP_ACTION]['summary']);
        $this->assertSame('Exchange; mode trade; ' . $trade, $pairedRows[OpenInventoryAction::ACTION]['summary']);
        $this->assertSame('Exchange; mode receive_gift; ' . $gift, $pairedRows[AcceptGiftAction::ACTION]['summary']);
        $this->assertSame('Follow; mode follow_actor; ' . $follow, $pairedRows[FollowActorAction::ACTION]['summary']);
        $this->assertSame(
            'Follow; mode follow_player; ' . DirectorSceneCatalog::summary(CompanionOrders::FOLLOW_ACTION),
            $pairedRows[CompanionOrders::FOLLOW_ACTION]['summary']
        );
        $this->assertSame('Observe; mode actor; ' . $inspect, $pairedRows[InspectAction::ACTION]['summary']);
        $this->assertSame(
            'Observe; mode surroundings; ' . DirectorSceneCatalog::summary(InspectSurroundingsAction::ACTION),
            $pairedRows[InspectSurroundingsAction::ACTION]['summary']
        );
        $this->assertSame(
            DirectorSceneCatalog::summary(SheatheWeaponAction::ACTION),
            $pairedRows[SheatheWeaponAction::ACTION]['summary']
        );
        $this->assertArrayNotHasKey('arguments', $pairedRows[SheatheWeaponAction::ACTION]);
        $this->assertSame($targetArgument, $pairedRows[FollowActorAction::ACTION]['arguments']);
        $this->assertSame($targetArgument, $pairedRows[InspectAction::ACTION]['arguments']);
        $this->assertArrayNotHasKey('arguments', $pairedRows[CompanionOrders::FOLLOW_ACTION]);
        $this->assertArrayNotHasKey('arguments', $pairedRows[InspectSurroundingsAction::ACTION]);

        $this->assertSame($seat, $aloneRows[CompanionOrders::SEAT_ACTION]['summary']);
        $this->assertSame($trade, $aloneRows[OpenInventoryAction::ACTION]['summary']);
        $this->assertSame($follow, $aloneRows[FollowActorAction::ACTION]['summary']);
        $this->assertSame($inspect, $aloneRows[InspectAction::ACTION]['summary']);
        $this->assertSame($targetArgument, $aloneRows[FollowActorAction::ACTION]['arguments']);
        $this->assertSame($targetArgument, $aloneRows[InspectAction::ACTION]['arguments']);
        $this->assertArrayNotHasKey('mode', $aloneRows[CompanionOrders::SEAT_ACTION]);
        $this->assertArrayNotHasKey('mode', $pairedRows[CompanionOrders::SEAT_ACTION]);

        $schema = json_encode(DirectorSceneScript::responseSchema(
            ['c1', 'c2'],
            $paired,
            [
                FollowActorAction::ACTION => ['c1', 'c2'],
                InspectAction::ACTION => ['c1', 'c2'],
            ]
        ), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString(CompanionOrders::SEAT_ACTION, $schema);
        $this->assertStringContainsString(CompanionOrders::SLEEP_ACTION, $schema);
        $this->assertStringContainsString(OpenInventoryAction::ACTION, $schema);
        $this->assertStringContainsString(AcceptGiftAction::ACTION, $schema);
        $this->assertStringContainsString(FollowActorAction::ACTION, $schema);
        $this->assertStringContainsString(InspectAction::ACTION, $schema);
        $this->assertStringContainsString(SheatheWeaponAction::ACTION, $schema);
        $this->assertStringNotContainsString('Rest', $schema);
        $this->assertStringNotContainsString('Exchange', $schema);
        $this->assertStringNotContainsString('Observe', $schema);
        $this->assertStringNotContainsString('Grouped', $schema);
    }

    /**
     * Indexes planner rows by the leaf action id, in catalog order.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private function byAction(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $action = $row['action'] ?? null;
            $this->assertIsString($action);
            $indexed[$action] = $row;
        }

        return $indexed;
    }
}
