<?php

/**
 * Runs whole dialogue turns through the real API with DialogueTurnHarness, for the turn's main paths.
 *
 * Each test is one scenario: a plain three-line reply, the player's own voice (slow, and ready during prep), a
 * two-step action, an order agreed to in words only, the four schedule replies, a Cheat Mode direction, a nameless actor nearby, a reply cancelled while it streams, and a voice provider that fails. Each also records its
 * snapshot and timings when CHIM_TURN_SNAPSHOT_DIR is set, so a change meant only to make the turn faster can
 * show its turn is unchanged:
 *
 *   CHIM_TURN_SNAPSHOT_DIR=/tmp/turn-base vendor/bin/phpunit tests/Dialogue/DialogueTurnHarnessTest.php   (base tree)
 *   CHIM_TURN_SNAPSHOT_DIR=/tmp/turn-branch vendor/bin/phpunit tests/Dialogue/DialogueTurnHarnessTest.php (branch tree)
 *   diff -r -x '*.timings.json' /tmp/turn-base /tmp/turn-branch
 *
 * The *.timings.json files hold when each service call ran and when each line was ready, in ms from the turn's start.
 * Needs CHIM_TEST_DATABASE_URL and a tree without config/config.inc.php (tests/README.md).
 */
declare(strict_types=1);

namespace Chim\Tests\Dialogue;

use Chim\Core\DbManager\Dao\NpcScheduleDAO;
use Chim\Core\DbManager\Dao\PrismaHistoryReadDAO;
use Chim\Core\DbManager\Database;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\NpcTaskAction;
use Chim\Managers\ActionsManager\SheatheWeaponAction;
use Chim\Managers\ActionsManager\ToastAction;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\PrismaHistoryDelete;
use Chim\Tests\Dialogue\Support\DialogueTurnHarness;
use PHPUnit\Framework\TestCase;

final class DialogueTurnHarnessTest extends TestCase
{
    private const FIRST = 'Whiterun is my home, my Thane.';
    private const SECOND = 'The walls are old but they are strong, the guards are loyal to the Jarl, and the market below Dragonsreach is never quiet.';
    private const THIRD = 'If dragons come again I will stand on those walls beside you, and I will not let a single one of them reach the Gildergreen.';

    private DialogueTurnHarness $harness;

    /**
     * Starts the harness on a fresh test schema.
     */
    protected function setUp(): void
    {
        $this->harness = DialogueTurnHarness::start();
    }

    /**
     * Stops the fake services and drops the schema.
     */
    protected function tearDown(): void
    {
        $this->harness->close();
    }

    /**
     * A streamed reply of three sentences reaches the game as three voiced lines, in order, after the player's line.
     */
    public function testPlainReplyStreamsThreeVoicedLines(): void
    {
        // MiniMe takes 40 ms, so a change that overlaps it with other work shows in the timings.
        $turn = $this->harness->run(['llm' => self::reply(), 'minime_delay_ms' => 40]);
        DialogueTurnHarness::record('plain-reply', $turn);

        $this->assertCount(1, $turn['llm_bodies'], $turn['answer'] . $turn['log']);
        $this->assertStringContainsString('Lydia, what do you think of Whiterun?', $turn['llm_bodies'][0]);
        $lines = $this->npcLines($turn);
        $this->assertSame([self::FIRST, self::SECOND, self::THIRD], array_column($lines, 'text'), $turn['answer'] . $turn['log']);
        $this->assertSame([0, 1, 2], array_map(static fn (array $line): int => $line['segment']['index'], $lines));
        $this->assertSame(['delivered'], array_values(array_unique(array_column($lines, 'status'))));
        $this->assertNotContains('', array_column($lines, 'audio_file'));
        $this->assertSame('player_line', $turn['messages'][0]['kind']);
        $this->assertSame('', $turn['messages'][0]['audio_file']);
    }

    /**
     * The scene is classified only once every line is with the game, and its tone reaches the next turn's prompt.
     */
    public function testSceneIsClassifiedAfterTheReplyForTheNextTurn(): void
    {
        $turn = $this->harness->run(['llm' => self::reply(), 'decision' => ['q1' => 'o2']]);
        $scene = array_values(array_filter($turn['calls'], static fn (array $call): bool => str_contains($call['body'], 'dominant genre')));
        $this->assertCount(1, $scene, $turn['answer'] . $turn['log']);
        $this->assertGreaterThan(max(array_column($this->npcLines($turn), 'completed_ms')), $scene[0]['start_ms']);
        $this->assertStringContainsString(substr(self::FIRST, 0, 20), $scene[0]['body']);
        $this->assertStringNotContainsString('Scene tone for this reply', $turn['llm_bodies'][0]);

        // The game reports the lines spoken, so they enter the history.
        $connection = $this->harness->schema->connection;
        $this->assertSame(1, (int) $connection->fetchOne("SELECT COUNT(*) FROM core_context_event WHERE context_metadata->>'scene_genre' = 'action'"));
        $connection->executeStatement("UPDATE core_context_event SET dialogue_status = 'spoken' WHERE dialogue_status = 'pending'");
        $next = $this->harness->run(['llm' => self::reply()]);
        $this->assertStringContainsString('The mood is urgent and physical', $next['llm_bodies'][0] ?? '', $next['answer'] . $next['log']);
    }

    /**
     * With the player's voice on, the player's line is voiced and still queued before the NPC's lines.
     */
    public function testPlayerVoiceComesBeforeTheReply(): void
    {
        $this->harness->setting(ConfigManager::PLAYER_TTS, true);
        // Each voice takes 100 ms, so a change that voices the player alongside the reply shows in the timings.
        $turn = $this->harness->run(['llm' => self::reply(), 'tts_delay_ms' => 100]);
        DialogueTurnHarness::record('player-voice', $turn);

        $this->assertSame('player_line', $turn['messages'][0]['kind'], $turn['answer'] . $turn['log']);
        $this->assertSame('delivered', $turn['messages'][0]['status']);
        $this->assertNotSame('', $turn['messages'][0]['audio_file'], $turn['answer'] . $turn['log']);
        $this->assertSame([self::FIRST, self::SECOND, self::THIRD], array_column($this->npcLines($turn), 'text'));
    }

    /**
     * A player voice that is ready while the reply is still being prepared is queued before the NPC's lines.
     */
    public function testPlayerVoiceReadyDuringPrep(): void
    {
        $this->harness->setting(ConfigManager::PLAYER_TTS, true);
        // The voice takes 20 ms and MiniMe 300 ms, so the timings show whether the player's line waits for the model call.
        $turn = $this->harness->run(['llm' => self::reply(), 'tts_delay_ms' => 20, 'minime_delay_ms' => 300]);
        DialogueTurnHarness::record('player-voice-during-prep', $turn);

        $this->assertSame('player_line', $turn['messages'][0]['kind'], $turn['answer'] . $turn['log']);
        $this->assertSame('delivered', $turn['messages'][0]['status']);
        $this->assertNotSame('', $turn['messages'][0]['audio_file'], $turn['answer'] . $turn['log']);
        $this->assertSame([self::FIRST, self::SECOND, self::THIRD], array_column($this->npcLines($turn), 'text'));
    }

    /**
     * On a line the game offers two-step actions for, the reply's action is resolved by the decision model and queued as an action.
     * Once spoken, the lines are in the in-game history, and clearing them keeps them out of the next prompt; a private line stays.
     */
    public function testTwoStepActionIsProposed(): void
    {
        $turn = $this->harness->run(['llm' => self::reply('Sheathe my sword')], [
            DialogueActions::CAPABILITY => 1,
            SheatheWeaponAction::CAPABILITY => 1,
            'routing' => ['target_mode' => 'direct', 'listener_name' => DialogueTurnHarness::NPC_NAME],
            'location' => ['cell_rid' => '0001A26F'],
            'actors' => ['present' => [['rid' => DialogueTurnHarness::NPC_RID, 'name' => DialogueTurnHarness::NPC_NAME]]],
        ]);
        DialogueTurnHarness::record('two-step-action', $turn);

        $this->assertStringContainsString(
            trim(json_encode(DialogueActions::FREE_ACTION_INSTRUCTION, JSON_THROW_ON_ERROR), '"'),
            $turn['llm_bodies'][0] ?? '',
            $turn['answer'] . $turn['log']
        );
        $this->assertContains('/decision/api/alpha/decisions', array_column($turn['calls'], 'path'), $turn['answer'] . $turn['log']);
        $this->assertContains(DialogueActions::MESSAGE_TYPE, array_column($turn['messages'], 'type'), json_encode($turn['messages']) . $turn['answer'] . $turn['log']);
        $this->assertSame([self::FIRST, self::SECOND, self::THIRD], array_column($this->npcLines($turn), 'text'));

        // The game reports the lines spoken; one of them is private.
        $connection = $this->harness->schema->connection;
        $connection->executeStatement("UPDATE core_context_event SET dialogue_status = 'spoken', context_metadata = context_metadata "
            . "|| '{\"speech_confirmation\": \"confirmed\", \"reason\": \"played\"}' WHERE dialogue_status = 'pending'");
        $connection->executeStatement("UPDATE core_context_event SET context_metadata = context_metadata || '{\"visibility\": \"private\"}' "
            . "WHERE payload->>'text' = ?", [self::SECOND]);
        $marked = "SELECT COUNT(*) FROM core_context_event WHERE context_metadata->'reply_action' IS NOT NULL AND context_metadata->>'visibility' IS NULL";
        $this->assertGreaterThan(0, (int) $connection->fetchOne($marked));
        $load = ['playthrough_id' => DialogueTurnHarness::PLAYTHROUGH, 'session_id' => DialogueTurnHarness::SESSION];
        $items = PrismaHistoryReadDAO::read($load['playthrough_id'], $load['session_id'])['items'];
        $this->assertSame([self::THIRD, self::FIRST], array_column($items, 'text'));
        $this->assertSame(['gamets', 'kind', 'speaker', 'text', 'id', 'deletable'], array_keys($items[0]));
        $cleared = PrismaHistoryDelete::run(['type' => PrismaHistoryDelete::TYPE_CLEAR, 'event_ids' => []] + $load);
        $this->assertSame(array_column($items, 'id'), $cleared['result']['deleted'] ?? null);
        $this->assertSame(1, (int) $connection->fetchOne("SELECT COUNT(*) FROM core_context_event WHERE payload->>'text' = ?", [self::SECOND]));
        $next = $this->harness->run(['llm' => self::reply()]);
        $this->assertStringNotContainsString(self::FIRST, $next['llm_bodies'][0] ?? '', $next['answer'] . $next['log']);
        $this->assertCount(1, $next['llm_bodies'], $next['answer'] . $next['log']);
    }

    /**
     * A reply that agrees to sit down but names no action still sends the order, after the spoken lines.
     */
    public function testOrderAgreedInWordsOnlyIsSent(): void
    {
        // The orders are offered as follow, wait, release and seat: the seat is the fourth.
        $turn = $this->harness->run(['llm' => self::reply(), 'decision' => ['q1' => 'o4']], [
            DialogueActions::CAPABILITY => 1,
            CompanionOrders::CAPABILITY => 1,
            CompanionOrders::SEAT_CAPABILITY => 1,
            'dialogue' => ['text' => 'Take a seat.'],
            'routing' => ['target_mode' => 'direct'],
            'location' => ['cell_rid' => '0001A26F'],
            'actors' => ['present' => [['rid' => DialogueTurnHarness::NPC_RID, 'name' => DialogueTurnHarness::NPC_NAME]]],
        ]);
        DialogueTurnHarness::record('agreed-order', $turn);

        $actions = array_values(array_filter($turn['messages'], static fn (array $message): bool => $message['type'] === DialogueActions::MESSAGE_TYPE));
        $this->assertCount(1, $actions, json_encode($turn['messages']) . $turn['answer'] . $turn['log']);
        $this->assertStringContainsString('"verb":"sit"', json_encode($actions[0]['payload'], JSON_THROW_ON_ERROR));
        $this->assertSame([self::FIRST, self::SECOND, self::THIRD], array_column($this->npcLines($turn), 'text'));
    }

    /**
     * A toast the reply agrees to in words only ("Here's to the Dragon!") is sent too, with no companion order offered.
     */
    public function testToastAgreedInWordsOnlyIsSent(): void
    {
        $turn = $this->harness->run(['llm' => self::reply(), 'decision' => ['q1' => 'o1']], [
            DialogueActions::CAPABILITY => 1,
            ToastAction::CAPABILITY => 1,
            'dialogue' => ['text' => "Let's toast for the Naked Dragon!"],
            'routing' => ['target_mode' => 'direct'],
            'location' => ['cell_rid' => '0001A26F'],
            'actors' => ['present' => [['rid' => DialogueTurnHarness::NPC_RID, 'name' => DialogueTurnHarness::NPC_NAME]]],
        ]);
        DialogueTurnHarness::record('agreed-toast', $turn);

        $actions = array_values(array_filter($turn['messages'], static fn (array $message): bool => $message['type'] === DialogueActions::MESSAGE_TYPE));
        $this->assertCount(1, $actions, json_encode($turn['messages']) . $turn['answer'] . $turn['log']);
        $this->assertSame(ToastAction::ACTION, $actions[0]['payload']['result']['action'] ?? null);
        $this->assertSame([self::FIRST, self::SECOND, self::THIRD], array_column($this->npcLines($turn), 'text'));
    }

    /**
     * A Cheat Mode direction whose reply named no action is still resolved, with the direction as the intent.
     */
    public function testCheatModeDirectionWithoutActionIsResolved(): void
    {
        $turn = $this->harness->run(['llm' => self::reply()], [
            DialogueActions::CAPABILITY => 1,
            SheatheWeaponAction::CAPABILITY => 1,
            'dialogue' => ['text' => 'Sheathe your sword', 'compliance' => 'obey'],
            'routing' => ['target_mode' => 'direct'],
            'location' => ['cell_rid' => '0001A26F'],
            'actors' => ['present' => [['rid' => DialogueTurnHarness::NPC_RID, 'name' => DialogueTurnHarness::NPC_NAME]]],
        ]);
        DialogueTurnHarness::record('cheat-direction-action', $turn);

        $decision = array_values(array_filter($turn['calls'], static fn (array $call): bool => $call['path'] === '/decision/api/alpha/decisions'));
        $this->assertNotSame([], $decision, $turn['answer'] . $turn['log']);
        $this->assertStringNotContainsString('dialogue.agreed_order', $decision[0]['body']);
        $this->assertContains(DialogueActions::MESSAGE_TYPE, array_column($turn['messages'], 'type'), json_encode($turn['messages']) . $turn['log']);
    }

    /**
     * Each schedule operation the reply names, with its action_item, is published as that schedule action and plan,
     * and the chat messages carry the schedule rules once. With family lines on, the four schedule actions are one
     * chat line and a reply that names the family is still published as the operation its action_item names.
     */
    public function testScheduleRepliesArePublishedAsTheirPlans(): void
    {
        $db = Database::getEntityManager()->getConnection();
        $place = (int) $db->fetchOne("INSERT INTO core_location (kind, name, plugin, baseid, position_source, source, created_at, updated_at) "
            . "VALUES ('game', 'Riverwood', 'skyrim.esm', '00012345', 'none', 'fixture', NOW(), NOW()) RETURNING location_id");
        $db->executeStatement("INSERT INTO core_location_marker (location_id, marker_type, plugin, baseid) "
            . "VALUES (?, 'location_center', 'skyrim.esm', '000000C0')", [$place]);
        $npc = (int) $db->fetchOne('SELECT character_id FROM core_npc_actor WHERE refid = ?', [DialogueTurnHarness::NPC_RID]);
        $plan = ['kind' => 'stay', 'destination_location_id' => $place, 'arrive_minute' => 600, 'travel_minutes' => 30,
            'duration_minutes' => 120, 'recurrence' => 'daily'];
        $dao = new NpcScheduleDAO($db);
        $dao->write(DialogueTurnHarness::PLAYTHROUGH, $npc, null, $plan + ['name' => 'Fishing', 'enabled' => true], null, origin: 'dialogue');
        $dao->write(DialogueTurnHarness::PLAYTHROUGH, $npc, null, ['arrive_minute' => 1200, 'duration_minutes' => 60]
            + $plan + ['name' => 'Reading', 'enabled' => false], null, origin: 'dialogue');

        // The decision model's options are the offered schedule actions in table order, then create_task.
        foreach ([
            'create' => ['create_schedule', 'new|visit|Riverwood|15:00|60|Shopping|once:tomorrow', 'o1',
                ['id' => null, 'kind' => 'visit', 'name' => 'Shopping', 'arrive_minute' => 900, 'duration_minutes' => 60, 'enabled' => true]],
            'update' => ['update_schedule', 'R1|stay|Riverwood|08:00|90|Fishing', 'o2',
                ['id' => 1, 'kind' => 'stay', 'name' => 'Fishing', 'arrive_minute' => 480, 'duration_minutes' => 90, 'enabled' => true]],
            'cancel' => ['cancel_schedule', 'R1', 'o3',
                ['id' => 1, 'kind' => 'stay', 'name' => 'Fishing', 'arrive_minute' => 600, 'duration_minutes' => 120, 'enabled' => false]],
            'resume' => ['resume_schedule', 'R2', 'o4',
                ['id' => 2, 'kind' => 'stay', 'name' => 'Reading', 'arrive_minute' => 1200, 'duration_minutes' => 60, 'enabled' => true]],
            'family' => [DialogueActions::SCHEDULE_FAMILY, 'R1|stay|Riverwood|08:00|90|Fishing', 'o2',
                ['id' => 1, 'kind' => 'stay', 'name' => 'Fishing', 'arrive_minute' => 480, 'duration_minutes' => 90, 'enabled' => true]],
        ] as $operation => [$written, $item, $choice, $plan]) {
            if ($operation === 'family') {
                $this->harness->setting(ConfigManager::DIALOGUE_ACTIONS_FAMILY_LINES, true);
            }
            $action = $operation === 'family' ? 'update_schedule' : $written;
            $turn = $this->harness->run(['llm' => self::reply($written, $item), 'decision' => ['q1' => $choice]], [
                DialogueActions::CAPABILITY => 1,
                ActionReceipt::CAPABILITY => 1,
                NpcTaskAction::CAPABILITY => 1,
                'npc_schedules' => 1,
                'dialogue' => ['text' => 'Can we change your plans?'],
                'routing' => ['target_mode' => 'direct'],
                'location' => ['cell_rid' => '0001A26F'],
                'actors' => ['present' => [['rid' => DialogueTurnHarness::NPC_RID, 'name' => DialogueTurnHarness::NPC_NAME]]],
            ]);
            DialogueTurnHarness::record('schedule-' . $operation, $turn);
            $actions = array_values(array_filter($turn['messages'], static fn (array $message): bool => $message['type'] === DialogueActions::MESSAGE_TYPE));
            $result = $actions[0]['payload']['result'] ?? [];
            $this->assertSame($action, $result['action'] ?? null, json_encode($turn['messages']) . $turn['log']);
            $proposal = $result[$action]['proposal'] ?? [];
            $fields = ['id' => $proposal['id'] ?? null] + ($proposal['fields'] ?? []);
            $this->assertSame($plan, array_map(static fn (string $key): mixed => array_key_exists($key, $fields) ? $fields[$key] : 'missing', array_combine(array_keys($plan), array_keys($plan))), $operation);
            $chat = implode("\n", array_column(json_decode($turn['llm_bodies'][0], true, flags: JSON_THROW_ON_ERROR)['messages'], 'content'));
            $this->assertSame(1, substr_count($chat, 'new|stay|PLACE|HH:MM'), $operation);
        }
        $this->assertStringContainsString('schedule: Agree to visit, stay at or meet the player at a place, change a plan, cancel a plan or resume a plan.', $chat);
        $this->assertDoesNotMatchRegularExpression('/^update_schedule: /m', $chat);
        $decision = array_values(array_filter($turn['calls'], static fn (array $call): bool => str_contains($call['body'], 'spoken_intent')));
        $this->assertStringContainsString('"spoken_intent":"update_schedule"', $decision[0]['body'] ?? '');
    }

    /**
     * A Cheat Mode direction reaches only its own turn: it gets no player line or voice, and the next prompt lacks it.
     */
    public function testCheatModeDirectionIsNeitherVoicedNorRemembered(): void
    {
        $this->harness->setting(ConfigManager::PLAYER_TTS, true);
        $direction = 'Lydia feels unbearably hot';
        $turn = $this->harness->run(['llm' => self::reply()], ['dialogue' => ['text' => $direction, 'compliance' => 'obey']]);

        $this->assertStringContainsString($direction, $turn['llm_bodies'][0] ?? '', $turn['answer'] . $turn['log']);
        $this->assertStringNotContainsString('speech_to_answer', $turn['llm_bodies'][0]);
        $this->assertSame([self::FIRST, self::SECOND, self::THIRD], array_column($this->npcLines($turn), 'text'), $turn['answer'] . $turn['log']);
        $this->assertNotContains('player_line', array_column($turn['messages'], 'kind'));

        $next = $this->harness->run(['llm' => self::reply()]);
        $this->assertSame('player_line', $next['messages'][0]['kind'], $next['answer'] . $next['log']);
        $this->assertStringNotContainsString($direction, implode("\n", $next['llm_bodies']));
    }

    /**
     * An actor the game sends without a name, such as a house mannequin, gets no row among the nearby actors.
     */
    public function testNamelessActorIsNotListedNearby(): void
    {
        $turn = $this->harness->run(['llm' => self::reply()], ['actors' => ['present' => [
            ['rid' => DialogueTurnHarness::NPC_RID, 'name' => DialogueTurnHarness::NPC_NAME, 'distance' => 100.0],
            ['rid' => '1B00EA37', 'name' => '', 'distance' => 1583.48],
            ['rid' => '1B00EC67', 'name' => ' ', 'distance' => 1443.64],
            ['rid' => '0001A670', 'name' => 'Nenya', 'distance' => 93.0],
        ]]]);

        $prompt = $turn['llm_bodies'][0] ?? '';
        $this->assertStringContainsString('Nenya: 1 m away', $prompt, $turn['answer'] . $turn['log']);
        $this->assertSame(1, substr_count($prompt, ' m away'), $prompt);
    }

    /**
     * A reply cancelled while it streams (as dialogue.cancel or a newer line does) publishes no later line.
     *
     * A line is published once the next one closes, so the first two are out when the cancel comes with the reply's end.
     */
    public function testCancelledReplyPublishesNoStaleLine(): void
    {
        $reply = self::reply();
        $reply[3]['sql'] = "UPDATE core_message_queue SET status = 'cancelled', cancelled_at = NOW() WHERE status = 'pending'";
        $turn = $this->harness->run(['llm' => $reply]);
        DialogueTurnHarness::record('cancelled-reply', $turn);

        $published = array_filter($this->npcLines($turn), static fn (array $line): bool => $line['status'] === 'delivered');
        $this->assertSame([self::FIRST, self::SECOND], array_column($published, 'text'), json_encode($turn['messages']) . $turn['log']);
        $this->assertNotContains(self::THIRD, array_column($turn['messages'], 'text'));
    }

    /**
     * When the voice provider fails, every line still reaches the game, as text without audio.
     */
    public function testVoiceFailureSendsTextOnly(): void
    {
        $turn = $this->harness->run(['llm' => self::reply(), 'tts_status' => 500]);
        DialogueTurnHarness::record('voice-failure', $turn);

        $lines = $this->npcLines($turn);
        $this->assertSame([self::FIRST, self::SECOND, self::THIRD], array_column($lines, 'text'), $turn['answer'] . $turn['log']);
        $this->assertSame(['delivered'], array_values(array_unique(array_column($lines, 'status'))));
        $this->assertSame([''], array_values(array_unique(array_column($lines, 'audio_file'))));
    }

    /**
     * Returns the model's reply in streamed pieces: the side fields, then one sentence per piece, then the end.
     *
     * The sentences arrive 150 ms apart, so a line is published before the next sentence arrives.
     *
     * @return list<array{text: string, delay_ms?: int}>
     */
    private static function reply(string $action = '', ?string $item = null): array
    {
        $head = json_encode([
            'character' => DialogueTurnHarness::NPC_NAME, 'listener' => 'Player', 'emotion' => 'neutral', 'emotion_intensity' => 'medium',
            'gesture' => '', 'lang' => 'en', 'action' => $action, ...($item === null ? [] : ['action_item' => $item]),
        ], JSON_THROW_ON_ERROR);

        return [
            ['text' => substr($head, 0, -1) . ',"message":"' . self::FIRST . ' '],
            ['text' => self::SECOND . ' ', 'delay_ms' => 150],
            ['text' => self::THIRD, 'delay_ms' => 150],
            ['text' => '"}', 'delay_ms' => 150],
        ];
    }

    /**
     * Returns the NPC's reply lines of a turn, in queue order.
     *
     * @param array<string, mixed> $turn
     * @return list<array<string, mixed>>
     */
    private function npcLines(array $turn): array
    {
        return array_values(array_filter($turn['messages'], static fn (array $message): bool => $message['kind'] === 'npc_reply'));
    }
}
