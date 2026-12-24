<?php

/**
 * Tests the message queue lifecycle against an in-memory SQLite database.
 */
declare(strict_types=1);

namespace Chim\Tests\MessageHandler;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractQueuedMessage;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Managers\MessageHandler\Message\MessageStateException;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Tests\MessageHandler\Support\FakeMessageNotifier;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessageHandlerTest extends TestCase
{
    private FakeMessageNotifier $notifier;
    private DateTimeImmutable $now;
    private MessageHandler $handler;

    /**
     * Creates a fresh queue table, a fake notify-server, and a clock the test controls.
     */
    protected function setUp(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $entityManager = new EntityManager($connection, $configuration);
        (new SchemaTool($entityManager))->createSchema([$entityManager->getClassMetadata(AbstractQueuedMessage::class)]);
        Database::bootWith($entityManager);

        $this->notifier = new FakeMessageNotifier();
        $this->now = new DateTimeImmutable('2026-10-27 10:00:00.000000 UTC');
        $this->handler = new MessageHandler($this->notifier, 60, 1024, fn (): DateTimeImmutable => $this->now);
    }

    /**
     * New work is pending and cannot be retrieved until it is completed.
     */
    public function testPendingWorkIsNotVisible(): void
    {
        $message = $this->handler->enqueue($this->handler->createRequest(), 'dialogue');

        $this->assertSame(MessageStatus::Pending, $message->status);
        $this->assertSame([], $this->notifier->sent);
        $this->assertRetrievalRefused($message->id, MessageStatus::Pending);
    }

    /**
     * Completing work stores the payload, announces the exact message ID, and the DLL receives the same object once.
     */
    public function testCompletedMessageIsAnnouncedAndDeliveredOnce(): void
    {
        $request = $this->handler->createRequest();
        $message = $this->handler->enqueue($request, 'dialogue');
        $payload = ['speaker' => 'Lydia', 'text' => 'I am sworn to carry your burdens.', 'lines' => [1, 2.5, ['ok' => true]]];

        $completed = $this->handler->complete($message->id, $payload);
        $this->now = $this->now->modify('+2 seconds');
        $delivery = $this->handler->getCompleted($message->id);

        $this->assertSame(MessageStatus::Completed, $completed->status);
        $this->assertCount(1, $this->notifier->sent);
        $this->assertSame(
            ['type' => 'message_available', 'message_id' => $message->id, 'message_type' => 'dialogue', 'request_id' => $request->requestId],
            $this->notifier->sent[0]->toArray()
        );
        $this->assertSame($payload, $delivery->payload);
        $this->assertSame('2026-10-27T10:00:00.000Z', $delivery->toArray()['completed_at']);
        $this->assertSame('2026-10-27T10:00:02.000Z', $delivery->toArray()['delivered_at']);
        $this->assertNotNull(QueuedMessage::findById($message->id)?->getNotifiedAt());
        $this->assertRetrievalRefused($message->id, MessageStatus::Delivered);
    }

    /**
     * Several responses of one request share its ID but keep their own IDs and states.
     */
    public function testOneRequestCanHaveSeveralResponses(): void
    {
        $request = $this->handler->createRequest();
        $dialogue = $this->handler->enqueue($request, 'dialogue');
        $speech = $this->handler->enqueue($request, 'tts_ready');

        $this->handler->complete($speech->id, ['file' => 'line.wav']);

        $this->assertNotSame($dialogue->id, $speech->id);
        $this->assertSame($request->requestId, $dialogue->requestId);
        $this->assertSame($request->requestId, $speech->requestId);
        $this->assertSame('line.wav', $this->handler->getCompleted($speech->id)->payload['file']);
        $this->assertRetrievalRefused($dialogue->id, MessageStatus::Pending);
    }

    /**
     * The originating request payload is kept with every response of the request, but not sent to the DLL.
     */
    public function testRequestPayloadIsStoredWithEachResponse(): void
    {
        $origin = ['speaker' => 'Varek', 'text' => 'Xana, what do you think of Whiterun?', 'targets' => ['Xana']];
        $request = $this->handler->createRequest('player', $origin);
        $dialogue = $this->handler->enqueue($request, 'dialogue');
        $speech = $this->handler->enqueue($request, 'tts_ready');
        $withoutOrigin = $this->handler->enqueue($this->handler->createRequest(), 'dialogue');

        $this->handler->complete($dialogue->id, ['text' => 'Good walls.']);
        $delivery = $this->handler->getCompleted($dialogue->id);

        $this->assertSame($origin, $dialogue->requestPayload);
        $this->assertSame($origin, QueuedMessage::findById($speech->id)?->getRequestPayload());
        $this->assertNull(QueuedMessage::findById($withoutOrigin->id)?->getRequestPayload());
        $this->assertArrayNotHasKey('request_payload', $delivery->toArray());
    }

    /**
     * A request payload that cannot be stored is refused before any work is queued.
     */
    public function testOversizedRequestPayloadIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The request payload is');

        $this->handler->createRequest('player', ['text' => str_repeat('x', 2000)]);
    }

    /**
     * Unknown IDs are reported as missing.
     */
    public function testUnknownMessageIsReported(): void
    {
        $this->assertRetrievalRefused(999, null);
    }

    /**
     * Work can be completed only once.
     */
    public function testCompletingTwiceIsRefused(): void
    {
        $message = $this->handler->enqueue($this->handler->createRequest(), 'dialogue');
        $this->handler->complete($message->id, ['text' => 'first']);

        try {
            $this->handler->complete($message->id, ['text' => 'second']);
            $this->fail('A second completion was accepted.');
        } catch (MessageStateException $exception) {
            $this->assertSame(MessageStatus::Completed, $exception->getCurrentStatus());
        }

        $this->assertSame(['text' => 'first'], $this->handler->getCompleted($message->id)->payload);
    }

    /**
     * A new request cancels older pending and completed work in its own scope only.
     */
    public function testNewRequestCancelsOlderWorkInItsScope(): void
    {
        $older = $this->handler->createRequest('player');
        $olderPending = $this->handler->enqueue($older, 'dialogue');
        $olderCompleted = $this->handler->enqueue($older, 'tts_ready');
        $olderDelivered = $this->handler->enqueue($older, 'metadata');
        $this->handler->complete($olderCompleted->id, ['file' => 'old.wav']);
        $this->handler->complete($olderDelivered->id, ['note' => 'seen']);
        $this->handler->getCompleted($olderDelivered->id);
        $otherScope = $this->handler->enqueue($this->handler->createRequest('narrator'), 'dialogue');

        // The new request is made a microsecond later, within the same second.
        $this->now = $this->now->modify('+1 microsecond');
        $newer = $this->handler->createRequest('player');
        $newerWork = $this->handler->enqueue($newer, 'dialogue');

        $cancelled = $this->handler->cancelOlderRequests($newer);
        sort($cancelled);
        $this->assertSame([$olderPending->id, $olderCompleted->id], $cancelled);
        $this->assertRetrievalRefused($olderPending->id, MessageStatus::Cancelled);
        $this->assertRetrievalRefused($olderCompleted->id, MessageStatus::Cancelled);
        $this->assertSame(MessageStatus::Delivered, QueuedMessage::findById($olderDelivered->id)?->getStatus());
        $this->assertSame(MessageStatus::Pending, QueuedMessage::findById($otherScope->id)?->getStatus());
        $this->assertSame(MessageStatus::Pending, QueuedMessage::findById($newerWork->id)?->getStatus());
    }

    /**
     * Cancelling one message leaves the other messages of its request alone.
     */
    public function testCancelOneMessage(): void
    {
        $request = $this->handler->createRequest();
        $dialogue = $this->handler->enqueue($request, 'dialogue');
        $speech = $this->handler->enqueue($request, 'tts_ready');
        $this->handler->complete($dialogue->id, ['text' => 'Hello.']);

        $this->assertSame(MessageStatus::Cancelled, $this->handler->cancel($speech->id)->status);
        $this->assertRetrievalRefused($speech->id, MessageStatus::Cancelled);
        $this->assertSame(['text' => 'Hello.'], $this->handler->getCompleted($dialogue->id)->payload);

        $this->expectException(MessageStateException::class);
        $this->handler->cancel($dialogue->id);
    }

    /**
     * Cancelling a request affects only its own active messages.
     */
    public function testCancelRequest(): void
    {
        $request = $this->handler->createRequest();
        $first = $this->handler->enqueue($request, 'dialogue');
        $second = $this->handler->enqueue($request, 'tts_ready');
        $other = $this->handler->enqueue($this->handler->createRequest(), 'dialogue');
        $this->handler->complete($second->id, ['file' => 'a.wav']);

        $this->assertSame(2, $this->handler->cancelRequest($request->requestId));
        $this->assertRetrievalRefused($first->id, MessageStatus::Cancelled);
        $this->assertNotNull(QueuedMessage::findById($second->id)?->getCancelledAt());
        $this->assertSame(MessageStatus::Pending, QueuedMessage::findById($other->id)?->getStatus());
    }

    /**
     * Expired work is never completed or delivered, whether or not expire() has run yet.
     */
    public function testExpiredWorkIsNeverHandedOut(): void
    {
        $request = $this->handler->createRequest();
        $pending = $this->handler->enqueue($request, 'dialogue');
        $completed = $this->handler->enqueue($request, 'tts_ready');
        $longLived = $this->handler->enqueue($request, 'metadata', $this->now->modify('+1 hour'));
        $this->handler->complete($completed->id, ['file' => 'a.wav']);

        $this->now = $this->now->modify('+61 seconds');

        $this->assertRetrievalRefused($completed->id, MessageStatus::Expired);
        try {
            $this->handler->complete($pending->id, ['text' => 'too late']);
            $this->fail('Expired work was completed.');
        } catch (MessageStateException $exception) {
            $this->assertSame(MessageStatus::Expired, $exception->getCurrentStatus());
        }
        $this->assertSame(0, $this->handler->expire());
        $this->assertSame(MessageStatus::Pending, QueuedMessage::findById($longLived->id)?->getStatus());
    }

    /**
     * expire() marks every active message past its expiry time.
     */
    public function testExpireMarksStaleWork(): void
    {
        $request = $this->handler->createRequest();
        $first = $this->handler->enqueue($request, 'dialogue');
        $this->handler->enqueue($request, 'tts_ready');
        $delivered = $this->handler->enqueue($request, 'metadata');
        $this->handler->complete($delivered->id, ['note' => 'x']);
        $this->handler->getCompleted($delivered->id);

        $this->now = $this->now->modify('+60 seconds');

        $this->assertSame(2, $this->handler->expire());
        $this->assertSame(MessageStatus::Expired, QueuedMessage::findById($first->id)?->getStatus());
        $this->assertSame(MessageStatus::Delivered, QueuedMessage::findById($delivered->id)?->getStatus());
    }

    /**
     * A failed announcement keeps the message available and is retried a limited number of times.
     */
    public function testFailedNotificationIsRetried(): void
    {
        $message = $this->handler->enqueue($this->handler->createRequest(), 'dialogue');
        $this->notifier->failing = true;

        $this->handler->complete($message->id, ['text' => 'Hello.']);

        $stored = QueuedMessage::findById($message->id);
        $this->assertSame(MessageStatus::Completed, $stored?->getStatus());
        $this->assertNull($stored->getNotifiedAt());
        $this->assertStringContainsString('Connection refused', (string) $stored->getLastError());
        $this->assertSame(1, $this->handler->getStatistics()['notification_failures']);

        // Four more failures use up the five attempts; after that the message is left alone.
        for ($run = 0; $run < 4; $run++) {
            $this->assertSame(0, $this->handler->retryNotifications());
        }
        $this->notifier->failing = false;
        $this->assertSame(0, $this->handler->retryNotifications());
        $this->assertSame([], $this->notifier->sent);
        $this->assertSame(['text' => 'Hello.'], $this->handler->getCompleted($message->id)->payload);
    }

    /**
     * Work completed without notification is never announced, now or by later retries, but can still be retrieved.
     */
    public function testCompletionWithoutNotification(): void
    {
        $message = $this->handler->enqueue($this->handler->createRequest('ui-task'), 'task_result');

        $this->handler->complete($message->id, ['result' => 'done'], notifyClients: false);

        $this->assertSame([], $this->notifier->sent);
        $this->assertSame(0, $this->handler->retryNotifications());
        $this->assertSame([], $this->notifier->sent);
        $this->assertSame(0, $this->handler->getStatistics()['notification_failures']);
        $this->assertFalse(QueuedMessage::findById($message->id)?->shouldNotifyClients());
        $this->assertSame(['result' => 'done'], $this->handler->getCompleted($message->id)->payload);
    }

    /**
     * A message announced while no client is connected is announced again once one is.
     */
    public function testAnnouncementWithoutClientsIsRepeated(): void
    {
        $message = $this->handler->enqueue($this->handler->createRequest(), 'dialogue');
        $this->notifier->clients = 0;
        $this->handler->complete($message->id, ['text' => 'Hello.']);

        $this->notifier->clients = 1;

        $this->assertSame(1, $this->handler->retryNotifications());
        $this->assertSame(0, $this->handler->retryNotifications());
        $this->assertCount(2, $this->notifier->sent);
        $this->assertNull(QueuedMessage::findById($message->id)?->getLastError());
    }

    /**
     * Lists payloads that must be refused, with part of the expected explanation.
     *
     * @return array<string, array{array<mixed>, string}>
     */
    public static function invalidPayloads(): array
    {
        $deep = ['level' => 'bottom'];
        for ($level = 0; $level < 40; $level++) {
            $deep = ['next' => $deep];
        }

        return [
            'empty' => [[], 'at least one field'],
            'list' => [['a', 'b'], 'JSON object'],
            'reserved field' => [['status' => 'done', 'text' => 'x'], 'reserved fields: status'],
            'too large' => [['text' => str_repeat('x', 2000)], 'the limit is 1024'],
            'too deep' => [$deep, 'cannot be stored as JSON'],
            'invalid text' => [['text' => "\xB1\x31"], 'cannot be stored as JSON'],
        ];
    }

    /**
     * Invalid payloads are refused and the work stays pending.
     *
     * @param array<mixed> $payload
     */
    #[DataProvider('invalidPayloads')]
    public function testInvalidPayloadsAreRefused(array $payload, string $expectedMessage): void
    {
        $message = $this->handler->enqueue($this->handler->createRequest(), 'dialogue');

        try {
            $this->handler->complete($message->id, $payload);
            $this->fail('The payload was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($expectedMessage, $exception->getMessage());
        }

        $this->assertSame(MessageStatus::Pending, QueuedMessage::findById($message->id)?->getStatus());
    }

    /**
     * Malformed message types, scopes, request IDs, and past expiry times are refused.
     */
    public function testMalformedValuesAreRefused(): void
    {
        $request = $this->handler->createRequest();
        $attempts = [
            fn () => $this->handler->enqueue($request, 'Dialogue'),
            fn () => $this->handler->enqueue($request, str_repeat('a', 65)),
            fn () => $this->handler->enqueue($request, 'dialogue', $this->now),
            fn () => $this->handler->createRequest('player one'),
            fn () => $this->handler->createRequest(''),
            fn () => $this->handler->cancelRequest("x' OR 1=1"),
        ];

        foreach ($attempts as $index => $attempt) {
            try {
                $attempt();
                $this->fail("Attempt {$index} was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Generated request IDs are random version 4 UUIDs.
     */
    public function testRequestIdsAreUuids(): void
    {
        $first = $this->handler->createRequest();
        $second = $this->handler->createRequest();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $first->requestId);
        $this->assertNotSame($first->requestId, $second->requestId);
    }

    /**
     * purge() deletes old finished messages and never active work.
     */
    public function testPurgeKeepsActiveWork(): void
    {
        $request = $this->handler->createRequest();
        $pending = $this->handler->enqueue($request, 'dialogue', $this->now->modify('+10 days'));
        $delivered = $this->handler->enqueue($request, 'tts_ready');
        $cancelled = $this->handler->enqueue($this->handler->createRequest(), 'dialogue');
        $this->handler->complete($delivered->id, ['file' => 'a.wav']);
        $this->handler->getCompleted($delivered->id);
        $this->handler->cancelRequest($cancelled->requestId);

        $this->now = $this->now->modify('+8 days');

        $this->assertSame(2, $this->handler->purge($this->now->modify('-7 days')));
        $this->assertNotNull(QueuedMessage::findById($pending->id));
        $this->assertNull(QueuedMessage::findById($delivered->id));
    }

    /**
     * Statistics count states and measure completion and delivery times.
     */
    public function testStatistics(): void
    {
        $request = $this->handler->createRequest();
        $this->handler->enqueue($request, 'dialogue');
        $done = $this->handler->enqueue($request, 'tts_ready');
        $this->now = $this->now->modify('+3 seconds');
        $this->handler->complete($done->id, ['file' => 'a.wav']);
        $this->now = $this->now->modify('+1 second');
        $this->handler->getCompleted($done->id);

        $statistics = $this->handler->getStatistics();

        $this->assertSame(1, $statistics['counts']['pending']);
        $this->assertSame(1, $statistics['counts']['delivered']);
        $this->assertSame(0, $statistics['counts']['cancelled']);
        $this->assertEqualsWithDelta(4.0, $statistics['oldest_pending_age_seconds'], 0.001);
        $this->assertEqualsWithDelta(3.0, $statistics['average_completion_seconds'], 0.001);
        $this->assertEqualsWithDelta(1.0, $statistics['average_delivery_seconds'], 0.001);
    }

    /**
     * Asserts that retrieving a message fails and reports the given state (null for a missing message).
     */
    private function assertRetrievalRefused(int $messageId, ?MessageStatus $expectedStatus): void
    {
        try {
            $this->handler->getCompleted($messageId);
            $this->fail("Message #{$messageId} was handed out.");
        } catch (MessageStateException $exception) {
            $this->assertSame($expectedStatus, $exception->getCurrentStatus());
            $this->assertSame(MessageStatus::Delivered, $exception->getWantedStatus());
        }
    }
}
