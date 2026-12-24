<?php

/**
 * Tests the decisions.* settings and how TypedChoice::forConnector() reads them.
 */
declare(strict_types=1);

namespace Chim\Tests\DecisionManager;

use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\ChoiceResult;
use Chim\Managers\DecisionManager\TypedChoice;
use Chim\Tests\Support\SettingsDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TypedChoiceSettingsTest extends TestCase
{
    /**
     * Stores the settings in an in-memory SQLite database, empty for every test.
     */
    protected function setUp(): void
    {
        SettingsDatabase::boot();
    }

    /**
     * The switch and floor are global and refuse values out of range. The time limit is built in.
     */
    public function testSettingsHaveDefaultsRangesAndGlobalScope(): void
    {
        $config = new ConfigManager();

        $this->assertTrue($config->get(ConfigManager::DECISIONS_ENABLED));
        $this->assertSame(0.5, $config->get(ConfigManager::DECISIONS_CONFIDENCE_FLOOR));
        $this->assertSame(1500, TypedChoice::TIMEOUT_MS);

        $definitions = array_column($config->definitions(), null, 'key');
        foreach (['decisions.enabled', 'decisions.confidence_floor'] as $key) {
            $this->assertSame('decisions', $definitions[$key]['group']);
            $this->assertSame([ConfigManager::SCOPE_GLOBAL], $definitions[$key]['scopes']);
        }
        $this->assertArrayNotHasKey('decisions.timeout_ms', $definitions);
        $this->assertContains('decisions.timeout_ms', ConfigManager::RETIRED_SETTING_KEYS);
        $this->assertSame([], $config->metadataWarnings(ConfigManager::SCOPE_GLOBAL, [
            'settings' => ['decisions.timeout_ms' => 4000],
        ]));
        try {
            $config->get('decisions.timeout_ms');
            $this->fail('The retired time limit was still readable.');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame(0.25, $config->set(ConfigManager::DECISIONS_CONFIDENCE_FLOOR, 0.25));
        foreach ([
            [ConfigManager::DECISIONS_CONFIDENCE_FLOOR, 1.1],
            [ConfigManager::DECISIONS_CONFIDENCE_FLOOR, -0.1],
            [ConfigManager::DECISIONS_ENABLED, 'yes'],
        ] as [$key, $value]) {
            try {
                $config->set($key, $value);
                $this->fail("{$key} accepted an invalid value.");
            } catch (InvalidArgumentException) {
            }
        }
    }

    /**
     * With no Decisions model stored, a caller-supplied ID is ignored and the fallback reason is "no_connector".
     */
    public function testWithoutAnyConnectorTheFallbackIsUsed(): void
    {
        foreach ([null, 0, 3] as $connectorId) {
            $result = TypedChoice::forConnector($connectorId)->choose($this->question());

            $this->assertSame('wait', $result->chosen);
            $this->assertSame(ChoiceResult::REASON_NO_CONNECTOR, $result->reason);
        }
    }

    /**
     * decisions.enabled off wins over a connector the caller passes: the fallback is used and no connector is loaded.
     */
    public function testStoredSwitchTurnsEveryChoiceIntoTheFallback(): void
    {
        (new ConfigManager())->set(ConfigManager::DECISIONS_ENABLED, false);

        $result = TypedChoice::forConnector(3)->choose($this->question());

        $this->assertSame('wait', $result->chosen);
        $this->assertSame(ChoiceResult::SOURCE_FALLBACK, $result->source);
        $this->assertSame(ChoiceResult::REASON_DISABLED, $result->reason);
    }

    /**
     * The global switch also gates the decision model when a caller selects an explicit connector.
     */
    public function testExplicitDecisionConnectorHonorsTheDecisionsSwitch(): void
    {
        (new ConfigManager())->set(ConfigManager::DECISIONS_ENABLED, false);

        $gated = TypedChoice::forDecisionConnector(404)->choose($this->question());

        $this->assertSame(ChoiceResult::REASON_DISABLED, $gated->reason);
    }

    /**
     * Returns a two-option question with "wait" as the fallback.
     */
    private function question(): ChoiceQuestion
    {
        return new ChoiceQuestion(
            'order',
            'Decide what the follower does.',
            ['player_line' => 'Stay here.'],
            [['id' => 'follow', 'description' => 'Keep following the player.'], ['id' => 'wait', 'description' => 'Wait at this spot.']],
            'wait'
        );
    }
}
