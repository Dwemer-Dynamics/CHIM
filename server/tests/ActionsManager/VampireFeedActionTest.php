<?php

/**
 * Tests vampire_feed: the frozen victim list, the prompt row, the closed selection and the receipt shape.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionDefinitions;
use Chim\Managers\ActionsManager\ActionMetadata;
use Chim\Managers\ActionsManager\VampireFeedAction;
use PHPUnit\Framework\TestCase;

final class VampireFeedActionTest extends TestCase
{
    private const OWNER = '0001A694';
    private const BANDIT = '000A2C94';
    private const SLEEPER = '00013480';

    /**
     * Only exact rows of helpless, non-player, non-feeder actors in range are kept; a repeated rid drops every copy.
     */
    public function testOfferKeepsOnlyExactHelplessRows(): void
    {
        $offer = VampireFeedAction::offer([
            VampireFeedAction::CAPABILITY => 1,
            VampireFeedAction::TARGETS => [
                ['rid' => self::BANDIT, 'name' => 'Bandit Chief', 'state' => 'bleeding_out', 'distance' => 120.5],
                ['rid' => self::SLEEPER, 'name' => 'Ysolda', 'state' => 'sleeping', 'distance' => 900],
                ['rid' => '00000014', 'name' => 'Player', 'state' => 'sleeping', 'distance' => 10],
                ['rid' => self::OWNER, 'name' => 'Feeder', 'state' => 'sleeping', 'distance' => 10],
                ['rid' => '000B1111', 'name' => 'Far', 'state' => 'sleeping', 'distance' => 1500],
                ['rid' => '000B2222', 'name' => 'Awake', 'state' => 'standing', 'distance' => 50],
                ['rid' => '000B3333', 'name' => 'Extra', 'state' => 'sleeping', 'distance' => 50, 'player' => false],
            ],
        ], self::OWNER);

        $this->assertSame([
            ['rid' => self::BANDIT, 'name' => 'Bandit Chief', 'state' => 'bleeding_out'],
            ['rid' => self::SLEEPER, 'name' => 'Ysolda', 'state' => 'sleeping'],
        ], $offer['targets'] ?? null);

        $repeated = ['rid' => self::BANDIT, 'name' => 'Bandit Chief', 'state' => 'bleeding_out', 'distance' => 1.0];
        $this->assertNull(VampireFeedAction::offer([VampireFeedAction::CAPABILITY => 1, VampireFeedAction::TARGETS => [$repeated, $repeated]], self::OWNER));
        $this->assertNull(VampireFeedAction::offer([VampireFeedAction::CAPABILITY => true, VampireFeedAction::TARGETS => [$repeated]], self::OWNER));
    }

    /**
     * The row lists names with their states, and is left out when the switch is off.
     */
    public function testOfferedRowsNameVictimsAndFollowTheSwitch(): void
    {
        $offer = ['targets' => [['rid' => self::BANDIT, 'name' => 'Bandit Chief', 'state' => 'bleeding_out']]];
        $policy = ['enabled' => true, 'summary' => 'Feed.', 'description' => 'Drink blood.'];
        $rows = VampireFeedAction::offeredRows($offer, $policy);

        $this->assertCount(1, $rows);
        $this->assertStringContainsString('Bandit Chief (knocked down and bleeding out)', $rows[0]['description']);
        $this->assertStringContainsString('["Bandit Chief"]', $rows[0]['arguments']['target']);
        $this->assertSame([], VampireFeedAction::offeredRows($offer, ['enabled' => false] + $policy));
        $this->assertSame([], VampireFeedAction::offeredRows($offer, null));
    }

    /**
     * Selection takes exactly one frozen victim; an item, an amount or an unknown name drops it.
     */
    public function testSelectionAndReceiptShape(): void
    {
        $targets = [['rid' => self::BANDIT, 'name' => 'Bandit Chief'], ['rid' => self::SLEEPER, 'name' => 'Ysolda']];

        $this->assertSame(['target_rid' => self::SLEEPER], VampireFeedAction::selection(['target' => 'Ysolda'], $targets));
        $this->assertNull(VampireFeedAction::selection(['target' => 'player'], $targets));
        $this->assertNull(VampireFeedAction::selection(['target' => 'Ysolda', 'item' => 'Sword'], $targets));
        $this->assertNull(VampireFeedAction::selection(['target' => 'Ysolda', 'amount' => 3], $targets));
        $this->assertNull(VampireFeedAction::selection(['target' => 'Lydia'], $targets));

        $fields = VampireFeedAction::result(['target_rid' => self::BANDIT]);
        $this->assertTrue(VampireFeedAction::coversReceipt($fields, VampireFeedAction::ACTION));
        $this->assertFalse(VampireFeedAction::coversReceipt([VampireFeedAction::ACTION => ['target_rid' => '00000014']], VampireFeedAction::ACTION));
        $this->assertTrue(ActionDefinitions::acceptsReceipt(VampireFeedAction::ACTION));
        $this->assertTrue(ActionDefinitions::capabilities()[VampireFeedAction::CAPABILITY] ?? false);
    }

    /**
     * The metadata declaration ships enabled, in the combat category, and its texts fit the field limits.
     */
    public function testMetadataShipsEnabled(): void
    {
        $definition = ActionMetadata::shippedDefinition(VampireFeedAction::ACTION);

        $this->assertNotNull($definition);
        $this->assertTrue($definition['fields']['enabled']['default']);
        $this->assertSame('combat', ActionMetadata::defaultCategory(VampireFeedAction::ACTION));
        $row = VampireFeedAction::actions()[0];
        $this->assertLessThanOrEqual(ActionMetadata::DESCRIPTION_MAX, strlen($row['description']));
        $this->assertLessThanOrEqual(ActionMetadata::SUMMARY_MAX, strlen($row['summary']));
    }
}
