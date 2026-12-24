<?php

/**
 * Proves the Background Life encounter ledger against a disposable PostgreSQL schema.
 *
 * The migration's checks and the one-hold index are exercised with rejected
 * rows. The lifecycle tests cover independent outcome and loot completion,
 * exclusive reservations, idempotent receipts, stale and crossed
 * acknowledgements, failure without a native success, and rewind through save
 * and load.
 */
declare(strict_types=1);

namespace Chim\Tests\BglManager;

use Chim\Core\DbManager\Dao\BglEncounterDAO;
use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use PHPUnit\Framework\TestCase;
use Throwable;

final class BglEncounterLifecycleTest extends TestCase
{
    private const PLAYTHROUGH = '0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b';
    private const OTHER_PLAYTHROUGH = '1a2b3c4d-5e6f-4a1b-8c2d-3e4f5a6b7c8d';
    private const SESSION = '6d1f0c3e-8a2b-4c5d-9e7f-1a2b3c4d5e6f';
    private const OTHER_SESSION = '7e2a1d4f-9b3c-4d6e-8f0a-2b3c4d5e6f7a';
    private const AGGRESSOR = 12;
    private const DEFENDER = 47;
    private const OTHER_AGGRESSOR = 90;
    private const OTHER_DEFENDER = 91;

    private ?PostgresTestSchema $schema = null;
    private BglEncounterDAO $encounters;

    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $connection = $this->schema->connection;
        foreach ([self::PLAYTHROUGH => true, self::OTHER_PLAYTHROUGH => false] as $playthrough => $active) {
            $connection->executeStatement(
                'INSERT INTO core_playthrough (playthrough_id, active, created_at, updated_at) VALUES (?, ?, NOW(), NOW())',
                [$playthrough, $active ? 'true' : 'false']
            );
        }
        foreach ([self::AGGRESSOR => 'Lydia', self::DEFENDER => 'Faendal', self::OTHER_AGGRESSOR => 'Aela', self::OTHER_DEFENDER => 'Ralof'] as $id => $name) {
            $connection->executeStatement(
                "INSERT INTO core_npc (character_id, canonical_name, metadata) VALUES (?, ?, '{\"active\": true}'::jsonb)",
                [$id, $name]
            );
        }
        $this->setSession(self::PLAYTHROUGH, self::SESSION);
        $this->setSession(self::OTHER_PLAYTHROUGH, self::SESSION);
        $this->encounters = new BglEncounterDAO($connection);
    }

    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    public function testMigrationRejectsAnUnknownStateAndASecondHold(): void
    {
        $reserved = $this->reserve(self::PLAYTHROUGH, self::AGGRESSOR, self::DEFENDER, 1000);
        $this->assertSame(BglEncounterDAO::ACCEPTED, $reserved['outcome']);

        $this->assertSqlState('23514', function (): void {
            $this->schema->connection->executeStatement(
                'INSERT INTO core_bgl_encounter (playthrough_id, encounter_key, gamets, state, initiator_character_id, '
                . 'target_character_id, planned_result, planned_winning_side, loot_status, outcome_operation_id, '
                . 'expected_transition, bound_session) VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    self::PLAYTHROUGH,
                    '11111111-1111-4111-8111-111111111111',
                    'nope',
                    self::OTHER_AGGRESSOR,
                    self::OTHER_DEFENDER,
                    'victory',
                    'aggressor',
                    'locked',
                    '22222222-2222-4222-8222-222222222222',
                    'resolve',
                    self::SESSION,
                ]
            );
        });
        $this->assertSqlState('23505', function (): void {
            $this->schema->connection->executeStatement(
                'INSERT INTO core_bgl_encounter_hold (playthrough_id, character_id, encounter_id, hold) '
                . 'SELECT playthrough_id, character_id, encounter_id, hold FROM core_bgl_encounter_hold LIMIT 1'
            );
        });
    }

    public function testOutcomeAndLootCompleteIndependentlyFromExactReceipts(): void
    {
        $reserved = $this->reserve(self::PLAYTHROUGH, self::AGGRESSOR, self::DEFENDER, 1000, 'dead');
        $encounter = $reserved['encounter'];
        $resolved = $this->encounters->advance(self::PLAYTHROUGH, self::SESSION, $encounter['encounter_key'], $encounter['outcome_operation_id'], BglEncounterDAO::GATE_RESOLVE, 1000);
        $dispatched = $this->encounters->advance(self::PLAYTHROUGH, self::SESSION, $encounter['encounter_key'], $encounter['outcome_operation_id'], BglEncounterDAO::GATE_DISPATCH, 1100);
        $this->assertSame(BglEncounterDAO::STATE_APPLYING, $dispatched['encounter']['state']);
        $this->assertNull($dispatched['encounter']['result']);
        $this->assertSame(0, $this->countEncounters("status = 'applied'"));

        $first = $this->ackOutcome($encounter, self::AGGRESSOR, 'unhurt', 1200);
        $this->assertSame(BglEncounterDAO::STATE_APPLYING, $first['encounter']['state']);
        $this->assertSame('locked', $first['encounter']['loot_status']);
        $this->assertSame(0, $this->countLoot());

        $applied = $this->ackOutcome($encounter, self::DEFENDER, 'incapacitated', 1300, intendedOutcome: 'dead');
        $this->assertTrue($applied['changed']);
        $this->assertSame(BglEncounterDAO::STATE_APPLIED, $applied['encounter']['state']);
        $this->assertSame('victory', $applied['encounter']['result']);
        $this->assertSame('available', $applied['encounter']['loot_status']);
        $this->assertSame('incapacitated', $applied['encounter']['participants'][1]['applied_outcome']);
        $this->assertSame('dead', $applied['encounter']['participants'][1]['intended_outcome']);
        $this->assertSame(0, $this->holds(self::PLAYTHROUGH));
        $this->assertSame(0, $this->countLoot());

        $again = $this->encounters->advance(self::PLAYTHROUGH, self::SESSION, $encounter['encounter_key'], $encounter['outcome_operation_id'], BglEncounterDAO::GATE_DISPATCH, 1400);
        $this->assertSame('closed', $again['reason']);
        $this->assertSame('available', $this->encounters->nextLoot(self::PLAYTHROUGH, self::SESSION)['loot_status']);
        $this->assertNull($this->encounters->nextLoot(self::PLAYTHROUGH, self::OTHER_SESSION));
        $loot = $this->encounters->reserveLoot(self::PLAYTHROUGH, self::SESSION, $encounter['encounter_key'], 2000, [[
            'source_character_id' => self::DEFENDER,
            'recipient_character_id' => self::AGGRESSOR,
            'item_key' => 'Skyrim.esm:00012EB7',
            'count' => 2,
        ]]);
        $this->assertSame(BglEncounterDAO::STATE_LOOT_PENDING, $loot['encounter']['state']);
        $this->assertSame($loot['encounter']['loot_operation_id'], $this->encounters->nextLoot(self::PLAYTHROUGH, self::SESSION)['loot_operation_id']);
        $this->assertNotSame($encounter['outcome_operation_id'], $loot['encounter']['loot_operation_id']);
        $this->assertSame(2, $this->holds(self::PLAYTHROUGH));
        $short = $this->ackLoot($loot['encounter'], 'applied', 1, 2100);
        $this->assertSame('unexpected_count', $short['reason']);
        $this->assertSame(BglEncounterDAO::STATE_LOOT_PENDING, $short['encounter']['state']);
        $this->assertSame(0, $short['encounter']['loot'][0]['applied_count']);

        $done = $this->ackLoot($loot['encounter'], 'applied', 2, 2200);
        $this->assertSame(BglEncounterDAO::STATE_COMPLETE, $done['encounter']['state']);
        $this->assertSame('complete', $done['encounter']['loot_status']);
        $this->assertSame(2, $done['encounter']['loot'][0]['applied_count']);
        $this->assertNull($this->encounters->nextLoot(self::PLAYTHROUGH, self::SESSION));
        $this->assertSame(0, $this->holds(self::PLAYTHROUGH));
        $this->assertSame('victory', $done['encounter']['result']);
    }

    public function testPartialAndUnknownLootReceiptsStopFurtherTransfer(): void
    {
        foreach (['partial' => 1, 'unknown' => null] as $status => $count) {
            $encounter = $this->apply(1000);
            $key = $encounter['encounter_key'];
            $item = 'skyrim.esm:0001397e';
            $loot = $this->encounters->reserveLoot(self::PLAYTHROUGH, self::SESSION, $key, 1100, [[
                'source_character_id' => self::DEFENDER, 'recipient_character_id' => self::AGGRESSOR, 'item_key' => $item, 'count' => 2,
            ]])['encounter'];
            $ack = fn (): array => $this->encounters->acknowledgeLoot(
                self::PLAYTHROUGH, self::SESSION, $key, $loot['loot_operation_id'], BglEncounterDAO::GATE_STOP_LOOT,
                self::DEFENDER, self::AGGRESSOR, $item, $status, $count, 1200,
            );
            $stopped = $ack();
            $this->assertSame('not_available', $stopped['encounter']['loot_status']);
            $this->assertSame('victory', $stopped['encounter']['result']);
            $this->assertNull($this->encounters->nextLoot(self::PLAYTHROUGH, self::SESSION));
            $this->assertFalse($ack()['changed']);
            $stored = $this->schema->connection->fetchAssociative(
                'SELECT status, detail FROM core_bgl_encounter_receipt WHERE operation_id = ?', [$loot['loot_operation_id']]
            );
            $this->assertSame(['status' => $status, 'detail' => $count === null ? 'unknown' : (string) $count], $stored);
        }
    }

    public function testDeclinedLootIsNotOfferedAgainAndCanBeRewound(): void
    {
        $encounter = $this->apply(1000);
        $key = $encounter['encounter_key'];
        $this->assertNotNull($this->encounters->nextLoot(self::PLAYTHROUGH, self::SESSION));
        $decision = $this->encounters->declineLoot(self::PLAYTHROUGH, self::SESSION, $key, 1200);
        $this->assertSame('not_available', $decision['encounter']['loot_status']);
        $this->assertSame('victory', $decision['encounter']['result']);
        $this->assertNull($this->encounters->nextLoot(self::PLAYTHROUGH, self::SESSION));
        $this->assertSame(0, $this->countLoot());
        PlaythroughDAO::recordSave(self::PLAYTHROUGH, 1100, 5, self::SESSION);
        $this->assertSame($key, $this->encounters->nextLoot(self::PLAYTHROUGH, self::SESSION)['encounter_key']);
    }

    public function testOneParticipantCannotBeHeldByTwoEncounters(): void
    {
        $this->reserve(self::PLAYTHROUGH, self::AGGRESSOR, self::DEFENDER, 1000);
        $overlap = $this->reserve(self::PLAYTHROUGH, self::DEFENDER, self::OTHER_DEFENDER, 1000);
        $this->assertSame('participant_busy', $overlap['reason']);
        $this->assertSame(2, $this->holds(self::PLAYTHROUGH));

        $this->activate(self::OTHER_PLAYTHROUGH);
        $other = $this->reserve(self::OTHER_PLAYTHROUGH, self::AGGRESSOR, self::DEFENDER, 1000);
        $this->assertSame(BglEncounterDAO::ACCEPTED, $other['outcome']);
        $this->assertSame(2, $this->holds(self::OTHER_PLAYTHROUGH));
        $this->assertSame(2, $this->holds(self::PLAYTHROUGH));
    }

    public function testEncounterBindingsResolveNormalAndLightActorsAndRefuseAmbiguity(): void
    {
        (new \Chim\Managers\ReferenceResolver\LoadOrderSynchronizer())->synchronize([
            ['name' => 'Skyrim.esm', 'compile_index' => 0],
            ['name' => 'Fixture.esl', 'small_file_compile_index' => 1],
        ], new \DateTimeImmutable());
        $add = function (int $npc, string $plugin, string $refid): void {
            $this->schema->connection->insert('core_npc_actor', [
                'character_id' => $npc, 'plugin' => $plugin, 'refid' => $refid, 'name' => 'Fixture NPC',
            ]);
        };
        $add(self::AGGRESSOR, 'skyrim.esm', '0001A67E');
        $add(self::DEFENDER, 'fixture.esl', '00000ABC');
        $manager = \Chim\Managers\BglManager\BglManager::createDefault();
        $this->assertSame([], $manager->encounterCandidates(self::PLAYTHROUGH, self::AGGRESSOR));
        foreach ([self::AGGRESSOR, self::DEFENDER] as $id) {
            $this->schema->connection->executeStatement(
                'UPDATE core_npc SET metadata = CAST(:metadata AS JSONB) WHERE character_id = :id',
                ['id' => $id, 'metadata' => json_encode([
                    'active' => true,
                    'settings' => ['bgl.enabled' => true, 'bgl.encounter.participate' => true, 'bgl.encounter.initiate' => $id === self::AGGRESSOR],
                ], JSON_THROW_ON_ERROR)],
            );
        }
        $config = new \Chim\Managers\ConfigManager\ConfigManager();
        $effective = $config->effectiveValuesForCharacter(self::AGGRESSOR, ...\Chim\Managers\ConfigManager\ConfigManager::BGL_ENCOUNTER_PREFERENCES);
        foreach (\Chim\Managers\ConfigManager\ConfigManager::BGL_ENCOUNTER_PREFERENCES as $key) {
            $this->assertSame(in_array($key, ['bgl.encounter.participate', 'bgl.encounter.initiate'], true), $effective[$key], $key);
        }
        $this->assertTrue($config->getForCharacter(\Chim\Managers\ConfigManager\ConfigManager::BGL_ENCOUNTER_INITIATE, self::AGGRESSOR));
        $this->assertSame([self::AGGRESSOR, self::DEFENDER], $manager->encounterCandidates(self::PLAYTHROUGH, self::AGGRESSOR));
        $this->assertSame([], $manager->encounterCandidates(self::PLAYTHROUGH, self::DEFENDER));
        $this->assertSame([
            self::AGGRESSOR => ['plugin' => 'skyrim.esm', 'refid' => '0001A67E', 'rid' => '0001A67E'],
            self::DEFENDER => ['plugin' => 'fixture.esl', 'refid' => '00000ABC', 'rid' => 'FE001ABC'],
        ], $manager->encounterBindings([self::AGGRESSOR, self::DEFENDER]));
        $this->assertNull($manager->encounterBindings([self::OTHER_DEFENDER]));
        $this->assertNull($manager->encounterBindings([self::AGGRESSOR, self::AGGRESSOR]));
        $add(self::AGGRESSOR, 'skyrim.esm', '0001A67F');
        $this->assertNull($manager->encounterBindings([self::AGGRESSOR]));
    }

    public function testDispatchRetriesOnlyTheActorWhoseReceiptWasMissing(): void
    {
        $reserved = $this->reserve(self::PLAYTHROUGH, self::AGGRESSOR, self::DEFENDER, 1000)['encounter'];
        $ids = [self::AGGRESSOR => '0001A67E', self::DEFENDER => '000A2C94'];
        $ledgerId = $reserved['outcome_operation_id'];
        $key = $reserved['encounter_key'];
        $this->encounters->advance(self::PLAYTHROUGH, self::SESSION, $key, $ledgerId, BglEncounterDAO::GATE_RESOLVE, 1000);
        $this->assertSame($key, $this->encounters->nextOutcome(self::PLAYTHROUGH, self::SESSION)['encounter_key']);
        $this->assertNull($this->encounters->nextOutcome(self::PLAYTHROUGH, self::OTHER_SESSION));
        $calls = [];
        $broker = new \Chim\Managers\BglManager\BglEncounterBroker(
            static function (string $method, array $params) use (&$calls): array {
                $calls[] = [$params['actor']['refid'], $params['operation_id']];
                if (count($calls) === 2) {
                    throw new \Chim\Managers\GameRpc\GameTimeoutException('Missing fixture receipt');
                }

                return array_intersect_key($params, array_flip(['playthrough_id', 'session_id', 'operation_id', 'actor', 'other', 'observation_id'])) + [
                    'gamets' => 1100,
                    'intended_outcome' => $params['outcome'], 'applied_outcome' => $params['outcome'],
                    'status' => 'applied', 'reason' => null, 'dead' => false,
                    'downgraded' => false, 'repeat' => count($calls) === 3, 'mutated' => false,
                ];
            },
            static fn (): array => ['playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::SESSION, 'gamets' => 1100],
            static fn (): array => array_values(array_map(
                static fn (string $rid): array => ['plugin' => 'skyrim.esm', 'refid' => $rid, 'rid' => $rid], $ids
            )),
        );
        $first = $broker->dispatchOutcomes($this->encounters, self::PLAYTHROUGH, self::SESSION, $key, $ledgerId, $ids);
        $this->assertSame('unavailable', $first['state']);
        $this->assertSame(BglEncounterDAO::STATE_APPLYING, $this->stateOf($reserved));
        $second = $broker->dispatchOutcomes($this->encounters, self::PLAYTHROUGH, self::SESSION, $key, $ledgerId, $ids);
        $this->assertSame(BglEncounterDAO::STATE_APPLIED, $second['encounter']['state']);
        $this->assertCount(3, $calls);
        $this->assertNotSame($calls[0][1], $calls[1][1]);
        $this->assertSame($calls[1], $calls[2]);
    }

    public function testDuplicateAcknowledgementIsIdempotent(): void
    {
        $encounter = $this->applying();
        $first = $this->ackOutcome($encounter, self::AGGRESSOR, 'unhurt', 1200);
        $again = $this->ackOutcome($encounter, self::AGGRESSOR, 'unhurt', 1800);
        $conflict = $this->ackOutcome($encounter, self::AGGRESSOR, 'unhurt', 1800, intendedOutcome: 'escaped');
        $this->assertSame('unexpected_outcome', $conflict['reason']);
        $this->assertFalse($again['changed']);
        $this->assertSame($first['encounter']['state'], $again['encounter']['state']);
        $this->assertSame(1, $this->countEncounters("subject_key = '" . self::AGGRESSOR . "'"));
        $this->assertSame($this->transitions($encounter), $this->transitions($again['encounter']));
    }

    public function testStaleAndCrossedAcknowledgementsDoNotAdvance(): void
    {
        $encounter = $this->applying();
        $before = $this->evidence();
        $staleOperation = $this->ackOutcome($encounter, self::AGGRESSOR, 'unhurt', 1200, '33333333-3333-4333-8333-333333333333');
        $earlyGate = $this->encounters->acknowledgeOutcome(
            self::PLAYTHROUGH,
            self::SESSION,
            $encounter['encounter_key'],
            $encounter['outcome_operation_id'],
            BglEncounterDAO::GATE_APPLY_OUTCOME,
            self::AGGRESSOR,
            'applied',
            'unhurt',
            'unhurt',
            900
        );
        $crossedStatus = $this->encounters->acknowledgeOutcome(
            self::PLAYTHROUGH,
            self::SESSION,
            $encounter['encounter_key'],
            $encounter['outcome_operation_id'],
            BglEncounterDAO::GATE_APPLY_OUTCOME,
            self::AGGRESSOR,
            'failed',
            'unhurt',
            null,
            1200
        );
        $crossedOutcome = $this->encounters->acknowledgeOutcome(
            self::PLAYTHROUGH,
            self::SESSION,
            $encounter['encounter_key'],
            $encounter['outcome_operation_id'],
            BglEncounterDAO::GATE_APPLY_OUTCOME,
            self::AGGRESSOR,
            'applied',
            'dead',
            'dead',
            1200
        );
        $this->assertSame(['stale_operation', 'stale_gamets', 'crossed', 'unexpected_outcome'], [
            $staleOperation['reason'],
            $earlyGate['reason'],
            $crossedStatus['reason'],
            $crossedOutcome['reason'],
        ]);
        $this->assertSame($before, $this->evidence());
        $this->assertSame(BglEncounterDAO::STATE_APPLYING, $this->stateOf($encounter));

        $this->setSession(self::PLAYTHROUGH, self::OTHER_SESSION);
        $newSession = $this->encounters->advance(self::PLAYTHROUGH, self::OTHER_SESSION, $encounter['encounter_key'], $encounter['outcome_operation_id'], BglEncounterDAO::GATE_DISPATCH, 1300);
        $oldSession = $this->encounters->advance(self::PLAYTHROUGH, self::SESSION, $encounter['encounter_key'], $encounter['outcome_operation_id'], BglEncounterDAO::GATE_DISPATCH, 1300);
        $this->assertSame(['stale_session', 'stale_session'], [$newSession['reason'], $oldSession['reason']]);
        $this->assertSame($before, $this->evidence());
        $this->assertSame(BglEncounterDAO::STATE_APPLYING, $this->stateOf($encounter));
    }

    public function testFailureReleasesWithoutNativeSuccess(): void
    {
        $encounter = $this->applying();
        $failed = $this->encounters->acknowledgeOutcome(
            self::PLAYTHROUGH,
            self::SESSION,
            $encounter['encounter_key'],
            $encounter['outcome_operation_id'],
            BglEncounterDAO::GATE_FAIL_OUTCOME,
            self::DEFENDER,
            'failed',
            'incapacitated',
            null,
            1500
        );
        $this->assertSame(BglEncounterDAO::STATE_FAILED, $failed['encounter']['state']);
        $this->assertNull($failed['encounter']['result']);
        $this->assertSame('locked', $failed['encounter']['loot_status']);
        $this->assertNull($failed['encounter']['participants'][1]['applied_outcome']);
        $this->assertNull($failed['encounter']['participants'][1]['applied_outcome']);
        $this->assertSame(0, $this->holds(self::PLAYTHROUGH));
        $this->assertSame(0, $this->countEncounters("status = 'applied'"));
        $this->assertSame(1, $this->countEncounters("status = 'failed'"));

        $loot = $this->encounters->reserveLoot(self::PLAYTHROUGH, self::SESSION, $encounter['encounter_key'], 1600, [[
            'source_character_id' => self::DEFENDER,
            'recipient_character_id' => self::AGGRESSOR,
            'item_key' => '00000f',
            'count' => 1,
        ]]);
        $this->assertSame('loot_unavailable', $loot['reason']);
        $repeat = $this->encounters->acknowledgeOutcome(
            self::PLAYTHROUGH,
            self::SESSION,
            $encounter['encounter_key'],
            $encounter['outcome_operation_id'],
            BglEncounterDAO::GATE_FAIL_OUTCOME,
            self::DEFENDER,
            'failed',
            'incapacitated',
            null,
            1700
        );
        $this->assertFalse($repeat['changed']);
        $this->assertSame(1, $this->countEncounters("status = 'failed'"));
        $replacement = $this->reserve(self::PLAYTHROUGH, self::AGGRESSOR, self::DEFENDER, 1800);
        $this->assertSame(BglEncounterDAO::ACCEPTED, $replacement['outcome']);
    }

    public function testRewindDropsFutureLootAndANewLoadCannotDispatch(): void
    {
        $applied = $this->apply(1000);
        $loot = $this->encounters->reserveLoot(self::PLAYTHROUGH, self::SESSION, $applied['encounter_key'], 5000, [[
            'source_character_id' => self::DEFENDER,
            'recipient_character_id' => self::AGGRESSOR,
            'item_key' => '00000f',
            'count' => 1,
        ]]);
        $this->ackLoot($loot['encounter'], 'applied', 1, 5100);
        $running = $this->reserve(self::PLAYTHROUGH, self::OTHER_AGGRESSOR, self::OTHER_DEFENDER, 2000);
        $running = $this->encounters->advance(self::PLAYTHROUGH, self::SESSION, $running['encounter']['encounter_key'], $running['encounter']['outcome_operation_id'], BglEncounterDAO::GATE_RESOLVE, 2000)['encounter'];
        $running = $this->encounters->advance(self::PLAYTHROUGH, self::SESSION, $running['encounter_key'], $running['outcome_operation_id'], BglEncounterDAO::GATE_DISPATCH, 2100)['encounter'];
        $this->assertSame(BglEncounterDAO::STATE_APPLYING, $running['state']);

        $this->activate(self::OTHER_PLAYTHROUGH);
        $kept = $this->reserve(self::OTHER_PLAYTHROUGH, self::AGGRESSOR, self::DEFENDER, 9000);
        $this->activate(self::PLAYTHROUGH);
        PlaythroughDAO::recordSave(self::PLAYTHROUGH, 6000, 5, self::SESSION);
        $this->assertSame(BglEncounterDAO::STATE_APPLYING, $this->stateOf($running));
        $this->assertSame(BglEncounterDAO::STATE_COMPLETE, $this->stateOf($applied));

        PlaythroughDAO::recordSave(self::PLAYTHROUGH, 1000, 5, self::SESSION);
        $this->assertSame(BglEncounterDAO::STATE_APPLIED, $this->stateOf($applied));
        $this->assertSame('available', $this->lootStatus($applied));
        $this->assertSame(0, $this->countLoot());
        $this->assertSame(0, $this->countEncounters("kind = 'loot'"));
        $this->assertSame(0, $this->futureEvidence(1000));
        $this->assertNull($this->stateOf($running));

        $reloaded = $this->reserve(self::PLAYTHROUGH, self::AGGRESSOR, self::DEFENDER, 3000)['encounter'];
        $reloaded = $this->encounters->advance(self::PLAYTHROUGH, self::SESSION, $reloaded['encounter_key'], $reloaded['outcome_operation_id'], BglEncounterDAO::GATE_RESOLVE, 3000);
        $reloaded = $this->encounters->advance(self::PLAYTHROUGH, self::SESSION, $reloaded['encounter']['encounter_key'], $reloaded['encounter']['outcome_operation_id'], BglEncounterDAO::GATE_DISPATCH, 3100);
        $this->assertSame(BglEncounterDAO::STATE_APPLYING, $reloaded['encounter']['state']);
        PlaythroughDAO::restoreLoad(self::PLAYTHROUGH, 3000, null, self::OTHER_SESSION);
        $this->assertSame(BglEncounterDAO::STATE_FAILED, $this->stateOf($reloaded['encounter']));
        $this->assertSame(0, $this->countEncounters("status = 'applied' AND encounter_id IN (SELECT encounter_id FROM core_bgl_encounter WHERE encounter_key = '{$reloaded['encounter']['encounter_key']}')"));
        $this->assertNull($this->resultOf($reloaded['encounter']));
        $dispatch = $this->encounters->advance(
            self::PLAYTHROUGH,
            self::OTHER_SESSION,
            $reloaded['encounter']['encounter_key'],
            $reloaded['encounter']['outcome_operation_id'],
            BglEncounterDAO::GATE_DISPATCH,
            3200
        );
        $this->assertSame('closed', $dispatch['reason']);
        $this->assertSame(BglEncounterDAO::STATE_FAILED, $this->stateOf($reloaded['encounter']));
        $this->assertSame(BglEncounterDAO::STATE_PENDING, $this->stateOf($kept['encounter']));
        $this->assertSame(2, $this->holds(self::OTHER_PLAYTHROUGH));
    }

    /**
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    private function reserve(string $playthrough, int $initiator, int $defender, int $gamets, string $defenderOutcome = 'incapacitated'): array
    {
        return $this->encounters->reserveOutcome($playthrough, self::SESSION, $gamets, $initiator, $defender, 'victory', 'aggressor', [
            ['character_id' => $initiator, 'side' => 'aggressor', 'intended_outcome' => 'unhurt'],
            ['character_id' => $defender, 'side' => 'defender', 'intended_outcome' => $defenderOutcome],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function applying(): array
    {
        $reserved = $this->reserve(self::PLAYTHROUGH, self::AGGRESSOR, self::DEFENDER, 1000);
        $this->assertSame(BglEncounterDAO::ACCEPTED, $reserved['outcome']);
        $key = $reserved['encounter']['encounter_key'];
        $operation = $reserved['encounter']['outcome_operation_id'];
        $this->encounters->advance(self::PLAYTHROUGH, self::SESSION, $key, $operation, BglEncounterDAO::GATE_RESOLVE, 1000);
        $dispatched = $this->encounters->advance(self::PLAYTHROUGH, self::SESSION, $key, $operation, BglEncounterDAO::GATE_DISPATCH, 1100);
        $this->assertSame(BglEncounterDAO::STATE_APPLYING, $dispatched['encounter']['state']);

        return $dispatched['encounter'];
    }

    /**
     * @return array<string, mixed>
     */
    private function apply(int $gamets): array
    {
        $reserved = $this->reserve(self::PLAYTHROUGH, self::AGGRESSOR, self::DEFENDER, $gamets);
        $encounter = $reserved['encounter'];
        $this->encounters->advance(self::PLAYTHROUGH, self::SESSION, $encounter['encounter_key'], $encounter['outcome_operation_id'], BglEncounterDAO::GATE_RESOLVE, $gamets);
        $this->encounters->advance(self::PLAYTHROUGH, self::SESSION, $encounter['encounter_key'], $encounter['outcome_operation_id'], BglEncounterDAO::GATE_DISPATCH, $gamets);
        $this->ackOutcome($encounter, self::AGGRESSOR, 'unhurt', $gamets);
        $applied = $this->ackOutcome($encounter, self::DEFENDER, 'incapacitated', $gamets);

        return $applied['encounter'];
    }

    /**
     * @param array<string, mixed> $encounter
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    private function ackOutcome(array $encounter, int $characterId, string $outcome, int $gamets, ?string $operationId = null, ?string $intendedOutcome = null): array
    {
        return $this->encounters->acknowledgeOutcome(
            self::PLAYTHROUGH,
            self::SESSION,
            $encounter['encounter_key'],
            $operationId ?? $encounter['outcome_operation_id'],
            BglEncounterDAO::GATE_APPLY_OUTCOME,
            $characterId,
            'applied',
            $intendedOutcome ?? $outcome,
            $outcome,
            $gamets
        );
    }

    /**
     * @param array<string, mixed> $encounter
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    private function ackLoot(array $encounter, string $status, int $count, int $gamets): array
    {
        return $this->encounters->acknowledgeLoot(
            self::PLAYTHROUGH,
            self::SESSION,
            $encounter['encounter_key'],
            $encounter['loot_operation_id'],
            BglEncounterDAO::GATE_APPLY_LOOT,
            self::DEFENDER,
            self::AGGRESSOR,
            $encounter['loot'][0]['item_key'],
            $status,
            $count,
            $gamets
        );
    }

    private function setSession(string $playthrough, string $session): void
    {
        $this->schema->connection->executeStatement(
            'UPDATE core_playthrough SET companion_comment_session = ? WHERE playthrough_id = ?',
            [$session, $playthrough]
        );
    }

    private function activate(string $playthrough): void
    {
        $this->schema->connection->executeStatement('UPDATE core_playthrough SET active = FALSE');
        $this->schema->connection->executeStatement(
            'UPDATE core_playthrough SET active = TRUE WHERE playthrough_id = ?',
            [$playthrough]
        );
    }

    private function holds(string $playthrough): int
    {
        return (int) $this->schema->connection->fetchOne(
            'SELECT COUNT(*) FROM core_bgl_encounter_hold WHERE playthrough_id = ?',
            [$playthrough]
        );
    }

    private function countEncounters(string $where): int
    {
        return (int) $this->schema->connection->fetchOne('SELECT COUNT(*) FROM core_bgl_encounter_receipt WHERE ' . $where);
    }

    private function countLoot(): int
    {
        return (int) $this->schema->connection->fetchOne('SELECT COUNT(*) FROM core_bgl_encounter_loot');
    }

    private function futureEvidence(int $gamets): int
    {
        return (int) $this->schema->connection->fetchOne(
            'SELECT (SELECT COUNT(*) FROM core_bgl_encounter_transition WHERE playthrough_id = ? AND gamets > ?) '
            . '+ (SELECT COUNT(*) FROM core_bgl_encounter_receipt WHERE playthrough_id = ? AND gamets > ?)',
            [self::PLAYTHROUGH, $gamets, self::PLAYTHROUGH, $gamets]
        );
    }

    /**
     * @param array<string, mixed> $encounter
     */
    private function transitions(array $encounter): int
    {
        return (int) $this->schema->connection->fetchOne(
            'SELECT COUNT(*) FROM core_bgl_encounter_transition t JOIN core_bgl_encounter e ON e.encounter_id = t.encounter_id WHERE e.encounter_key = ?',
            [$encounter['encounter_key']]
        );
    }

    /**
     * @return array{transitions: int, receipts: int, holds: int, loot: int}
     */
    private function evidence(): array
    {
        $connection = $this->schema->connection;

        return [
            'transitions' => (int) $connection->fetchOne('SELECT COUNT(*) FROM core_bgl_encounter_transition'),
            'receipts' => (int) $connection->fetchOne('SELECT COUNT(*) FROM core_bgl_encounter_receipt'),
            'holds' => (int) $connection->fetchOne('SELECT COUNT(*) FROM core_bgl_encounter_hold'),
            'loot' => (int) $connection->fetchOne('SELECT COUNT(*) FROM core_bgl_encounter_loot'),
        ];
    }

    /**
     * @param array<string, mixed> $encounter
     */
    private function stateOf(array $encounter): ?string
    {
        $state = $this->schema->connection->fetchOne(
            'SELECT state FROM core_bgl_encounter WHERE encounter_key = ?',
            [$encounter['encounter_key']]
        );

        return $state === false ? null : (string) $state;
    }

    /**
     * @param array<string, mixed> $encounter
     */
    private function lootStatus(array $encounter): string
    {
        return (string) $this->schema->connection->fetchOne(
            'SELECT loot_status FROM core_bgl_encounter WHERE encounter_key = ?',
            [$encounter['encounter_key']]
        );
    }

    /**
     * @param array<string, mixed> $encounter
     */
    private function resultOf(array $encounter): ?string
    {
        $result = $this->schema->connection->fetchOne(
            'SELECT result FROM core_bgl_encounter WHERE encounter_key = ?',
            [$encounter['encounter_key']]
        );

        return $result === null || $result === false ? null : (string) $result;
    }

    private function assertSqlState(string $sqlState, callable $write): void
    {
        try {
            $write();
        } catch (Throwable $caught) {
            $current = $caught;
            while ($current !== null) {
                if ($current instanceof \PDOException && (string) $current->getCode() === $sqlState) {
                    return;
                }
                if (method_exists($current, 'getSQLState') && $current->getSQLState() === $sqlState) {
                    return;
                }
                $current = $current->getPrevious();
            }
            throw $caught;
        }
        $this->fail('The ledger stored a row the migration must reject.');
    }
}
