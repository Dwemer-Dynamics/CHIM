<?php

/**
 * Tests the dynamic profile worker against PostgreSQL with a completion scripted per field: one call per field, all or nothing, copies, revert and the timeline.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Core\Entities\System\NpcDynamicBiography;
use Chim\Managers\CharacterManager\CharacterManager;
use Chim\Managers\CharacterManager\DynamicProfileControl;
use Chim\Managers\CharacterManager\DynamicProfileRefused;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Lib\PlayerName;
use Chim\Tests\Workers\Support\LoggingCompletion;
use Chim\Tests\Workers\Support\ScriptedFieldCompletion;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Chim\Workers\DynamicBiography\DynamicBiographyWorker;
use Chim\Workers\Supervisor\WorkerWake;
use Chim\Workers\TextCompletion;
use Chim\Workers\WorkerLimits;
use Doctrine\DBAL\Schema\Schema;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DynamicBiographyWorkerTest extends TestCase
{
    private const AUTHORED = "core = 'A housecarl.', npc_static_bio = 'Born in Whiterun.', personality = 'Loyal', occupation = 'Housecarl', "
        . "appearance = 'Tall', speechstyle = 'Dry', goals = '[{\"id\": \"protect\", \"status\": \"active\", \"text\": \"Protect the Thane.\"}]'";
    private const DAY = WorldManager::GAMETS_PER_DAY;

    private ?WorkerDatabase $database = null;
    private int $lydia;
    private string $wakeDirectory;

    /**
     * Creates the tables, switches the feature on and adds Lydia with authored texts and her Dynamic profile flag set.
     */
    protected function setUp(): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        (new ConfigManager())->set(ConfigManager::BIOGRAPHY_DYNAMIC_ENABLED, true);
        // Most tests update from one or two lines; the fewest-events check has its own tests.
        (new ConfigManager())->set(ConfigManager::BIOGRAPHY_DYNAMIC_MIN_UPDATE_EVENTS, 0);
        $this->lydia = $this->database->addNpc('Lydia');
        $this->database->connection->executeStatement(
            'UPDATE core_npc SET dynamic_profile = 1, lock_profile = 0, ' . self::AUTHORED
            . ", extended_data = '{\"state\": {\"activity\": \"Idle\"}}' WHERE character_id = :id",
            ['id' => $this->lydia]
        );
        $this->wakeDirectory = sys_get_temp_dir() . '/chim-wake-' . bin2hex(random_bytes(4));
    }

    /**
     * Drops the temporary schema and the wake directory.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
        @unlink("{$this->wakeDirectory}/" . DynamicBiographyWorker::NAME);
        @rmdir($this->wakeDirectory);
    }

    /**
     * A queued request runs one call per default field, then the recent developments, and publishes them together with a copy.
     */
    public function testRequestedUpdateCallsEachFieldAndPublishesEverything(): void
    {
        $this->database->addLine(100, $this->lydia, 'I will stand watch tonight.');
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $before = $this->row($this->lydia);
        $completion = $this->script([
            'personality' => 'Loyal, and newly wary of strangers.',
            'occupation' => 'UNCHANGED',
            'speechstyle' => 'Dry, with a new edge of humour.',
            'goals' => '{"ops": [{"op": "complete", "id": "protect"}, {"op": "add", "text": "Find who attacked the Thane."}]}',
            'recent_developments' => 'Lydia kept watch through the night.',
        ]);

        $report = $this->worker($completion)->run(new WorkerLimits(5));

        $this->assertSame(1, $report->unitsDone);
        $this->assertSame(
            ["npc:{$this->lydia}:personality", "npc:{$this->lydia}:occupation", "npc:{$this->lydia}:speechstyle", "npc:{$this->lydia}:goals", "npc:{$this->lydia}:recent_developments"],
            array_column(array_column($completion->calls, 'meta'), 'request_id')
        );
        $this->assertSame([false, false, false, true, false], array_column($completion->calls, 'json'));
        $this->assertStringContainsString('# Backstory (fixed, never changes)', $completion->promptText(0));
        $this->assertStringContainsString('I will stand watch tonight.', $completion->promptText(0));

        $document = $this->document($this->lydia);
        $this->assertSame('Lydia kept watch through the night.', $document['text']);
        $this->assertSame('Loyal, and newly wary of strangers.', $document['profile']['personality']);
        $this->assertArrayNotHasKey('occupation', $document['profile']);
        $this->assertSame(['completed', 'active'], array_column($document['profile']['goals'], 'status'));
        $this->assertSame(100, $document['event_gamets']);
        $this->assertSame(100, $document['updated_gamets']);

        // Authored columns are untouched; only extended_data changed, and its other keys stay.
        $after = $this->row($this->lydia);
        $this->assertSame(['activity' => 'Idle'], json_decode((string) $after['extended_data'], true)['state']);
        unset($before['extended_data'], $after['extended_data']);
        $this->assertSame($before, $after);

        // The replaced document (none yet) was copied, and the request is gone.
        $this->assertSame(1, $this->database->count('core_npc_dynamic_profile_history', 'character_id = :id', ['id' => $this->lydia]));
        $this->assertSame(0, $this->database->count('core_npc_biography_request'));

        // The prompt shows the evolved values instead of the authored ones, while the field is selected.
        $profile = $this->promptProfile($this->lydia);
        $this->assertSame('Loyal, and newly wary of strangers.', $profile['personality']);
        $this->assertSame('Housecarl', $profile['occupation']);
        $this->assertStringContainsString('Find who attacked the Thane.', (string) $profile['goals']);
        $this->assertStringNotContainsString('Protect the Thane.', (string) $profile['goals']);
        $this->pickFields($this->lydia, ['occupation']);
        $this->assertSame('Loyal', $this->promptProfile($this->lydia)['personality']);
    }

    /**
     * One unusable answer writes nothing at all: no field, no text, no copy; the request stays and the unit waits to retry.
     */
    public function testOneBadAnswerWritesNothing(): void
    {
        $this->database->addLine(100, $this->lydia, 'Hello.');
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $before = $this->row($this->lydia);
        $completion = $this->script([
            'personality' => 'Changed.',
            'occupation' => str_repeat('x', NpcDynamicBiography::MAX_FIELD_LENGTH + 1),
        ]);

        $report = $this->worker($completion)->run(new WorkerLimits(5));

        $this->assertSame(0, $report->unitsDone);
        $this->assertSame(1, $report->unitsFailed);
        $this->assertCount(2, $completion->calls);
        $this->assertSame($before, $this->row($this->lydia));
        $this->assertSame(0, $this->database->count('core_npc_dynamic_profile_history'));
        $this->assertSame(1, $this->database->count('core_npc_biography_request'));
        $this->assertSame(1, $this->database->count('core_worker_unit', 'unit_key = :key', ['key' => "npc:{$this->lydia}"]));

        // A goals answer that is not the JSON object asked for fails the same way.
        $this->database->connection->executeStatement('DELETE FROM core_worker_unit');
        $goals = $this->script(['goals' => 'Lydia wants to rest.']);
        $this->worker($goals)->run(new WorkerLimits(5));
        $this->assertCount(4, $goals->calls);
        $this->assertSame($before, $this->row($this->lydia));
    }

    /**
     * An invalid goals operation is skipped alone; the valid ones and the other fields are still published.
     */
    public function testInvalidGoalOperationsAreSkipped(): void
    {
        $this->database->addLine(100, $this->lydia, 'Hello.');
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $adds = implode(', ', array_map(static fn (int $n): string => "{\"op\": \"add\", \"text\": \"Goal {$n}.\"}", range(1, 6)));
        $completion = $this->script([
            'personality' => 'Calmer.',
            'goals' => "{\"ops\": [{\"op\": \"complete\", \"id\": \"unknown\"}, {\"op\": \"delete\", \"id\": \"protect\"}, {$adds}]}",
        ]);

        $report = $this->worker($completion)->run(new WorkerLimits(5));

        $this->assertSame(1, $report->unitsDone);
        $document = $this->document($this->lydia);
        $this->assertSame('Calmer.', $document['profile']['personality']);
        $this->assertSame(['Protect the Thane.', 'Goal 1.', 'Goal 2.', 'Goal 3.', 'Goal 4.', 'Goal 5.'], array_column($document['profile']['goals'], 'text'));
        $this->assertSame('active', $document['profile']['goals'][0]['status']);

        // With no valid operation left, goals stay as they were and the rest is published.
        $this->database->addLine(200, $this->lydia, 'Again.');
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $this->worker($this->script(['goals' => '{"ops": [{"op": "abandon", "id": "missing"}]}', 'recent_developments' => 'Still here.']))
            ->run(new WorkerLimits(5));
        $this->assertSame('Still here.', $this->document($this->lydia)['text']);
        $this->assertCount(6, $this->document($this->lydia)['profile']['goals']);
    }

    /**
     * Turning the switch off between two calls stops the run with nothing written.
     */
    public function testSwitchOffBetweenCallsStops(): void
    {
        $this->database->addLine(100, $this->lydia, 'Hello.');
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $completion = new ScriptedFieldCompletion(static function (string $field): string {
            (new ConfigManager())->set(ConfigManager::BIOGRAPHY_DYNAMIC_ENABLED, false);

            return 'Changed.';
        });

        $this->worker($completion)->run(new WorkerLimits(5));

        $this->assertCount(1, $completion->calls);
        $this->assertSame([], $this->document($this->lydia));
    }

    /**
     * Without a request an NPC is due after min_events new events or a newer middle-term summary, at most once per min_interval_hours.
     */
    public function testThresholdsAndInterval(): void
    {
        $worker = $this->worker($this->script([]));
        $this->addLines(1000, 29);
        $this->assertSame(0, $worker->pendingUnits());
        $this->addLines(2000, 1);
        $this->assertSame(1, $worker->pendingUnits());
        $worker->run(new WorkerLimits(5));
        $this->assertSame(2000, $this->document($this->lydia)['updated_gamets']);

        // Thirty more events within the interval wait; after 24 game hours they are due.
        $this->addLines(3000, 30);
        $this->assertSame(0, $worker->pendingUnits());
        $this->database->addLine(2000 + self::DAY, $this->lydia, 'A day later.');
        $this->assertSame(1, $worker->pendingUnits());
        $worker->run(new WorkerLimits(5));
        $this->assertSame(0, $worker->pendingUnits());

        // A newer middle-term summary alone is enough once the interval passed, and its text reaches the prompt.
        $key = 2000 + self::DAY + 5;
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET extended_data = jsonb_set(extended_data, '{middle_term_memory}', CAST(:summaries AS jsonb)) WHERE character_id = :id",
            ['summaries' => json_encode([(string) $key => 'Lydia remembers the long road.']), 'id' => $this->lydia]
        );
        $this->assertSame(0, $worker->pendingUnits());
        $this->database->addLine(2000 + 2 * self::DAY, 0, 'Time passes.');
        $completion = $this->script([]);
        $this->assertSame(1, $this->worker($completion)->pendingUnits());
        $this->worker($completion)->run(new WorkerLimits(5));
        $this->assertStringContainsString('Lydia remembers the long road.', $completion->promptText(0));
        $this->assertSame($key, $this->document($this->lydia)['middle_term_key']);
    }

    /**
     * With fewer than min_update_events new events nothing is updated: a summary does not make the NPC due and Update profile now is dropped; Force update still runs.
     */
    public function testFewEventsSkipEveryUpdateButAForcedOne(): void
    {
        (new ConfigManager())->set(ConfigManager::BIOGRAPHY_DYNAMIC_MIN_UPDATE_EVENTS, 3);
        $this->addLines(100, 2);
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET extended_data = jsonb_set(extended_data, '{middle_term_memory}', CAST(:summaries AS jsonb)) WHERE character_id = :id",
            ['summaries' => json_encode(['50' => 'Lydia remembers little.']), 'id' => $this->lydia]
        );
        $completion = $this->script([]);
        $worker = $this->worker($completion);
        $this->assertSame(0, $worker->pendingUnits());

        // An Update profile now queued before the check (an older page, or the API) is dropped with no model call.
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $report = $worker->run(new WorkerLimits(5));
        $this->assertSame(0, $report->unitsDone);
        $this->assertSame([], $completion->calls);
        $this->assertSame([], $this->document($this->lydia));
        $this->assertSame(0, $this->database->count('core_npc_biography_request'));

        // Force update runs with what there is, and tells the model that little happened.
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH, true);
        $this->assertSame(1, $worker->run(new WorkerLimits(5))->unitsDone);
        $this->assertStringContainsString('Very little is recorded since the last update', $completion->promptText(0));
        $this->assertSame(101, $this->document($this->lydia)['event_gamets']);

        // A third event after the cursor is still too few; three are enough with the summary newer than the one read.
        $this->addLines(200, 2);
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET extended_data = jsonb_set(extended_data, '{middle_term_memory}', CAST(:summaries AS jsonb)) WHERE character_id = :id",
            ['summaries' => json_encode(['50' => 'Lydia remembers little.', '150' => 'Lydia remembers more.']), 'id' => $this->lydia]
        );
        (new ConfigManager())->set(ConfigManager::BIOGRAPHY_DYNAMIC_MIN_INTERVAL_HOURS, 0);
        $this->assertSame(0, $worker->pendingUnits());
        $this->addLines(300, 1);
        $this->assertSame(1, $worker->pendingUnits());
    }

    /**
     * A recent developments answer of UNCHANGED keeps the previous note instead of failing or inventing one.
     */
    public function testUnchangedRecentDevelopmentsKeepThePreviousNote(): void
    {
        $this->update(100, ['recent_developments' => 'Lydia kept watch.']);
        $this->update(200, ['recent_developments' => 'UNCHANGED']);

        $this->assertSame('Lydia kept watch.', $this->document($this->lydia)['text']);
        $this->assertSame(200, $this->document($this->lydia)['updated_gamets']);
    }

    /**
     * Each call of an update keeps its request-log row in the document, and the editor route serves exactly those prompts.
     */
    public function testPromptsOfTheLastUpdateAreKeptAndServed(): void
    {
        $this->database->addLine(100, $this->lydia, 'I will stand watch tonight.');
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        // An older row of the same call must not be picked up.
        $older = $this->logCall("npc:{$this->lydia}:personality", [['role' => 'user', 'content' => 'OLD PROMPT']], 'Old.');
        $answers = ['personality' => 'Warm and patient.', 'recent_developments' => 'Lydia kept watch.'];
        $completion = new ScriptedFieldCompletion(function (string $field) use ($answers): string {
            return $answers[$field] ?? ($field === 'goals' ? '{"ops": []}' : 'UNCHANGED');
        });
        $logging = new LoggingCompletion($completion, fn (string $correlation, array $messages, string $answer): int => $this->logCall($correlation, $messages, $answer));

        $this->worker($logging)->run(new WorkerLimits(5));

        // Read as the editor reads it: in call order, whatever key order the stored JSON keeps.
        $prompts = NpcDynamicBiography::documentOf($this->document($this->lydia))['prompts'];
        $this->assertSame(['personality', 'occupation', 'speechstyle', 'goals', 'recent_developments'], array_keys($prompts));
        $this->assertNotSame($older, $prompts['personality']);
        $control = new DynamicProfileControl(new ConfigManager(), new WorkerWake($this->wakeDirectory));
        $this->assertSame(array_keys($prompts), $control->status($this->lydia)['prompt_calls']);
        $served = array_column($control->prompts($this->lydia), null, 'call');
        $this->assertTrue($served['personality']['available']);
        $this->assertSame('Warm and patient.', $served['personality']['response']);
        $this->assertSame(['system', 'user'], array_values(array_unique(array_column($served['personality']['messages'], 'role'))));
        $this->assertStringContainsString('Three paragraphs of prose', end($served['personality']['messages'])['content']);
        $this->assertStringContainsString('I will stand watch tonight.', implode("\n", array_column($served['personality']['messages'], 'content')));

        // A document pointing at another row (another call, NPC or purpose) or at a private row serves nothing from it.
        $foreign = $this->logCall('npc:999:personality', [['role' => 'user', 'content' => 'FOREIGN']], 'Foreign.');
        $private = $this->logCall("npc:{$this->lydia}:occupation", [], 'Hidden.', true);
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET extended_data = jsonb_set(extended_data, '{dynamic_biography,prompts}', CAST(:prompts AS jsonb)) WHERE character_id = :id",
            ['prompts' => json_encode(['personality' => $foreign, 'occupation' => $private, 'goals' => 987654]), 'id' => $this->lydia]
        );
        $served = array_column($control->prompts($this->lydia), null, 'call');
        $this->assertSame(['call' => 'personality', 'log_id' => $foreign, 'available' => false, 'private' => false], $served['personality']);
        $this->assertSame(['private' => true, 'call' => 'occupation', 'log_id' => $private, 'available' => false], $served['occupation']);
        $this->assertFalse($served['goals']['available']);
        $this->assertStringNotContainsString('FOREIGN', json_encode($served));
        $this->assertStringNotContainsString('Hidden.', json_encode($served));
    }

    /**
     * A new text follows the authored one, which every text call shows; the last text is shown for facts, unless it tells changes.
     */
    public function testFieldCallsShowTheOriginalAndACleanLastText(): void
    {
        $this->update(100, ['personality' => 'Loyal and patient.', 'speechstyle' => 'Dry, and her jokes come slower now.']);
        $this->database->addLine(200, $this->lydia, 'Again.');
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $completion = $this->script([]);
        $this->worker($completion)->run(new WorkerLimits(5));

        [$personality, , $speech, $goals, $recent] = array_map($completion->promptText(...), range(0, 4));
        $this->assertStringContainsString("# Original \"Personality\", as its author wrote it: the form to follow\nLoyal\n", $personality);
        $this->assertStringContainsString("never as a model of wording or form\nLoyal and patient.", $personality);
        $this->assertStringContainsString('Personality: (given below)', $personality);
        $this->assertStringContainsString('replaces the old text whole', $personality);
        $this->assertStringContainsString("as its author wrote it: the form to follow\nDry\n", $speech);
        $this->assertStringNotContainsString('her jokes come slower now', $speech);
        $this->assertStringContainsString('Personality: Loyal and patient.', $speech);
        $this->assertStringNotContainsString('# Original', $goals);
        $this->assertStringNotContainsString('replaces the old text whole', $goals);
        $this->assertStringNotContainsString('# Original', $recent);
        // UNCHANGED then means the authored text, the only one shown, so the last one that tells changes goes.
        $this->assertSame(['personality' => 'Loyal and patient.'], $this->document($this->lydia)['profile']);
        $this->assertSame('Dry', $this->promptProfile($this->lydia)['speech_style']);
    }

    /**
     * A text that tells changes is asked for once more; the better of the two answers is kept, and the cycle never fails for it.
     */
    public function testTextThatTellsChangesIsCorrectedOnce(): void
    {
        $answers = [
            'personality' => ['She is loyal. Her laugh comes slower now.', 'She is loyal. She laughs slowly.'],
            'speechstyle' => ['She still speaks drily.', str_repeat('x', NpcDynamicBiography::MAX_SPEECHSTYLE_LENGTH + 1)],
        ];
        $completion = new ScriptedFieldCompletion(static function (string $field) use (&$answers): string {
            return isset($answers[$field]) ? (string) array_shift($answers[$field])
                : match ($field) { 'goals' => '{"ops": []}', 'occupation' => 'UNCHANGED', default => 'Lydia carries on.' };
        });
        $this->database->addLine(100, $this->lydia, 'Hello.');
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);

        $this->assertSame(1, $this->worker($completion)->run(new WorkerLimits(5))->unitsDone);

        $this->assertCount(7, $completion->calls);
        $this->assertStringContainsString("- Her laugh comes slower now.\n", $completion->promptText(1));
        $this->assertStringNotContainsString('- She is loyal.', $completion->promptText(1));
        $profile = $this->document($this->lydia)['profile'];
        $this->assertSame('She is loyal. She laughs slowly.', $profile['personality']);
        $this->assertSame('She still speaks drily.', $profile['speechstyle']);
    }

    /**
     * A somewhat too long answer is cut at its last whole sentence or list line and the update is published; far too long is refused.
     */
    public function testLongAnswersAreCutAtASentenceInsteadOfLosingTheUpdate(): void
    {
        $sentence = str_repeat('a', 98) . '.';
        $personality = implode(' ', array_fill(0, 27, $sentence));
        $speech = "Phrases:\n" . implode("\n", array_fill(0, 25, '- Greeting: "' . str_repeat('b', 80) . '"'));
        $this->update(100, ['personality' => $personality, 'speechstyle' => $speech]);

        $profile = $this->document($this->lydia)['profile'];
        $this->assertSame(implode(' ', array_fill(0, 25, $sentence)), $profile['personality']);
        $this->assertLessThanOrEqual(NpcDynamicBiography::MAX_SPEECHSTYLE_LENGTH, mb_strlen($profile['speechstyle']));
        $this->assertStringStartsWith($profile['speechstyle'] . "\n", $speech);
        $this->assertStringEndsWith('b"', $profile['speechstyle']);

        $this->database->addLine(200, $this->lydia, 'Again.');
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $huge = $this->script(['personality' => implode(' ', array_fill(0, 60, $sentence))]);
        $this->assertSame(1, $this->worker($huge)->run(new WorkerLimits(5))->unitsFailed);
    }

    /**
     * A part nobody wrote is asked for as a first text; a written one may stay UNCHANGED.
     */
    public function testEmptyFieldsAreAskedForAsAFirstText(): void
    {
        $this->database->connection->executeStatement("UPDATE core_npc SET occupation = ' ' WHERE character_id = :id", ['id' => $this->lydia]);
        $this->database->connection->executeStatement("UPDATE core_npc_actor SET race = 'NordRace', gender = 'female' WHERE character_id = :id", ['id' => $this->lydia]);
        $this->database->addLine(100, $this->lydia, 'I keep the gate.');
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $completion = $this->script(['occupation' => 'Keeper of the gate.']);
        $this->worker($completion)->run(new WorkerLimits(5));

        $this->assertStringNotContainsString('Write it for the first time', $completion->promptText(0));
        $this->assertStringContainsString('Write it for the first time', $completion->promptText(1));
        $this->assertStringNotContainsString('# Original "Occupation"', $completion->promptText(1));
        $this->assertStringContainsString("# Current character sheet
Race: NordRace
Gender: female
Core identity", $completion->promptText(1));
        $this->assertSame('Keeper of the gate.', $this->document($this->lydia)['profile']['occupation']);
    }

    /**
     * Furniture, weapon and hidden menu lines stay out of the prompt, and what nobody says is told without a speaker.
     */
    public function testNoisyEventsStayOutAndNarrationHasNoSpeaker(): void
    {
        $event = fn (int $gamets, string $type, string $text) => ContextEvent::record(
            WorkerDatabase::PLAYTHROUGH, $type, $gamets, 0, null, [['character_id' => $this->lydia, 'role' => 'present']], null, [],
            ['text' => $text], [], null, null, new DateTimeImmutable()
        );
        $event(100, 'npc.action', 'Lydia starts using the Chair.');
        $event(101, 'npc.action', 'Lydia stops using the Chair.');
        $event(102, 'player.action', 'Varek draws Iron Mace.');
        $event(103, 'menu_dialogue', 'DialogueGenericHello');
        $event(104, 'player.action', 'Varek attacks Corrupted Shade.');
        $event(105, 'menu_dialogue', 'Need a dagger?');
        $this->database->addLine(106, $this->lydia, 'Behind you!');
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $completion = $this->script([]);
        $this->worker($completion)->run(new WorkerLimits(5));

        $prompt = $completion->promptText(0);
        foreach (['the Chair', 'Iron Mace', 'DialogueGeneric', 'Someone: Varek'] as $noise) {
            $this->assertStringNotContainsString($noise, $prompt);
        }
        $this->assertMatchesRegularExpression('/[AP]M: Varek attacks Corrupted Shade\./', $prompt);
        $this->assertStringContainsString('Someone: Need a dagger?', $prompt);
        $this->assertStringContainsString('Lydia: Behind you!', $prompt);
    }

    /**
     * Personality may be about three paragraphs: up to MAX_PERSONALITY_LENGTH characters, while other fields keep their limit.
     */
    public function testPersonalityTakesThreeParagraphs(): void
    {
        $this->database->addLine(100, $this->lydia, 'Hello.');
        $long = implode("\n\n", [str_repeat('a', 800), str_repeat('b', 800), str_repeat('c', 800)]);
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $completion = $this->script(['personality' => $long]);
        $this->assertSame(1, $this->worker($completion)->run(new WorkerLimits(5))->unitsDone);
        $this->assertSame($long, $this->document($this->lydia)['profile']['personality']);
        $this->assertStringContainsString('about 300 words', $completion->promptText(0));

        $this->database->addLine(200, $this->lydia, 'Again.');
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $tooLong = $this->script(['personality' => str_repeat('x', NpcDynamicBiography::MAX_PERSONALITY_LENGTH + 1)]);
        $this->assertSame(1, $this->worker($tooLong)->run(new WorkerLimits(5))->unitsFailed);
        $this->assertSame($long, $this->document($this->lydia)['profile']['personality']);
        $this->assertSame(NpcDynamicBiography::MAX_FIELD_LENGTH, NpcDynamicBiography::maxLengthOf('occupation'));
    }

    /**
     * Records one call in core_llm_request_log as the LLM recorder does, and returns its ID.
     *
     * @param list<array{role: string, content: string}> $messages
     */
    private function logCall(string $correlation, array $messages, string $answer, bool $private = false): int
    {
        $entry = LlmRequestLog::start(
            'fake', 'fake-model', null, [],
            $private ? ['private_npc_context' => true] : ['messages' => $messages],
            null, NpcDynamicBiography::PROMPT_PURPOSE, $correlation, null
        );
        LlmRequestLog::finish((int) $entry->getId(), 'completed', 1, 200, $private ? null : $answer, null, null, 'stop', null, null, null);

        return (int) $entry->getId();
    }

    /**
     * Revert puts the previous text and fields back and keeps the cursor; a stale revision is refused.
     */
    public function testRevertRestoresThePreviousVersion(): void
    {
        $control = new DynamicProfileControl(new ConfigManager(), new WorkerWake($this->wakeDirectory));
        $this->update(100, ['personality' => 'First change.', 'recent_developments' => 'First text.']);
        $this->update(200, ['personality' => 'Second change.', 'recent_developments' => 'Second text.']);
        $this->assertSame(2, $control->status($this->lydia)['copies']);

        try {
            $control->revert($this->lydia, 'stale');
            $this->fail('A stale revision was accepted.');
        } catch (DynamicProfileRefused $refusal) {
            $this->assertSame(DynamicProfileRefused::STALE_REVISION, $refusal->reason);
        }
        $status = $control->revert($this->lydia, $control->status($this->lydia)['revision']);

        $document = $this->document($this->lydia);
        $this->assertSame('First text.', $document['text']);
        $this->assertSame('First change.', $document['profile']['personality']);
        $this->assertSame(200, $document['updated_gamets']);
        $this->assertSame(1, $status['copies']);
        $this->assertSame('Loyal', $this->row($this->lydia)['personality']);
    }

    /**
     * Ten copies are kept per NPC and playthrough; the oldest go first.
     */
    public function testKeepsTenCopies(): void
    {
        for ($index = 1; $index <= 12; $index++) {
            $this->update($index * 100, ['recent_developments' => "Text {$index}."]);
        }

        $this->assertSame(NpcDynamicBiography::MAX_COPIES, $this->database->count('core_npc_dynamic_profile_history'));
        $this->assertSame(300, (int) $this->database->connection->fetchOne('SELECT MIN(updated_gamets) FROM core_npc_dynamic_profile_history'));
    }

    /**
     * The dynamic profile follows the timeline: a load restores it, drops later copies and every queued request.
     */
    public function testLoadRewindsTheProfileAndItsCopies(): void
    {
        $this->update(100, ['personality' => 'Before the save.', 'recent_developments' => 'Saved text.']);
        $this->database->save(150);
        $this->update(200, ['personality' => 'After the save.', 'recent_developments' => 'Later text.']);
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);

        $this->database->load(150);

        $document = $this->document($this->lydia);
        $this->assertSame('Before the save.', $document['profile']['personality']);
        $this->assertSame('Saved text.', $document['text']);
        $this->assertSame(1, $this->database->count('core_npc_dynamic_profile_history'));
        $this->assertSame(0, $this->database->count('core_npc_biography_request'));
        $this->assertSame('Loyal', $this->row($this->lydia)['personality']);
    }

    /**
     * Update profile now is refused with a reason while it cannot run, and otherwise queues, clears the retry delay and wakes the worker.
     */
    public function testRefreshRefusesWithAReasonOrQueues(): void
    {
        $control = new DynamicProfileControl(new ConfigManager(), new WorkerWake($this->wakeDirectory));
        $reason = static function (callable $call): ?string {
            try {
                $call();

                return null;
            } catch (DynamicProfileRefused $refusal) {
                return $refusal->reason;
            }
        };
        $this->assertSame(DynamicProfileRefused::NO_CONNECTOR, $reason(fn () => $control->refresh($this->lydia)));
        $this->database->connection->insert('core_llm_connector', ['id' => 901, 'enforce_json' => 1, 'prefill_json' => 0]);
        (new ConfigManager())->set(ConfigManager::LLM_BACKGROUND_LARGE, 901);
        (new ConfigManager())->set(ConfigManager::BIOGRAPHY_DYNAMIC_ENABLED, false);
        $this->assertSame(DynamicProfileRefused::DISABLED, $reason(fn () => $control->refresh($this->lydia)));
        (new ConfigManager())->set(ConfigManager::BIOGRAPHY_DYNAMIC_ENABLED, true);
        $this->database->connection->executeStatement('UPDATE core_npc SET lock_profile = 1 WHERE character_id = :id', ['id' => $this->lydia]);
        $this->assertSame(DynamicProfileRefused::LOCKED, $reason(fn () => $control->refresh($this->lydia)));
        $this->database->connection->executeStatement('UPDATE core_npc SET lock_profile = 0, dynamic_profile = 0 WHERE character_id = :id', ['id' => $this->lydia]);
        $this->assertSame(DynamicProfileRefused::NOT_DYNAMIC, $reason(fn () => $control->refresh($this->lydia)));
        $this->database->connection->executeStatement('UPDATE core_npc SET dynamic_profile = 1 WHERE character_id = :id', ['id' => $this->lydia]);
        $this->pickFields($this->lydia, []);
        $this->assertSame(DynamicProfileRefused::NO_FIELDS, $reason(fn () => $control->refresh($this->lydia)));
        $this->pickFields($this->lydia, ['personality']);
        $this->assertSame(DynamicProfileRefused::NOT_FOUND, $reason(fn () => $control->refresh(999999)));
        $this->assertSame(0, $this->database->count('core_npc_biography_request'));

        $this->database->connection->executeStatement(
            "INSERT INTO core_worker_unit (worker, unit_key, failures, last_error, retry_after, updated_at) "
            . "VALUES (:worker, :unit, 3, 'x', NOW() + INTERVAL '1 hour', NOW())",
            ['worker' => DynamicBiographyWorker::NAME, 'unit' => "npc:{$this->lydia}"]
        );
        $status = $control->refresh($this->lydia);

        $this->assertNotNull($status['queued_at']);
        $this->assertFalse($status['queued_forced']);
        $this->assertSame(1, $this->database->count('core_npc_biography_request'));
        $this->assertSame(0, $this->database->count('core_worker_unit'));
        $this->assertTrue((new WorkerWake($this->wakeDirectory))->consume(DynamicBiographyWorker::NAME));

        // With fewer new events than min_update_events only Force update is offered, and it queues a forced request.
        $this->database->connection->executeStatement('DELETE FROM core_npc_biography_request');
        (new ConfigManager())->set(ConfigManager::BIOGRAPHY_DYNAMIC_MIN_UPDATE_EVENTS, 2);
        $this->database->addLine(100, $this->lydia, 'Hello.');
        $control = new DynamicProfileControl(new ConfigManager(), new WorkerWake($this->wakeDirectory));
        $status = $control->status($this->lydia);
        $this->assertFalse($status['can_refresh']);
        $this->assertTrue($status['can_force']);
        $this->assertSame(DynamicProfileRefused::TOO_FEW_EVENTS, $status['reason']);
        $this->assertSame([1, 2], [$status['pending_events'], $status['min_update_events']]);
        $this->assertSame(DynamicProfileRefused::TOO_FEW_EVENTS, $reason(fn () => $control->refresh($this->lydia)));
        $this->assertSame(0, $this->database->count('core_npc_biography_request'));
        $status = $control->refresh($this->lydia, true);
        $this->assertTrue($status['queued_forced']);
        $this->database->addLine(101, $this->lydia, 'Again.');
        $this->assertTrue($control->status($this->lydia)['can_refresh']);
    }

    /**
     * An NPC set to Inherit follows biography.dynamic.npc_default: its Profile, then NPC defaults, then Global, else off; its own Yes or No wins.
     */
    public function testInheritedDynamicProfileResolvesLevelByLevel(): void
    {
        $this->database->addLine(100, $this->lydia, 'Hello.');
        $this->setOwnDynamic(null);
        // Each read is a new request, as in the editor: a fresh ConfigManager and no cached entity.
        $status = function (): array {
            Database::getEntityManager()->clear();

            return (new DynamicProfileControl(new ConfigManager(), new WorkerWake($this->wakeDirectory)))->status($this->lydia);
        };
        $worker = $this->worker($this->script([]));
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        // Nothing set: off by default.
        $this->assertSame(0, $worker->pendingUnits());
        $this->assertFalse($status()['dynamic_profile']);
        $this->assertSame('default', $status()['inherited']['source']);

        // Global on.
        (new ConfigManager())->set(ConfigManager::BIOGRAPHY_DYNAMIC_NPC_DEFAULT, true);
        $this->assertSame(1, $worker->pendingUnits());
        $this->assertSame(['value' => true, 'source' => 'global'], array_intersect_key($status()['inherited'], ['value' => 0, 'source' => 0]));

        // The NPC defaults profile says off, so it wins over Global; SQL and ConfigManager agree.
        $defaults = $this->npcDefaultsProfileId();
        $this->setProfileDefault($defaults, '0');
        $this->assertSame(0, $worker->pendingUnits());
        $this->assertSame(['value' => false, 'source' => 'npc_defaults'], array_intersect_key($status()['inherited'], ['value' => 0, 'source' => 0]));

        // The assigned profile says on (as a word, read as ConfigManager reads it), so it wins over NPC defaults.
        $this->database->connection->insert('core_profiles', ['id' => 7, 'label' => 'Followers', 'metadata' => json_encode(['settings' => new \stdClass()])]);
        $this->database->connection->executeStatement('UPDATE core_npc SET profile_id = 7 WHERE character_id = :id', ['id' => $this->lydia]);
        $this->setProfileDefault(7, ' Yes ');
        $this->assertSame(1, $worker->pendingUnits());
        $this->assertTrue($status()['dynamic_profile']);
        $this->assertSame(['value' => true, 'source' => 'profile'], array_intersect_key($status()['inherited'], ['value' => 0, 'source' => 0]));

        // The NPC's own No wins over everything; its own Yes does too.
        $this->setOwnDynamic(0);
        $this->assertSame(0, $worker->pendingUnits());
        $this->setProfileDefault(7, false);
        $this->setOwnDynamic(1);
        $this->assertSame(1, $worker->pendingUnits());

        // Back to Inherit with the profile on: the worker writes it and the prompt shows the text.
        $this->setOwnDynamic(null);
        $this->setProfileDefault(7, true);
        $this->worker($this->script(['recent_developments' => 'Inherited text.']))->run(new WorkerLimits(5));
        $this->assertSame('Inherited text.', $this->document($this->lydia)['text']);
        $this->assertSame('Inherited text.', $this->promptProfile($this->lydia)['recent_developments']);
        $this->setProfileDefault(7, false);
        $this->assertNull($this->promptProfile($this->lydia)['recent_developments']);
    }

    /**
     * Turning the inherited Dynamic profile off in the profile while the model answers voids the publication.
     */
    public function testProfileTurnedOffDuringTheCallsWritesNothing(): void
    {
        $this->database->addLine(100, $this->lydia, 'Hello.');
        $this->database->connection->insert('core_profiles', ['id' => 7, 'label' => 'Followers', 'metadata' => json_encode(['settings' => new \stdClass()])]);
        $this->database->connection->executeStatement('UPDATE core_npc SET profile_id = 7 WHERE character_id = :id', ['id' => $this->lydia]);
        $this->setOwnDynamic(null);
        $this->setProfileDefault(7, true);
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $completion = new ScriptedFieldCompletion(function (string $field): string {
            $this->setProfileDefault(7, false);

            return $field === 'goals' ? '{"ops": []}' : 'Changed.';
        });

        $report = $this->worker($completion)->run(new WorkerLimits(5));

        $this->assertSame(0, $report->unitsDone);
        $this->assertSame([], $this->document($this->lydia));
        $this->assertSame(0, $this->database->count('core_npc_dynamic_profile_history'));
    }

    /**
     * An explicit No (0) stays off although its Profile turns biography.dynamic.npc_default on: in the worker, ConfigManager and the editor.
     */
    public function testExplicitNoWinsOverAnInheritingProfile(): void
    {
        $this->database->addLine(100, $this->lydia, 'Hello.');
        $this->database->connection->insert('core_profiles', ['id' => 7, 'label' => 'Followers', 'metadata' => json_encode(['settings' => new \stdClass()])]);
        $this->database->connection->executeStatement('UPDATE core_npc SET profile_id = 7 WHERE character_id = :id', ['id' => $this->lydia]);
        $this->setProfileDefault(7, true);
        $this->setOwnDynamic(0);
        $this->database->connection->insert('core_llm_connector', ['id' => 901, 'enforce_json' => 1, 'prefill_json' => 0]);
        (new ConfigManager())->set(ConfigManager::LLM_BACKGROUND_LARGE, 901);
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);

        // Worker SQL: not a candidate, even with a queued request.
        $this->assertSame(0, $this->worker($this->script([]))->pendingUnits());
        // ConfigManager sees the profile on, but the NPC's own 0 decides for it.
        Database::getEntityManager()->clear();
        $this->assertTrue((new ConfigManager())->isOn(ConfigManager::BIOGRAPHY_DYNAMIC_NPC_DEFAULT, $this->lydia));
        $this->assertFalse(\Chim\Core\Entities\System\Npc::findByCharacterId($this->lydia)?->hasDynamicProfile());
        // Status and refresh agree.
        $control = new DynamicProfileControl(new ConfigManager(), new WorkerWake($this->wakeDirectory));
        $status = $control->status($this->lydia);
        $this->assertFalse($status['dynamic_profile']);
        $this->assertSame(0, $status['dynamic_own']);
        $this->assertSame(['value' => true, 'source' => 'profile'], array_intersect_key($status['inherited'], ['value' => 0, 'source' => 0]));
        try {
            $control->refresh($this->lydia);
            $this->fail('Update profile now accepted an NPC set to No.');
        } catch (DynamicProfileRefused $refusal) {
            $this->assertSame(DynamicProfileRefused::NOT_DYNAMIC, $refusal->reason);
        }
    }

    /**
     * Sets Lydia's own Dynamic profile: null to inherit, else 0 or 1.
     */
    private function setOwnDynamic(?int $value): void
    {
        $this->database->connection->executeStatement(
            'UPDATE core_npc SET dynamic_profile = :value WHERE character_id = :id',
            ['value' => $value, 'id' => $this->lydia]
        );
    }

    /**
     * Stores biography.dynamic.npc_default in a profile's settings, as written.
     */
    private function setProfileDefault(int $profileId, mixed $value): void
    {
        $this->database->connection->executeStatement(
            "UPDATE core_profiles SET metadata = jsonb_set(COALESCE(metadata, '{}'::jsonb) || jsonb_build_object('settings', COALESCE(metadata->'settings', '{}'::jsonb)), "
            . "'{settings,biography.dynamic.npc_default}', CAST(:value AS jsonb)) WHERE id = :id",
            ['value' => json_encode($value), 'id' => $profileId]
        );
        Database::getEntityManager()->clear();
    }

    /**
     * Returns the NPC defaults profile's ID, creating the row when the schema has none.
     */
    private function npcDefaultsProfileId(): int
    {
        $id = $this->database->connection->fetchOne('SELECT id FROM core_profiles WHERE settings_role = :role', ['role' => ConfigManager::NPC_DEFAULTS_ROLE]);
        if ($id !== false) {
            return (int) $id;
        }
        $this->database->connection->insert('core_profiles', [
            'id' => 2, 'label' => 'NPC defaults', 'settings_role' => ConfigManager::NPC_DEFAULTS_ROLE, 'metadata' => json_encode(['settings' => new \stdClass()]),
        ]);

        return 2;
    }

    /**
     * The field setting accepts only distinct current fields; a stored retired "skills" is dropped when read.
     */
    public function testFieldSelectionRules(): void
    {
        $manager = new ConfigManager();
        $settings = static fn (mixed $fields): array => [ConfigManager::OVERRIDES_FIELD => [ConfigManager::BIOGRAPHY_DYNAMIC_FIELDS => $fields]];
        $this->assertSame($settings(['goals', 'core']), $manager->validateMetadata(ConfigManager::SCOPE_PROFILE, $settings(['goals', 'core']), null));
        foreach ([['goals', 'goals'], ['bio'], ['skills'], 'goals', [1]] as $invalid) {
            try {
                $manager->validateMetadata(ConfigManager::SCOPE_PROFILE, $settings($invalid), null);
                $this->fail('Accepted ' . json_encode($invalid));
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(['goals'], NpcDynamicBiography::selectionOf(['skills', 'goals']));
        $this->assertSame(NpcDynamicBiography::DEFAULT_FIELDS, NpcDynamicBiography::resolveFields(false, null, null, static fn (): mixed => null)['fields']);
    }

    /**
     * Runs one requested update at a game time with the given answers by field.
     *
     * @param array<string, string> $answers
     */
    private function update(int $gamets, array $answers): void
    {
        $this->database->addLine($gamets, $this->lydia, "Line at {$gamets}.");
        NpcDynamicBiography::requestRefresh($this->lydia, WorkerDatabase::PLAYTHROUGH);
        $report = $this->worker($this->script($answers))->run(new WorkerLimits(5));
        if ($report->unitsDone !== 1) {
            throw new RuntimeException("The update at {$gamets} was not written.");
        }
    }

    /**
     * Records consecutive lines of Lydia, one gamets apart.
     */
    private function addLines(int $fromGamets, int $count): void
    {
        for ($index = 0; $index < $count; $index++) {
            $this->database->addLine($fromGamets + $index, $this->lydia, "Line {$index}.");
        }
    }

    /**
     * Returns a completion answering each field from the map; a missing field keeps its value and the text gets a default.
     *
     * @param array<string, string> $answers
     */
    private function script(array $answers): ScriptedFieldCompletion
    {
        return new ScriptedFieldCompletion(static fn (string $field): string => $answers[$field]
            ?? ($field === DynamicBiographyWorker::RECENT_DEVELOPMENTS ? 'Lydia carries on.' : ($field === 'goals' ? '{"ops": []}' : 'UNCHANGED')));
    }

    /**
     * Returns the NPC's stored dynamic profile document, [] when it has none.
     *
     * @return array<string, mixed>
     */
    private function document(int $characterId): array
    {
        $stored = $this->database->connection->fetchOne(
            "SELECT extended_data->'dynamic_biography' FROM core_npc WHERE character_id = :id",
            ['id' => $characterId]
        );

        return is_string($stored) ? json_decode($stored, true) : [];
    }

    /**
     * Returns the NPC's profile as a new dialogue process reads it.
     *
     * @return array<string, mixed>
     */
    private function promptProfile(int $characterId): array
    {
        Database::getEntityManager()->clear();

        return (array) (new CharacterManager())->profile($characterId);
    }

    /**
     * Stores an NPC's own dynamic-biography field selection in its metadata, keeping the other keys.
     */
    private function pickFields(int $characterId, mixed $fields): void
    {
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET metadata = jsonb_set(COALESCE(metadata, '{}'::jsonb), '{dynamic_biography_fields}', CAST(:fields AS jsonb)) "
            . 'WHERE character_id = :id',
            ['fields' => json_encode($fields), 'id' => $characterId]
        );
    }

    /**
     * Creates the worker with a scripted completion.
     */
    private function worker(TextCompletion $completion): DynamicBiographyWorker
    {
        return new DynamicBiographyWorker(new ConfigManager(), $completion);
    }

    /**
     * Returns the stored NPC row with every column as text, so two reads can be compared.
     *
     * @return array<string, mixed>
     */
    private function row(int $characterId): array
    {
        return $this->database->connection->fetchAssociative('SELECT * FROM core_npc WHERE character_id = :id', ['id' => $characterId]);
    }

    /**
     * Private events cannot schedule an update or enter provider input when a public line makes it due.
     */
    public function testPrivateEventsDoNotScheduleOrReachTheBiographyModel(): void
    {
        $config = new ConfigManager();
        $config->set(ConfigManager::BIOGRAPHY_DYNAMIC_MIN_EVENTS, 1);
        $this->pickFields($this->lydia, ['personality']);
        $this->database->setNpcSetting($this->lydia, ConfigManager::CONTEXT_INCLUDE_AMBIENT_DIALOGUE, false);
        $types = [
            'bgl.thought' => 'PRIVATE BACKGROUND LIFE THOUGHT',
            'memory.recall' => 'RECALLED PRIVATE MEMORY',
            'ambient_dialogue' => 'DISABLED AMBIENT LINE',
        ];
        foreach ($types as $type => $text) {
            ContextEvent::record(
                WorkerDatabase::PLAYTHROUGH,
                $type,
                1000,
                0,
                $type === 'ambient_dialogue' ? 'spoken' : null,
                [['character_id' => $this->lydia, 'role' => 'present']],
                null,
                [],
                ['text' => $text],
                [],
                null,
                null,
                new DateTimeImmutable()
            );
        }
        $this->assertSame(0, $this->worker($this->script([]))->pendingUnits());

        $this->database->addLine(2000, $this->lydia, 'PUBLIC NPC LINE');
        $completion = $this->script(['personality' => 'UNCHANGED', 'recent_developments' => 'Public developments.']);
        $this->assertSame(1, $this->worker($completion)->run(new WorkerLimits(5))->unitsDone);
        $this->assertStringContainsString('PUBLIC NPC LINE', $completion->promptText(0));
        foreach ($types as $text) {
            $this->assertStringNotContainsString($text, $completion->promptText(0));
        }
    }

}
