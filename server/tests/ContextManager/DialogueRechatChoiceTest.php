<?php

/**
 * Tests a stored finished-playback exchange against PostgreSQL: one reservation, settlement of the usual
 * speaker, and a follow-up claim that accepts only a speaker already stored on the reply.
 *
 * One exchange is written as rows: Lydia's two-line root reply, delivered and reported as played, heard by
 * Faendal and Camilla. Faendal is the NPC the usual order picks. Camilla is a speaker stored before retirement.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\Npc;
use Chim\Managers\ContextManager\DialogueRechat;
use Chim\Managers\ContextManager\DialogueRechatChoice;
use Chim\Managers\ActionsManager\GroupWillingness;
use Chim\Managers\ContextManager\PlaybackStatus;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DialogueRechatChoiceTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const SESSION = '5b0c3e2a-7d41-4f6e-9a2b-1c3d5e7f9a0b';
    private const ROOT = 'c1d2e3f4-a5b6-4c7d-8e9f-0a1b2c3d4e5f';
    private const CHAIN = 'chain-rechat-1';
    private const LYDIA = '000A2C94';
    private const FAENDAL = '0001A695';
    private const CAMILLA = '0001A696';
    private const LINES = ['We should move on.', 'What do you two think?'];

    private ?PostgresTestSchema $schema = null;
    /** @var array<string, int> RID => character ID */
    private array $ids = [];
    /** @var list<int> The queue message IDs of the root reply's lines, in order. */
    private array $messages = [];

    /**
     * Creates fresh tables with the three NPCs active and the played root reply, or skips without PostgreSQL.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        (new LoadOrderSynchronizer())->synchronize(
            [['name' => 'Skyrim.esm', 'compile_index' => 0]],
            new DateTimeImmutable('2026-11-23 10:00:00')
        );
        foreach (['Lydia' => self::LYDIA, 'Faendal' => self::FAENDAL, 'Camilla' => self::CAMILLA] as $name => $rid) {
            $this->ids[$rid] = Npc::registerActor(0, $name, 'skyrim.esm', $rid, null, null, null, null, null)['character_id'];
            Npc::activate($this->ids[$rid], 'test');
        }
        $this->writeRootReply();
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /** Later turns still need the group's refusals after the opening queue entries expire. */
    public function testGroupRefusalsSurviveOpeningExpiry(): void {
        $connection = $this->schema->connection;
        $refusals = [self::CAMILLA => $this->ids[self::CAMILLA]];
        $connection->executeStatement("UPDATE core_dialogue_request SET status = 'pending' WHERE request_id = ?", [self::ROOT]);
        $accepted = GroupWillingness::acceptedByActor(
            [['rid' => self::FAENDAL, 'id' => $this->ids[self::FAENDAL], 'name' => 'Faendal', 'action' => 'go_to_sleep', 'target' => null]],
            ['n1' => ['rid' => self::FAENDAL, 'name' => 'Faendal'], 'n2' => ['rid' => self::CAMILLA, 'name' => 'Camilla']]
        );
        DialogueRequest::sealRechatReply(self::ROOT, 2, self::FAENDAL, groupRefusals: $refusals, groupAccepted: $accepted);
        DialogueRequest::markCompleted(self::ROOT, new DateTimeImmutable());
        $connection->executeStatement('UPDATE core_message_queue SET expires_at = now() WHERE request_id = ?', [self::ROOT]);

        self::assertSame([], DialogueRequest::rechatSegments(self::ROOT, self::PLAYTHROUGH, 1));
        $seal = $this->root()['request_payload']['rechat_seal'];
        self::assertSame($refusals, $seal['group_refusals']);
        // A companion who accepted is told so on its later turn; another NPC or a changed character ID is not.
        self::assertSame($accepted, $seal['group_accepted']);
        self::assertNotNull(GroupWillingness::agreedOrderOf($seal['group_accepted'], self::FAENDAL, $this->ids[self::FAENDAL]));
        self::assertNull(GroupWillingness::agreedOrderOf($seal['group_accepted'], self::CAMILLA, $this->ids[self::CAMILLA]));
        self::assertNull(GroupWillingness::agreedOrderOf($seal['group_accepted'], self::FAENDAL, $this->ids[self::FAENDAL] + 1000));
        self::assertNull(GroupWillingness::agreedOrderOf(null, self::FAENDAL, $this->ids[self::FAENDAL]));
        // Every other companion learns what the ones who accepted are doing; the one who accepted is not listed to itself.
        self::assertStringStartsWith('Faendal: ', (string) GroupWillingness::othersAgreed($seal['group_accepted'], self::CAMILLA));
        self::assertNull(GroupWillingness::othersAgreed($seal['group_accepted'], self::FAENDAL));
        self::assertNull(GroupWillingness::othersAgreed(null, self::CAMILLA));
        self::assertSame(self::FAENDAL, $seal['target']);
        self::assertSame(2, $seal['count']);
    }

    /**
     * A valid report reserves the reply. While that reservation is still asking, the same report can be read
     * again so a lost response can be settled. Settlement stores the usual first NPC, and a second settlement
     * does not replace that NPC with another candidate.
     */
    public function testReservesTheUsualSpeakerAndRefusesALaterCandidate(): void
    {
        // A report that does not name the sealed count reserves nothing.
        $this->assertNull($this->reserve(['count' => 1]));
        $this->assertNull(DialogueRequest::rechatChoice(self::ROOT));
        $offer = $this->reserve();
        $this->assertNotNull($offer);
        $this->assertSame([self::FAENDAL, self::CAMILLA], array_column($offer['candidates'], 'rid'));
        $this->assertSame(['Faendal', 'Camilla'], array_column($offer['candidates'], 'name'));
        $this->assertSame(self::LINES, $offer['lines']);
        $this->assertSame(['state' => 'asking'], DialogueRequest::rechatChoice(self::ROOT));
        $this->assertSame(self::FAENDAL, DialogueRechatChoice::usualSpeaker($this->reserve()));

        $chosen = DialogueRechatChoice::settle($this->receipt(), $offer, DialogueRechatChoice::usualSpeaker($offer));
        $this->assertSame(self::FAENDAL, $chosen?->rid);
        $stored = ['state' => 'speaker', 'rid' => self::FAENDAL, 'character_id' => $this->ids[self::FAENDAL]];
        $this->assertStoredChoice($stored);
        $this->assertNotNull(DialogueRequest::openRechat());
        $this->assertNull($this->reserve(), 'already settled');

        $this->assertSame(self::FAENDAL, DialogueRechat::next($this->claim(), $this->root())['actor']->rid);
        $approved = DialogueRechatChoice::approved($this->claim(), $this->root());
        $this->assertSame(self::FAENDAL, $approved['actor']->rid);

        $this->assertNull(DialogueRechatChoice::settle($this->receipt(), $offer, self::CAMILLA), 'settled twice');
        $this->assertStoredChoice($stored);
    }

    /**
     * A speaker stored before this server stopped asking a connector remains the only follow-up the claim accepts.
     */
    public function testPendingStoredSpeakerIsStillTheOnlyClaim(): void
    {
        $offer = $this->reserve();
        $this->assertNotNull($offer);
        $chosen = DialogueRechatChoice::settle($this->receipt(), $offer, self::CAMILLA);
        $this->assertSame(self::CAMILLA, $chosen?->rid);

        $this->assertSame(self::FAENDAL, DialogueRechat::next($this->claim(), $this->root())['actor']->rid);
        $approved = DialogueRechatChoice::approved($this->claim(), $this->root());
        $this->assertSame(self::CAMILLA, $approved['actor']->rid);
        $this->assertNotSame(self::FAENDAL, $approved['actor']->rid);
    }

    /**
     * End stores the end and closes the exchange, so no follow-up is accepted.
     */
    public function testEndClosesTheExchange(): void
    {
        $offer = $this->reserve();
        $this->assertNotNull($offer);

        $this->assertNull(DialogueRechatChoice::settle($this->receipt(), $offer, DialogueRechatChoice::END));
        $this->assertSame(['state' => 'end'], DialogueRequest::rechatChoice(self::ROOT));
        $this->assertNull(DialogueRequest::openRechat());
        $this->assertNull(DialogueRechatChoice::approved($this->claim(), $this->storedRoot()));
    }

    /**
     * A picked NPC, the model's or the fallback's, that no longer qualifies ends the exchange; the other is not used.
     */
    #[DataProvider('picks')]
    public function testStalePickEndsInsteadOfPassingTheTurn(string $picked): void
    {
        $offer = $this->reserve();
        $this->assertNotNull($offer);
        $this->schema->connection->executeStatement(
            "UPDATE core_npc SET metadata = metadata || '{\"active\": false}'::jsonb WHERE character_id = ?",
            [$this->ids[$picked]]
        );

        $this->assertNull(DialogueRechatChoice::settle($this->receipt(), $offer, $picked));
        $this->assertSame(['state' => 'end'], DialogueRequest::rechatChoice(self::ROOT));
        $this->assertNull(DialogueRequest::openRechat());
    }

    /** A stored speaker, whether the old non-default one or the usual first NPC. */
    public static function picks(): array
    {
        return ['model pick' => [self::CAMILLA], 'fallback pick' => [self::FAENDAL]];
    }

    /**
     * A reply no longer the exchange's latest, after a follow-up was claimed meanwhile, is not settled.
     */
    public function testStaleReplyIsNotSettled(): void
    {
        $offer = $this->reserve();
        $this->assertNotNull($offer);
        $this->schema->connection->insert('core_dialogue_request', [
            'request_id' => 'd2e3f4a5-b6c7-4d8e-9f0a-1b2c3d4e5f60', 'request_created_at' => '2026-11-23 10:00:05+00',
            'request_type' => 'dialogue.rechat', 'gamets' => 1001, 'gametm' => 8, 'chain_id' => self::CHAIN,
            'speaker_rid' => self::LYDIA, 'listener_rid' => self::FAENDAL, 'speaker_character_id' => $this->ids[self::LYDIA],
            'listener_character_id' => $this->ids[self::FAENDAL], 'input_mode' => null,
            'request_payload' => json_encode(['rechat_root' => self::ROOT, 'rechat_ordinal' => 1, 'playthrough_id' => self::PLAYTHROUGH]),
            'created_at' => '2026-11-23 10:00:05+00', 'status' => 'pending', 'rechat_open' => 'false',
        ]);

        $this->assertNull(DialogueRechatChoice::settle($this->receipt(), $offer, self::CAMILLA));
        $this->assertSame(['state' => 'asking'], DialogueRequest::rechatChoice(self::ROOT));
    }

    /**
     * A completion report before the final line's start receipt was recorded reserves nothing and leaves the line pending.
     */
    public function testCompletionBeforeTheStartReceiptIsRefused(): void
    {
        $this->schema->connection->executeStatement(
            "UPDATE core_context_event SET dialogue_status = 'pending', context_metadata = jsonb_build_object('message_id', CAST(? AS BIGINT))
             WHERE context_metadata->'message_id' = to_jsonb(CAST(? AS BIGINT))",
            [$this->messages[1], $this->messages[1]]
        );

        $this->assertNull($this->reserve());
        $this->assertNull(DialogueRequest::rechatChoice(self::ROOT));
        $this->assertSame('pending', $this->schema->connection->fetchOne(
            "SELECT dialogue_status FROM core_context_event WHERE context_metadata->'message_id' = to_jsonb(CAST(? AS BIGINT))",
            [$this->messages[1]]
        ));
    }

    /**
     * Runs the completion report's checks as the spoken endpoint does under its lock.
     */
    private function reserve(mixed $report = ['count' => 2]): ?array
    {
        $root = $this->root();
        $segment = $root === null ? null : DialogueRechat::receiptSegment($this->receipt(), $root);
        $this->assertNotNull($segment);
        $hearers = [self::FAENDAL => $this->ids[self::FAENDAL], self::CAMILLA => $this->ids[self::CAMILLA]];

        return DialogueRechatChoice::reserve($this->receipt(), $root, $segment, $report, $hearers);
    }

    /**
     * Returns the report of the reply's final line, as the spoken endpoint validates it.
     */
    private function receipt(): array
    {
        return ['playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::SESSION, 'chain_id' => self::CHAIN,
            'request_id' => self::ROOT, 'message_id' => $this->messages[1], 'status' => PlaybackStatus::Spoken];
    }

    /**
     * Returns the follow-up claim input that answers the root reply.
     */
    private function claim(): array
    {
        return ['playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::SESSION, 'chain_id' => self::CHAIN,
            'parent_request_id' => self::ROOT];
    }

    /**
     * Returns the open exchange matching this session, or null once it is closed.
     */
    private function root(): ?array
    {
        return DialogueRechat::root($this->claim());
    }

    /**
     * Reads the root row whether or not the exchange is still open.
     */
    private function storedRoot(): array
    {
        $row = $this->schema->connection->fetchAssociative(
            'SELECT request_id, chain_id, request_payload FROM core_dialogue_request WHERE request_id = ?',
            [self::ROOT]
        );
        $row['request_payload'] = json_decode($row['request_payload'], true, 32, JSON_THROW_ON_ERROR);

        return $row;
    }

    /**
     * Writes the open, completed and sealed root reply, its two delivered lines and their played start receipts.
     */
    private function writeRootReply(): void
    {
        $connection = $this->schema->connection;
        $audience = [self::FAENDAL => $this->ids[self::FAENDAL], self::CAMILLA => $this->ids[self::CAMILLA],
            self::LYDIA => $this->ids[self::LYDIA]];
        $connection->insert('core_dialogue_request', [
            'request_id' => self::ROOT, 'request_created_at' => '2026-11-23 10:00:00+00', 'request_type' => 'dialogue.request',
            'gamets' => 1000, 'gametm' => 7, 'chain_id' => self::CHAIN, 'speaker_rid' => '00000014', 'listener_rid' => self::LYDIA,
            'speaker_character_id' => null, 'listener_character_id' => $this->ids[self::LYDIA],
            'input_mode' => null, 'request_payload' => json_encode([
                'playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::SESSION, 'rechat_mode' => 'conversational',
                'rechat_audience' => $audience, 'rechat_max_turns' => 2, DialogueRechatChoice::FIELD => true,
                'rechat_seal' => ['count' => 2, 'target' => null],
            ]),
            'created_at' => '2026-11-23 10:00:00+00', 'status' => 'completed', 'rechat_open' => 'true',
        ]);
        $hearers = [self::FAENDAL => $this->ids[self::FAENDAL], self::CAMILLA => $this->ids[self::CAMILLA]];
        foreach (self::LINES as $index => $text) {
            $result = ['kind' => 'npc_reply', 'speaker_rid' => self::LYDIA, 'speaker_character_id' => $this->ids[self::LYDIA],
                'speech' => ['text' => $text], 'segment' => ['index' => $index, 'count' => 2],
                'rechat' => ['ordinal' => 0, 'address' => '00000014', 'target' => null, 'completion' => true]];
            $connection->insert('core_message_queue', [
                'message_type' => 'dialogue', 'request_id' => self::ROOT, 'request_scope' => 'dialogue',
                'payload' => json_encode(['chain_id' => self::CHAIN, 'session_id' => self::SESSION, 'origin_request_id' => self::ROOT,
                    'result' => $result]),
                'request_created_at' => '2026-11-23 10:00:00+00', 'created_at' => '2026-11-23 10:00:01+00', 'status' => 'delivered',
                'completed_at' => '2026-11-23 10:00:02+00', 'delivered_at' => '2026-11-23 10:00:03+00',
                'expires_at' => '2099-01-01 00:00:00+00', 'notify_clients' => 'false', 'notify_attempts' => 0,
            ]);
            $this->messages[$index] = (int) $connection->lastInsertId();
            $connection->insert('core_context_event', [
                'playthrough_id' => self::PLAYTHROUGH, 'event_type' => 'dialogue', 'gamets' => 1000, 'gametm' => 7,
                'recorded_at' => '2026-11-23 10:00:01+00', 'dialogue_status' => 'spoken', 'characters_present' => '[]',
                'party' => '[]', 'payload' => '{}', 'request_id' => self::ROOT, 'chain_id' => self::CHAIN,
                'context_metadata' => json_encode(['message_id' => $this->messages[$index], 'reason' => 'played', 'rechat_hearers' => $hearers]),
                'updated_at' => '2026-11-23 10:00:02+00',
            ]);
        }
    }

    /** JSONB sorts object keys, so the stored choice is compared field by field, with types still checked. */
    private function assertStoredChoice(array $expected): void
    {
        $actual = DialogueRequest::rechatChoice(self::ROOT);
        $this->assertIsArray($actual);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }
}
