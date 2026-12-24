<?php

/**
 * Tests the reservation of NPC schedule occurrences against PostgreSQL: one stable token per occurrence, strict owner
 * scope, at most one open occurrence per NPC, superseding by a schedule write, and what deferred, missed, rewound, a
 * native dispatch in the exact load session and an arrival after it mean.
 *
 * Both schedule tables are built by their own migrations in a temporary schema, not by the mappings, so their checks
 * and partial unique indexes are tested too. The schema is dropped after each test.
 */
declare(strict_types=1);

namespace Chim\Tests\ScheduleManager;

use Chim\Core\DbManager\Dao\NpcScheduleDAO;
use Chim\Core\DbManager\Dao\NpcScheduleOccurrenceDAO;
use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Managers\ScheduleManager\ScheduleClock;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NpcScheduleOccurrenceTest extends TestCase
{
    private const PLAYTHROUGH = '0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b';
    private const OTHER_PLAYTHROUGH = '1a2b3c4d-5e6f-4a1b-8c2d-3e4f5a6b7c8d';
    // The load session the active playthrough records, and one of an earlier or later load.
    private const SESSION = '6d1f0c3e-8a2b-4c5d-9e7f-1a2b3c4d5e6f';
    private const OTHER_SESSION = '7e2a1d4f-9b3c-4d6e-8f0a-2b3c4d5e6f7a';
    private const NPC = 12;
    private const OTHER_NPC = 47;

    // A visit arriving at 10:00 after an hour of travel, for two hours, at start offset 0.
    private const TRAVEL_STARTS = 3750000;
    private const ARRIVES = 4166667;
    private const ENDS = 5000000;

    private ?PostgresTestSchema $schema = null;
    private NpcScheduleDAO $schedules;
    private NpcScheduleOccurrenceDAO $occurrences;
    private int $locationId;

    /**
     * Builds both schedule tables with their migrations, an active playthrough, two active NPCs and a curated place.
     */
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
        foreach ([self::NPC => 'Lydia', self::OTHER_NPC => 'Faendal'] as $id => $name) {
            $connection->executeStatement(
                "INSERT INTO core_npc (character_id, canonical_name, metadata) VALUES (?, ?, '{\"active\": true}'::jsonb)",
                [$id, $name]
            );
        }
        $this->setSession(self::SESSION);
        $this->locationId = (int) $connection->fetchOne(
            "INSERT INTO core_location (kind, name, position_source, map_worldspace_id, source, created_at, updated_at) "
            . "VALUES ('curated', 'Riverwood Market', 'manual', 1, 'test', NOW(), NOW()) RETURNING location_id"
        );
        $this->schedules = new NpcScheduleDAO($connection);
        $this->occurrences = new NpcScheduleOccurrenceDAO($connection);
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * A due occurrence is reserved once, with the window it has now; asking again returns the same token and writes nothing.
     */
    public function testClaimReservesOneOccurrenceWithAStableToken(): void
    {
        $schedule = $this->createSchedule(600, 60, 120);

        $first = $this->claim($schedule, self::TRAVEL_STARTS + 50000);
        $again = $this->claim($schedule, self::ARRIVES);

        $this->assertSame(NpcScheduleOccurrenceDAO::ACCEPTED, $first['outcome']);
        $this->assertTrue($first['changed']);
        $occurrence = $first['occurrence'];
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $occurrence['token']);
        $this->assertSame(NpcScheduleOccurrenceDAO::STATE_RESERVED, $occurrence['state']);
        $this->assertSame([0, self::TRAVEL_STARTS, self::ARRIVES, self::ENDS, "curated:{$this->locationId}"], [
            $occurrence['day'], $occurrence['travel_starts_at'], $occurrence['arrives_at'], $occurrence['ends_at'], $occurrence['destination_key'],
        ]);
        $this->assertFalse($again['changed']);
        $this->assertSame($occurrence, $again['occurrence']);
        $this->assertCount(1, $this->occurrences->listForCharacter(self::PLAYTHROUGH, self::NPC));
    }

    public function testEncountersAndScheduledTravelCannotHoldTheSameNpc(): void
    {
        $schedule = $this->createSchedule(600, 60, 120);
        $encounters = new \Chim\Core\DbManager\Dao\BglEncounterDAO($this->schema->connection);
        $reserve = fn (int $gamets): array => $encounters->reserveOutcome(
            self::PLAYTHROUGH, self::SESSION, $gamets, self::NPC, self::OTHER_NPC, 'draw', 'none', [
                ['character_id' => self::NPC, 'side' => 'aggressor', 'intended_outcome' => 'unhurt'],
                ['character_id' => self::OTHER_NPC, 'side' => 'defender', 'intended_outcome' => 'unhurt'],
            ],
        );

        $held = $reserve(self::TRAVEL_STARTS);
        $this->assertSame('accepted', $held['outcome']);
        $this->assertSame('npc_busy', $this->claim($schedule, self::TRAVEL_STARTS + 50000)['reason']);

        $this->schema->connection->delete('core_bgl_encounter', ['encounter_key' => $held['encounter']['encounter_key']]);
        $this->assertSame('accepted', $this->claim($schedule, self::TRAVEL_STARTS + 50000)['outcome']);
        $this->assertSame('participant_scheduled', $reserve(self::ARRIVES)['reason']);
        $this->assertSame('accepted', $reserve(self::ENDS)['outcome']);
    }

    /**
     * Nothing is reserved before travel starts, from another revision, from an inactive playthrough or for a disabled schedule.
     */
    public function testClaimNeedsADueUsableRevision(): void
    {
        $schedule = $this->createSchedule(600, 60, 120);

        $early = $this->claim($schedule, self::TRAVEL_STARTS - 1);
        $this->assertSame('not_due', $early['reason']);
        $this->assertSame(self::TRAVEL_STARTS, $early['window']['travel_starts_at']);
        $this->assertSame('stale_revision', $this->occurrences->claim(self::PLAYTHROUGH, self::NPC, $schedule['schedule_id'], 2, self::ARRIVES, 0, self::SESSION)['reason']);
        $this->assertSame('not_found', $this->occurrences->claim(self::PLAYTHROUGH, self::OTHER_NPC, $schedule['schedule_id'], 1, self::ARRIVES, 0, self::SESSION)['reason']);

        $this->schema->connection->executeStatement('UPDATE core_playthrough SET active = FALSE');
        $this->assertSame('inactive_playthrough', $this->claim($schedule, self::ARRIVES)['reason']);
        $this->schema->connection->executeStatement('UPDATE core_playthrough SET active = TRUE WHERE playthrough_id = ?', [self::PLAYTHROUGH]);

        $disabled = $this->schedules->write(self::PLAYTHROUGH, self::NPC, $schedule['schedule_id'], ['enabled' => false] + $this->fields(600, 60, 120), 1);
        $this->assertSame('disabled', $this->claim($disabled['schedule'], self::ARRIVES)['reason']);
        $this->assertSame([], $this->occurrences->listForCharacter(self::PLAYTHROUGH, self::NPC));

        $this->expectException(InvalidArgumentException::class);
        $this->occurrences->claim(self::PLAYTHROUGH, self::NPC, $schedule['schedule_id'], 1, -1, 0, self::SESSION);
    }

    /**
     * A schedule write ends the open occurrence of the older revision in its own transaction; the new revision may then claim the same day.
     */
    public function testAWriteSupersedesTheOpenOccurrence(): void
    {
        $schedule = $this->createSchedule(600, 60, 120);
        $old = $this->claim($schedule, self::ARRIVES)['occurrence'];

        $renamed = $this->schedules->write(self::PLAYTHROUGH, self::NPC, $schedule['schedule_id'], ['name' => 'Market day'] + $this->fields(600, 60, 120), 1);
        $after = $this->occurrences->listForCharacter(self::PLAYTHROUGH, self::NPC);

        $this->assertSame(2, $renamed['schedule']['revision']);
        $this->assertSame([NpcScheduleOccurrenceDAO::STATE_CANCELLED, 'superseded'], [$after[0]['state'], $after[0]['cancel_reason']]);
        $this->assertSame('stale_revision', $this->claim($schedule, self::ARRIVES + 1)['reason']);
        $new = $this->claim($renamed['schedule'], self::ARRIVES + 1);
        $this->assertTrue($new['changed']);
        $this->assertSame([2, 0], [$new['occurrence']['revision'], $new['occurrence']['day']]);
        $this->assertNotSame($old['token'], $new['occurrence']['token']);
        $this->assertSame('not_found', $this->occurrences->defer(self::PLAYTHROUGH, self::OTHER_NPC, $new['occurrence']['token'], self::ARRIVES + 2, 'in_combat', self::SESSION)['reason']);
        $this->assertSame('closed', $this->occurrences->defer(self::PLAYTHROUGH, self::NPC, $old['token'], self::ARRIVES + 2, 'in_combat', self::SESSION)['reason']);
    }

    /**
     * An occurrence whose window ended unseen is missed when the NPC's next one is claimed; the database holds one open occurrence per NPC.
     */
    public function testOneOpenOccurrencePerNpc(): void
    {
        $morning = $this->createSchedule(600, 60, 120);
        // Arrives at 12:30, so its travel starts when the morning window ends: the two only touch.
        $noon = $this->createSchedule(750, 30, 60);
        $first = $this->claim($morning, self::ARRIVES)['occurrence'];

        $second = $this->claim($noon, self::ENDS);
        $byToken = array_column($this->occurrences->listForCharacter(self::PLAYTHROUGH, self::NPC), null, 'token');

        $this->assertTrue($second['changed']);
        $this->assertSame(NpcScheduleOccurrenceDAO::STATE_MISSED, $byToken[$first['token']]['state']);
        $this->assertSame(NpcScheduleOccurrenceDAO::STATE_RESERVED, $byToken[$second['occurrence']['token']]['state']);
        $this->assertSame(ScheduleClock::OUTCOME_MISSED, ScheduleClock::outcome($byToken[$first['token']], self::ENDS, null));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->schema->connection->executeStatement(
            'INSERT INTO core_npc_schedule_occurrence (token, playthrough_id, character_id, schedule_id, revision, day, kind, '
            . 'destination_location_id, destination_key, travel_starts_at, arrives_at, ends_at, claimed_at, state) '
            . "SELECT gen_random_uuid(), playthrough_id, character_id, schedule_id, revision, day + 1, kind, destination_location_id, "
            . "destination_key, travel_starts_at, arrives_at, ends_at, claimed_at, 'reserved' FROM core_npc_schedule_occurrence WHERE token = ?",
            [$first['token']]
        );
    }

    /**
     * A deferral keeps the window; once the window ended the occurrence is missed, never moved or made up.
     */
    public function testDeferredKeepsTheWindowUntilMissed(): void
    {
        $schedule = $this->createSchedule(600, 60, 120);
        $token = $this->claim($schedule, self::TRAVEL_STARTS)['occurrence']['token'];

        $deferred = $this->occurrences->defer(self::PLAYTHROUGH, self::NPC, $token, self::ARRIVES, 'not_loaded', self::SESSION);
        $repeat = $this->occurrences->defer(self::PLAYTHROUGH, self::NPC, $token, self::ARRIVES + 10, 'not_loaded', self::SESSION);
        $late = $this->occurrences->defer(self::PLAYTHROUGH, self::NPC, $token, self::ENDS, 'in_dialogue', self::SESSION);

        $this->assertSame([NpcScheduleOccurrenceDAO::STATE_DEFERRED, 'not_loaded', self::ARRIVES], [
            $deferred['occurrence']['state'], $deferred['occurrence']['defer_reason'], $deferred['occurrence']['deferred_at'],
        ]);
        $this->assertSame(self::ENDS, $deferred['occurrence']['ends_at']);
        $this->assertFalse($repeat['changed']);
        $this->assertSame('closed', $late['reason']);
        $this->assertSame(NpcScheduleOccurrenceDAO::STATE_MISSED, $late['occurrence']['state']);
        $this->assertSame('closed', $this->claim($schedule, self::ENDS - 1)['reason']);

        $this->expectException(InvalidArgumentException::class);
        $this->occurrences->defer(self::PLAYTHROUGH, self::NPC, $token, self::ARRIVES, 'busy', self::SESSION);
    }

    /**
     * Loading an older save, back before the reservation, cancels it as rewound; the same occurrence gets a new token.
     */
    public function testAnOlderLoadRewindsTheReservation(): void
    {
        $schedule = $this->createSchedule(600, 60, 120);
        $future = $this->claim($schedule, self::ARRIVES + 100000)['occurrence'];

        $replayed = $this->claim($schedule, self::ARRIVES);
        $byToken = array_column($this->occurrences->listForCharacter(self::PLAYTHROUGH, self::NPC), null, 'token');

        $this->assertTrue($replayed['changed']);
        $this->assertNotSame($future['token'], $replayed['occurrence']['token']);
        $this->assertSame([NpcScheduleOccurrenceDAO::STATE_CANCELLED, 'rewound'], [$byToken[$future['token']]['state'], $byToken[$future['token']]['cancel_reason']]);
        // The schedule itself is not part of saves and stays as written.
        $this->assertSame(1, $this->schedules->read(self::PLAYTHROUGH, self::NPC, $schedule['schedule_id'])['schedule']['revision']);
    }

    /**
     * Only a report with the token, of the exact owner and revision, in the session it was dispatched in and after that dispatch, marks it arrived.
     */
    public function testOnlyTheExactDispatchArrives(): void
    {
        $schedule = $this->createSchedule(600, 60, 120);
        $token = $this->claim($schedule, self::TRAVEL_STARTS + 1000)['occurrence']['token'];

        $dispatched = $this->dispatch($token, self::TRAVEL_STARTS + 2000);
        $again = $this->dispatch($token, self::TRAVEL_STARTS + 3000);
        $this->assertSame([NpcScheduleOccurrenceDAO::STATE_DISPATCHED, self::TRAVEL_STARTS + 2000], [
            $dispatched['occurrence']['state'], $dispatched['occurrence']['dispatched_at'],
        ]);
        $this->assertFalse($again['changed']);
        $this->assertSame(self::TRAVEL_STARTS + 2000, $again['occurrence']['dispatched_at']);
        $this->assertArrayNotHasKey('dispatch_session', $dispatched['occurrence']);
        $this->assertSame('dispatched', $this->occurrences->defer(self::PLAYTHROUGH, self::NPC, $token, self::ARRIVES, 'in_combat', self::SESSION)['reason']);
        // Reserving stays advisory: it reads the dispatched occurrence as still open and changes nothing.
        $held = $this->claim($schedule, self::ARRIVES);
        $this->assertSame([false, NpcScheduleOccurrenceDAO::STATE_DISPATCHED], [$held['changed'], $held['occurrence']['state']]);

        $this->assertSame('not_found', $this->occurrences->recordNativeArrival(self::PLAYTHROUGH, self::OTHER_NPC, $token, self::SESSION, 1, self::ARRIVES, self::ARRIVES)['reason']);
        $this->assertSame('inactive_playthrough', $this->occurrences->recordNativeArrival(self::OTHER_PLAYTHROUGH, self::NPC, $token, self::SESSION, 1, self::ARRIVES, self::ARRIVES)['reason']);
        $this->assertSame('stale_revision', $this->arrive($token, self::ARRIVES, self::ARRIVES, revision: 2)['reason']);
        // Before the dispatch, or later than the report itself.
        $this->assertSame('outside_window', $this->arrive($token, self::TRAVEL_STARTS + 1999, self::ARRIVES)['reason']);
        $this->assertSame('outside_window', $this->arrive($token, self::ARRIVES, self::ARRIVES - 1)['reason']);
        $this->assertSame(NpcScheduleOccurrenceDAO::STATE_DISPATCHED, $this->occurrences->listForCharacter(self::PLAYTHROUGH, self::NPC)[0]['state']);

        $arrived = $this->arrive($token, self::ARRIVES, self::ARRIVES + 10);

        $this->assertSame([NpcScheduleOccurrenceDAO::STATE_ARRIVED, self::ARRIVES], [$arrived['occurrence']['state'], $arrived['occurrence']['arrived_at']]);
        $this->assertSame(ScheduleClock::OUTCOME_COMPLETED, ScheduleClock::outcome($arrived['occurrence'], self::ENDS, $arrived['occurrence']['arrived_at']));
        $this->assertSame('closed', $this->arrive($token, self::ARRIVES, self::ARRIVES + 20)['reason']);
        $this->assertSame('closed', $this->dispatch($token, self::ARRIVES + 20)['reason']);
        $this->assertSame('closed', $this->claim($schedule, self::ARRIVES + 1)['reason']);
    }

    /** An earlier save restores authored schedules without carrying later progress or authority from the old session. */
    public function testEarlierSaveRestoresScheduleAndFencesDelayedArrival(): void
    {
        $schedule = $this->createSchedule(600, 60, 120);
        PlaythroughDAO::recordSave(self::PLAYTHROUGH, self::TRAVEL_STARTS, 5, self::SESSION);
        $token = $this->claim($schedule, self::TRAVEL_STARTS)['occurrence']['token'];
        $this->assertSame('dispatched', $this->dispatch($token, self::TRAVEL_STARTS)['occurrence']['state']);
        $this->assertSame('arrived', $this->arrive($token, self::ARRIVES, self::ARRIVES)['occurrence']['state']);
        PlaythroughDAO::recordSave(self::PLAYTHROUGH, self::ARRIVES, 5, self::SESSION);

        PlaythroughDAO::restoreLoad(self::OTHER_PLAYTHROUGH, self::ARRIVES, session: self::OTHER_SESSION);
        PlaythroughDAO::restoreLoad(self::PLAYTHROUGH, self::ARRIVES, session: self::OTHER_SESSION);
        $this->assertSame('arrived', $this->occurrences->listForCharacter(self::PLAYTHROUGH, self::NPC)[0]['state']);

        PlaythroughDAO::restoreLoad(self::PLAYTHROUGH, self::TRAVEL_STARTS, session: self::OTHER_SESSION);
        $this->assertSame([], $this->occurrences->listForCharacter(self::PLAYTHROUGH, self::NPC));
        $replacement = $this->occurrences->claim(self::PLAYTHROUGH, self::NPC, $schedule['schedule_id'], 1, self::TRAVEL_STARTS, 0, self::OTHER_SESSION)['occurrence'];
        $this->assertNotSame($token, $replacement['token']);
        $this->assertSame('stale_session', $this->claim($schedule, self::TRAVEL_STARTS)['reason']);
        $this->assertSame('stale_session', $this->occurrences->defer(
            self::PLAYTHROUGH, self::NPC, $replacement['token'], self::TRAVEL_STARTS, 'in_combat', self::SESSION
        )['reason']);
        $this->assertSame('stale_session', $this->dispatch($replacement['token'], self::TRAVEL_STARTS)['reason']);
        $this->assertSame('stale_session', $this->arrive($token, self::ARRIVES, self::ARRIVES)['reason']);
        $this->assertSame('reserved', $this->occurrences->listForCharacter(self::PLAYTHROUGH, self::NPC)[0]['state']);
    }

    /**
     * A reserved or deferred occurrence was never issued to the game, so no report can make it arrive, whatever it carries.
     */
    public function testAReservedOccurrenceCannotArrive(): void
    {
        $schedule = $this->createSchedule(600, 60, 120);
        $token = $this->claim($schedule, self::TRAVEL_STARTS)['occurrence']['token'];

        $reserved = $this->arrive($token, self::ARRIVES, self::ARRIVES);
        $this->occurrences->defer(self::PLAYTHROUGH, self::NPC, $token, self::ARRIVES, 'not_loaded', self::SESSION);
        $deferred = $this->arrive($token, self::ARRIVES + 1, self::ARRIVES + 1);

        $this->assertSame(['not_dispatched', NpcScheduleOccurrenceDAO::STATE_RESERVED], [$reserved['reason'], $reserved['occurrence']['state']]);
        $this->assertSame(['not_dispatched', NpcScheduleOccurrenceDAO::STATE_DEFERRED], [$deferred['reason'], $deferred['occurrence']['state']]);
        // A dispatch at a game time before the deferral is a rewind: the occurrence is cancelled, never dispatched.
        $this->assertSame('closed', $this->dispatch($token, self::ARRIVES - 1)['reason']);
        $occurrence = $this->occurrences->listForCharacter(self::PLAYTHROUGH, self::NPC)[0];
        $this->assertSame([NpcScheduleOccurrenceDAO::STATE_CANCELLED, 'rewound', null], [
            $occurrence['state'], $occurrence['cancel_reason'], $occurrence['dispatched_at'],
        ]);
    }

    /**
     * Dispatch and arrival need the load session the playthrough records now; an older or another one fails closed and writes nothing.
     */
    public function testDispatchAndArrivalNeedTheExactCurrentSession(): void
    {
        $schedule = $this->createSchedule(600, 60, 120);
        $token = $this->claim($schedule, self::TRAVEL_STARTS)['occurrence']['token'];

        $this->assertSame('stale_session', $this->dispatch($token, self::TRAVEL_STARTS + 10, self::OTHER_SESSION)['reason']);
        $this->assertSame(NpcScheduleOccurrenceDAO::STATE_RESERVED, $this->occurrences->listForCharacter(self::PLAYTHROUGH, self::NPC)[0]['state']);
        $this->dispatch($token, self::TRAVEL_STARTS + 10);

        // Another session, even while the current one is still recorded.
        $this->assertSame('stale_session', $this->arrive($token, self::ARRIVES, self::ARRIVES, self::OTHER_SESSION)['reason']);

        // A load records a new session: the old one is refused, and the new one never takes over the old dispatch.
        $this->setSession(self::OTHER_SESSION);
        $old = $this->arrive($token, self::ARRIVES, self::ARRIVES);
        $new = $this->arrive($token, self::ARRIVES, self::ARRIVES, self::OTHER_SESSION);
        $redispatch = $this->dispatch($token, self::ARRIVES, self::OTHER_SESSION);

        $this->assertSame('stale_session', $old['reason']);
        $this->assertArrayNotHasKey('occurrence', $old);
        $this->assertSame(['stale_session', NpcScheduleOccurrenceDAO::STATE_DISPATCHED], [$new['reason'], $new['occurrence']['state']]);
        $this->assertSame('stale_session', $redispatch['reason']);

        // No session recorded at all fails closed too.
        $this->setSession(null);
        $this->assertSame('stale_session', $this->arrive($token, self::ARRIVES, self::ARRIVES)['reason']);
        $occurrence = $this->occurrences->listForCharacter(self::PLAYTHROUGH, self::NPC)[0];
        $this->assertSame([NpcScheduleOccurrenceDAO::STATE_DISPATCHED, null], [$occurrence['state'], $occurrence['arrived_at']]);

        $this->expectException(InvalidArgumentException::class);
        $this->arrive($token, self::ARRIVES, self::ARRIVES, strtoupper(self::SESSION));
    }

    /**
     * The last game time of the window still counts when reported then; a report at ends_at is late, so the occurrence is missed.
     */
    public function testTheWindowCloseIsTheLastArrival(): void
    {
        $schedule = $this->createSchedule(600, 60, 120);
        $onTime = $this->claim($schedule, self::TRAVEL_STARTS)['occurrence']['token'];
        $this->dispatch($onTime, self::ARRIVES);

        $last = $this->arrive($onTime, self::ENDS - 1, self::ENDS - 1);
        $this->assertSame([NpcScheduleOccurrenceDAO::STATE_ARRIVED, self::ENDS - 1], [$last['occurrence']['state'], $last['occurrence']['arrived_at']]);

        // The next day's occurrence: arrived inside its window, but reported only once it ended.
        $day = WorldManager::GAMETS_PER_DAY;
        $late = $this->claim($schedule, self::TRAVEL_STARTS + $day)['occurrence']['token'];
        $this->dispatch($late, self::ARRIVES + $day);
        $reported = $this->arrive($late, self::ENDS + $day - 1, self::ENDS + $day);

        $this->assertSame('closed', $reported['reason']);
        $this->assertSame([NpcScheduleOccurrenceDAO::STATE_MISSED, null], [$reported['occurrence']['state'], $reported['occurrence']['arrived_at']]);
        $this->assertSame(ScheduleClock::OUTCOME_MISSED, ScheduleClock::outcome($reported['occurrence'], self::ENDS + $day, null));
        $this->assertSame('closed', $this->dispatch($late, self::ENDS + $day - 1)['reason']);
    }

    /**
     * However often a load rewinds, an NPC keeps its open occurrence and at most MAX_CLOSED_PER_CHARACTER closed ones.
     */
    public function testClosedOccurrencesAreBounded(): void
    {
        $schedule = $this->createSchedule(600, 60, 120);
        for ($gamets = self::ENDS - 1; $gamets > self::ENDS - 61; $gamets--) {
            $this->claim($schedule, $gamets);
        }

        $count = (int) $this->schema->connection->fetchOne('SELECT COUNT(*) FROM core_npc_schedule_occurrence');

        $this->assertSame(NpcScheduleOccurrenceDAO::MAX_CLOSED_PER_CHARACTER + 1, $count);
    }

    /**
     * Writes an enabled schedule of the NPC to the curated place and returns it.
     *
     * @return array<string, mixed>
     */
    private function createSchedule(int $arrive, int $travel, int $duration): array
    {
        $result = $this->schedules->write(self::PLAYTHROUGH, self::NPC, null, $this->fields($arrive, $travel, $duration), null);
        $this->assertSame(NpcScheduleDAO::ACCEPTED, $result['outcome'], $result['reason'] ?? '');

        return $result['schedule'];
    }

    /**
     * Records the native dispatch of revision 1 of the NPC's occurrence at $gamets, in the current session unless another is given.
     *
     * @return array<string, mixed>
     */
    private function dispatch(string $token, int $gamets, string $session = self::SESSION): array
    {
        return $this->occurrences->recordNativeDispatch(self::PLAYTHROUGH, self::NPC, $token, $session, 1, $gamets);
    }

    /**
     * Records a native arrival report of the NPC's occurrence, in the current session and at revision 1 unless others are given.
     *
     * @return array<string, mixed>
     */
    private function arrive(string $token, int $arrivedAt, int $gamets, string $session = self::SESSION, int $revision = 1): array
    {
        return $this->occurrences->recordNativeArrival(self::PLAYTHROUGH, self::NPC, $token, $session, $revision, $arrivedAt, $gamets);
    }

    /**
     * Records $session as the playthrough's current load session, as a load would; null records none.
     */
    private function setSession(?string $session): void
    {
        $this->schema->connection->executeStatement(
            'UPDATE core_playthrough SET companion_comment_session = ? WHERE playthrough_id = ?',
            [$session, self::PLAYTHROUGH]
        );
    }

    /**
     * Claims the occurrence of the schedule's revision due at $gamets, at start offset 0.
     *
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>
     */
    private function claim(array $schedule, int $gamets): array
    {
        return $this->occurrences->claim(self::PLAYTHROUGH, self::NPC, $schedule['schedule_id'], $schedule['revision'], $gamets, 0, self::SESSION);
    }

    /**
     * Returns the seven fields of a visit to the curated place.
     *
     * @return array<string, mixed>
     */
    private function fields(int $arrive, int $travel, int $duration): array
    {
        return [
            'name' => 'Market',
            'kind' => 'visit',
            'destination_location_id' => $this->locationId,
            'arrive_minute' => $arrive,
            'travel_minutes' => $travel,
            'duration_minutes' => $duration,
            'enabled' => true,
        ];
    }
}
