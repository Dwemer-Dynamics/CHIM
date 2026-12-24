<?php

/**
 * Tests the offer-identity capture and the selected-NPC preview rules.
 *
 * These checks do not open a database, call a model, or run a plugin.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionGroups;
use Chim\Managers\ActionsManager\ActionMetadata;
use Chim\Managers\ActionsManager\ActionOfferCapture;
use Chim\Managers\ActionsManager\ActionOfferPreview;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\GiveGoldToAction;
use Chim\Managers\ActionsManager\GiveItemToAction;
use Chim\Managers\ActionsManager\HireCarriageAction;
use Chim\Managers\ActionsManager\InspectAction;
use Chim\Managers\ActionsManager\TakeGoldFromPlayerAction;
use PHPUnit\Framework\TestCase;

final class ActionOfferPreviewTest extends TestCase
{
    private const REQUEST = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const PLAYTHROUGH = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private const SESSION = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    public function testProjectionKeepsIdsOwnersAndActiveModesOnly(): void
    {
        $projected = ActionOfferCapture::project([
            [
                'name' => GiveItemToAction::ACTION,
                'description' => 'secret prompt body',
                'arguments' => ['item' => 'Ebony Sword'],
                'target_name' => 'Lydia',
            ],
            [
                'name' => GiveGoldToAction::ACTION,
                'description' => 'hand the gold over',
                'arguments' => ['amount' => '50 gold'],
            ],
        ], [
            GiveGoldToAction::ACTION => ['owner' => 'plugin_owner', 'revision' => 3],
        ]);

        $encoded = json_encode($projected, JSON_THROW_ON_ERROR);
        $this->assertSame([
            ['id' => GiveItemToAction::ACTION, 'owner' => ActionRegistry::find(GiveItemToAction::ACTION)?->owner],
            ['id' => GiveGoldToAction::ACTION, 'owner' => 'plugin_owner'],
        ], $projected['actions']);
        $this->assertSame([
            ['code' => 'GroupedGive', 'selector' => 'Give', 'mode' => 'item'],
            ['code' => 'GroupedGive', 'selector' => 'Give', 'mode' => 'gold'],
        ], $projected['modes']);
        $this->assertSame(ActionGroups::active([GiveItemToAction::ACTION, GiveGoldToAction::ACTION]), ['GroupedGive' => true]);
        $this->assertStringNotContainsString('secret prompt body', $encoded);
        $this->assertStringNotContainsString('Ebony Sword', $encoded);
        $this->assertStringNotContainsString('Lydia', $encoded);
        $this->assertStringNotContainsString('hand the gold', $encoded);
        $this->assertStringNotContainsString('"revision"', $encoded);
    }

    public function testOneLeafDoesNotInventASelectorMode(): void
    {
        $projected = ActionOfferCapture::project([
            ['name' => CompanionOrders::SLEEP_ACTION, 'description' => 'Go to sleep in a bed.'],
        ], []);

        $this->assertSame([], $projected['modes']);
        $this->assertSame(CompanionOrders::SLEEP_ACTION, $projected['actions'][0]['id']);
    }

    public function testCurrentViewReportsMetadataGatesAndUnknownTurnConditions(): void
    {
        $closed = ActionOfferPreview::currentActions([
            [
                'owner' => ActionMetadata::OWNER,
                'id' => CompanionOrders::SLEEP_ACTION,
                'revision' => 2,
                'overrides' => ['enabled' => false],
            ],
            [
                'owner' => ActionMetadata::OWNER,
                'id' => HireCarriageAction::ACTION,
                'revision' => 4,
                'overrides' => [HireCarriageAction::ROSTER_FIELD => "ZzPreviewDriverOnly\n"],
            ],
        ], true);
        $byId = array_column($closed, null, 'id');
        $this->assertSame(ActionOfferPreview::GATE_CLOSED, $byId[CompanionOrders::SLEEP_ACTION]['metadata_gate']);
        $this->assertSame(ActionOfferPreview::GATE_CLOSED, $byId[TakeGoldFromPlayerAction::ACTION]['metadata_gate']);
        $this->assertSame(ActionOfferPreview::GATE_OPEN, $byId[CompanionOrders::ACTION]['metadata_gate']);
        $this->assertSame(ActionOfferPreview::GATE_OPEN, $byId[InspectAction::ACTION]['metadata_gate']);
        $this->assertSame(ActionOfferPreview::GATE_UNKNOWN, $byId[InspectAction::ACTION]['turn_conditions']);
        $encoded = json_encode($closed, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('ZzPreviewDriverOnly', $encoded);

        $unknown = ActionOfferPreview::currentActions([], false);
        $unknownById = array_column($unknown, null, 'id');
        $this->assertSame(ActionOfferPreview::GATE_UNKNOWN, $unknownById[CompanionOrders::SLEEP_ACTION]['metadata_gate']);
        $this->assertSame(ActionOfferPreview::GATE_UNKNOWN, $unknownById[InspectAction::ACTION]['metadata_gate']);
    }

    public function testCapturedTurnIsUsedOnlyWhenIdentityMatches(): void
    {
        $capture = $this->capture(GiveGoldToAction::ACTION);
        $request = $this->request(42, '0001A694');
        $view = ActionOfferPreview::turnView($request, [$capture], 42, self::REQUEST);
        $this->assertSame(ActionOfferPreview::CAPTURED, $view['status']);
        $this->assertSame(GiveGoldToAction::ACTION, $view['actions'][0]['id']);

        $otherNpc = ActionOfferPreview::turnView($this->request(7, '0001A695'), [$capture], 42, self::REQUEST);
        $this->assertSame(ActionOfferPreview::MISMATCH, $otherNpc['status']);
        $this->assertArrayNotHasKey('actions', $otherNpc);

        $otherSession = $request;
        $otherSession['session_id'] = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
        $mismatchedTurn = ActionOfferPreview::turnView($otherSession, [$capture], 42, self::REQUEST);
        $this->assertSame(ActionOfferPreview::MISMATCH, $mismatchedTurn['status']);

        $oldRow = ActionOfferPreview::turnView($request, [], 42, self::REQUEST);
        $this->assertSame(ActionOfferPreview::UNCAPTURED, $oldRow['status']);
        $this->assertArrayNotHasKey('actions', $oldRow);

        $missing = ActionOfferPreview::turnView(null, [], 42, self::REQUEST);
        $this->assertSame(ActionOfferPreview::UNKNOWN_REQUEST, $missing['status']);
    }

    public function testSceneCaptureMatchesTheRosterRidAndNotAnotherActor(): void
    {
        $capture = $this->capture(CompanionOrders::SLEEP_ACTION);
        $capture['surface'] = ActionOfferCapture::DIRECTOR_MULTI;
        $request = [
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'listener_rid' => null,
            'listener_character_id' => null,
            'roster' => [
                ['rid' => '0001A694', 'character_id' => 42, 'name' => 'Lydia'],
                ['rid' => '0001A695', 'character_id' => 43],
            ],
        ];

        $matched = ActionOfferPreview::turnView($request, [$capture], 42, self::REQUEST);
        $this->assertSame(ActionOfferPreview::CAPTURED, $matched['status']);
        $encoded = json_encode($matched, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Lydia', $encoded);

        $neighbor = ActionOfferPreview::turnView($request, [$capture], 43, self::REQUEST);
        $this->assertSame(ActionOfferPreview::UNCAPTURED, $neighbor['status']);
    }

    public function testPreviewPathAndLocalReadRefusal(): void
    {
        $this->assertSame(
            ['character_id' => 42, 'request_id' => self::REQUEST],
            ActionOfferPreview::path(['42', strtoupper(self::REQUEST)])
        );
        $this->assertSame(['character_id' => 42, 'request_id' => null], ActionOfferPreview::path(['42']));
        $this->assertNull(ActionOfferPreview::path(['0']));
        $this->assertNull(ActionOfferPreview::path(['42', 'not-a-request']));
        $this->assertNull(ActionOfferPreview::path(['42', self::REQUEST, 'extra']));

        $local = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'];
        $this->assertNull(ActionOfferPreview::refusal($local, 'GET', '', []));
        $this->assertSame(400, ActionOfferPreview::refusal($local, 'GET', '{"write":true}', [])['status']);
        $this->assertSame(400, ActionOfferPreview::refusal($local, 'GET', '', ['replay' => '1'])['status']);
        $this->assertSame(405, ActionOfferPreview::refusal($local, 'POST', '', [])['status']);
        $this->assertSame(403, ActionOfferPreview::refusal(['REMOTE_ADDR' => '203.0.113.8', 'HTTP_HOST' => 'localhost'], 'GET', '', [])['status']);
    }

    /**
     * @return array<string, mixed>
     */
    private function capture(string $actionId): array
    {
        return [
            'request_id' => self::REQUEST,
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'owner_rid' => '0001A694',
            'character_id' => 42,
            'surface' => ActionOfferCapture::DIALOGUE_SINGLE,
            'actions' => [[
                'id' => $actionId,
                'owner' => ActionRegistry::find($actionId)?->owner,
            ]],
            'modes' => [],
        ];
    }

    /**
     * @return array{playthrough_id: string, session_id: string, listener_rid: string, listener_character_id: int, roster: list<array{rid: string, character_id: int}>}
     */
    private function request(int $characterId, string $rid): array
    {
        return [
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'listener_rid' => $rid,
            'listener_character_id' => $characterId,
            'roster' => [],
        ];
    }
}
