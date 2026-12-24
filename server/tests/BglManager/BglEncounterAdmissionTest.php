<?php

/**
     * Proves Background Life encounter consent from the flags in a case. No database, provider or game call.
     *
     * preferences() reports the object it is given. Runtime authorization uses ConfigManager::effectiveValuesForCharacter(), which stays off while these settings are unpublished.
 */
declare(strict_types=1);

namespace Chim\Tests\BglManager;

use Chim\Managers\BglManager\BglEncounterAdmission;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Tests\Support\SettingsDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BglEncounterAdmissionTest extends TestCase
{
    private const HOUR = WorldManager::GAMETS_PER_HOUR;

    private const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';

    private const SESSION = '22222222-2222-4222-8222-222222222222';

    private BglEncounterAdmission $admission;

    protected function setUp(): void
    {
        $this->admission = new BglEncounterAdmission();
    }

    public function testPreferencesAreNpcOnlyDefaultOffAndPublished(): void
    {
        SettingsDatabase::boot();
        $manager = new ConfigManager();
        $keys = ConfigManager::BGL_ENCOUNTER_PREFERENCES;
        self::assertSame([
            ConfigManager::BGL_ENCOUNTER_PARTICIPATE,
            ConfigManager::BGL_ENCOUNTER_INITIATE,
            ConfigManager::BGL_ENCOUNTER_LETHAL,
            ConfigManager::BGL_ENCOUNTER_LOOT,
        ], $keys);
        $defined = array_column($manager->definitions(), 'key');
        foreach ($keys as $key) {
            self::assertTrue(ConfigManager::isPublished($key), $key);
            self::assertFalse($manager->get($key), $key);
            self::assertContains($key, $defined, $key);
            foreach ([ConfigManager::SCOPE_GLOBAL, ConfigManager::SCOPE_PROFILE] as $scope) {
                try {
                    $manager->validateMetadata($scope, ['settings' => [$key => true]], null);
                    self::fail($key . ' was accepted at ' . $scope . ' scope.');
                } catch (InvalidArgumentException) {
                    self::assertContains($key, $defined, $key);
                }
            }
            $stored = $manager->validateMetadata(ConfigManager::SCOPE_NPC, ['settings' => [$key => true]], null);
            self::assertTrue($stored['settings'][$key]);
        }
        self::assertSame(
            ['participate' => false, 'initiate' => false, 'lethal' => false, 'loot' => false],
            $this->admission->preferences(null)
        );
        self::assertSame(
            ['participate' => true, 'initiate' => false, 'lethal' => true, 'loot' => false],
            $this->admission->preferences(['settings' => [
                ConfigManager::BGL_ENCOUNTER_PARTICIPATE => '1',
                ConfigManager::BGL_ENCOUNTER_LETHAL => true,
                ConfigManager::BGL_ENCOUNTER_LOOT => 'off',
            ]])
        );
    }

    public function testEachConsentIsSeparateAndNothingIsExecuted(): void
    {
        $now = 10 * self::HOUR;
        $base = $this->flags(true, false, false, false);
        $participate = $this->admission->admit($this->case(BglEncounterAdmission::PARTICIPATE, $base));
        self::assertSame($this->pass(BglEncounterAdmission::PARTICIPATE), $participate);

        $initiate = $this->admission->admit($this->case(BglEncounterAdmission::INITIATE, $base, $this->flags(true, false, false, false)));
        self::assertFalse($initiate['admitted']);
        self::assertSame(BglEncounterAdmission::INITIATE_OFF, $initiate['reason']);
        self::assertSame('actor', $initiate['subject']);
        self::assertFalse($initiate['queued']);
        self::assertFalse($initiate['executed']);

        $lethal = $this->admission->admit($this->case(BglEncounterAdmission::LETHAL, $base));
        self::assertSame(BglEncounterAdmission::LETHAL_OFF, $lethal['reason']);

        $lootOnly = $this->flags(false, false, false, true);
        $loot = $this->admission->admit($this->case(BglEncounterAdmission::LOOT, $lootOnly));
        self::assertSame($this->pass(BglEncounterAdmission::LOOT), $loot);
        self::assertArrayNotHasKey('winner', $loot);
        self::assertArrayNotHasKey('transfers', $loot);

        $enabledOff = $this->flags(true, true, true, true);
        $enabledOff['settings'][ConfigManager::BGL_ENABLED] = false;
        $enabledOff['settings'][ConfigManager::BGL_LLM_ENABLED] = true;
        self::assertSame(
            BglEncounterAdmission::NOT_ENABLED,
            $this->admission->admit($this->case(BglEncounterAdmission::PARTICIPATE, $enabledOff))['reason']
        );
    }

    public function testIdentityFreshnessAndOccupancyRefuseBeforeAnyOutcome(): void
    {
        $now = 10 * self::HOUR;
        $ready = $this->flags(true, true, true, true);
        $other = $this->flags(true, false, false, false, 2, '000A2C94');

        $player = $this->case(BglEncounterAdmission::PARTICIPATE, $ready);
        $player['actor']['rid'] = '00000014';
        self::assertSame(BglEncounterAdmission::PLAYER, $this->admission->admit($player)['reason']);

        $namedPlayer = $this->case(BglEncounterAdmission::PARTICIPATE, $ready);
        $namedPlayer['actor']['name'] = 'Dragonborn';
        $namedPlayer['player_name'] = 'Dragonborn';
        self::assertSame(BglEncounterAdmission::PLAYER, $this->admission->admit($namedPlayer)['reason']);

        $narrator = $this->case(BglEncounterAdmission::PARTICIPATE, $ready);
        $narrator['actor']['name'] = 'The Narrator';
        $narrator['actor']['rid'] = null;
        self::assertSame(BglEncounterAdmission::NARRATOR, $this->admission->admit($narrator)['reason']);
        // A bound game actor is a real NPC whatever its name.
        $namesake = $this->case(BglEncounterAdmission::PARTICIPATE, $ready);
        $namesake['actor']['name'] = 'The Narrator';
        self::assertTrue($this->admission->admit($namesake)['admitted']);

        $otherLife = $this->case(BglEncounterAdmission::PARTICIPATE, $ready);
        $otherLife['actor']['playthrough_id'] = self::SESSION;
        self::assertSame(BglEncounterAdmission::PLAYTHROUGH_MISMATCH, $this->admission->admit($otherLife)['reason']);

        $stale = $this->case(BglEncounterAdmission::PARTICIPATE, $ready, null, $now, $now - (6 * self::HOUR) - 1);
        self::assertSame(BglEncounterAdmission::STALE_NEARBY, $this->admission->admit($stale)['reason']);
        $edge = $this->case(BglEncounterAdmission::PARTICIPATE, $ready, null, $now, $now - (6 * self::HOUR));
        self::assertTrue($this->admission->admit($edge)['admitted']);

        $future = $this->case(BglEncounterAdmission::PARTICIPATE, $ready, null, $now, $now + 1);
        self::assertSame(BglEncounterAdmission::STALE_NEARBY, $this->admission->admit($future)['reason']);

        $unknown = $this->case(BglEncounterAdmission::INITIATE, $ready, $other);
        $unknown['actor']['stats_known'] = false;
        self::assertSame(BglEncounterAdmission::STATS_UNKNOWN, $this->admission->admit($unknown)['reason']);

        $oldGear = $this->case(BglEncounterAdmission::INITIATE, $ready, $other);
        $oldGear['actor']['equipment_gamets'] = $now - (6 * self::HOUR) - 1;
        self::assertSame(BglEncounterAdmission::STALE_SNAPSHOT, $this->admission->admit($oldGear)['reason']);

        $busy = $this->case(BglEncounterAdmission::INITIATE, $ready, $other);
        $busy['target']['encounter_state'] = 'loot_pending';
        $decision = $this->admission->admit($busy);
        self::assertSame(BglEncounterAdmission::BUSY, $decision['reason']);
        self::assertSame('target', $decision['subject']);

        $party = $this->case(BglEncounterAdmission::LOOT, $ready);
        $party['actor']['in_party'] = true;
        self::assertSame(BglEncounterAdmission::PARTY, $this->admission->admit($party)['reason']);

        $travel = $this->case(BglEncounterAdmission::PARTICIPATE, $ready);
        $travel['actor']['schedule_phase'] = 'travelling';
        self::assertSame(BglEncounterAdmission::SCHEDULE, $this->admission->admit($travel)['reason']);
        $pending = $this->case(BglEncounterAdmission::PARTICIPATE, $ready);
        $pending['actor']['schedule_pending'] = 'ensure';
        self::assertSame(BglEncounterAdmission::SCHEDULE, $this->admission->admit($pending)['reason']);

        $finished = $this->case(BglEncounterAdmission::PARTICIPATE, $ready);
        $finished['actor']['schedule_phase'] = 'done';
        $finished['actor']['schedule_pending'] = 'wait';
        $finished['actor']['encounter_state'] = 'applied';
        self::assertTrue($this->admission->admit($finished)['admitted']);
    }

    public function testLethalAndLootDoNotBecomeAResolvedEncounter(): void
    {
        $open = $this->flags(true, false, true, false);
        $admitted = $this->admission->admit($this->case(BglEncounterAdmission::LETHAL, $open));
        self::assertSame($this->pass(BglEncounterAdmission::LETHAL), $admitted);

        $essential = $this->case(BglEncounterAdmission::LETHAL, $open);
        $essential['actor']['essential'] = true;
        self::assertSame(BglEncounterAdmission::ESSENTIAL, $this->admission->admit($essential)['reason']);

        $protected = $this->case(BglEncounterAdmission::LETHAL, $open);
        $protected['actor']['protected'] = true;
        self::assertSame(BglEncounterAdmission::PROTECTED, $this->admission->admit($protected)['reason']);

        $dead = $this->case(BglEncounterAdmission::LETHAL, $open);
        $dead['actor']['dead'] = true;
        self::assertSame(BglEncounterAdmission::DEAD, $this->admission->admit($dead)['reason']);

        $target = $this->flags(true, false, true, false);
        $target['essential'] = true;
        $fight = $this->admission->admit($this->case(
            BglEncounterAdmission::INITIATE,
            $this->flags(true, true, false, false),
            $target
        ));
        self::assertSame($this->pass(BglEncounterAdmission::INITIATE), $fight);

        $same = $this->case(BglEncounterAdmission::INITIATE, $this->flags(true, true, false, false), $this->flags(true, false, false, false));
        $same['target']['character_id'] = $same['actor']['character_id'];
        self::assertSame(BglEncounterAdmission::SAME_ACTOR, $this->admission->admit($same)['reason']);

        $staleLoot = $this->case(BglEncounterAdmission::LOOT, $this->flags(true, false, false, true));
        $staleLoot['actor']['inventory_gamets'] = 0;
        $staleLoot['actor']['equipment_gamets'] = 10 * self::HOUR;
        self::assertSame(BglEncounterAdmission::STALE_SNAPSHOT, $this->admission->admit($staleLoot)['reason']);
    }

    public function testAMalformedCaseIsRefusedBeforeADecision(): void
    {
        $case = $this->case(BglEncounterAdmission::PARTICIPATE, $this->flags(true, true, true, true));
        $case['execute'] = true;
        $this->expectException(InvalidArgumentException::class);
        $this->admission->admit($case);
    }

    /**
     * @param array{settings: array<string, mixed>, essential?: bool} $metadata
     * @param array{settings: array<string, mixed>, essential?: bool}|null $target
     * @return array<string, mixed>
     */
    private function case(string $step, array $metadata, ?array $target = null, ?int $gamets = null, ?int $observed = null): array
    {
        $gamets ??= 10 * self::HOUR;

        return [
            'step' => $step,
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'gamets' => $gamets,
            'observed_gamets' => $observed ?? $gamets,
            'player_name' => 'Prisoner',
            'actor' => $this->actor(1, '000A2C8E', 'Lydia', $metadata),
            'target' => $target === null ? null : $this->actor(2, '000A2C94', 'Farengar', $target),
        ];
    }

    /**
     * @param array{settings: array<string, mixed>, essential?: bool} $metadata
     * @return array<string, mixed>
     */
    private function actor(int $id, string $rid, string $name, array $metadata): array
    {
        $now = 10 * self::HOUR;

        return [
            'character_id' => $id,
            'playthrough_id' => self::PLAYTHROUGH,
            'rid' => $rid,
            'name' => $name,
            'metadata' => ['settings' => $metadata['settings']],
            'dead' => false,
            'essential' => $metadata['essential'] ?? false,
            'protected' => false,
            'stats_known' => true,
            'encounter_state' => null,
            'in_party' => false,
            'schedule_phase' => null,
            'schedule_pending' => null,
            'inventory_gamets' => $now,
            'equipment_gamets' => $now,
            'stats_gamets' => $now,
        ];
    }

    /**
     * @return array{settings: array<string, bool>}
     */
    private function flags(bool $participate, bool $initiate, bool $lethal, bool $loot): array
    {
        return ['settings' => [
            ConfigManager::BGL_ENABLED => true,
            ConfigManager::BGL_ENCOUNTER_PARTICIPATE => $participate,
            ConfigManager::BGL_ENCOUNTER_INITIATE => $initiate,
            ConfigManager::BGL_ENCOUNTER_LETHAL => $lethal,
            ConfigManager::BGL_ENCOUNTER_LOOT => $loot,
        ]];
    }

    /**
     * @return array{admitted: true, step: string, reason: string, subject: null, queued: false, executed: false}
     */
    private function pass(string $step): array
    {
        return [
            'admitted' => true,
            'step' => $step,
            'reason' => BglEncounterAdmission::ADMITTED,
            'subject' => null,
            'queued' => false,
            'executed' => false,
        ];
    }
}
