<?php

/**
 * Tests the diagnostic journal: allowlist, canaries, rotation, rate limit, and shared file mode.
 */
declare(strict_types=1);

namespace Chim\Tests\Lib;

use Chim\Lib\DiagnosticEvents;
use PHPUnit\Framework\TestCase;

final class DiagnosticEventsTest extends TestCase
{
    private string $directory;

    /**
     * Gives the journal a private directory and keeps repeats visible to the rotation test.
     */
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/chim-diagnostic-events-' . bin2hex(random_bytes(4));
        mkdir($this->directory, 0770);
        DiagnosticEvents::useFixture($this->directory, null, null);
    }

    /**
     * Removes the fixture and restores the fixed installation path.
     */
    protected function tearDown(): void
    {
        DiagnosticEvents::useFixture(null);
        if (is_dir($this->directory)) {
            chmod($this->directory, 0770);
        }
        $this->removeDirectory($this->directory);
    }

    /**
     * A failure keeps only allowlisted ids and the fixed sentence, and a repeat stays quiet until recovery.
     */
    public function testFailureIsAllowlistedRateLimitedAndRecovered(): void
    {
        $requestId = '550e8400-e29b-41d4-a716-446655440000';
        $sessionId = '11111111-1111-4111-8111-111111111111';
        DiagnosticEvents::failure(DiagnosticEvents::DIALOGUE_UNAVAILABLE, [
            'request_id' => $requestId,
            'session_id' => $sessionId,
            'chain_id' => '99bbdd97-172f-4d3e-96b0-62ab32b88372',
            'message_id' => 12,
            'prompt' => 'CANARY-PROMPT',
            'api_key' => 'CANARY-KEY',
            'path' => '/tmp/CANARY-PATH',
            'message' => 'CANARY-FREE-TEXT',
        ]);
        DiagnosticEvents::failure(DiagnosticEvents::DIALOGUE_UNAVAILABLE, ['request_id' => $requestId]);

        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertSame(DiagnosticEvents::MESSAGES[DiagnosticEvents::DIALOGUE_UNAVAILABLE], $lines[0]['message']);
        $this->assertSame($requestId, $lines[0]['request_id']);
        $this->assertSame($sessionId, $lines[0]['session_id']);
        $this->assertSame('99bbdd97-172f-4d3e-96b0-62ab32b88372', $lines[0]['chain_id']);
        $this->assertSame(12, $lines[0]['message_id']);
        $this->assertSame(['timestamp', 'event', 'severity', 'component', 'reason', 'message', 'request_id', 'chain_id', 'session_id', 'message_id'], array_keys($lines[0]));
        $journal = (string) file_get_contents($this->directory . '/events.jsonl');
        $this->assertStringNotContainsString('CANARY-', $journal);
        $this->assertStringNotContainsString('prompt', $journal);
        $this->assertStringNotContainsString('api_key', $journal);

        DiagnosticEvents::recover(DiagnosticEvents::DIALOGUE_RECOVERED, ['request_id' => $requestId]);
        DiagnosticEvents::failure(DiagnosticEvents::DIALOGUE_UNAVAILABLE, ['request_id' => $requestId]);
        $this->assertCount(3, $this->lines());
        $this->assertSame(1, $this->lines()[1]['suppressed_count']);
        $this->assertSame(
            DiagnosticEvents::MESSAGES[DiagnosticEvents::DIALOGUE_RECOVERED],
            $this->lines()[1]['message']
        );
    }

    /**
     * Connector failures are suppressed and recovered per connector; a recovery naming no connector closes them all.
     */
    public function testConnectorFailuresAreKeyedPerConnector(): void
    {
        DiagnosticEvents::failure(DiagnosticEvents::LLM_PROVIDER, ['connector_id' => 4]);
        DiagnosticEvents::failure(DiagnosticEvents::LLM_PROVIDER, ['connector_id' => 7]);
        DiagnosticEvents::failure(DiagnosticEvents::LLM_PROVIDER, ['connector_id' => 4]);
        DiagnosticEvents::recover(DiagnosticEvents::LLM_RECOVERED, ['connector_id' => 7]);
        DiagnosticEvents::recover(DiagnosticEvents::LLM_RECOVERED, ['connector_id' => 7]);
        DiagnosticEvents::failure(DiagnosticEvents::TTS_PROVIDER, ['connector_id' => 2]);
        DiagnosticEvents::failure(DiagnosticEvents::TTS_PROVIDER, ['connector_id' => 3]);
        DiagnosticEvents::recover(DiagnosticEvents::TTS_RECOVERED);
        DiagnosticEvents::failure(DiagnosticEvents::DIALOGUE_UNAVAILABLE, ['connector_id' => 9]);

        $events = array_map(static fn (array $line): string => $line['event'] . ':' . ($line['connector_id'] ?? '-'), $this->lines());
        $this->assertSame([
            'llm.provider:4', 'llm.provider:7', 'llm.recovered:7',
            'tts.provider:2', 'tts.provider:3', 'tts.recovered:-',
            'dialogue.unavailable:-',
        ], $events);
    }

    /**
     * Failover is a warning outcome; an RPC timeout is a warning failure closed by the notify recovery.
     */
    public function testFailoverAndNotifyEvents(): void
    {
        DiagnosticEvents::record(DiagnosticEvents::LLM_FAILOVER, ['request_id' => '550e8400-e29b-41d4-a716-446655440000']);
        DiagnosticEvents::failure(DiagnosticEvents::NOTIFY_RPC_TIMEOUT);
        DiagnosticEvents::failure(DiagnosticEvents::NOTIFY_RPC_TIMEOUT);
        DiagnosticEvents::recover(DiagnosticEvents::NOTIFY_RECOVERED);
        $lines = $this->lines();
        $this->assertSame(['llm.failover', 'notify.rpc_timeout', 'notify.recovered'], array_column($lines, 'event'));
        $this->assertSame(['warn', 'warn', 'info'], array_column($lines, 'severity'));
    }

    /**
     * Unknown codes and a missing directory do nothing.
     */
    public function testUnknownCodeAndMissingDirectoryAreSkipped(): void
    {
        DiagnosticEvents::failure('dialogue.free_text', ['request_id' => 'not-an-id']);
        DiagnosticEvents::recover('dialogue.free_text');
        $this->assertFileDoesNotExist($this->directory . '/events.jsonl');

        DiagnosticEvents::useFixture($this->directory . '/missing');
        DiagnosticEvents::failure(DiagnosticEvents::DB_UNAVAILABLE);
        $this->assertFileDoesNotExist($this->directory . '/events.jsonl');
    }

    /**
     * The current file rotates through exactly three generations and the lock inode stays.
     */
    public function testRotationKeepsThreeGenerationsAndTheSameLock(): void
    {
        DiagnosticEvents::useFixture($this->directory, 384, 0);
        DiagnosticEvents::failure(DiagnosticEvents::DB_UNAVAILABLE);
        $lock = $this->directory . '/events.lock';
        $this->assertFileExists($lock);
        $inode = fileinode($lock);

        for ($count = 0; $count < 40; $count++) {
            DiagnosticEvents::failure(DiagnosticEvents::NOTIFY_UNAVAILABLE);
        }

        $this->assertFileExists($this->directory . '/events.jsonl');
        $this->assertFileExists($this->directory . '/events.jsonl.1');
        $this->assertFileExists($this->directory . '/events.jsonl.2');
        $this->assertFileExists($this->directory . '/events.jsonl.3');
        $this->assertFileDoesNotExist($this->directory . '/events.jsonl.4');
        $this->assertLessThanOrEqual(384, filesize($this->directory . '/events.jsonl'));
        if (is_int($inode) && $inode > 0) {
            $this->assertSame($inode, fileinode($lock));
        }
        $this->assertSame(8388608, DiagnosticEvents::MAX_BYTES);
        $this->assertSame(3, DiagnosticEvents::GENERATIONS);
    }

    /**
     * A directory this account cannot write is left untouched and raises no error.
     */
    public function testUnwritableDirectoryIsSkipped(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('Directory modes are checked on Linux.');
        }
        chmod($this->directory, 0555);
        clearstatcache();
        if (is_writable($this->directory)) {
            chmod($this->directory, 0770);
            $this->markTestSkipped('This user can write a directory without write permission.');
        }

        DiagnosticEvents::failure(DiagnosticEvents::NOTIFY_UNAVAILABLE, ['path' => 'CANARY-PATH']);

        $this->assertFileDoesNotExist($this->directory . '/events.jsonl');
        $this->assertFileDoesNotExist($this->directory . '/events.lock');
        chmod($this->directory, 0770);
    }

    /**
     * New journal files are group-writable and not world-readable.
     */
    public function testNewFilesAreGroupWritable(): void
    {
        DiagnosticEvents::failure(DiagnosticEvents::SAVE_UNAVAILABLE);
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('Group mode is checked on Linux.');
        }
        foreach (['events.jsonl', 'events.lock', 'state.json', 'incident'] as $name) {
            $this->assertSame(0660, fileperms($this->directory . '/' . $name) & 0777, $name);
        }
    }

    /**
     * Deletes a fixture directory created by this test.
     */
    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $files = scandir($directory);
        if ($files === false) {
            return;
        }
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $path = $directory . '/' . $file;
            if (is_file($path)) {
                chmod($path, 0660);
                unlink($path);
            }
        }
        rmdir($directory);
    }

    /**
     * Reads the current journal as decoded objects.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(): array
    {
        $text = (string) file_get_contents($this->directory . '/events.jsonl');
        $decoded = [];
        foreach (preg_split("/\n/", trim($text)) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            $this->assertIsArray($row);
            $decoded[] = $row;
        }

        return $decoded;
    }
}
