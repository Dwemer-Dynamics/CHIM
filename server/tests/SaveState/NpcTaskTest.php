<?php

/**
 * Tests NPC persistent tasks: authored definitions that survive loads, and explicit completions that follow the save timeline.
 */
declare(strict_types=1);

namespace Chim\Tests\SaveState;

use Chim\Core\DbManager\Dao\NpcTaskDAO;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ContextManager\NpcTaskReminders;
use Chim\Managers\PromptManager\PromptManager;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\PluginFormId;
use Chim\Managers\ReferenceResolver\ReferenceResolution;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\UnresolvedReason;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NpcTaskTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const OTHER_PLAYTHROUGH = '9a1b2c3d-0000-4000-8000-000000000001';
    private const SESSION = '5b0c3e2a-7d41-4f6e-9a2b-1c3d5e7f9a0b';
    private const TASK = 'a0000000-0000-4000-8000-000000000001';
    private const TASK_2 = 'a0000000-0000-4000-8000-000000000002';
    private const TASK_3 = 'a0000000-0000-4000-8000-000000000003';
    private const TASK_4 = 'a0000000-0000-4000-8000-000000000004';
    private const TASK_5 = 'a0000000-0000-4000-8000-000000000005';
    private const LYDIA_RID = '000A2C94';
    private const FARENGAR_RID = '00013BBB';
    private const REMINDER = ['format_version' => 1, 'kind' => 'reminder', 'text' => 'Bring the Dragonstone to Farengar.'];

    private ?PostgresTestSchema $schema = null;
    private Connection $connection;
    private int $lydia;
    private int $farengar;

    /**
     * Creates fresh tables with two NPCs and three locations, or skips when PostgreSQL is unavailable.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $this->connection = $this->schema->connection;
        $npc = fn (string $name): int => (int) $this->connection->fetchOne(
            "INSERT INTO core_npc (canonical_name, metadata) VALUES (:name, CAST('{\"active\": true}' AS jsonb)) RETURNING character_id",
            ['name' => $name]
        );
        $this->lydia = $npc('Lydia');
        $this->farengar = $npc('Farengar');
        $this->connection->executeStatement(
            "INSERT INTO core_worldspace (worldspace_id, plugin, baseid, uses_parent_map, map_worldspace_id, created_at, updated_at) "
            . "VALUES (1, 'skyrim.esm', '0000003C', FALSE, 1, NOW(), NOW())"
        );
        foreach ([
            [10, 'game', 'skyrim.esm', '00018A56', 'Whiterun', null],
            [11, 'game', 'skyrim.esm', '00018A57', '', null],
            [12, 'player', null, null, "Hunter's Camp", self::PLAYTHROUGH],
        ] as [$id, $kind, $plugin, $baseid, $name, $owner]) {
            $this->connection->executeStatement(
                'INSERT INTO core_location (location_id, kind, plugin, baseid, name, keywords, tags, map_worldspace_id, map_x, map_y, '
                . "position_source, source, playthrough_id, created_at, updated_at) VALUES (:id, :kind, :plugin, :baseid, :name, '[]', '[]', 1, "
                . "20000, -10000, 'map_marker', 'game', :owner, NOW(), NOW())",
                ['id' => $id, 'kind' => $kind, 'plugin' => $plugin, 'baseid' => $baseid, 'name' => $name, 'owner' => $owner]
            );
        }
        Playthrough::restoreLoad(self::PLAYTHROUGH, 1000, null, self::SESSION);
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * Assign, edit and withdraw move the revision; a repeated creation replays; wrong scope is not_found.
     */
    public function testAuthoredLifecycleWithRevisionsAndScope(): void
    {
        $created = NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER);
        $this->assertSame([NpcTaskDAO::ACCEPTED, true, 1, 'assigned', ['state' => 'open']], [
            $created['outcome'], $created['changed'], $created['task']['revision'], $created['task']['state'], $created['task']['progress'],
        ]);
        $this->assertSame(['exists' => true, 'name' => 'Lydia'], $created['task']['owner']);
        $this->assertSame(['kind' => 'reminder', 'text' => self::REMINDER['text']], $created['task']['task']);

        // The same creation again is a replay; the same ID for anything else is task_exists, here or in another playthrough.
        $this->assertFalse(NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER)['changed']);
        $this->assertSame('task_exists', NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->farengar, self::REMINDER)['reason']);
        Playthrough::recordSave(self::OTHER_PLAYTHROUGH, 10, 50);
        $this->assertSame('task_exists', NpcTaskDAO::assign(self::OTHER_PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER)['reason']);
        Playthrough::restoreLoad(self::PLAYTHROUGH, 1000, null, self::SESSION);

        $destination = ['format_version' => 1, 'kind' => 'destination', 'destination' => ['location_id' => '10']];
        $edited = NpcTaskDAO::edit(self::PLAYTHROUGH, self::TASK, $this->lydia, $destination, 1);
        $this->assertSame([true, 2], [$edited['changed'], $edited['task']['revision']]);
        $this->assertSame(['kind' => 'destination', 'destination' => [
            'plugin' => 'skyrim.esm', 'baseid' => '00018A56', 'resolved' => true, 'location_id' => '10', 'name' => 'Whiterun',
        ]], $edited['task']['task']);
        $this->assertFalse(NpcTaskDAO::edit(self::PLAYTHROUGH, self::TASK, $this->lydia, $destination, 2)['changed']);
        $stale = NpcTaskDAO::edit(self::PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER, 1);
        $this->assertSame(['stale_revision', 2], [$stale['reason'], $stale['task']['revision']]);

        // Scope: another NPC or playthrough never reaches the task, and says nothing about it.
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'not_found'], NpcTaskDAO::edit(self::PLAYTHROUGH, self::TASK, $this->farengar, self::REMINDER, 2));
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'not_found'], NpcTaskDAO::cancel(self::OTHER_PLAYTHROUGH, self::TASK, $this->lydia, 2));

        $cancelled = NpcTaskDAO::cancel(self::PLAYTHROUGH, self::TASK, $this->lydia, 2);
        $this->assertSame([true, 3, 'withdrawn'], [$cancelled['changed'], $cancelled['task']['revision'], $cancelled['task']['state']]);
        $this->assertFalse(NpcTaskDAO::cancel(self::PLAYTHROUGH, self::TASK, $this->lydia, 3)['changed']);
        $this->assertSame('withdrawn', NpcTaskDAO::edit(self::PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER, 3)['reason']);
        $this->assertSame([], NpcTaskDAO::listFor(self::PLAYTHROUGH)['tasks']);
        $this->assertNull(NpcTaskDAO::listFor('00000000-0000-4000-8000-000000000000'));
        // Only the three timeline signals above moved the control revision; authored changes never do.
        $this->assertSame(3, (int) $this->connection->fetchOne('SELECT control_revision FROM core_timeline_control'));
    }

    /**
     * Destinations must resolve now to one named game location; named places and unknown IDs are refused.
     */
    public function testDestinationMustResolveToANamedGameLocation(): void
    {
        $destination = static fn (string $id): array => ['format_version' => 1, 'kind' => 'destination', 'destination' => ['location_id' => $id]];
        $this->assertSame('unresolved_destination', NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, $destination('999'))['reason']);
        $this->assertSame('unresolved_destination', NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, $destination('11'))['reason']);
        $this->assertSame('unsupported_destination', NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, $destination('12'))['reason']);
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_npc_task'));

        // The stored key is plugin + local FormID: a catalog row that goes away leaves the task unresolved, not pointing elsewhere.
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, $destination('10'));
        $this->connection->executeStatement('DELETE FROM core_location WHERE location_id = 10');
        $this->assertSame(['plugin' => 'skyrim.esm', 'baseid' => '00018A56', 'resolved' => false, 'location_id' => null, 'name' => null],
            NpcTaskDAO::listFor(self::PLAYTHROUGH)['tasks'][0]['task']['destination']);
    }

    /**
     * Malformed input is refused before the database is used.
     */
    public function testInvalidInputIsRefused(): void
    {
        $invalid = [
            'no format' => ['kind' => 'reminder', 'text' => 'x'],
            'other format' => ['format_version' => 2, 'kind' => 'reminder', 'text' => 'x'],
            'extra key' => self::REMINDER + ['destination' => ['location_id' => '10']],
            'unknown kind' => ['format_version' => 1, 'kind' => 'schedule', 'text' => 'x'],
            'empty text' => ['format_version' => 1, 'kind' => 'reminder', 'text' => ''],
            'only spaces' => ['format_version' => 1, 'kind' => 'reminder', 'text' => " \u{00A0}\n"],
            'control character' => ['format_version' => 1, 'kind' => 'reminder', 'text' => "a\rb"],
            'too long' => ['format_version' => 1, 'kind' => 'reminder', 'text' => str_repeat('é', NpcTaskDAO::TEXT_MAX_LENGTH + 1)],
            'integer location' => ['format_version' => 1, 'kind' => 'destination', 'destination' => ['location_id' => 10]],
            'leading zero' => ['format_version' => 1, 'kind' => 'destination', 'destination' => ['location_id' => '010']],
            'too large location' => ['format_version' => 1, 'kind' => 'destination', 'destination' => ['location_id' => '9223372036854775808']],
        ];
        foreach ($invalid as $case => $definition) {
            try {
                NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, $definition);
                $this->fail("{$case} was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertTrue(NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, ['format_version' => 1, 'kind' => 'reminder', 'text' => str_repeat('é', NpcTaskDAO::TEXT_MAX_LENGTH)])['changed']);
        foreach ([[strtoupper(self::PLAYTHROUGH), self::TASK, $this->lydia], [self::PLAYTHROUGH, 'task', $this->lydia], [self::PLAYTHROUGH, self::TASK, '1']] as [$playthrough, $task, $character]) {
            try {
                NpcTaskDAO::cancel($playthrough, $task, $character, 1);
                $this->fail('An invalid scope was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        NpcTaskDAO::cancel(self::PLAYTHROUGH, self::TASK, $this->lydia, 0);
    }

    /**
     * The owner must be registered, and assigned tasks are bounded per NPC; a withdrawn one frees its place.
     */
    public function testOwnerAndLimits(): void
    {
        $this->assertSame('unknown_character', NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, 999999, self::REMINDER)['reason']);
        $this->assertSame('not_found', NpcTaskDAO::assign('00000000-0000-4000-8000-000000000000', self::TASK, $this->lydia, self::REMINDER)['reason']);
        for ($i = 1; $i <= NpcTaskDAO::MAX_ASSIGNED_PER_CHARACTER; $i++) {
            $this->assertTrue(NpcTaskDAO::assign(self::PLAYTHROUGH, sprintf('b0000000-0000-4000-8000-%012d', $i), $this->lydia, self::REMINDER)['changed']);
        }
        $this->assertSame('task_limit', NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER)['reason']);
        $this->assertTrue(NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->farengar, self::REMINDER)['changed']);
        NpcTaskDAO::cancel(self::PLAYTHROUGH, 'b0000000-0000-4000-8000-000000000001', $this->lydia, 1);
        $this->assertTrue(NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK_2, $this->lydia, self::REMINDER)['changed']);
        $this->assertCount(NpcTaskDAO::MAX_ASSIGNED_PER_CHARACTER, NpcTaskDAO::listFor(self::PLAYTHROUGH, $this->lydia)['tasks']);

        // A deleted owner keeps its tasks readable and withdrawable, but they cannot be edited or completed.
        $this->connection->executeStatement('DELETE FROM core_npc WHERE character_id = :id', ['id' => $this->farengar]);
        $list = NpcTaskDAO::listFor(self::PLAYTHROUGH, $this->farengar);
        $this->assertSame(['exists' => false, 'name' => null], $list['tasks'][0]['owner']);
        $this->assertSame('unknown_character', NpcTaskDAO::edit(self::PLAYTHROUGH, self::TASK, $this->farengar, ['text' => 'x'] + self::REMINDER, 1)['reason']);
        $this->assertSame('unknown_character', NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->farengar, 1, $list['witness'])['reason']);
        $this->assertTrue(NpcTaskDAO::cancel(self::PLAYTHROUGH, self::TASK, $this->farengar, 1)['changed']);
    }

    /**
     * A completion after a save at the same gamets is rewound by loading that save; the authored withdrawal and edit stay.
     */
    public function testCompletionRewindsAtTheExactSaveBoundaryWhileAuthoredChangesStay(): void
    {
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER);
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK_2, $this->lydia, self::REMINDER);
        Playthrough::recordSave(self::PLAYTHROUGH, 2000, 50);

        $witness = NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness'];
        $done = NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 1, $witness);
        $this->assertSame([true, 'completed', 1], [$done['changed'], $done['task']['progress']['state'], $done['task']['progress']['definition_revision']]);
        $this->assertFalse(NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 1, $witness)['changed']);
        $this->assertSame('completed', NpcTaskDAO::edit(self::PLAYTHROUGH, self::TASK, $this->lydia, ['text' => 'x'] + self::REMINDER, 1)['reason']);
        // Authored changes after the save: TASK_2 is withdrawn and a third task is assigned.
        NpcTaskDAO::cancel(self::PLAYTHROUGH, self::TASK_2, $this->lydia, 1);
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK_3, $this->farengar, self::REMINDER);

        // Loading the save at the same gamets 2000: the completion was made after it, so it goes; the authored changes stay.
        Playthrough::restoreLoad(self::PLAYTHROUGH, 2000, null, self::SESSION);
        $tasks = $this->tasksById();
        $this->assertSame(['state' => 'open'], $tasks[self::TASK]['progress']);
        $this->assertArrayNotHasKey(self::TASK_2, $tasks);
        $this->assertSame('withdrawn', $this->connection->fetchOne('SELECT authored_state FROM core_npc_task WHERE task_id = :t', ['t' => self::TASK_2]));
        $this->assertArrayHasKey(self::TASK_3, $tasks);

        // Reopened by the load, the task can be edited again; a completion saved before a later save survives loading that save.
        $this->assertTrue(NpcTaskDAO::edit(self::PLAYTHROUGH, self::TASK, $this->lydia, ['text' => 'Visit Farengar.'] + self::REMINDER, 1)['changed']);
        NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 2, NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);
        Playthrough::recordSave(self::PLAYTHROUGH, 3000, 50);
        NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK_3, $this->farengar, 1, NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);
        Playthrough::restoreLoad(self::PLAYTHROUGH, 3000, null, self::SESSION);
        $tasks = $this->tasksById();
        $this->assertSame(['completed', 2], [$tasks[self::TASK]['progress']['state'], $tasks[self::TASK]['progress']['definition_revision']]);
        $this->assertSame(['state' => 'open'], $tasks[self::TASK_3]['progress']);

        Playthrough::restoreLoad(self::PLAYTHROUGH, 2000, null, self::SESSION);
        $this->assertSame(['state' => 'open'], $this->tasksById()[self::TASK]['progress']);
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_npc_task_progress'));
        $this->assertSame([[self::PLAYTHROUGH, 2000]], array_map(
            static fn (array $row): array => [$row['playthrough_id'], (int) $row['gamets']],
            $this->connection->fetchAllAssociative('SELECT playthrough_id, gamets FROM core_npc_task_save_mark ORDER BY gamets')
        ));
    }

    /**
     * The duplicate-time limit: a second save at the same gamets replaces the first, so loading either keeps what the second held.
     */
    public function testASecondSaveAtTheSameGametsReplacesTheMark(): void
    {
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER);
        Playthrough::recordSave(self::PLAYTHROUGH, 2000, 50);
        NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 1, NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);
        Playthrough::recordSave(self::PLAYTHROUGH, 2000, 50);
        Playthrough::restoreLoad(self::PLAYTHROUGH, 2000, null, self::SESSION);
        $this->assertSame('completed', $this->tasksById()[self::TASK]['progress']['state']);
    }

    /**
     * A load at a point without its own mark uses the newest earlier one, and with none rewinds all progress.
     */
    public function testLoadWithoutAnExactMarkRewindsToTheNewestEarlierOne(): void
    {
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER);
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK_2, $this->lydia, self::REMINDER);
        Playthrough::recordSave(self::PLAYTHROUGH, 2000, 50);
        NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 1, NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);
        Playthrough::recordSave(self::PLAYTHROUGH, 3000, 50);
        NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK_2, $this->lydia, 1, NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);

        // 3500 was never recorded: the mark of 3000 holds TASK's completion but not TASK_2's.
        Playthrough::restoreLoad(self::PLAYTHROUGH, 3500, null, self::SESSION);
        $tasks = $this->tasksById();
        $this->assertSame(['completed', 'open'], [$tasks[self::TASK]['progress']['state'], $tasks[self::TASK_2]['progress']['state']]);

        // 1500 is older than every mark: nothing is known about it, so every completion is rewound.
        Playthrough::restoreLoad(self::PLAYTHROUGH, 1500, null, self::SESSION);
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_npc_task_progress'));
    }

    /**
     * A completion needs a witness that is still current and the active playthrough; a switch keeps both progress and marks.
     */
    public function testCompletionNeedsTheCurrentTimeline(): void
    {
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER);
        $witness = NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness'];
        Playthrough::recordSave(self::PLAYTHROUGH, 2000, 50);
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'stale_load'], NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 1, $witness));
        $witness = NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness'];
        $this->assertSame('stale_revision', NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 2, $witness)['reason']);
        $this->assertTrue(NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 1, $witness)['changed']);
        // A completion never moves the control revision, so no worker result is discarded.
        $this->assertSame($witness['control_revision'], (int) $this->connection->fetchOne('SELECT control_revision FROM core_timeline_control'));

        Playthrough::restoreLoad(self::OTHER_PLAYTHROUGH, 10, null, self::SESSION);
        $inactive = NpcTaskDAO::listFor(self::PLAYTHROUGH);
        $this->assertNull($inactive['witness']);
        $this->assertSame('completed', $inactive['tasks'][0]['progress']['state']);
        // The save point and task mark of the inactive playthrough survive the switch.
        $this->assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_save_point'));
        $this->assertSame([[self::PLAYTHROUGH, 2000, 0]], $this->marks());
        $this->assertSame('stale_load', NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 1, $witness)['reason']);
        // Authored changes do not need the playthrough to be active.
        $this->assertTrue(NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK_2, $this->lydia, self::REMINDER)['changed']);

        // Switching back by loading the save at 2000: the completion came after it, so it is rewound; the task assigned meanwhile stays.
        Playthrough::restoreLoad(self::PLAYTHROUGH, 2000, null, self::SESSION);
        $tasks = $this->tasksById();
        $this->assertSame(['state' => 'open'], $tasks[self::TASK]['progress']);
        $this->assertArrayHasKey(self::TASK_2, $tasks);
        $this->expectException(InvalidArgumentException::class);
        NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 1, ['control_revision' => 0, 'playthrough_id' => self::OTHER_PLAYTHROUGH]);
    }

    /**
     * Switching away and back to the save that held a completion keeps it.
     */
    public function testSwitchingBackToTheSaveThatHeldACompletionKeepsIt(): void
    {
        $this->saveCompletionBetweenTwoSavesThenSwitchAway();

        Playthrough::restoreLoad(self::PLAYTHROUGH, 3000, null, self::SESSION);
        $this->assertSame(['completed', 1], [$this->tasksById()[self::TASK]['progress']['state'], $this->tasksById()[self::TASK]['progress']['definition_revision']]);
        $this->assertSame([[self::PLAYTHROUGH, 2000, 0], [self::PLAYTHROUGH, 3000, 1]], $this->marks(self::PLAYTHROUGH));
    }

    /**
     * Switching away and back to a save older than a completion rewinds it, and drops the later marks of that timeline.
     */
    public function testSwitchingBackToAnOlderSaveRewindsTheCompletion(): void
    {
        $this->saveCompletionBetweenTwoSavesThenSwitchAway();

        Playthrough::restoreLoad(self::PLAYTHROUGH, 2000, null, self::SESSION);
        $this->assertSame(['state' => 'open'], $this->tasksById()[self::TASK]['progress']);
        $this->assertSame([[self::PLAYTHROUGH, 2000, 0]], $this->marks(self::PLAYTHROUGH));
        // The other playthrough's mark is not touched by this timeline.
        $this->assertSame([[self::OTHER_PLAYTHROUGH, 10, 0]], $this->marks(self::OTHER_PLAYTHROUGH));

        // The mark of 3000 described the discarded future: a completion on the reloaded branch is not kept by loading 3000 again.
        NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK_2, $this->lydia, 1, NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);
        Playthrough::restoreLoad(self::PLAYTHROUGH, 3000, null, self::SESSION);
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_npc_task_progress'));
    }

    /**
     * A save that switches back without a load rewinds to the newest retained mark at or before it, the most the server can vouch for.
     */
    public function testASwitchingSaveWithoutALoadRewindsToTheNewestRetainedMark(): void
    {
        // TASK_2 is completed after the last save of the playthrough, so no recorded save holds it.
        $this->saveCompletionBetweenTwoSavesThenSwitchAway(completeAfterLastSave: true);

        Playthrough::recordSave(self::PLAYTHROUGH, 3500, 50);
        $tasks = $this->tasksById();
        $this->assertSame(['completed', 'open'], [$tasks[self::TASK]['progress']['state'], $tasks[self::TASK_2]['progress']['state']]);
        $this->assertSame([[self::PLAYTHROUGH, 2000, 0], [self::PLAYTHROUGH, 3000, 1], [self::PLAYTHROUGH, 3500, 1]], $this->marks(self::PLAYTHROUGH));
    }

    /**
     * A save of the same playthrough before one of its retained marks follows a load the server missed, so it rewinds first.
     *
     * A save at the same game time as a retained mark, or later than all of them, cannot be told from no load and keeps the progress.
     */
    public function testASaveBeforeARetainedMarkRewindsAsAMissedLoad(): void
    {
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER);
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK_2, $this->lydia, self::REMINDER);
        Playthrough::recordSave(self::PLAYTHROUGH, 2000, 50);
        NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 1, NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);
        Playthrough::recordSave(self::PLAYTHROUGH, 3000, 50);
        NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK_2, $this->lydia, 1, NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);

        // The game loaded the save at 2000 without the server hearing of it, then saved at 2500.
        Playthrough::recordSave(self::PLAYTHROUGH, 2500, 50);
        $tasks = $this->tasksById();
        $this->assertSame(['open', 'open'], [$tasks[self::TASK]['progress']['state'], $tasks[self::TASK_2]['progress']['state']]);
        $this->assertSame([[self::PLAYTHROUGH, 2000, 0], [self::PLAYTHROUGH, 2500, 0]], $this->marks(self::PLAYTHROUGH));

        NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 1, NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);
        Playthrough::recordSave(self::PLAYTHROUGH, 2500, 50);
        Playthrough::recordSave(self::PLAYTHROUGH, 2600, 50);
        $this->assertSame('completed', $this->tasksById()[self::TASK]['progress']['state']);
    }

    /**
     * A normal direct line: the NPC the player addresses gets its own open reminders, as escaped authored data, and nothing else.
     */
    public function testDirectDialogueGivesTheAddressedNpcOnlyItsOwnOpenReminders(): void
    {
        $reminder = static fn (string $text): array => ['format_version' => 1, 'kind' => 'reminder', 'text' => $text];
        $this->connection->executeStatement(
            'INSERT INTO core_playthrough (playthrough_id, active, created_at, updated_at) VALUES (:p, FALSE, NOW(), NOW())',
            ['p' => self::OTHER_PLAYTHROUGH]
        );
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, $reminder('Bring the Dragonstone to Farengar.'));
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK_2, $this->lydia, $reminder('Ask about <Ulfric> & the war.'));
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK_3, $this->farengar, $reminder('FARENGAR-ONLY'));
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK_4, $this->lydia, ['format_version' => 1, 'kind' => 'destination', 'destination' => ['location_id' => '10']]);
        NpcTaskDAO::assign(self::OTHER_PLAYTHROUGH, self::TASK_5, $this->lydia, $reminder('OTHER-PLAYTHROUGH'));

        $section = $this->remindersFor($this->directLine(self::LYDIA_RID), $this->placed(self::LYDIA_RID, $this->lydia));
        $this->assertSame(PromptManager::taskReminders(['Bring the Dragonstone to Farengar.', 'Ask about <Ulfric> & the war.']), $section);
        $this->assertStringContainsString('<reminder>Ask about &lt;Ulfric&gt; &amp; the war.</reminder>', $section);
        foreach (['FARENGAR-ONLY', 'OTHER-PLAYTHROUGH', 'Whiterun', '00018A56'] as $absent) {
            $this->assertStringNotContainsString($absent, $section);
        }
        $this->assertSame(
            PromptManager::taskReminders(['FARENGAR-ONLY']),
            $this->remindersFor($this->directLine(self::FARENGAR_RID), $this->placed(self::FARENGAR_RID, $this->farengar))
        );
        // The read itself writes nothing: no progress, no revision, no control change.
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_npc_task_progress'));
        $this->assertSame(5, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_npc_task WHERE revision = 1'));
    }

    /**
     * Other turns, a stale or switched load, and cancelled or completed tasks give no reminders.
     */
    public function testOtherTurnsStaleLoadsAndFinishedTasksGetNoReminders(): void
    {
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER);
        $lydia = $this->placed(self::LYDIA_RID, $this->lydia);
        $line = $this->directLine(self::LYDIA_RID);
        $this->assertStringContainsString('Bring the Dragonstone', $this->remindersFor($line, $lydia));

        // The line routes to another NPC than the resolved listener, or an NPC speaks.
        $this->assertSame('', $this->remindersFor($this->directLine(self::FARENGAR_RID), $lydia));
        $this->assertSame('', $this->remindersFor($this->directLine(self::LYDIA_RID, self::FARENGAR_RID), $lydia, $this->placed(self::FARENGAR_RID, $this->farengar)));
        // A group or conversational Rechat root, a Rechat follow-up, an observation or book turn (not a plain player line), another input mode.
        foreach ([['rechat_mode' => 'group'], ['rechat_mode' => 'conversational'], ['rechat_child_mode' => 'group'], ['rechat_audience' => []]] as $rechat) {
            $this->assertSame('', $this->remindersFor($line + $rechat, $lydia));
        }
        $this->assertSame('', $this->remindersFor($line, $lydia, plainPlayerLine: false));
        $this->assertSame('', $this->remindersFor(array_replace_recursive($line, ['dialogue' => ['input_mode' => 'soulgaze']]), $lydia));
        // A runtime (FF) or unresolved listener, as the narrator or an unregistered actor would be.
        $runtime = ReferenceResolution::resolvedRuntime(ActorReferenceResolver::REFERENCE_TYPE, RuntimeId::tryParse('FF000801'), $this->lydia);
        $this->assertSame('', $this->remindersFor($this->directLine('FF000801'), $runtime));
        $unresolved = ReferenceResolution::unresolved(ActorReferenceResolver::REFERENCE_TYPE, self::LYDIA_RID, UnresolvedReason::UnknownReference);
        $this->assertSame('', $this->remindersFor($line, $unresolved));
        // A stale load: another session, or a line that is no longer pending or whose rid no longer names this NPC.
        $this->assertSame('', $this->remindersFor($line, $lydia, session: '00000000-0000-4000-8000-0000000000ff'));
        $this->assertSame('', $this->remindersFor($line, $lydia, stillCurrent: false));

        // Completed on this timeline: none, until a load from before the completion reopens it.
        Playthrough::recordSave(self::PLAYTHROUGH, 2000, 50);
        NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 1, NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);
        $this->assertSame('', $this->remindersFor($line, $lydia));
        Playthrough::restoreLoad(self::PLAYTHROUGH, 2000, null, self::SESSION);
        $this->assertStringContainsString('Bring the Dragonstone', $this->remindersFor($line, $lydia));
        // Cancelled: none, and loading an older save does not bring it back.
        NpcTaskDAO::cancel(self::PLAYTHROUGH, self::TASK, $this->lydia, 1);
        $this->assertSame('', $this->remindersFor($line, $lydia));
        Playthrough::restoreLoad(self::PLAYTHROUGH, 1000, null, self::SESSION);
        $this->assertSame('', $this->remindersFor($line, $lydia));

        // Another playthrough is active, even under the same session ID.
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK_2, $this->lydia, self::REMINDER);
        Playthrough::restoreLoad(self::OTHER_PLAYTHROUGH, 10, null, self::SESSION);
        $this->assertSame('', $this->remindersFor($line, $lydia));
        $this->assertSame([], NpcTaskDAO::remindersForPrompt(self::PLAYTHROUGH, $this->lydia));
        $this->expectException(InvalidArgumentException::class);
        NpcTaskDAO::remindersForPrompt(self::PLAYTHROUGH, '1');
    }

    /**
     * Each playthrough keeps its own newest $keptSaves marks; a load of a pruned save rewinds conservatively.
     */
    public function testMarksAreRetainedPerPlaythroughUpToTheKeptSaves(): void
    {
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER);
        Playthrough::recordSave(self::PLAYTHROUGH, 2000, 2);
        NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 1, NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);
        Playthrough::recordSave(self::PLAYTHROUGH, 3000, 2);
        Playthrough::recordSave(self::PLAYTHROUGH, 4000, 2);
        foreach ([10, 20, 30] as $gamets) {
            Playthrough::recordSave(self::OTHER_PLAYTHROUGH, $gamets, 2);
        }
        $this->assertSame([[self::PLAYTHROUGH, 3000, 1], [self::PLAYTHROUGH, 4000, 1]], $this->marks(self::PLAYTHROUGH));
        $this->assertSame([[self::OTHER_PLAYTHROUGH, 20, 0], [self::OTHER_PLAYTHROUGH, 30, 0]], $this->marks(self::OTHER_PLAYTHROUGH));

        // 3500 has no mark of its own: the retained one of 3000 holds the completion.
        Playthrough::restoreLoad(self::PLAYTHROUGH, 3500, null, self::SESSION);
        $this->assertSame('completed', $this->tasksById()[self::TASK]['progress']['state']);
        // The mark of 2000 was pruned, so nothing is known at 2000 and the completion goes.
        Playthrough::restoreLoad(self::PLAYTHROUGH, 2000, null, self::SESSION);
        $this->assertSame(['state' => 'open'], $this->tasksById()[self::TASK]['progress']);
        $this->assertSame([], $this->marks(self::PLAYTHROUGH));
    }

    /**
     * A repeated creation replays only while its destination still resolves to the stored key; otherwise task_exists, and nothing is rebound.
     */
    public function testAssignReplayNeverRebindsAChangedDestination(): void
    {
        $destination = ['format_version' => 1, 'kind' => 'destination', 'destination' => ['location_id' => '10']];
        $this->assertTrue(NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, $destination)['changed']);
        $this->assertFalse(NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, $destination)['changed']);

        $this->connection->executeStatement("UPDATE core_location SET baseid = '00018A99' WHERE location_id = 10");
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'task_exists'], NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, $destination));
        $this->connection->executeStatement('DELETE FROM core_location WHERE location_id = 10');
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'task_exists'], NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, $destination));
        $stored = $this->connection->fetchAssociative('SELECT destination_baseid, revision FROM core_npc_task WHERE task_id = :t', ['t' => self::TASK]);
        $this->assertSame(['00018A56', 1], [$stored['destination_baseid'], (int) $stored['revision']]);
    }

    /**
     * Saves at 2000, completes TASK, saves at 3000 (optionally completes TASK_2 too), then switches to the other playthrough by a save at 10.
     */
    private function saveCompletionBetweenTwoSavesThenSwitchAway(bool $completeAfterLastSave = false): void
    {
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK, $this->lydia, self::REMINDER);
        NpcTaskDAO::assign(self::PLAYTHROUGH, self::TASK_2, $this->lydia, self::REMINDER);
        Playthrough::recordSave(self::PLAYTHROUGH, 2000, 50);
        NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK, $this->lydia, 1, NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);
        Playthrough::recordSave(self::PLAYTHROUGH, 3000, 50);
        if ($completeAfterLastSave) {
            NpcTaskDAO::complete(self::PLAYTHROUGH, self::TASK_2, $this->lydia, 1, NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);
        }
        Playthrough::recordSave(self::OTHER_PLAYTHROUGH, 10, 50);
        $this->assertNull(NpcTaskDAO::listFor(self::PLAYTHROUGH)['witness']);
    }

    /**
     * Runs what the dialogue route does for one turn: the gate, the read under the active playthrough, and the typed section.
     *
     * @param array<string, mixed> $input
     */
    private function remindersFor(
        array $input,
        ReferenceResolution $listener,
        ?ReferenceResolution $speaker = null,
        bool $plainPlayerLine = true,
        string $session = self::SESSION,
        bool $stillCurrent = true
    ): string {
        $speaker ??= ReferenceResolution::unresolved(ActorReferenceResolver::REFERENCE_TYPE, RuntimeId::PLAYER, UnresolvedReason::UnknownReference);
        if (!NpcTaskReminders::admits($input + ['session_id' => $session], $speaker, $listener, $plainPlayerLine)) {
            return '';
        }

        return PromptManager::taskReminders(NpcTaskReminders::read(self::PLAYTHROUGH, $session, (int) $listener->stableId, static fn (): bool => $stillCurrent));
    }

    /**
     * Returns an accepted dialogue request: a typed line from $speakerRid (the player by default) routed to $listenerRid.
     *
     * @return array<string, mixed>
     */
    private function directLine(string $listenerRid, string $speakerRid = RuntimeId::PLAYER): array
    {
        return [
            'type' => 'dialogue.request',
            'playthrough_id' => self::PLAYTHROUGH,
            'dialogue' => ['speaker' => ['reference_type' => 'actor', 'rid' => $speakerRid], 'speaker_name' => 'Dragonborn', 'text' => 'Anything on your mind?', 'input_mode' => 'standard'],
            'routing' => ['listener' => ['reference_type' => 'actor', 'rid' => $listenerRid], 'listener_name' => 'Someone'],
        ];
    }

    /**
     * Returns a placed NPC of Skyrim.esm resolved to $characterId.
     */
    private function placed(string $rid, int $characterId): ReferenceResolution
    {
        return ReferenceResolution::resolved(
            ActorReferenceResolver::REFERENCE_TYPE,
            new PluginFormId(RuntimeId::tryParse($rid), 'skyrim.esm', 'Skyrim.esm', $rid, false),
            $characterId
        );
    }

    /**
     * Returns the task marks as [playthrough, gamets, watermark], of one playthrough or all, in order.
     *
     * @return list<array{string, int, int}>
     */
    private function marks(?string $playthroughId = null): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row['playthrough_id'], (int) $row['gamets'], (int) $row['progress_watermark']],
            $this->connection->fetchAllAssociative(
                'SELECT playthrough_id, gamets, progress_watermark FROM core_npc_task_save_mark '
                . 'WHERE CAST(:p AS uuid) IS NULL OR playthrough_id = CAST(:p AS uuid) ORDER BY playthrough_id, gamets',
                ['p' => $playthroughId]
            )
        );
    }

    /**
     * Returns the listed tasks of the playthrough by task ID.
     *
     * @return array<string, array<string, mixed>>
     */
    private function tasksById(): array
    {
        $tasks = [];
        foreach (NpcTaskDAO::listFor(self::PLAYTHROUGH)['tasks'] as $task) {
            $tasks[$task['task_id']] = $task;
        }

        return $tasks;
    }
}
