<?php

/**
 * Tests the Background Life roster, position samples, their timeline and the bgl-track worker on PostgreSQL.
 */
declare(strict_types=1);

namespace Chim\Tests\BglManager;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\BglRun;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\BglManager\BglManager;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\BglManager\BglPositionResolver;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Chim\Workers\BglTrack\BglTrackWorker;
use Chim\Workers\WorkerLimits;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BglManagerTest extends TestCase
{
    private const PLAYTHROUGH = WorkerDatabase::PLAYTHROUGH;
    private const HOUR = BglPositionResolver::GAMETS_PER_HOUR;
    private const LYDIA = '000A2C94';
    private const FARENGAR = '00013BBB';
    private const IDLE = '00013B9C';

    private ?WorkerDatabase $database = null;
    private BglManager $manager;
    /** @var array<string, int> */
    private array $npcs = [];

    /**
     * Creates a schema with Skyrim.esm loaded, Tamriel and Whiterun in the catalog, and three NPCs: two on the roster.
     */
    protected function setUp(): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            self::markTestSkipped('PostgreSQL is not available.');
        }
        (new LoadOrderSynchronizer())->synchronize([['name' => 'Skyrim.esm', 'compile_index' => 0]], new DateTimeImmutable());
        $connection = $this->database->connection;
        $connection->executeStatement(
            "INSERT INTO core_worldspace (worldspace_id, plugin, baseid, uses_parent_map, map_worldspace_id, created_at, updated_at) "
            . "VALUES (1, 'skyrim.esm', '0000003C', FALSE, 1, NOW(), NOW())"
        );
        $connection->executeStatement(
            "INSERT INTO core_location (location_id, kind, plugin, baseid, name, keywords, tags, map_worldspace_id, map_x, map_y, "
            . "position_source, source, created_at, updated_at) VALUES (10, 'game', 'skyrim.esm', '00018A56', 'Whiterun', '[]', '[]', 1, "
            . "20000, -10000, 'map_marker', 'game', NOW(), NOW())"
        );
        foreach (['Lydia' => self::LYDIA, 'Farengar' => self::FARENGAR, 'Idle' => self::IDLE] as $name => $refid) {
            $id = Npc::registerActor(0, $name, 'skyrim.esm', $refid, null, null, null, null, null)['character_id'];
            Npc::activate($id, 'manual');
            $this->npcs[$name] = $id;
        }
        $this->setNpc($this->npcs['Lydia'], ['bgl.enabled' => true, 'bgl.control' => 'drive', 'bgl.relation' => 'companion']);
        $this->setNpc($this->npcs['Farengar'], ['bgl.enabled' => '1']);
        $this->setNpc($this->npcs['Idle'], ['bgl.enabled' => false]);
        $this->manager = BglManager::createDefault();
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * The roster holds only active NPCs whose own setting is on, with their actors and resolved modes.
     */
    public function testRosterComesFromNpcSettings(): void
    {
        $roster = $this->manager->roster();

        self::assertSame(['Lydia', 'Farengar'], array_column($roster, 'name'));
        self::assertSame([['plugin' => 'skyrim.esm', 'refid' => self::LYDIA]], $roster[0]['actors']);
        self::assertSame(['standard', 'drive', 'companion'], [$roster[0]['schedule'], $roster[0]['control'], $roster[0]['relation']]);
        self::assertSame(['standard', 'observe', 'detached'], [$roster[1]['schedule'], $roster[1]['control'], $roster[1]['relation']]);
    }

    /**
     * The game's cosave copy is compared by plugin + refid, ignoring case; the server's list wins.
     */
    public function testMirrorDifferences(): void
    {
        $differences = $this->manager->compareMirror(
            [['plugin' => 'Skyrim.esm', 'refid' => '000a2c94'], ['plugin' => 'Skyrim.esm', 'refid' => self::IDLE]],
            $this->manager->roster()
        );

        self::assertSame([['plugin' => 'skyrim.esm', 'refid' => self::FARENGAR]], $differences['added']);
        self::assertSame([['plugin' => 'Skyrim.esm', 'refid' => self::IDLE]], $differences['removed']);

        $this->expectException(InvalidArgumentException::class);
        $this->manager->compareMirror([['plugin' => 'Skyrim.esm', 'refid' => 'not hex']], []);
    }

    /**
     * A sample is stored raw and resolved; samples of unknown or non-roster actors, or without a worldspace outdoors, are refused alone.
     */
    public function testRecordsAndResolvesSamples(): void
    {
        $summary = $this->manager->recordPositions(self::PLAYTHROUGH, 'package', [
            $this->sample(self::LYDIA, 5 * self::HOUR, ['package' => ['rid' => '0001F1B5', 'procedure' => 'Sandbox', 'editor_id' => 'WhiterunLydiaSandbox']]),
            $this->sample(self::IDLE, 5 * self::HOUR),
            $this->sample('00ABCDEF', 5 * self::HOUR),
            ['rid' => self::FARENGAR, 'gamets' => 5, 'x' => 1, 'y' => 2, 'z' => 3],
        ]);

        self::assertSame(1, $summary['stored']);
        self::assertSame([[1, 'not_on_roster'], [2, 'unknown_actor'], [3, 'missing_worldspace']], array_map(
            static fn (array $refusal): array => [$refusal['index'], $refusal['reason']],
            $summary['refused']
        ));
        $stored = BglPosition::findLatest(self::PLAYTHROUGH, [$this->npcs['Lydia']])[$this->npcs['Lydia']];
        self::assertSame(10, (int) $stored['location_id']);
        self::assertSame('reported', $stored['confidence']);
        self::assertSame('package', $stored['source']);
        self::assertEquals(['plugin' => 'skyrim.esm', 'baseid' => '0001F1B5', 'procedure' => 'Sandbox', 'editor_id' => 'WhiterunLydiaSandbox', 'target_plugin' => null, 'target_baseid' => null], $stored['package']);
        $lydia = array_values(array_filter($this->manager->overview(self::PLAYTHROUGH), fn (array $npc): bool => $npc['character_id'] === $this->npcs['Lydia']))[0];
        self::assertSame(['procedure' => 'Sandbox', 'editor_id' => 'WhiterunLydiaSandbox', 'plugin' => 'skyrim.esm', 'baseid' => '0001F1B5',
            'target_plugin' => null, 'target_baseid' => null, 'bgl' => false], $lydia['package'], 'the roster shows the package it runs');
    }

    /**
     * Loading a save deletes the samples after the save point, like every other timeline result.
     */
    public function testLoadDiscardsLaterSamples(): void
    {
        Playthrough::recordSave(self::PLAYTHROUGH, 2 * self::HOUR, 50);
        $this->manager->recordPositions(self::PLAYTHROUGH, 'rpc', [
            $this->sample(self::LYDIA, self::HOUR),
            $this->sample(self::FARENGAR, 3 * self::HOUR),
        ]);

        Playthrough::restoreLoad(self::PLAYTHROUGH, 2 * self::HOUR);

        self::assertSame([$this->npcs['Lydia']], array_keys(BglPosition::findLatest(self::PLAYTHROUGH, array_values($this->npcs))));
    }

    /**
     * Right after a load the newest moment is just after the save point, not the older event left before it, so what
     * Background Life writes then is dropped by a later load of the same save.
     */
    public function testNewestMomentIsAfterTheLoadedSavePoint(): void
    {
        $this->recordGameTime(self::HOUR);
        $this->recordGameTime(3 * self::HOUR);
        Playthrough::recordSave(self::PLAYTHROUGH, 2 * self::HOUR, 50);
        Playthrough::restoreLoad(self::PLAYTHROUGH, 2 * self::HOUR);

        self::assertSame(2 * self::HOUR + 1, BglRun::findNewestMoment(self::PLAYTHROUGH)['gamets']);
        $this->recordGameTime(2 * self::HOUR + 500);
        self::assertSame(2 * self::HOUR + 500, BglRun::findNewestMoment(self::PLAYTHROUGH)['gamets'], 'new events take over again');
    }

    /**
     * An NPC is due without a position, or when its newest one is older than its refresh age: 1 game hour driven, 24 observed.
     */
    public function testDuePositionsFollowGameTime(): void
    {
        self::assertSame([], $this->manager->duePositions(self::PLAYTHROUGH), 'nothing is due before the playthrough has a game time');

        $this->recordGameTime(10 * self::HOUR);
        self::assertSame([$this->npcs['Lydia'], $this->npcs['Farengar']], array_column($this->manager->duePositions(self::PLAYTHROUGH), 'character_id'));

        $this->manager->recordPositions(self::PLAYTHROUGH, 'rpc', [$this->sample(self::LYDIA, 10 * self::HOUR), $this->sample(self::FARENGAR, 10 * self::HOUR)]);
        self::assertSame([], $this->manager->duePositions(self::PLAYTHROUGH));

        $this->recordGameTime(11 * self::HOUR);
        self::assertSame([$this->npcs['Lydia']], array_column($this->manager->duePositions(self::PLAYTHROUGH), 'character_id'));

        $this->recordGameTime(34 * self::HOUR);
        self::assertCount(2, $this->manager->duePositions(self::PLAYTHROUGH));
    }

    /**
     * Hourly tracking is one NPC's own switch: on caps that NPC at one game hour, off restores the configured age, and a profile value does not apply.
     */
    public function testHourlyTrackingCapsOneNpcsRefreshAge(): void
    {
        $definition = array_column((new ConfigManager())->definitions(), null, 'key')[ConfigManager::BGL_TRACK_HOURLY];
        self::assertSame(['bool', false, ['npc']], [$definition['type'], $definition['default'], $definition['scopes']]);
        try {
            (new ConfigManager())->set(ConfigManager::BGL_TRACK_HOURLY, true);
            self::fail('Hourly tracking has no global value.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('cannot be set', $exception->getMessage());
        }

        $farengar = $this->npcs['Farengar'];
        $lydia = $this->npcs['Lydia'];
        $this->recordGameTime(30 * self::HOUR);
        $this->manager->recordPositions(self::PLAYTHROUGH, 'rpc', [
            $this->sample(self::LYDIA, 30 * self::HOUR),
            $this->sample(self::FARENGAR, 30 * self::HOUR),
        ]);
        $this->recordGameTime(32 * self::HOUR);
        self::assertSame([$lydia], $this->dueIds($this->manager), 'a driven NPC is due after one hour; an observed one is not due after two');

        (new ConfigManager())->set(ConfigManager::BGL_TRACK_DRIVE_MAX_AGE_HOURS, 4);
        self::assertSame([], $this->dueIds(BglManager::createDefault()), 'hourly tracking is off, so the longer drive age still waits');
        (new ConfigManager())->set(ConfigManager::BGL_TRACK_DRIVE_MAX_AGE_HOURS, 1);
        self::assertSame([$lydia], $this->dueIds(BglManager::createDefault()));

        Database::getEntityManager()->clear();
        $editor = new EntityEditor(Database::getEntityManager());
        $before = $this->hourlySetting($editor, $farengar);
        self::assertFalse($before['override']['present']);
        self::assertFalse($before['effective']['value']);
        try {
            $editor->updateSetting('profile', ['1'], ConfigManager::BGL_TRACK_HOURLY, [
                'present' => true, 'value' => true, 'expected' => $before['override']['revision'],
            ]);
            self::fail('Hourly tracking cannot be set on a profile.');
        } catch (EditError $exception) {
            self::assertSame(400, $exception->getStatus());
        }
        $editor->updateSetting('npc', [(string) $farengar], ConfigManager::BGL_TRACK_HOURLY, [
            'present' => true, 'value' => true, 'expected' => $before['override']['revision'],
        ]);
        Database::getEntityManager()->clear();
        $hourly = BglManager::createDefault();
        self::assertEqualsCanonicalizing([$lydia, $farengar], $this->dueIds($hourly));
        $rows = array_column($hourly->overview(self::PLAYTHROUGH), null, 'character_id');
        self::assertSame([24, 1], [$rows[$farengar]['track_hours'], $rows[$farengar]['track_hours_effective']]);
        self::assertSame([1, 1], [$rows[$lydia]['track_hours'], $rows[$lydia]['track_hours_effective']]);

        $hourly->recordPositions(self::PLAYTHROUGH, 'rpc', [
            $this->sample(self::LYDIA, 32 * self::HOUR),
            $this->sample(self::FARENGAR, 32 * self::HOUR),
        ]);
        self::assertSame([], $this->dueIds($hourly), 'a fresh sample is not due, including a driven NPC whose age is already one hour');
        $this->recordGameTime(33 * self::HOUR);
        self::assertEqualsCanonicalizing([$lydia, $farengar], $this->dueIds(BglManager::createDefault()));

        $this->setNpc($farengar, [ConfigManager::BGL_TRACK_HOURLY => false]);
        Database::getEntityManager()->clear();
        $off = BglManager::createDefault();
        self::assertSame([$lydia], $this->dueIds($off));
        $observed = array_column($off->overview(self::PLAYTHROUGH), null, 'character_id')[$farengar];
        self::assertSame([24, 24], [$observed['track_hours'], $observed['track_hours_effective']]);

        $this->database->connection->executeStatement(
            "UPDATE core_npc SET metadata = metadata #- '{settings,bgl.track.hourly}' WHERE character_id = :id",
            ['id' => $farengar]
        );
        $this->database->connection->insert('core_profiles', [
            'id' => 41,
            'label' => 'Hourly',
            'metadata' => json_encode(['settings' => [ConfigManager::BGL_TRACK_HOURLY => true]]),
        ]);
        $this->database->connection->executeStatement(
            'UPDATE core_npc SET profile_id = 41 WHERE character_id = :id',
            ['id' => $farengar]
        );
        Database::getEntityManager()->clear();
        $inherited = BglManager::createDefault();
        self::assertSame([$lydia], $this->dueIds($inherited));
        self::assertSame(24, array_column($inherited->overview(self::PLAYTHROUGH), null, 'character_id')[$farengar]['track_hours_effective']);

        $this->setNpc($farengar, [ConfigManager::BGL_TRACK_HOURLY => true]);
        Database::getEntityManager()->clear();
        $manager = BglManager::createDefault();
        $calls = [];
        $worker = new BglTrackWorker($manager, function (string $method, array $params) use (&$calls): array {
            $calls[] = [$method, $params];

            return $method === BglTrackWorker::METHOD
                ? ['samples' => [$this->sample(self::LYDIA, 33 * self::HOUR)]]
                : ['available' => false];
        });
        $report = $worker->run(new WorkerLimits(5, 60));
        self::assertSame(["npc:{$farengar}: the game sent no usable position"], $report->errors);
        self::assertSame(0, $worker->pendingUnits(), 'the missed NPC still waits');
        $worker->run(new WorkerLimits(5, 60));
        $asked = array_values(array_filter($calls, static fn (array $call): bool => $call[0] === BglTrackWorker::METHOD));
        self::assertCount(1, $asked, 'the waiting NPC is not asked again on the next run');
        self::assertEqualsCanonicalizing([self::LYDIA, self::FARENGAR], array_column($asked[0][1]['actors'], 'refid'));
    }

    /**
     * The worker asks the game for due NPCs, stores the answer, and then has nothing left until game time moves.
     */
    public function testTrackWorkerStoresTheGameAnswer(): void
    {
        $this->recordGameTime(10 * self::HOUR);
        $calls = [];
        $worker = new BglTrackWorker($this->manager, function (string $method, array $params) use (&$calls): array {
            $calls[] = [$method, $params];
            return ['samples' => [$this->sample(self::LYDIA, 10 * self::HOUR), $this->sample(self::FARENGAR, 10 * self::HOUR)]];
        });

        self::assertSame(1, $worker->pendingUnits());
        $report = $worker->run(new WorkerLimits(5, 60));

        self::assertSame(1, $report->unitsDone);
        self::assertSame(0, $worker->pendingUnits());
        // Drive mode is settled after the positions: the game lists its Background Life slots.
        self::assertSame([['bgl.position.get', ['actors' => [
            ['plugin' => 'skyrim.esm', 'refid' => self::LYDIA],
            ['plugin' => 'skyrim.esm', 'refid' => self::FARENGAR],
        ], 'roster' => true]], ['bgl.drive.list', []]], $calls);
    }

    /**
     * An NPC the game sends nothing for waits before it is asked again; the others are stored.
     */
    public function testTrackWorkerBacksOffMissingNpcs(): void
    {
        $this->recordGameTime(10 * self::HOUR);
        $worker = new BglTrackWorker($this->manager, fn (): array => ['samples' => [$this->sample(self::LYDIA, 10 * self::HOUR)]]);

        $report = $worker->run(new WorkerLimits(5, 60));

        self::assertSame(1, $report->unitsDone);
        self::assertSame(["npc:{$this->npcs['Farengar']}: the game sent no usable position"], $report->errors);
        self::assertSame(0, $worker->pendingUnits(), 'Farengar waits after the failure');
    }

    /**
     * Without a connected game the run is idle and nothing is recorded as failed.
     */
    public function testTrackWorkerIsIdleWithoutTheGame(): void
    {
        $this->recordGameTime(10 * self::HOUR);
        $worker = new BglTrackWorker($this->manager, static fn (): array => throw new GameNotConnectedException('no game'));

        $report = $worker->run(new WorkerLimits(5, 60));

        self::assertSame('idle', $report->status());
        self::assertSame(1, $worker->pendingUnits());
    }

    /**
     * A game that does not answer in time (paused, in the background) leaves the run idle and blames no NPC.
     */
    public function testTrackWorkerIsIdleWhenTheGameDoesNotAnswer(): void
    {
        $this->recordGameTime(10 * self::HOUR);
        $worker = new BglTrackWorker($this->manager, static fn (): array => throw new GameTimeoutException('paused'));

        $report = $worker->run(new WorkerLimits(5, 60));

        self::assertSame('idle', $report->status());
        self::assertSame([], $report->errors);
        self::assertSame(1, $worker->pendingUnits(), 'no NPC waits after a timeout');
    }

    /**
     * The overview gives each NPC's newest map position, marked as Skyrim's map; an NPC without a position has none.
     */
    public function testOverviewHasTheMapPosition(): void
    {
        $this->manager->recordPositions(self::PLAYTHROUGH, 'package', [$this->sample(self::LYDIA, 5 * self::HOUR)]);

        $overview = $this->manager->overview(self::PLAYTHROUGH);

        self::assertSame(['skyrim' => true, 'map_id' => 'skyrim', 'x' => 20100.5, 'y' => -9900.0, 'interior' => false, 'confidence' => 'reported'], $overview[0]['map']);
        self::assertNull($overview[1]['map'], 'Farengar has no position yet');
    }

    /**
     * Refresh positions asks the game for every roster NPC, due or not, and stores the answer without settling drive mode.
     */
    public function testRefreshReadsEveryRosterNpc(): void
    {
        $this->manager->recordPositions(self::PLAYTHROUGH, 'package', [
            $this->sample(self::LYDIA, 10 * self::HOUR), $this->sample(self::FARENGAR, 10 * self::HOUR),
        ]);
        $this->recordGameTime(10 * self::HOUR);
        $calls = [];
        $worker = new BglTrackWorker($this->manager, function (string $method, array $params) use (&$calls): array {
            $calls[] = [$method, $params];
            return ['samples' => [
                $this->sample(self::LYDIA, 10 * self::HOUR + 60, ['x' => 21000.0]),
                $this->sample(self::FARENGAR, 10 * self::HOUR + 60),
            ]];
        });
        self::assertSame(0, $worker->pendingUnits(), 'nobody is due');

        $result = $worker->refreshAll(self::PLAYTHROUGH);

        self::assertSame(['asked' => 2, 'stored' => 2, 'missing' => []], $result);
        self::assertSame([['bgl.position.get', ['actors' => [
            ['plugin' => 'skyrim.esm', 'refid' => self::LYDIA],
            ['plugin' => 'skyrim.esm', 'refid' => self::FARENGAR],
        ], 'roster' => true]]], $calls, 'no bgl.drive.list: drive mode is not settled');
        self::assertSame(21000.0, $this->manager->overview(self::PLAYTHROUGH)[0]['map']['x']);
    }

    /**
     * An NPC the game sends nothing for is listed as missing and is not marked failed.
     */
    public function testRefreshListsMissingNpcs(): void
    {
        $this->recordGameTime(10 * self::HOUR);
        $worker = new BglTrackWorker($this->manager, fn (): array => ['samples' => [$this->sample(self::LYDIA, 10 * self::HOUR)]]);

        $result = $worker->refreshAll(self::PLAYTHROUGH);

        self::assertSame(['asked' => 2, 'stored' => 1, 'missing' => [$this->npcs['Farengar']]], $result);
        self::assertSame(1, $worker->pendingUnits(), 'Farengar is still due, not backed off');
    }

    /**
     * Without the game the refresh fails and frees its lock, so the worker can run afterwards.
     */
    public function testRefreshWithoutTheGameFreesTheLock(): void
    {
        $this->recordGameTime(10 * self::HOUR);
        $worker = new BglTrackWorker($this->manager, static fn (): array => throw new GameNotConnectedException('no game'));

        try {
            $worker->refreshAll(self::PLAYTHROUGH);
            self::fail('The refresh must fail without the game.');
        } catch (GameNotConnectedException) {
        }

        self::assertSame('idle', $worker->run(new WorkerLimits(5, 60))->status(), 'the run gets the lock and finds no game');
    }

    /**
     * Send Letters is one NPC boolean, edited by the existing one-key route, and the journal keeps it apart from may_write.
     */
    public function testSendLettersIsOneNpcSetting(): void
    {
        $manager = new ConfigManager();
        $definition = array_column($manager->definitions(), null, 'key')[ConfigManager::BGL_LETTERS];
        self::assertSame('bool', $definition['type']);
        self::assertTrue($definition['default']);
        self::assertSame(['npc'], $definition['scopes']);
        try {
            $manager->set(ConfigManager::BGL_LETTERS, false);
            self::fail('Send Letters has no global value.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('cannot be set', $exception->getMessage());
        }

        $lydia = $this->npcs['Lydia'];
        $this->setNpc($lydia, ['bgl.schedule' => 'daily']);
        Database::getEntityManager()->clear();
        $editor = new EntityEditor(Database::getEntityManager());
        $before = $this->letterSetting($editor, $lydia);
        self::assertFalse($before['override']['present']);
        self::assertTrue($before['effective']['value']);
        $open = $this->manager->overview(self::PLAYTHROUGH);
        $row = array_column($open, null, 'character_id')[$lydia];
        self::assertTrue($row['may_write']);
        self::assertTrue($row['letter_consent']);

        $editor->updateSetting('npc', [(string) $lydia], ConfigManager::BGL_LETTERS, [
            'present' => true,
            'value' => false,
            'expected' => $before['override']['revision'],
        ]);
        try {
            $editor->updateSetting('npc', [(string) $lydia], ConfigManager::BGL_LETTERS, [
                'present' => true,
                'value' => true,
                'expected' => $before['override']['revision'],
            ]);
            self::fail('A one-key write must refuse the revision it already replaced.');
        } catch (EditError $exception) {
            self::assertSame(409, $exception->getStatus());
        }
        try {
            $current = $this->letterSetting($editor, $lydia);
            $editor->updateSetting('npc', [(string) $lydia], ConfigManager::BGL_LETTERS, [
                'present' => true,
                'value' => 'off',
                'expected' => $current['override']['revision'],
            ]);
            self::fail('Send Letters accepts only a boolean.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('boolean', $exception->getMessage());
        }
        try {
            $editor->updateSetting('profile', ['1'], ConfigManager::BGL_LETTERS, [
                'present' => true,
                'value' => false,
                'expected' => $before['override']['revision'],
            ]);
            self::fail('Send Letters cannot be set on a profile.');
        } catch (EditError $exception) {
            self::assertSame(400, $exception->getStatus());
        }

        Database::getEntityManager()->clear();
        $saved = $this->letterSetting(new EntityEditor(Database::getEntityManager()), $lydia);
        self::assertTrue($saved['override']['present']);
        self::assertFalse($saved['override']['value']);
        self::assertFalse($saved['effective']['value']);
        self::assertNotSame($before['override']['revision'], $saved['override']['revision']);
        $after = array_column(BglManager::createDefault()->overview(self::PLAYTHROUGH), null, 'character_id')[$lydia];
        self::assertTrue($after['may_write']);
        self::assertFalse($after['letter_consent']);
    }

    /**
     * Returns the character ids whose position is due, in the scheduler's order.
     *
     * @return list<int>
     */
    private function dueIds(BglManager $manager): array
    {
        return array_column($manager->duePositions(self::PLAYTHROUGH), 'character_id');
    }

    /**
     * Returns the hourly-tracking definition and override from one NPC settings read.
     *
     * @return array<string, mixed>
     */
    private function hourlySetting(EntityEditor $editor, int $characterId): array
    {
        foreach ($editor->readSettings('npc', [(string) $characterId])['settings'] as $setting) {
            if ($setting['key'] === ConfigManager::BGL_TRACK_HOURLY) {
                return $setting;
            }
        }
        self::fail('Hourly tracking is not in the NPC settings read.');
    }

    /**
     * Returns the Send Letters definition and override from one NPC settings read.
     *
     * @return array<string, mixed>
     */
    private function letterSetting(EntityEditor $editor, int $characterId): array
    {
        foreach ($editor->readSettings('npc', [(string) $characterId])['settings'] as $setting) {
            if ($setting['key'] === ConfigManager::BGL_LETTERS) {
                return $setting;
            }
        }
        self::fail('Send Letters is not in the NPC settings read.');
    }

    /**
     * Merges settings into an NPC's metadata.
     *
     * @param array<string, mixed> $settings
     */
    private function setNpc(int $characterId, array $settings): void
    {
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET metadata = jsonb_set(metadata, '{settings}', COALESCE(metadata->'settings', '{}'::jsonb) || CAST(:settings AS jsonb)) "
            . 'WHERE character_id = :id',
            ['settings' => json_encode($settings), 'id' => $characterId]
        );
    }

    /**
     * Records a location event so the playthrough's newest game time is $gamets.
     */
    private function recordGameTime(int $gamets): void
    {
        ContextEvent::record(
            self::PLAYTHROUGH, 'location', $gamets, 0, null, [], null, [], ['name' => 'Whiterun'], [], null, null,
            new DateTimeImmutable()
        );
    }

    /**
     * Returns a raw sample in Whiterun's exterior as the game sends it.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function sample(string $rid, int $gamets, array $changes = []): array
    {
        return $changes + [
            'rid' => $rid, 'gamets' => $gamets, 'loaded' => false, 'interior' => false,
            'worldspace_rid' => '0000003C', 'cell_rid' => '0000D74D', 'x' => 20100.5, 'y' => -9900.0, 'z' => 1200.0,
            'location_rid' => '00018A56',
        ];
    }
}
