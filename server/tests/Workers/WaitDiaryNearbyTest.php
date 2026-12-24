<?php

/**
 * Checks nearby and sleep authors on the automatic diary worker against a disposable PostgreSQL schema.
 *
 * Completions are scripted. No provider is contacted and no live game data is read.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\GameFile;
use Chim\Core\Entities\System\RequestedDiary;
use Chim\Drivers\Llm\Http\HttpConnectionInterface;
use Chim\Drivers\Llm\Http\HttpRequest;
use Chim\Drivers\Llm\Http\HttpTransportInterface;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Logging\LlmRequestRecorder;
use Chim\Managers\Diary\RequestedDiaries;
use Chim\Managers\Diary\WaitDiaries;
use Chim\Managers\Diary\WaitIngress;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Schema\Schema;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class WaitDiaryNearbyTest extends TestCase
{
    private const SESSION = '0a1b2c3d-1111-4222-8333-444455556666';
    private const REPLY = 'I kept watch while the hours passed.';

    private ?WorkerDatabase $database = null;

    private const REQUESTED_FIELDS = [
        'id', 'character_id', 'gamets', 'gametm', 'first_event_id', 'last_event_id', 'source_count', 'connector_id', 'text', 'written_at',
    ];

    private const AUTOMATIC_FIELDS = [
        'id', 'character_id', 'gamets', 'gametm', 'source_count', 'text', 'written_at', 'provenance',
    ];

    private int $connectorId = 0;

    private int $requests = 0;

    private int $rowSerial = 0;

    private ?NearbyDiaryScriptedTransport $transport = null;

    /**
     * Creates the diary tables, one plugin and one diary connector on a fresh playthrough.
     */
    protected function setUp(): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            self::markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $this->database->connection->executeStatement(
            'UPDATE core_playthrough SET companion_comment_session = ? WHERE playthrough_id = ?',
            [self::SESSION, WorkerDatabase::PLAYTHROUGH]
        );
        Playthrough::recordSave(WorkerDatabase::PLAYTHROUGH, 100, 50);
        GameFile::synchronizeLoadOrder([[
            'canonical_name' => 'skyrim.esm',
            'reported_name' => 'Skyrim.esm',
            'is_light' => false,
            'compile_index' => 0,
            'small_file_compile_index' => 0,
            'partial_index' => 0,
            'formid_prefix' => '00',
        ]], new DateTimeImmutable());
        $this->connectorId = (int) $this->database->connection->fetchOne(
            "INSERT INTO core_llm_connector (label, driver, url, model, provider) "
            . "VALUES ('Diary', 'openaijson', 'http://127.0.0.1:9/v1', 'stub', 'openai') RETURNING id"
        );
        $profileId = (int) $this->database->connection->fetchOne(
            'INSERT INTO core_profiles (label, diary_connector_id) VALUES (?, ?) RETURNING id',
            ['Diary', $this->connectorId]
        );
        $this->database->connection->executeStatement('UPDATE core_npc SET profile_id = ?', [$profileId]);
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * A wait with no diary_nearby list still writes only the resolved party, and only under Auto Diary Wait.
     */
    public function testWaitWithoutNearbyListStaysPartyOnly(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $bystander = $this->author('Camilla', '00000022');
        $this->line($lydia, 'I am with you.');
        $this->allow($lydia, wait: true, nearby: false);
        $this->allow($bystander, wait: false, nearby: true);
        $eventId = $this->storeSkip('wait', [
            ['character_id' => $lydia, 'rid' => '00000021'],
            ['player' => true],
        ], null);

        $result = $this->diaries()->runJob($eventId);

        self::assertNull($result['refusal']);
        self::assertSame([$lydia => 'written'], $result['authors']);
        self::assertSame(1, $result['excluded_party']);
        self::assertSame('after_wait', $this->provenance($lydia));
        self::assertSame(0, $this->database->count('core_npc_diary', 'character_id = ?', [$bystander]));
        self::assertSame(1, $this->requests);
    }

    /**
     * Requested diaries can use dialogue the NPC heard or witnessed, while automatic diaries keep their reply-only source rule.
     */
    public function testRequestedDiaryIncludesDialogueWhereNpcListenedOrWasPresent(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $faendal = $this->author('Faendal', '00000022');
        $reply = $this->line($lydia, 'I will keep watch.', 1000);
        $heard = $this->lineWithParticipants([
            ['player' => true, 'role' => 'speaker'],
            ['character_id' => $lydia, 'role' => 'listener'],
        ], 'The road is dangerous.', 1001, 'Varek', 'Lydia');
        $witnessed = $this->lineWithParticipants([
            ['player' => true, 'role' => 'speaker'],
            ['character_id' => $faendal, 'role' => 'listener'],
            ['character_id' => $lydia, 'role' => 'present'],
        ], 'We should leave at dawn.', 1002, 'Varek', 'Faendal');
        $overheard = $this->lineWithParticipants([
            ['character_id' => $faendal, 'role' => 'speaker'],
            ['character_id' => $this->author('Camilla', '00000023'), 'role' => 'listener'],
            ['character_id' => $lydia, 'role' => 'present'],
        ], 'A conversation Lydia overheard.', 1003, 'Faendal', 'Camilla');
        $unrelated = $this->lineWithParticipants([
            ['character_id' => $faendal, 'role' => 'speaker'],
            ['character_id' => $this->author('Sven', '00000024'), 'role' => 'listener'],
        ], 'A conversation Lydia did not hear.', 1004);

        self::assertSame(
            [$reply],
            array_column(RequestedDiary::readSources(WorkerDatabase::PLAYTHROUGH, $lydia), 'event_id')
        );
        self::assertSame(
            [$reply, $heard, $witnessed, $overheard],
            array_column(RequestedDiary::readSources(
                WorkerDatabase::PLAYTHROUGH,
                $lydia,
                includeNpcInConversation: true
            ), 'event_id')
        );
        self::assertNotContains(
            $unrelated,
            array_column(RequestedDiary::readSources(
                WorkerDatabase::PLAYTHROUGH,
                $lydia,
                includeNpcInConversation: true
            ), 'event_id')
        );
        $preview = (new RequestedDiaries())->preview($this->diarySubject($lydia));
        $contextLines = array_column($preview['sources'], 'context_line');
        self::assertStringContainsString('The diarist ("Lydia") is the speaker', $contextLines[0]);
        self::assertStringContainsString('the player (named "Varek")', $contextLines[1]);
        self::assertStringContainsString('The diarist ("Lydia") is the listener', $contextLines[1]);
        self::assertStringContainsString('The diarist ("Lydia") was present as a witness', $contextLines[2]);
        self::assertStringContainsString('third-party speaker "Faendal" (not the diarist)', $contextLines[3]);
        self::assertStringContainsString('third-party listener "Camilla" (not the diarist)', $contextLines[3]);
        self::assertStringContainsString('"A conversation Lydia overheard."', $contextLines[3]);
    }

    /**
     * The requested diary reads the player's own lines to the NPC and keeps stored Recent developments; automatic ones do not read player lines.
     */
    public function testRequestedDiaryIncludesPlayerInputAndRecentDevelopments(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET dynamic_profile = 0, extended_data = CAST(? AS JSONB) WHERE character_id = ?",
            [json_encode(['dynamic_biography' => ['text' => 'Lydia now trusts Varek with her life.']], JSON_THROW_ON_ERROR), $lydia]
        );
        $reply = $this->line($lydia, 'I will keep watch.', 1000);
        $record = fn (array $payload, int $gamets): int => (int) ContextEvent::record(
            WorkerDatabase::PLAYTHROUGH, 'dialogue', $gamets, 0, 'spoken',
            [['player' => true, 'role' => 'speaker'], ['character_id' => $lydia, 'role' => 'listener']], null, [],
            $payload, ['speech_confirmation' => 'confirmed', 'reason' => 'player_input'], null, null, new DateTimeImmutable()
        )->getId();
        $said = $record(['text' => 'Let us rest here.', 'speaker_name' => 'Varek', 'input_mode' => 'voice'], 1001);
        $record(['text' => 'Translated line.', 'speaker_name' => 'Varek', 'input_mode' => 'standard',
            'translation' => ['provider' => 'x', 'text' => 'y']], 1002);

        self::assertSame([$reply], array_column(RequestedDiary::readSources(WorkerDatabase::PLAYTHROUGH, $lydia), 'event_id'));
        $preview = (new RequestedDiaries())->preview($this->diarySubject($lydia));
        self::assertSame([$reply, $said], array_column($preview['sources'], 'event_id'));
        $lines = array_column($preview['sources'], 'context_line');
        self::assertStringContainsString('Speaker: the player (named "Varek")', $lines[1]);
        self::assertStringContainsString('The diarist ("Lydia") is the listener', $lines[1]);
        self::assertStringContainsString('"recent_developments":"Lydia now trusts Varek with her life."', $preview['profile_context']);
    }

    /**
     * Loading a save drops a requested diary asked for after that save, and its memory, even when its lines are older.
     */
    public function testLoadDropsRequestedDiariesStartedAfterTheSave(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $line = $this->line($lydia, 'I will keep watch.', 90);
        $connection = $this->database->connection;
        $connection->executeStatement(
            "UPDATE core_save_point SET created_at = CLOCK_TIMESTAMP() - INTERVAL '1 minute' WHERE playthrough_id = ? AND gamets = 100",
            [WorkerDatabase::PLAYTHROUGH]
        );
        $before = $this->requestedEntry($lydia, 'Written before the save.', 90, 0, $line);
        $connection->executeStatement("UPDATE core_npc_diary SET started_at = CLOCK_TIMESTAMP() - INTERVAL '2 minutes' WHERE id = ?", [$before]);
        $after = $this->requestedEntry($lydia, 'Written after the save.', 90, 0, $line);
        $this->database->addMemory(90, 'Kept memory.', [$lydia], $lydia, (string) $before);
        $this->database->addMemory(90, 'Dropped memory.', [$lydia], $lydia, (string) $after);

        $connection->executeStatement("UPDATE core_memory SET source_type = 'npc_diary'");
        Playthrough::restoreLoad(WorkerDatabase::PLAYTHROUGH, 100, null, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa9');

        self::assertSame([$before], array_map('intval', $connection->fetchFirstColumn("SELECT id FROM core_npc_diary WHERE source = 'requested'")));
        self::assertSame([(string) $before], $connection->fetchFirstColumn("SELECT source_key FROM core_memory WHERE source_type = 'npc_diary'"));
    }

    /**
     * The previewed current profile is sent before history, and the roleplay/format instruction is the final user message.
     */
    public function testRequestedDiaryPromptIncludesProfileAndEndsWithInstruction(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $this->database->connection->executeStatement(
            'UPDATE core_npc SET npc_static_bio = ? WHERE character_id = ?',
            ['A courier who keeps a careful journal.', $lydia]
        );
        $this->line($lydia, 'I will keep watch.');
        $preview = (new RequestedDiaries())->preview($this->diarySubject($lydia));
        self::assertStringContainsString('A courier who keeps a careful journal.', $preview['profile_context']);
        $subject = RequestedDiary::readSubject(WorkerDatabase::PLAYTHROUGH, self::SESSION, $lydia);
        $digest = RequestedDiary::sourceDigest($lydia, $preview['sources']);
        self::assertSame(
            $preview['source_fingerprint'],
            RequestedDiary::consentFingerprint($digest, $subject, $preview['profile_context'])
        );
        self::assertNotSame(
            $preview['source_fingerprint'],
            RequestedDiary::consentFingerprint($digest, $subject, $preview['profile_context'] . ' changed')
        );

        $reply = (string) json_encode([
            'id' => 'requested-diary-script',
            'choices' => [['message' => ['role' => 'assistant', 'content' => self::REPLY], 'finish_reason' => 'stop']],
        ], JSON_THROW_ON_ERROR);
        $this->requests = 0;
        $transport = new NearbyDiaryScriptedTransport($reply, null, $this->requests);
        $writer = new RequestedDiaries(static function (LlmConnector $connector, LlmRequestRecorder $recorder) use ($transport): LLMWrapper {
            return LLMWrapper::fromConnector($connector, $transport, $recorder);
        });
        $connector = LlmConnector::findById($preview['connector_id']) ?? throw new \RuntimeException('Diary connector disappeared.');
        $writer->writeEntry(
            ['character_id' => $lydia, 'name' => 'Lydia', 'connector_id' => $preview['connector_id']],
            $connector,
            $preview['sources'],
            RequestedDiaries::PURPOSE,
            static fn (): bool => false,
            profileContext: $preview['profile_context']
        );

        self::assertCount(1, $transport->requestBodies);
        $payload = json_decode($transport->requestBodies[0], true, 512, JSON_THROW_ON_ERROR);
        $messages = $payload['messages'];
        self::assertSame(['system', 'user', 'user', 'user'], array_column($messages, 'role'));
        self::assertSame($preview['profile_context'], $messages[1]['content']);
        self::assertStringStartsWith("Historical context, in chronological order (oldest first):\n", $messages[2]['content']);
        self::assertStringContainsString("\n1. " . $preview['sources'][0]['context_line'], $messages[2]['content']);
        self::assertStringStartsWith('Instruction: Roleplay as Lydia', $messages[3]['content']);
        self::assertStringContainsString(RequestedDiaries::PRIVATE_DIARY, $messages[3]['content']);
    }

    /**
     * The wait diary sends the diarist's profile, its previous page, and its history since that page up to the wait,
     * with what another NPC said while it was there.
     */
    public function testWaitDiaryReadsProfileAndHistorySinceTheLastPage(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $faendal = $this->author('Faendal', '00000022');
        $this->database->connection->executeStatement(
            'UPDATE core_npc SET npc_static_bio = ? WHERE character_id = ?',
            ['A housecarl sworn to the Thane of Whiterun.', $lydia]
        );
        $old = $this->line($lydia, 'An old line already in the diary.', 1000);
        $this->requestedEntry($lydia, 'We reached Riverwood.', 1000, 0, $old);
        $this->line($lydia, 'I will keep watch.', 2000);
        $this->lineWithParticipants([
            ['character_id' => $faendal, 'role' => 'speaker'],
            ['player' => true, 'role' => 'listener'],
            ['character_id' => $lydia, 'role' => 'present'],
        ], 'Camilla will never look at me.', 2001, 'Faendal', 'Varek');
        $this->allow($lydia, wait: true, nearby: false);
        $eventId = $this->storeSkip('wait', [['character_id' => $lydia, 'rid' => '00000021']], null);

        $result = $this->diaries()->runJob($eventId);

        self::assertSame([$lydia => 'written'], $result['authors']);
        $messages = json_decode($this->transport->requestBodies[0], true, 512, JSON_THROW_ON_ERROR)['messages'];
        self::assertSame(['system', 'user', 'user', 'user', 'user'], array_column($messages, 'role'));
        self::assertStringContainsString('A housecarl sworn to the Thane of Whiterun.', $messages[1]['content']);
        self::assertStringContainsString('We reached Riverwood.', $messages[2]['content']);
        $history = $messages[3]['content'];
        self::assertStringStartsWith('What Lydia lived since the previous diary page', $history);
        self::assertStringContainsString('Lydia (to ', $history);
        self::assertStringContainsString('I will keep watch.', $history);
        self::assertStringContainsString('Faendal (to Varek): Camilla will never look at me.', $history);
        self::assertStringNotContainsString('An old line already in the diary.', $history);
        self::assertMatchesRegularExpression('/\nNow: .+, just after the wait\.\z/', $history);
        self::assertStringContainsString(RequestedDiaries::PRIVATE_DIARY, $messages[4]['content']);
        // The book writes the page's date itself: neither the default system text nor the last message asks for one.
        self::assertStringNotContainsString('current date', $messages[0]['content']);
        self::assertStringEndsWith(RequestedDiaries::NO_HEADING, $messages[4]['content']);
    }

    /**
     * A wait diary sends the recollections the NPC formed since its previous page, not older ones, and asks for a private page.
     */
    public function testWaitDiarySendsRecollectionsSinceTheLastPage(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $old = $this->line($lydia, 'An old line already in the diary.', 1000);
        $this->requestedEntry($lydia, 'We reached Riverwood.', 1000, 0, $old);
        $this->line($lydia, 'I will keep watch.', 2000);
        Npc::replaceMiddleTermMemory($lydia, -1, [
            500 => 'Lydia remembers swearing her oath in Dragonsreach.',
            1500 => 'Lydia remembers the cold road out of Riverwood.',
            9000 => 'Lydia remembers something that has not happened yet.',
        ]);
        $this->allow($lydia, wait: true, nearby: false);
        $eventId = $this->storeSkip('wait', [['character_id' => $lydia, 'rid' => '00000021']], null);

        $result = $this->diaries()->runJob($eventId);

        self::assertSame([$lydia => 'written'], $result['authors']);
        $messages = json_decode($this->transport->requestBodies[0], true, 512, JSON_THROW_ON_ERROR)['messages'];
        $sent = implode("\n", array_column($messages, 'content'));
        self::assertStringContainsString('Your recollections since your previous diary page', $sent);
        self::assertStringContainsString('the cold road out of Riverwood', $sent);
        self::assertStringNotContainsString('swearing her oath', $sent);
        self::assertStringNotContainsString('has not happened yet', $sent);
        self::assertStringContainsString(RequestedDiaries::PRIVATE_DIARY, end($messages)['content']);
    }

    /**
     * A line of a group conversation (metadata multichat) is a diary line like any other.
     */
    public function testRequestedDiaryKeepsGroupConversationLines(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $event = (int) ContextEvent::record(
            WorkerDatabase::PLAYTHROUGH, 'dialogue', 1000, 0, 'spoken',
            [['character_id' => $lydia, 'role' => 'speaker'], ['player' => true, 'role' => 'listener']], null, [],
            ['text' => 'We talk all together now.'],
            ['speech_confirmation' => 'confirmed', 'reason' => 'played', 'message_id' => 1000,
                'playback_session_id' => self::SESSION, 'multichat' => true],
            null, null, new DateTimeImmutable()
        )->getId();

        self::assertSame([$event], array_column(RequestedDiary::readSources(WorkerDatabase::PLAYTHROUGH, $lydia), 'event_id'));
    }

    /**
     * A nearby NPC needs Nearby waits & sleeps. Auto Diary Wait is not enough, and a character in both lists is one party author.
     */
    public function testNearbyWaitNeedsTheNearbySetting(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $this->database->connection->executeStatement(
            'INSERT INTO core_npc_actor (character_id, plugin, refid, name) VALUES (?, ?, ?, ?)',
            [$lydia, 'skyrim.esm', '00000031', 'Lydia']
        );
        $camilla = $this->author('Camilla', '00000022');
        $faendal = $this->author('Faendal', '00000023');
        $this->line($lydia, 'The road is clear.');
        $this->line($faendal, 'I saw the same road.');
        $this->allow($lydia, wait: true, nearby: true);
        $this->allow($camilla, wait: true, nearby: false);
        $this->allow($faendal, wait: false, nearby: true);
        $eventId = $this->storeSkip('wait', [
            ['character_id' => $lydia, 'rid' => '00000021'],
        ], [
            ['rid' => '00000021'],
            ['rid' => '00000031'],
            ['rid' => '00000022'],
            ['rid' => '00000023'],
            ['rid' => '00000014'],
        ]);

        $result = $this->diaries()->runJob($eventId);

        ksort($result['authors']);
        self::assertSame([
            $lydia => 'written',
            $camilla => 'no_consent',
            $faendal => 'written',
        ], $result['authors']);
        self::assertSame(1, $result['excluded_party']);
        self::assertNotSame($this->consentUsed($lydia), $this->consentUsed($faendal));
        self::assertSame('after_wait', $this->provenance($faendal));
        self::assertSame(2, $this->requests);
        self::assertSame(1, $this->database->count('core_npc_diary', 'character_id = ?', [$lydia]));
    }

    /**
     * A profile's Auto Diary lets its NPCs write; an NPC's own Auto Diary Off, or its own Auto Diary Wait Off, stops it.
     */
    public function testProfileAutoDiaryAppliesUnlessTheNpcTurnsItOff(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $camilla = $this->author('Camilla', '00000022');
        $faendal = $this->author('Faendal', '00000023');
        foreach ([$lydia, $camilla, $faendal] as $characterId) {
            $this->line($characterId, 'We waited together.');
        }
        $this->database->connection->executeStatement(
            "UPDATE core_profiles SET metadata = '{\"settings\": {\"diary.auto.enabled\": true}}'::jsonb"
        );
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET metadata = '{\"settings\": {\"diary.auto.enabled\": false}}'::jsonb WHERE character_id = ?",
            [$camilla]
        );
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET metadata = '{\"settings\": {\"diary.auto.wait\": false}}'::jsonb WHERE character_id = ?",
            [$faendal]
        );
        $eventId = $this->storeSkip('wait', [
            ['character_id' => $lydia, 'rid' => '00000021'],
            ['character_id' => $camilla, 'rid' => '00000022'],
            ['character_id' => $faendal, 'rid' => '00000023'],
        ], null);

        $result = $this->diaries()->runJob($eventId);

        ksort($result['authors']);
        self::assertSame([$lydia => 'written', $camilla => 'no_consent', $faendal => 'no_consent'], $result['authors']);
        self::assertSame(1, $this->requests);
        $settingConsent = $this->consentUsed($lydia);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $settingConsent);
    }

    /**
     * Turning Auto Diary off during the call cancels the entry the setting allowed.
     */
    public function testTurningAutoDiaryOffDuringTheCallKeepsNoEntry(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $this->line($lydia, 'We waited together.');
        $connection = $this->database->connection;
        $connection->executeStatement("UPDATE core_profiles SET metadata = '{\"settings\": {\"diary.auto.enabled\": true}}'::jsonb");
        $eventId = $this->storeSkip('wait', [['character_id' => $lydia, 'rid' => '00000021']], null);

        $result = $this->diaries(static function () use ($connection): void {
            usleep(300000);
            $connection->executeStatement("UPDATE core_profiles SET metadata = '{}'::jsonb");
        })->runJob($eventId);

        self::assertSame([$lydia => 'cancelled'], $result['authors']);
        self::assertSame('failed', $this->diaryRowStatus($lydia));
    }

    /**
     * Party members fill the four author places before a nearby NPC, even when that NPC has the lower character id.
     */
    public function testPartyFillsTheAuthorCapBeforeNearby(): void
    {
        $witness = $this->author('Witness', '00000021');
        $party = [
            $this->author('Aela', '00000022'),
            $this->author('Brelyna', '00000023'),
            $this->author('Cicero', '00000024'),
            $this->author('Delphine', '00000025'),
        ];
        $this->allow($witness, wait: false, nearby: true);
        $this->line($witness, 'I was close by.');
        $members = [];
        foreach ($party as $characterId) {
            $this->allow($characterId, wait: true, nearby: false);
            $this->line($characterId, 'I walked with you.');
            $members[] = ['character_id' => $characterId, 'rid' => sprintf('0000002%d', $characterId - $party[0] + 2)];
        }
        $eventId = $this->storeSkip('wait', $members, [
            ['rid' => '00000021'],
            ['rid' => '00000099'],
            ['rid' => '00000014'],
        ]);

        $result = $this->diaries()->runJob($eventId);

        self::assertSame('author_limit', $result['authors'][$witness]);
        foreach ($party as $characterId) {
            self::assertSame('written', $result['authors'][$characterId]);
        }
        self::assertSame(2, $result['excluded_party']);
        self::assertSame(4, $this->requests);
        self::assertSame(0, $this->database->count('core_npc_diary', 'character_id = ?', [$witness]));
    }

    /**
     * A sleep writes an NPC only from diary_nearby and only with Nearby waits & sleeps. The Player diary still records its own skip.
     */
    public function testSleepRequiresNearbyObservationAndNearbySleep(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $camilla = $this->author('Camilla', '00000022');
        $faendal = $this->author('Faendal', '00000023');
        $this->line($faendal, 'Rest. I will watch.');
        $this->allow($lydia, wait: true, nearby: false);
        $this->allow($camilla, wait: true, nearby: false);
        $this->allow($faendal, wait: false, nearby: true);
        $plain = $this->storeSkip('sleep', [['character_id' => $lydia, 'rid' => '00000021']], null);
        $plainResult = $this->diaries()->runJob($plain);
        self::assertNull($plainResult['refusal']);
        self::assertSame([], $plainResult['authors']);
        self::assertSame(0, $this->database->count('core_npc_diary'));
        self::assertSame('disabled', $this->playerReason($plain), (string) $this->database->connection->fetchOne(
            'SELECT outcome FROM core_wait_diary_job WHERE wait_event_id = ?',
            [$plain]
        ));

        $eventId = $this->storeSkip('sleep', [['character_id' => $lydia, 'rid' => '00000021']], [
            ['rid' => '00000021'],
            ['rid' => '00000022'],
            ['rid' => '00000023'],
        ]);
        $diaries = $this->diaries();
        $result = $diaries->runJob($eventId);

        self::assertSame([
            $lydia => 'no_consent',
            $camilla => 'no_consent',
            $faendal => 'written',
        ], $result['authors']);
        self::assertSame('after_sleep', $this->provenance($faendal));
        self::assertSame([], RequestedDiary::readWaitEntries(WorkerDatabase::PLAYTHROUGH, self::SESSION, $faendal, 10));
        $sleepEntries = RequestedDiary::readWaitEntries(
            WorkerDatabase::PLAYTHROUGH,
            self::SESSION,
            $faendal,
            10,
            RequestedDiary::PROVENANCE_AFTER_SLEEP
        );
        self::assertSame(self::REPLY, $sleepEntries[0]['text']);
        self::assertSame(1, $this->requests);

        $replay = $diaries->runJob($eventId);
        self::assertSame('repeat', $replay['authors'][$faendal]);
        self::assertSame(1, $this->requests);
        self::assertSame(1, $this->database->count('core_npc_diary', 'character_id = ?', [$faendal]));
    }

    /**
     * Turning Nearby waits & sleeps Off during the call keeps no reply, and a save from before the skip removes the attempt.
     */
    public function testCancellationAndSaveRewindKeepNoEntry(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $this->line($lydia, 'I will stay.');
        $this->allow($lydia, wait: false, nearby: true);
        $eventId = $this->storeSkip('wait', [], [['rid' => '00000021']]);
        $cancelled = $this->diaries(function () use ($lydia): void {
            usleep(300000);
            $this->allow($lydia, wait: false, nearby: false);
        })->runJob($eventId);

        self::assertSame([$lydia => 'cancelled'], $cancelled['authors']);
        self::assertSame('failed', $this->diaryRowStatus($lydia));
        self::assertNull($this->database->connection->fetchOne(
            "SELECT text FROM core_npc_diary WHERE source IN ('after_wait', 'after_sleep') AND character_id = ?",
            [$lydia]
        ));

        $faendal = $this->author('Faendal', '00000023');
        $this->line($faendal, 'Wake me if anyone comes.', 1200);
        $this->allow($faendal, wait: false, nearby: true);
        $sleepId = $this->storeSkip('sleep', [], [['rid' => '00000023']], 4800);
        $rewound = $this->diaries(function (): void {
            usleep(300000);
            Playthrough::restoreLoad(WorkerDatabase::PLAYTHROUGH, 100, null, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa9');
        })->runJob($sleepId);

        self::assertSame([$faendal => 'cancelled'], $rewound['authors']);
        self::assertSame(0, $this->database->count('core_npc_diary', "status = 'written'"));
        self::assertSame(0, $this->database->count('core_context_event', 'id = ?', [$sleepId]));
    }

    /**
     * The NPC diary list stays requested-only until include_automatic is true, then merges both written kinds in one limit.
     */
    public function testEntriesKeepRequestedShapeUntilAutomaticIsIncluded(): void
    {
        $lydia = $this->author('Lydia', '00000021');
        $camilla = $this->author('Camilla', '00000022');
        $lydiaLine = $this->line($lydia, 'I walked with you.');
        $camillaLine = $this->line($camilla, 'I stayed in the shop.');
        $otherPlaythrough = '11111111-1111-4111-8111-111111111111';
        $this->database->connection->executeStatement(
            'INSERT INTO core_playthrough (playthrough_id, active, player_background, player_speech_style, player_bio_known_by_all, '
            . "player_appearance, background_revision, created_at, updated_at) VALUES (?, FALSE, '', '', FALSE, '', 0, NOW(), NOW())",
            [$otherPlaythrough]
        );
        $this->requestedEntry($lydia, 'manual-old', 1000, 1, $lydiaLine);
        $waitOlder = $this->automaticEntry(
            $lydia,
            'wait-tie-older',
            RequestedDiary::PROVENANCE_AFTER_WAIT,
            2000,
            5,
            $lydiaLine,
            sessionId: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1'
        );
        // Requested and automatic entries share one id sequence; entries at the same time sort by id, newest first.
        $manualTie = $this->requestedEntry($lydia, 'manual-tie', 2000, 5, $lydiaLine);
        $waitNewer = $this->automaticEntry($lydia, 'wait-tie-newer', RequestedDiary::PROVENANCE_AFTER_WAIT, 2000, 5, $lydiaLine);
        $this->automaticEntry($lydia, 'sleep-tie', RequestedDiary::PROVENANCE_AFTER_SLEEP, 2000, 5, $lydiaLine);
        $this->automaticEntry($lydia, 'sleep-new', RequestedDiary::PROVENANCE_AFTER_SLEEP, 3000, 1, $lydiaLine);
        $waitLaterMinute = $this->automaticEntry($lydia, 'wait-newer-minute', RequestedDiary::PROVENANCE_AFTER_WAIT, 3000, 9, $lydiaLine);
        $this->automaticEntry($lydia, 'failed-later', RequestedDiary::PROVENANCE_AFTER_WAIT, 9000, 1, $lydiaLine, 'failed');
        $this->automaticEntry($lydia, 'running-later', RequestedDiary::PROVENANCE_AFTER_SLEEP, 9000, 2, $lydiaLine, 'running');
        $this->requestedEntry($camilla, 'other-manual', 8000, 2, $camillaLine);
        $this->automaticEntry($camilla, 'other-wait', RequestedDiary::PROVENANCE_AFTER_WAIT, 7000, 1, $camillaLine);
        $this->requestedEntry($lydia, 'foreign-manual', 8000, 9, $lydiaLine, $otherPlaythrough);
        $this->automaticEntry(
            $lydia,
            'foreign-wait',
            RequestedDiary::PROVENANCE_AFTER_WAIT,
            8000,
            9,
            $lydiaLine,
            playthroughId: $otherPlaythrough
        );
        self::assertGreaterThan($waitOlder, $manualTie);
        self::assertGreaterThan($manualTie, $waitNewer);

        $absent = $this->readEntries($lydia);
        $disabled = $this->readEntries($lydia, false);
        self::assertSame(
            RequestedDiary::readEntries(WorkerDatabase::PLAYTHROUGH, self::SESSION, $lydia, RequestedDiaries::DEFAULT_READ_ENTRIES),
            $absent['entries']
        );
        self::assertSame($absent, $disabled);
        self::assertSame(['type', 'playthrough_id', 'character_id', 'entries'], array_keys($absent));
        self::assertSame(WorkerDatabase::PLAYTHROUGH, $absent['playthrough_id']);
        self::assertSame(['manual-tie', 'manual-old'], array_column($absent['entries'], 'text'));
        self::assertSame(self::REQUESTED_FIELDS, array_keys($absent['entries'][0]));
        self::assertSame($manualTie, $absent['entries'][0]['id']);
        self::assertSame($lydia, $absent['entries'][0]['character_id']);
        self::assertSame(2000, $absent['entries'][0]['gamets']);
        self::assertSame(5, $absent['entries'][0]['gametm']);
        self::assertSame($lydiaLine, $absent['entries'][0]['first_event_id']);
        self::assertSame($lydiaLine, $absent['entries'][0]['last_event_id']);
        self::assertSame(1, $absent['entries'][0]['source_count']);
        self::assertSame($this->connectorId, $absent['entries'][0]['connector_id']);
        self::assertSame('manual-tie', $absent['entries'][0]['text']);
        self::assertSame($this->publishedAt('written_at', 'core_npc_diary', $manualTie), $absent['entries'][0]['written_at']);

        $merged = $this->readEntries($lydia, true);
        self::assertSame(['type', 'playthrough_id', 'character_id', 'entries'], array_keys($merged));
        self::assertSame([
            'wait-newer-minute',
            'sleep-new',
            'sleep-tie',
            'wait-tie-newer',
            'manual-tie',
            'wait-tie-older',
            'manual-old',
        ], array_column($merged['entries'], 'text'));
        self::assertSame([
            RequestedDiary::PROVENANCE_AFTER_WAIT,
            RequestedDiary::PROVENANCE_AFTER_SLEEP,
            RequestedDiary::PROVENANCE_AFTER_SLEEP,
            RequestedDiary::PROVENANCE_AFTER_WAIT,
            RequestedDiary::PROVENANCE_REQUESTED,
            RequestedDiary::PROVENANCE_AFTER_WAIT,
            RequestedDiary::PROVENANCE_REQUESTED,
        ], array_column($merged['entries'], 'provenance'));
        self::assertSame([...self::REQUESTED_FIELDS, 'provenance'], array_keys($merged['entries'][4]));
        self::assertSame($manualTie, $merged['entries'][4]['id']);
        self::assertSame(self::AUTOMATIC_FIELDS, array_keys($merged['entries'][0]));
        self::assertSame($waitLaterMinute, $merged['entries'][0]['id']);
        self::assertSame($lydia, $merged['entries'][0]['character_id']);
        self::assertSame(3000, $merged['entries'][0]['gamets']);
        self::assertSame(9, $merged['entries'][0]['gametm']);
        self::assertSame(1, $merged['entries'][0]['source_count']);
        self::assertSame('wait-newer-minute', $merged['entries'][0]['text']);
        self::assertSame(
            $this->publishedAt('written_at', 'core_npc_diary', $waitLaterMinute),
            $merged['entries'][0]['written_at']
        );
        self::assertSame(
            ['wait-newer-minute', 'sleep-new', 'sleep-tie'],
            array_column($this->readEntries($lydia, true, 3)['entries'], 'text')
        );
        self::assertSame(
            ['other-manual', 'other-wait'],
            array_column($this->readEntries($camilla, true)['entries'], 'text')
        );
        self::assertSame(
            ['wait-newer-minute', 'wait-tie-newer', 'wait-tie-older'],
            array_column(RequestedDiary::readWaitEntries(WorkerDatabase::PLAYTHROUGH, self::SESSION, $lydia, 10), 'text')
        );

        try {
            $this->readEntries($lydia, true, null, '0a1b2c3d-1111-4222-8333-444455556667');
            self::fail('A session that is not the loaded one must not return entries.');
        } catch (DomainException $exception) {
            self::assertSame('no_loaded_game', $exception->getMessage());
        }
        try {
            (new RequestedDiaries())->entries($this->diarySubject($lydia) + ['include_automatic' => 1]);
            self::fail('include_automatic must be a boolean.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('invalid_input', $exception->getMessage());
        }
    }

    /**
     * Registers an NPC on Skyrim.esm and points its profile at the diary connector.
     */
    private function author(string $name, string $rid): int
    {
        $characterId = Npc::registerActor(0, $name, 'skyrim.esm', $rid, null, null, null, null, null)['character_id'];
        $profileId = (int) $this->database->connection->fetchOne('SELECT id FROM core_profiles LIMIT 1');
        $this->database->connection->executeStatement(
            'UPDATE core_npc SET profile_id = ?, created_gamets = NULL WHERE character_id = ?',
            [$profileId, $characterId]
        );

        return $characterId;
    }

    /**
     * Stores one confirmed reply from the NPC to the player.
     */
    private function line(int $characterId, string $text, int $gamets = 1000): int
    {
        return (int) ContextEvent::record(
            WorkerDatabase::PLAYTHROUGH,
            'dialogue',
            $gamets,
            0,
            'spoken',
            [
                ['character_id' => $characterId, 'role' => 'speaker'],
                ['player' => true, 'role' => 'listener'],
            ],
            null,
            [],
            ['text' => $text],
            [
                'speech_confirmation' => 'confirmed',
                'reason' => 'played',
                'message_id' => $gamets,
                'playback_session_id' => self::SESSION,
            ],
            null,
            null,
            new DateTimeImmutable()
        )->getId();
    }

    /**
     * Stores one confirmed, played dialogue event with the supplied participants.
     *
     * @param list<array<string, int|string|bool>> $participants
     */
    private function lineWithParticipants(
        array $participants,
        string $text,
        int $gamets,
        ?string $speakerName = null,
        ?string $listenerName = null,
    ): int
    {
        $payload = ['text' => $text];
        if ($speakerName !== null) {
            $payload['speaker_name'] = $speakerName;
        }
        if ($listenerName !== null) {
            $payload['listener_name'] = $listenerName;
        }

        return (int) ContextEvent::record(
            WorkerDatabase::PLAYTHROUGH,
            'dialogue',
            $gamets,
            0,
            'spoken',
            $participants,
            null,
            [],
            $payload,
            [
                'speech_confirmation' => 'confirmed',
                'reason' => 'played',
                'message_id' => $gamets,
                'playback_session_id' => self::SESSION,
            ],
            null,
            null,
            new DateTimeImmutable()
        )->getId();
    }

    /**
     * Reads one NPC's diary list through the same action the page calls.
     *
     * @return array<string, mixed>
     */
    private function readEntries(int $characterId, ?bool $includeAutomatic = null, ?int $limit = null, ?string $sessionId = null): array
    {
        $values = $this->diarySubject($characterId);
        if ($sessionId !== null) {
            $values['session_id'] = $sessionId;
        }
        if ($limit !== null) {
            $values['limit'] = $limit;
        }
        if ($includeAutomatic !== null) {
            $values['include_automatic'] = $includeAutomatic;
        }

        return (new RequestedDiaries())->entries($values);
    }

    /**
     * @return array{playthrough_id: string, session_id: string, character_id: int}
     */
    private function diarySubject(int $characterId): array
    {
        return [
            'playthrough_id' => WorkerDatabase::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'character_id' => $characterId,
        ];
    }

    /**
     * Stores one written requested entry and returns its id.
     */
    private function requestedEntry(
        int $characterId,
        string $text,
        int $gamets,
        int $gametm,
        int $eventId,
        ?string $playthroughId = null,
    ): int {
        $playthroughId ??= WorkerDatabase::PLAYTHROUGH;

        return (int) $this->database->connection->fetchOne(
            'INSERT INTO core_npc_diary (source, playthrough_id, character_id, source_digest, operation_id, status, connector_id, '
            . 'source_event_ids, first_event_id, last_event_id, source_count, gamets, gametm, text, started_at, written_at) '
            . "VALUES ('requested', ?, ?, ?, ?, 'written', ?, CAST(? AS JSONB), ?, ?, 1, ?, ?, ?, CLOCK_TIMESTAMP(), "
            . "'2026-11-28 15:04:05.123456+00') RETURNING id",
            [
                $playthroughId, $characterId, hash('sha256', $playthroughId . ':requested:' . $text), $this->uuid(), $this->connectorId,
                json_encode([$eventId], JSON_THROW_ON_ERROR), $eventId, $eventId, $gamets, $gametm, $text,
            ]
        );
    }

    /**
     * Stores one automatic diary row and returns its id. Only status written has text.
     */
    private function automaticEntry(
        int $characterId,
        string $text,
        string $provenance,
        int $gamets,
        int $gametm,
        int $eventId,
        string $status = 'written',
        ?string $playthroughId = null,
        ?string $sessionId = null,
    ): int {
        $playthroughId ??= WorkerDatabase::PLAYTHROUGH;
        $waitId = $this->uuid();
        $consentId = $this->uuid();

        return (int) $this->database->connection->fetchOne(
            'INSERT INTO core_npc_diary (playthrough_id, character_id, wait_id, wait_event_id, session_id, source, consent_id, '
            . 'destination_digest, connector_id, status, source_digest, source_event_ids, source_count, last_event_id, gamets, gametm, '
            . 'text, started_at, written_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS JSONB), 1, ?, ?, ?, ?, CLOCK_TIMESTAMP(), ?) '
            . 'RETURNING id',
            [
                $playthroughId, $characterId, $waitId, $eventId, $sessionId ?? self::SESSION, $provenance, $consentId,
                hash('sha256', 'destination:' . $text), $this->connectorId, $status,
                hash('sha256', $playthroughId . ':' . $provenance . ':' . $status . ':' . $text),
                json_encode([$eventId], JSON_THROW_ON_ERROR), $eventId, $gamets, $gametm,
                $status === 'written' ? $text : null,
                $status === 'running' ? null : '2026-11-28 16:05:06.654321+00',
            ]
        );
    }

    /**
     * Returns one canonical UUID for a disposable row.
     */
    private function uuid(): string
    {
        $this->rowSerial++;

        return sprintf('7c1f9d3e-2b4a-4c8d-9e0f-%012d', $this->rowSerial);
    }

    /**
     * Returns a stored publish time in the same UTC form the diary card reads.
     */
    private function publishedAt(string $column, string $table, int $id): string
    {
        $raw = $this->database->connection->fetchOne(
            'SELECT ' . $column . ' FROM ' . $table . ' WHERE id = ?',
            [$id]
        );

        return (new DateTimeImmutable((string) $raw))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
    }

    /**
     * Turns this NPC's own Auto Diary On, with Auto Diary Wait and Nearby waits & sleeps as given.
     */
    private function allow(int $characterId, bool $wait, bool $nearby): void
    {
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET metadata = jsonb_set(COALESCE(metadata, '{}'::jsonb), '{settings}', "
            . "jsonb_build_object('diary.auto.enabled', true, 'diary.auto.wait', CAST(? AS boolean), 'diary.auto.nearby', CAST(? AS boolean))) "
            . 'WHERE character_id = ?',
            [$wait ? 'true' : 'false', $nearby ? 'true' : 'false', $characterId]
        );
    }

    /**
     * Returns the Auto Diary settings stored on the NPC itself.
     *
     * @return array<string, bool>
     */
    private function ownSettings(int $characterId): array
    {
        $settings = json_decode((string) $this->database->connection->fetchOne(
            "SELECT COALESCE(metadata -> 'settings', '{}'::jsonb) FROM core_npc WHERE character_id = ?",
            [$characterId]
        ), true);

        $own = array_intersect_key($settings, array_flip(['diary.auto.enabled', 'diary.auto.wait', 'diary.auto.nearby']));
        ksort($own);

        return $own;
    }

    /**
     * Stores a finished skip. $nearby null means the game sent no diary_nearby field.
     *
     * @param list<array<string, mixed>> $party
     * @param list<array{rid: string}>|null $nearby
     */
    private function storeSkip(string $cause, array $party, ?array $nearby, int $gamets = 5000): int
    {
        $metadata = ['session_id' => self::SESSION];
        if ($nearby !== null) {
            $metadata[WaitIngress::DIARY_NEARBY_METADATA] = $nearby;
        }
        $requestId = sprintf('6c1f9d3e-2b4a-4c8d-9e0f-%012d', $gamets + count($party) + ($nearby === null ? 0 : count($nearby)));
        $eventId = (int) ContextEvent::record(
            WorkerDatabase::PLAYTHROUGH,
            'time.skip',
            $gamets,
            1,
            null,
            [],
            null,
            $party,
            ['cause' => $cause, 'hours' => 1, 'interrupted' => false],
            $metadata,
            $requestId,
            null,
            new DateTimeImmutable()
        )->getId();
        RequestedDiary::queueWaitJob($eventId, WorkerDatabase::PLAYTHROUGH);

        return $eventId;
    }

    /**
     * Returns a worker whose calls use the scripted reply. $onFirstRead runs once, during the reply.
     */
    private function diaries(?Closure $onFirstRead = null): WaitDiaries
    {
        $body = (string) json_encode([
            'id' => 'diary-script',
            'choices' => [['message' => ['role' => 'assistant', 'content' => self::REPLY], 'finish_reason' => 'stop']],
        ], JSON_THROW_ON_ERROR);
        $transport = new NearbyDiaryScriptedTransport($body, $onFirstRead, $this->requests);
        $this->transport = $transport;
        $this->requests = 0;

        return new WaitDiaries(static function (LlmConnector $connector, LlmRequestRecorder $recorder) use ($transport): LLMWrapper {
            return LLMWrapper::fromConnector($connector, $transport, $recorder);
        });
    }

    /**
     * Returns the provenance stored for an author.
     */
    private function provenance(int $characterId): string
    {
        return (string) $this->database->connection->fetchOne(
            "SELECT source FROM core_npc_diary WHERE source IN ('after_wait', 'after_sleep') AND character_id = ? ORDER BY id DESC LIMIT 1",
            [$characterId]
        );
    }

    /**
     * Returns the consent id stored on an author's newest attempt.
     */
    private function consentUsed(int $characterId): string
    {
        return (string) $this->database->connection->fetchOne(
            "SELECT consent_id FROM core_npc_diary WHERE source IN ('after_wait', 'after_sleep') AND character_id = ? ORDER BY id DESC LIMIT 1",
            [$characterId]
        );
    }

    /**
     * Returns the status of an author's newest attempt.
     */
    private function diaryRowStatus(int $characterId): string
    {
        return (string) $this->database->connection->fetchOne(
            "SELECT status FROM core_npc_diary WHERE source IN ('after_wait', 'after_sleep') AND character_id = ? ORDER BY id DESC LIMIT 1",
            [$characterId]
        );
    }

    /**
     * Returns the Player diary reason recorded for one skip.
     */
    private function playerReason(int $eventId): string
    {
        return (string) $this->database->connection->fetchOne(
            'SELECT reason FROM core_player_diary_receipt WHERE trigger_event_id = ?',
            [$eventId]
        );
    }
}

/**
 * Serves one scripted diary reply and can change consent or the load while that reply is in flight.
 */
final class NearbyDiaryScriptedTransport implements HttpTransportInterface
{
    /** @var list<string> */
    public array $requestBodies = [];

    public function __construct(
        private readonly string $body,
        private readonly ?Closure $onFirstRead,
        private int &$requests,
    ) {
    }

    public function open(HttpRequest $request): HttpConnectionInterface
    {
        $this->requests++;
        $this->requestBodies[] = $request->body;
        $split = $this->onFirstRead === null ? [$this->body] : [substr($this->body, 0, 12), substr($this->body, 12)];

        return new NearbyDiaryScriptedConnection($split, $this->onFirstRead);
    }
}

/**
 * Delivers the scripted chunks. The first read of a split reply runs the test's hook.
 */
final class NearbyDiaryScriptedConnection implements HttpConnectionInterface
{
    private bool $hooked = false;

    private int $closeCount = 0;

    /**
     * @param list<string> $chunks
     */
    public function __construct(private array $chunks, private readonly ?Closure $onFirstRead)
    {
    }

    public function read(float $waitSeconds): string
    {
        if ($this->closeCount > 0) {
            return '';
        }
        if (!$this->hooked && $this->onFirstRead !== null) {
            $this->hooked = true;
            ($this->onFirstRead)();
        }

        return array_shift($this->chunks) ?? '';
    }

    public function isFinished(): bool
    {
        return $this->closeCount > 0 || $this->chunks === [];
    }

    public function getStatusCode(): int
    {
        return 200;
    }

    public function getError(): ?string
    {
        return null;
    }

    public function hasTimedOut(): bool
    {
        return false;
    }

    public function close(): void
    {
        $this->closeCount++;
    }
}
