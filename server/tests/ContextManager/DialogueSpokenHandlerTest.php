<?php

/**
 * Tests applying dialogue.spoken playback reports to NPC reply events, against PostgreSQL.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\DialogueEventRecorder;
use Chim\Managers\ContextManager\DialogueSpokenHandler;
use Chim\Managers\ContextManager\SpeechConfirmation;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DialogueSpokenHandlerTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const OTHER_PLAYTHROUGH = '9a1b2c3d-0000-4000-8000-000000000001';
    private const LYDIA_RID = '000A2C94';
    private const MESSAGE_ID = 62;

    private ?PostgresTestSchema $schema = null;
    private ContextManager $manager;
    private ?string $activePlaythrough = self::PLAYTHROUGH;

    /**
     * Creates fresh tables with Skyrim.esm loaded and Lydia registered, or skips without PostgreSQL.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        (new LoadOrderSynchronizer())->synchronize(
            [['name' => 'Skyrim.esm', 'compile_index' => 0]],
            new DateTimeImmutable('2026-10-28 10:00:00')
        );
        Npc::registerActor(0, 'Lydia', 'skyrim.esm', self::LYDIA_RID, null, null, null, null, null);
        $this->manager = ContextManager::createDefault();
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * A played line becomes spoken, confirmed, with the reason "played" and the report's game time.
     */
    public function testSpokenMarksLineSpoken(): void
    {
        $reply = $this->reply();

        $result = $this->handler()->handle($this->report('spoken'));

        $this->assertSame(200, $result->status);
        $this->assertSame([
            'type' => 'dialogue.spoken.recorded',
            'event_id' => (int) $reply->getId(),
            'dialogue_status' => 'spoken',
            'applied' => true,
        ], $result->body);
        $stored = ContextEvent::find((int) $reply->getId());
        $this->assertSame('spoken', $stored->getDialogueStatus());
        $this->assertEquals([
            'message_id' => self::MESSAGE_ID,
            'speech_confirmation' => 'confirmed',
            'reason' => 'played',
            'playback_gamets' => 1010,
            'playback_gametm' => 99,
        ], $stored->getContextMetadata());
    }

    /**
     * An interrupted line stays in the context as spoken, with the reason "interrupted".
     */
    public function testInterruptedKeepsLineAsSpoken(): void
    {
        $reply = $this->reply();

        $result = $this->handler()->handle($this->report('interrupted'));

        $this->assertSame(200, $result->status);
        $this->assertSame('spoken', $result->body['dialogue_status']);
        $this->assertTrue($result->body['applied']);
        $stored = ContextEvent::find((int) $reply->getId());
        $this->assertSame('spoken', $stored->getDialogueStatus());
        $this->assertSame('confirmed', $stored->getContextMetadata()['speech_confirmation']);
        $this->assertSame('interrupted', $stored->getContextMetadata()['reason']);
    }

    /**
     * A skipped line is cancelled.
     */
    public function testSkippedCancelsLine(): void
    {
        $reply = $this->reply();

        $result = $this->handler()->handle($this->report('skipped'));

        $this->assertSame(200, $result->status);
        $this->assertSame('cancelled', $result->body['dialogue_status']);
        $this->assertTrue($result->body['applied']);
        $stored = ContextEvent::find((int) $reply->getId());
        $this->assertSame('cancelled', $stored->getDialogueStatus());
        $this->assertSame('skipped', $stored->getContextMetadata()['reason']);
        $this->assertSame(1010, $stored->getContextMetadata()['playback_gamets']);
    }

    /**
     * A line no longer pending is not changed, and the report is answered with its current status.
     */
    public function testLineNoLongerPendingIsIgnored(): void
    {
        $assumed = $this->reply();
        $this->manager->markDialogueSpoken((int) $assumed->getId(), SpeechConfirmation::Assumed, SpeechConfirmation::RECHAT_PREFETCH);

        $result = $this->handler()->handle($this->report('skipped'));

        $this->assertSame(200, $result->status);
        $this->assertSame('spoken', $result->body['dialogue_status']);
        $this->assertFalse($result->body['applied']);
        $this->assertSame('assumed', ContextEvent::find((int) $assumed->getId())->getContextMetadata()['speech_confirmation']);

        $cancelled = $this->reply(63);
        $this->manager->cancelDialogue((int) $cancelled->getId());
        $result = $this->handler()->handle($this->report('spoken', ['message_id' => 63]));

        $this->assertSame(200, $result->status);
        $this->assertSame('cancelled', $result->body['dialogue_status']);
        $this->assertFalse($result->body['applied']);
    }

    /**
     * An unknown message, a line of another playthrough, or another request's ID is answered 404 without changes.
     */
    public function testUnknownLineIsNotFound(): void
    {
        $reply = $this->reply();
        $this->reply(64, self::OTHER_PLAYTHROUGH);

        $this->assertSame(404, $this->handler()->handle($this->report('spoken', ['message_id' => 999]))->status);
        $this->assertSame(404, $this->handler()->handle($this->report('spoken', ['message_id' => 64]))->status);
        $this->assertSame(404, $this->handler()->handle($this->report('spoken', ['request_id' => 'request-other']))->status);
        $this->assertSame('pending', ContextEvent::find((int) $reply->getId())->getDialogueStatus());
    }

    /**
     * A report for a playthrough that is not the active one is refused with 409 before anything is looked up.
     */
    public function testInactivePlaythroughIsRefused(): void
    {
        $reply = $this->reply();
        $this->activePlaythrough = self::OTHER_PLAYTHROUGH;

        $result = $this->handler()->handle($this->report('spoken'));

        $this->assertSame(409, $result->status);
        $this->assertSame('inactive_playthrough', $result->body['reason']);
        $this->assertSame('pending', ContextEvent::find((int) $reply->getId())->getDialogueStatus());

        $this->activePlaythrough = null;
        $this->assertSame(409, $this->handler()->handle($this->report('spoken'))->status);
    }

    /**
     * An older client may still send timing. It does not change validation, and the receipt is still applied.
     */
    public function testOptionalTimingIsIgnoredAndTheReceiptIsApplied(): void
    {
        $reply = $this->reply();
        $plain = $this->report('spoken');
        $withTiming = $plain + ['timing' => ['fetch_ms' => 40, 'download_ms' => -1, 'audio_ms' => 3200, 'note' => 'Follow me.']];

        $this->assertSame(DialogueSpokenHandler::validate($plain), DialogueSpokenHandler::validate($withTiming));
        $this->assertArrayNotHasKey('timing', DialogueSpokenHandler::validate($withTiming));
        DialogueSpokenHandler::validate($plain + ['timing' => 'fast']);
        DialogueSpokenHandler::validate($plain + ['timing' => [40, 50]]);

        $result = $this->handler()->handle($withTiming);

        $this->assertSame(200, $result->status);
        $this->assertTrue($result->body['applied']);
        $this->assertSame('spoken', ContextEvent::find((int) $reply->getId())->getDialogueStatus());
    }

    /**
     * request_id and chain_id are optional.
     */
    public function testOptionalIdentifiersMayBeLeftOut(): void
    {
        $this->reply();
        $report = $this->report('spoken');
        unset($report['request_id'], $report['chain_id']);

        $this->assertTrue($this->handler()->handle($report)->body['applied']);
    }

    /**
     * Malformed reports are rejected.
     *
     * @param array<string, mixed> $changes
     */
    #[DataProvider('invalidReports')]
    public function testRejectsInvalidReport(array $changes, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        DialogueSpokenHandler::validate(array_merge($this->report('spoken'), $changes));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidReports(): array
    {
        return [
            'type' => [['type' => 'dialogue.request'], 'type must be dialogue.spoken'],
            'playthrough' => [['playthrough_id' => 'not-a-uuid'], 'playthrough_id'],
            'message zero' => [['message_id' => 0], 'message_id'],
            'message text' => [['message_id' => '62'], 'message_id'],
            'status' => [['status' => 'played'], 'status'],
            'gamets' => [['gamets' => -1], 'gamets'],
            'gametm' => [['gametm' => 1.5], 'gametm'],
            'request id' => [['request_id' => str_repeat('r', 129)], 'request_id'],
            'chain id' => [['chain_id' => ''], 'chain_id'],
        ];
    }

    /**
     * A body that is not an object is rejected.
     */
    public function testRejectsNonObject(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DialogueSpokenHandler::validate([1, 2]);
    }

    /**
     * Returns a handler that sees $activePlaythrough as the active playthrough.
     */
    private function handler(): DialogueSpokenHandler
    {
        return new DialogueSpokenHandler($this->manager, fn (): ?string => $this->activePlaythrough);
    }

    /**
     * Records a pending NPC reply by Lydia delivered by a message of request-1.
     */
    private function reply(int $messageId = self::MESSAGE_ID, string $playthroughId = self::PLAYTHROUGH): ContextEvent
    {
        return (new DialogueEventRecorder($this->manager))->recordNpcReply(
            $playthroughId,
            [
                'gamets' => 1000,
                'gametm' => 7,
                'chain_id' => 'chain-1',
                'dialogue' => ['speaker_rid' => '00000014', 'speaker_name' => 'Varek', 'text' => 'Follow me.'],
                'routing' => ['listener_rid' => self::LYDIA_RID, 'listener_name' => 'Lydia'],
            ],
            'request-1',
            $messageId,
            '00000014',
            self::LYDIA_RID,
            ['text' => 'Lead the way.']
        );
    }

    /**
     * Builds a dialogue.spoken report for the default message.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function report(string $status, array $changes = []): array
    {
        return array_merge([
            'type' => 'dialogue.spoken',
            'playthrough_id' => self::PLAYTHROUGH,
            'message_id' => self::MESSAGE_ID,
            'request_id' => 'request-1',
            'chain_id' => 'chain-1',
            'status' => $status,
            'gamets' => 1010,
            'gametm' => 99,
        ], $changes);
    }
}
