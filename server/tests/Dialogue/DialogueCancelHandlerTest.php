<?php

/**
 * Tests cancelling the player's undelivered dialogue (dialogue.cancel) against an in-memory SQLite database.
 *
 * The NPC reply events live in PostgreSQL, so their cancellation is replaced by
 * a fake that records what it was asked to cancel.
 */
declare(strict_types=1);

namespace Chim\Tests\Dialogue;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractDialogueRequest;
use Chim\Core\Entities\Base\AbstractQueuedMessage;
use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Managers\ContextManager\DialogueCancelHandler;
use Chim\Managers\MessageHandler\Message\MessageEnvelope;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Chim\Managers\MessageHandler\Message\MessageStateException;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Tests\MessageHandler\Support\FakeMessageNotifier;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DialogueCancelHandlerTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const OTHER_PLAYTHROUGH = '9a1b2c3d-0000-4000-8000-000000000001';

    private Connection $connection;
    private MessageHandler $messages;
    private ?string $activePlaythrough = self::PLAYTHROUGH;

    /** @var array<int, array{message_ids: array<int, int>, reason: string, metadata: array<string, mixed>}> */
    private array $replyCancels = [];

    /**
     * Creates fresh queue and dialogue request tables and a queue with a fake notify-server.
     */
    protected function setUp(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $entityManager = new EntityManager($this->connection, $configuration);
        (new SchemaTool($entityManager))->createSchema([
            $entityManager->getClassMetadata(AbstractQueuedMessage::class),
            $entityManager->getClassMetadata(AbstractDialogueRequest::class),
        ]);
        Database::bootWith($entityManager);

        $this->messages = new MessageHandler(new FakeMessageNotifier());
    }

    /**
     * Without request_id or chain_id every undelivered message of the player's scopes is cancelled, and nothing else.
     */
    public function testCancelsAllUndeliveredPlayerDialogue(): void
    {
        [$pendingRequest, $pending] = $this->playerLine('chain-1');
        [$completedRequest, $completed] = $this->playerLine('chain-1');
        $this->messages->complete($completed->id, ['type' => 'dialogue.result']);
        DialogueRequest::markCompleted($completedRequest->requestId, new DateTimeImmutable());
        [, $delivered] = $this->playerLine('chain-1');
        $this->messages->complete($delivered->id, ['type' => 'dialogue.result']);
        $this->messages->getCompleted($delivered->id);
        $userInput = $this->messages->enqueue($this->messages->createRequest('user_input'), 'dialogue');
        $otherScope = $this->messages->enqueue($this->messages->createRequest('npc'), 'npc');

        $result = $this->handler()->handle($this->cancel([]));

        $this->assertSame(200, $result->status);
        $this->assertSame([
            'type' => 'dialogue.cancelled',
            'cancelled' => 3,
            'message_ids' => [$pending->id, $completed->id, $userInput->id],
            'replies_cancelled' => 3,
        ], $this->sorted($result->body));
        $this->assertStatus(MessageStatus::Cancelled, $pending, $completed, $userInput);
        $this->assertStatus(MessageStatus::Delivered, $delivered);
        $this->assertStatus(MessageStatus::Pending, $otherScope);
        $this->assertSame('cancelled', $this->requestStatus($pendingRequest->requestId));
        $this->assertSame('completed', $this->requestStatus($completedRequest->requestId));
        $this->assertSame('player_cancel', $this->replyCancels[0]['reason']);
        $this->assertSame(['cancel_gamets' => 1000, 'cancel_gametm' => 2000], $this->replyCancels[0]['metadata']);
    }

    /**
     * request_id cancels only that request's messages, including its player speech message.
     */
    public function testCancelsOneRequest(): void
    {
        [$request, $reply] = $this->playerLine('chain-1');
        $speech = $this->messages->enqueue($request, 'dialogue');
        [$otherRequest, $other] = $this->playerLine('chain-1');

        $result = $this->handler()->handle($this->cancel(['request_id' => $request->requestId, 'reason' => 'menu_closed']));

        $this->assertSame([$reply->id, $speech->id], $this->sorted($result->body)['message_ids']);
        $this->assertStatus(MessageStatus::Cancelled, $reply, $speech);
        $this->assertStatus(MessageStatus::Pending, $other);
        $this->assertSame('cancelled', $this->requestStatus($request->requestId));
        $this->assertSame('pending', $this->requestStatus($otherRequest->requestId));
        $this->assertSame('menu_closed', $this->replyCancels[0]['reason']);
    }

    /**
     * chain_id cancels the requests of that chain only; with request_id too, only that request if it is in the chain.
     */
    public function testCancelsOneChain(): void
    {
        [, $first] = $this->playerLine('chain-1');
        [$secondRequest, $second] = $this->playerLine('chain-1');
        [, $otherChain] = $this->playerLine('chain-2');

        $outside = $this->handler()->handle($this->cancel(['chain_id' => 'chain-2', 'request_id' => $secondRequest->requestId]));
        $this->assertSame(0, $outside->body['cancelled']);

        $result = $this->handler()->handle($this->cancel(['chain_id' => 'chain-1']));

        $this->assertSame([$first->id, $second->id], $this->sorted($result->body)['message_ids']);
        $this->assertStatus(MessageStatus::Pending, $otherChain);
    }

    /**
     * Nothing left to cancel is answered 200 with no messages, and the reply events are not touched.
     */
    public function testNothingToCancel(): void
    {
        $result = $this->handler()->handle($this->cancel(['request_id' => 'unknown']));

        $this->assertSame(200, $result->status);
        $this->assertSame(['type' => 'dialogue.cancelled', 'cancelled' => 0, 'message_ids' => [], 'replies_cancelled' => 0], $result->body);
        $this->assertSame([], $this->replyCancels);
    }

    /**
     * A cancel for a playthrough that is not the active one is refused and cancels nothing.
     */
    public function testRefusesInactivePlaythrough(): void
    {
        [, $reply] = $this->playerLine('chain-1');

        $result = $this->handler()->handle($this->cancel(['playthrough_id' => self::OTHER_PLAYTHROUGH]));

        $this->assertSame(409, $result->status);
        $this->assertSame('inactive_playthrough', $result->body['reason']);
        $this->assertStatus(MessageStatus::Pending, $reply);
    }

    /**
     * A reply still being generated when the player cancels can no longer be completed, so it never reaches the DLL.
     */
    public function testInFlightReplyCannotBeCompletedAfterCancel(): void
    {
        [, $reply] = $this->playerLine('chain-1');
        $this->handler()->handle($this->cancel([]));

        $this->expectException(MessageStateException::class);
        $this->messages->complete($reply->id, ['type' => 'dialogue.result']);
    }

    /**
     * A failure while cancelling the reply events does not undo the cancelled messages.
     */
    public function testReplyCancelFailureKeepsMessagesCancelled(): void
    {
        [, $reply] = $this->playerLine('chain-1');
        $handler = new DialogueCancelHandler(
            $this->messages,
            static fn (): int => throw new \RuntimeException('PostgreSQL is down'),
            fn (): ?string => $this->activePlaythrough
        );

        $result = $handler->handle($this->cancel([]));

        $this->assertSame([1, 0], [$result->body['cancelled'], $result->body['replies_cancelled']]);
        $this->assertStatus(MessageStatus::Cancelled, $reply);
    }

    /**
     * Malformed requests are refused before anything is cancelled.
     *
     * @param array<string, mixed> $fields
     */
    #[DataProvider('invalidRequests')]
    public function testRejectsInvalidRequests(array $fields): void
    {
        $this->expectException(InvalidArgumentException::class);

        DialogueCancelHandler::validate($fields + $this->cancel([]));
    }

    /**
     * Lists invalid field values, each replacing one field of a valid request.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidRequests(): array
    {
        return [
            'wrong type' => [['type' => 'dialogue.spoken']],
            'playthrough not a uuid' => [['playthrough_id' => 'abc']],
            'negative gamets' => [['gamets' => -1]],
            'gametm as text' => [['gametm' => '2000']],
            'empty request_id' => [['request_id' => ' ']],
            'long chain_id' => [['chain_id' => str_repeat('x', 129)]],
            'reason not a word' => [['reason' => 'Player Cancel!']],
            'reason not a string' => [['reason' => 5]],
        ];
    }

    /**
     * Creates a handler whose reply-event cancellation is recorded by the test.
     */
    private function handler(): DialogueCancelHandler
    {
        return new DialogueCancelHandler(
            $this->messages,
            function (array $messageIds, string $reason, array $metadata): int {
                $this->replyCancels[] = ['message_ids' => $messageIds, 'reason' => $reason, 'metadata' => $metadata];

                return count($messageIds);
            },
            fn (): ?string => $this->activePlaythrough
        );
    }

    /**
     * Starts one player line the way /dialogue/request does: a 'player' request, its stored row, and its reply message.
     *
     * @return array{0: MessageRequest, 1: MessageEnvelope}
     */
    private function playerLine(string $chainId): array
    {
        $request = $this->messages->createRequest('player');
        DialogueRequest::create(
            requestId: $request->requestId,
            requestCreatedAt: $request->createdAt,
            requestType: 'dialogue.request',
            gamets: 1000,
            gametm: 2000,
            chainId: $chainId,
            speakerRid: '00000014',
            listenerRid: '000A2C94',
            speakerCharacterId: null,
            listenerCharacterId: null,
            inputMode: null,
            requestPayload: ['type' => 'dialogue.request'],
            createdAt: new DateTimeImmutable(),
        );

        return [$request, $this->messages->enqueue($request, 'dialogue')];
    }

    /**
     * Builds a valid dialogue.cancel request with the given fields replaced.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function cancel(array $fields): array
    {
        return $fields + ['type' => 'dialogue.cancel', 'playthrough_id' => self::PLAYTHROUGH, 'gamets' => 1000, 'gametm' => 2000];
    }

    /**
     * Returns the answer with its message IDs in ascending order, which the database does not guarantee.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function sorted(array $body): array
    {
        sort($body['message_ids']);

        return $body;
    }

    /**
     * Asserts the stored state of each message.
     */
    private function assertStatus(MessageStatus $status, MessageEnvelope ...$messages): void
    {
        foreach ($messages as $message) {
            $this->assertSame($status, QueuedMessage::findById($message->id)->getStatus(), "Message #{$message->id}");
        }
    }

    /**
     * Reads a dialogue request's status straight from the table.
     */
    private function requestStatus(string $requestId): string
    {
        return (string) $this->connection->fetchOne('SELECT status FROM core_dialogue_request WHERE request_id = ?', [$requestId]);
    }
}
