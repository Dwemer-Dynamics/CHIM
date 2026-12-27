<?php

/**
 * Tests that decision requests, such as the two-step action resolver's, are recorded in the LLM request log on PostgreSQL.
 */
declare(strict_types=1);

namespace Chim\Tests\Llm;

use Chim\Drivers\Llm\DriverSettings;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Tests\Llm\Support\FakeTransport;
use Chim\Tests\Workers\Support\WorkerDatabase;
use PHPUnit\Framework\TestCase;

final class DecisionModelLogTest extends TestCase
{
    private const API_KEY = 'sk-or-v1-decision-test-key';

    private ?WorkerDatabase $database = null;

    /**
     * Creates a temporary schema.
     */
    protected function setUp(): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            self::markTestSkipped('PostgreSQL is not available.');
        }
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * A decision is recorded with the body it sent and the reply it got; the API key, sent in a header, is not stored.
     */
    public function testDecisionIsRecorded(): void
    {
        $reply = '{"answers": {"q1": {"type": "choice", "choice": "take_seat", "probabilities": {"take_seat": 0.75, "none": 0.25}}}}';

        $answer = $this->driver([$reply])->choose('{"line": "take a seat"}', 'Pick the action the reply carries out.',
            ['take_seat' => 'Sit down.', 'none' => 'No action.'], 5.0, 65536);

        self::assertSame(['take_seat' => 0.75, 'none' => 0.25], $answer);
        $row = $this->database->connection->fetchAssociative('SELECT * FROM core_llm_request_log ORDER BY id DESC LIMIT 1');
        self::assertSame([DecisionModelDriver::LOG_PURPOSE, 'completed', $reply], [$row['purpose'], $row['status'], $row['response_content']]);
        self::assertStringContainsString('take a seat', (string) $row['request_body']);
        self::assertStringNotContainsString(self::API_KEY, json_encode($row), 'the key is never stored');
    }

    /** A caller's purpose, such as the scene classifier's, is the purpose the request log keeps, for a batch too. */
    public function testCallerPurposeIsRecorded(): void {
        $one = '{"answers":{"q1":{"type":"choice","choice":"comedy","probabilities":{"comedy":0.8,"none":0.2}}}}';
        $batch = '{"answers":{"genre":{"type":"choice","choice":"none","probabilities":{"comedy":0.1,"none":0.9}},'
            . '"timing":{"type":"choice","choice":"wait","probabilities":{"wait":1.0,"end":0.0}}}}';
        $this->driver([$one])->choose('{"player_line":"a joke"}', 'Choose the genre.',
            ['comedy' => 'Funny.', 'none' => 'Ordinary.'], 5.0, 65536, purpose: 'decision.scene.classifier');
        $this->driver([$batch])->chooseMany('{"player_line":"a joke"}', [
            'genre' => ['instructions' => 'Choose the genre.', 'criteria' => ['comedy' => 'Funny.', 'none' => 'Ordinary.']],
            'timing' => ['instructions' => 'Choose the timing.', 'criteria' => ['wait' => 'Wait.', 'end' => 'End.']],
        ], 5.0, 65536, purpose: 'decision.dialogue.rechat.turn');

        self::assertSame(['decision.scene.classifier', 'decision.dialogue.rechat.turn'],
            $this->database->connection->fetchFirstColumn('SELECT purpose FROM core_llm_request_log ORDER BY id'));
    }

    /** An actor's private willingness prompt and its answer stay out of the shared log. */
    public function testPrivateDecisionIsNotRecorded(): void {
        $reply = '{"answers":{"q1":{"type":"choice","choice":"accept","probabilities":{"accept":1.0,"refuse":0.0}}}}';
        $answer = $this->driver([$reply])->choose('{"memory":"private"}', 'Decide for yourself.',
            ['accept' => 'Agree.', 'refuse' => 'Decline.'], 1.5, 65536, record: false);
        self::assertSame(1.0, $answer['accept']);
        self::assertSame(0, (int) $this->database->connection->fetchOne('SELECT COUNT(*) FROM core_llm_request_log'));
    }

    /**
     * A reply that is not a usable answer is recorded as failed, with the reply and the error.
     */
    public function testRefusedReplyIsRecordedAsFailed(): void
    {
        try {
            $this->driver(['{"answers": {}}'])->choose('{"line": "hello"}', 'Pick one.', ['a' => 'A.', 'b' => 'B.'], 5.0, 65536);
            self::fail('The reply must be refused.');
        } catch (ResponseParseException) {
        }

        $row = $this->database->connection->fetchAssociative('SELECT * FROM core_llm_request_log ORDER BY id DESC LIMIT 1');
        self::assertSame(['failed', '{"answers": {}}', ResponseParseException::class], [$row['status'], $row['response_content'], $row['error_class']]);
    }

    /**
     * Returns a decision driver whose transport answers the given chunks.
     *
     * @param list<string> $chunks
     */
    private function driver(array $chunks): DecisionModelDriver
    {
        return new DecisionModelDriver(new DriverSettings(
            driver: 'openrouterjson',
            url: 'https://openrouter.ai/api/alpha/decisions',
            model: DecisionModelDriver::MODEL,
            apiKey: self::API_KEY,
        ), new FakeTransport($chunks));
    }
}
