<?php

/**
 * Checks the bounded global request-log projection used by Roleplay AI Responses.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Core\Entities\System\LlmRequestLogBrowser;
use Chim\Tests\Llm\Support\ReplyLogFixture;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class LlmRequestLogBrowserTest extends TestCase
{
    private ReplyLogFixture $fixture;

    /** Creates the isolated database and its two saved playthroughs. */
    protected function setUp(): void
    {
        $this->fixture = ReplyLogFixture::create();
    }

    /** Global purpose filters include other request types without returning prompts in the list projection. */
    public function testListsGlobalRequestsByPurposeWithPayloadFreeRows(): void
    {
        $this->fixture->addReply(ReplyLogFixture::PLAYTHROUGH, 'Timeline reply.');
        $workerId = $this->addRequest('worker.sentiments', 'Worker result.');
        $this->addRequest(null, 'Unlabelled result.');

        self::assertSame(
            ['purposes' => ['dialogue', 'worker.sentiments'], 'has_unlabelled' => true],
            LlmRequestLogBrowser::purposeOptions()
        );

        $filtered = LlmRequestLogBrowser::page(['purpose' => 'worker.sentiments', 'limit' => '10']);
        self::assertSame(1, $filtered['total']);
        self::assertSame($workerId, $filtered['items'][0]['log_id']);
        self::assertSame(7, $filtered['items'][0]['connector_id']);
        self::assertSame('Worker result.', $filtered['items'][0]['response_preview']);
        self::assertArrayNotHasKey('request', $filtered['items'][0]);
        self::assertArrayNotHasKey('request_body', $filtered['items'][0]);

        self::assertSame(1, LlmRequestLogBrowser::page(['unlabelled' => '1'])['total']);
        self::assertSame(3, LlmRequestLogBrowser::page()['total']);
        self::assertCount(1, LlmRequestLogBrowser::page(['limit' => 1])['items']);
    }

    /** Rejects unsupported filters and page sizes instead of silently broadening the global read. */
    public function testRejectsInvalidGlobalRequestLogFilters(): void
    {
        foreach ([
            ['limit' => '201'],
            ['purpose' => ''],
            ['purpose' => 'worker.sentiments', 'unlabelled' => '1'],
            ['status' => 'failed'],
        ] as $query) {
            try {
                LlmRequestLogBrowser::page($query);
                self::fail('Invalid request-log filters must be rejected.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    /** Adds a completed request that has no dialogue correlation. */
    private function addRequest(?string $purpose, string $reply): string
    {
        $entry = LlmRequestLog::start('test-driver', 'test-model', 7, [], ['messages' => []], null, $purpose, null, null);
        $id = (int) $entry->getId();
        LlmRequestLog::finish($id, 'completed', 12, 200, $reply, ['message' => $reply], null, 'stop', null, null, null);

        return (string) $id;
    }
}
