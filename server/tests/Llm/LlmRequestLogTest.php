<?php

/**
 * Tests that LLMWrapper logs every request with its result, and that a logged request can be rebuilt.
 */
declare(strict_types=1);

namespace Chim\Tests\Llm;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractApiBadge;
use Chim\Core\Entities\Base\AbstractLlmRequestLog;
use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Drivers\Llm\Exception\DriverRequestException;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Logging\LlmRequestReplayer;
use Chim\Drivers\Llm\Response\DialogueResponseParser;
use Chim\Tests\Llm\Support\FakeTransport;
use Chim\Tests\Llm\Support\TestLlmConnector;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class LlmRequestLogTest extends TestCase
{
    private const API_KEY = 'sk-or-v1-log-test-key';
    private const MESSAGES = [
        ['role' => 'system', 'content' => 'You are Xana.'],
        ['role' => 'user', 'content' => 'Hello.'],
    ];

    private static int $badgeId;

    /**
     * Stores the log and an API badge in an in-memory SQLite database.
     */
    public static function setUpBeforeClass(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $entityManager = new EntityManager($connection, $configuration);
        // Registers the precise date type the log entity uses.
        Database::bootWith($entityManager);
        (new SchemaTool($entityManager))->createSchema([
            $entityManager->getClassMetadata(AbstractApiBadge::class),
            $entityManager->getClassMetadata(AbstractLlmRequestLog::class),
        ]);

        $badge = new AbstractApiBadge('openrouter', self::API_KEY);
        $entityManager->persist($badge);
        $entityManager->flush();
        self::$badgeId = (int) $badge->getId();
    }

    /**
     * A streamed request is logged with its definition, the body sent, the reply, and the usage.
     */
    public function testStreamedRequestIsLoggedWithResultAndUsage(): void
    {
        $transport = FakeTransport::fromFile(__DIR__ . '/fixtures/openrouter-dialogue.sse', 40);
        $request = LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser())
            ->withMeta(['purpose' => 'dialogue', 'request_id' => 'req-1']);

        $response = $this->wrapper($transport)->run($request, static fn (): bool => true);

        $entry = $this->lastEntry();
        $this->assertSame('completed', $entry->getStatus());
        $this->assertSame('dialogue', $entry->getPurpose());
        $this->assertSame('req-1', $entry->getCorrelationId());
        $this->assertSame(5, $entry->getConnectorId());
        $this->assertSame(self::MESSAGES, $entry->getRequest()['messages']);
        $this->assertSame(DialogueResponseParser::class, $entry->getRequest()['parser']);
        $this->assertSame($transport->lastBody()['messages'], $entry->getRequestBody()['messages']);
        $this->assertSame($response->data, json_decode((string) $entry->getResponseContent(), true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame($response->data, $entry->getResponseData());
        $this->assertSame('stop', $entry->getFinishReason());
        $this->assertSame(120, $entry->getPromptTokens());
        $this->assertSame(60, $entry->getCompletionTokens());
        $this->assertSame(180, $entry->getTotalTokens());
        $this->assertNotNull($entry->getDurationMs());
        $this->assertNotNull($entry->getFinishedAt());
        $this->assertSame(200, $entry->getHttpStatus());
        // The time to the first generated text is stored with the result, and is never longer than the whole request.
        $this->assertNotNull($entry->getFirstTokenMs());
        $this->assertGreaterThanOrEqual(0, $entry->getFirstTokenMs());
        $this->assertLessThanOrEqual($entry->getDurationMs(), $entry->getFirstTokenMs());
    }

    /**
     * Nothing stored may contain the API key.
     */
    public function testApiKeyIsNeverStored(): void
    {
        $this->wrapper(FakeTransport::fromFile(__DIR__ . '/fixtures/openrouter-dialogue.sse', 40))
            ->run(LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser()), static fn (): bool => true);

        $entry = $this->lastEntry();
        $stored = json_encode([$entry->getConnectorSettings(), $entry->getRequest(), $entry->getRequestBody(), $entry->getResponseEnvelope()]);
        $this->assertStringNotContainsString(self::API_KEY, (string) $stored);
        $this->assertSame('google/gemini-2.5-flash', $entry->getModel());
    }

    /**
     * A non-streamed request is logged too, with the cost the provider reports.
     */
    public function testFastRequestIsLoggedWithCost(): void
    {
        $body = json_encode([
            'id' => 'gen-2',
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'A short answer.'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 7, 'total_tokens' => 12, 'cost' => 0.000123],
        ]);

        $response = $this->wrapper(new FakeTransport(str_split((string) $body, 10)))
            ->fastRequest(LLMRequest::forText(self::MESSAGES));

        $entry = $this->lastEntry();
        $this->assertSame('A short answer.', $response->content);
        $this->assertSame('completed', $entry->getStatus());
        $this->assertFalse($entry->getRequest()['stream']);
        $this->assertSame(12, $entry->getTotalTokens());
        $this->assertSame(0.000123, $entry->getCost());
    }

    /**
     * A provider error is logged as a failed request with its message and HTTP status.
     */
    public function testFailedRequestIsLoggedWithError(): void
    {
        $errorBody = json_encode(['error' => ['message' => 'Rate limited', 'code' => 429]]);
        $request = LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser());

        try {
            $this->wrapper(new FakeTransport([$errorBody], 429))->run($request, static fn (): bool => true);
            $this->fail('The provider error should have been thrown.');
        } catch (DriverRequestException) {
        }

        $entry = $this->lastEntry();
        $this->assertSame('failed', $entry->getStatus());
        $this->assertSame(429, $entry->getHttpStatus());
        $this->assertNull($entry->getFirstTokenMs(), 'A request that produced no text has no first-token time.');
        $this->assertSame(DriverRequestException::class, $entry->getErrorClass());
        $this->assertStringContainsString('Rate limited', (string) $entry->getErrorMessage());
    }

    /**
     * A request cancelled by its callback is logged as cancelled.
     */
    public function testCancelledRequestIsLogged(): void
    {
        $request = LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser());

        $this->wrapper(FakeTransport::fromFile(__DIR__ . '/fixtures/openrouter-dialogue.sse', 40))
            ->run($request, static fn (): bool => false);

        $this->assertSame('cancelled', $this->lastEntry()->getStatus());
    }

    /**
     * A logged request is rebuilt with the same messages, format, limits, options and parser, and linked to the original.
     */
    public function testLoggedRequestCanBeRebuilt(): void
    {
        $original = new LLMRequest(
            messages: self::MESSAGES,
            jsonMode: true,
            responseParser: new DialogueResponseParser(),
            totalTimeout: 12.0,
            options: ['seed' => 7],
            meta: ['purpose' => 'dialogue'],
        );
        $this->wrapper(FakeTransport::fromFile(__DIR__ . '/fixtures/openrouter-dialogue.sse', 40))
            ->run($original, static fn (): bool => true);
        $entry = $this->lastEntry();

        $warnings = [];
        $rebuilt = (new LlmRequestReplayer())->rebuild($entry, $warnings);

        $this->assertSame([], $warnings);
        $this->assertSame(self::MESSAGES, $rebuilt->messages);
        $this->assertTrue($rebuilt->jsonMode);
        $this->assertSame(12.0, $rebuilt->totalTimeout);
        $this->assertSame(['seed' => 7], $rebuilt->options);
        $this->assertInstanceOf(DialogueResponseParser::class, $rebuilt->responseParser);
        $this->assertSame($entry->getId(), $rebuilt->meta['replay_of']);
        $this->assertSame('dialogue', $rebuilt->meta['purpose']);
    }

    /**
     * A request is still recorded after an earlier failure closed the shared EntityManager.
     */
    public function testRequestIsRecordedAfterTheSharedManagerClosed(): void
    {
        $before = count(LlmRequestLog::findRecent(100));
        Database::getEntityManager()->close();

        $this->wrapper(FakeTransport::fromFile(__DIR__ . '/fixtures/openrouter-dialogue.sse', 40))
            ->run(LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser())->withMeta(['request_id' => 'after-close']), static fn (): bool => true);

        $this->assertCount($before + 1, LlmRequestLog::findRecent(100));
        $this->assertSame('after-close', $this->lastEntry()->getCorrelationId());
        $this->assertSame('completed', $this->lastEntry()->getStatus());
    }

    /**
     * Pruning deletes old entries in batches and keeps rated ones and everything newer than the cutoff.
     */
    public function testPruneDeletesOldUnratedEntries(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->wrapper(FakeTransport::fromFile(__DIR__ . '/fixtures/openrouter-dialogue.sse', 40))
                ->run(LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser())->withMeta(['request_id' => "prune-{$i}"]), static fn (): bool => true);
        }
        $connection = Database::getEntityManager()->getConnection();
        $ids = array_map(static fn (LlmRequestLog $entry): int => (int) $entry->getId(), LlmRequestLog::findRecent(3));
        $connection->executeStatement("UPDATE core_llm_request_log SET created_at = '2001-01-01 00:00:00.000000+00:00' WHERE id IN (" . implode(',', $ids) . ')');
        $connection->executeStatement('CREATE TABLE IF NOT EXISTS core_reply_rating (log_id INTEGER PRIMARY KEY)');
        $connection->executeStatement('INSERT INTO core_reply_rating (log_id) VALUES (' . $ids[0] . ')');
        $total = count(LlmRequestLog::findRecent(1000));

        $deleted = \Chim\Core\DbManager\Dao\LlmRequestLogDAO::pruneBefore(new \DateTimeImmutable('2010-01-01'), 1);
        $deleted += \Chim\Core\DbManager\Dao\LlmRequestLogDAO::pruneBefore(new \DateTimeImmutable('2010-01-01'), 10);

        $this->assertSame(2, $deleted);
        $this->assertCount($total - 2, LlmRequestLog::findRecent(1000));
        $this->assertNotNull(LlmRequestLog::findById($ids[0]));
        $this->assertSame(0, \Chim\Core\DbManager\Dao\LlmRequestLogDAO::pruneBefore(new \DateTimeImmutable('2010-01-01')));
    }

    /**
     * Creates a wrapper over a scripted transport; the log is written to the test database.
     */
    private function wrapper(FakeTransport $transport): LLMWrapper
    {
        return LLMWrapper::fromConnector(new TestLlmConnector(['apiBadgeId' => self::$badgeId]), $transport);
    }

    /**
     * Returns the newest log entry.
     */
    private function lastEntry(): LlmRequestLog
    {
        return LlmRequestLog::findRecent(1)[0] ?? $this->fail('No request was logged.');
    }
}
