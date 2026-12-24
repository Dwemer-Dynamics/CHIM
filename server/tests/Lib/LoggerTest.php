<?php

/** Checks that application logging preserves the PHP sink and leaves legacy files alone. */
declare(strict_types=1);

namespace Chim\Tests\Lib;

use Chim\Lib\Logger;
use PHPUnit\Framework\TestCase;

final class LoggerTest extends TestCase
{
    /** The existing PHP sink still receives the same entry, without a second per-caller write. */
    public function testWritesOnlyToPhpErrorLog(): void
    {
        $sink = tempnam(sys_get_temp_dir(), 'chim-logger-');
        self::assertIsString($sink);
        $legacy = __DIR__ . '/../../log/LoggerTest.php.log';
        $before = is_file($legacy) ? file_get_contents($legacy) : null;
        $previousSink = ini_set('error_log', $sink);
        try {
            Logger::log(Logger::ERROR, 'LoggerTest', 'first line');

            self::assertStringContainsString('[LoggerTest]', (string) file_get_contents($sink));
            self::assertStringContainsString('first line', (string) file_get_contents($sink));
            self::assertSame($before, is_file($legacy) ? file_get_contents($legacy) : null);
        } finally {
            ini_set('error_log', (string) $previousSink);
            unlink($sink);
        }
    }

    /** Levels gate output, WARN is written as such, and names parse case-insensitively. */
    public function testLevelsAndWarn(): void
    {
        self::assertSame(Logger::WARN, Logger::parseLevel(' Warning '));
        self::assertSame(Logger::DEBUG, Logger::parseLevel('debug'));
        self::assertNull(Logger::parseLevel('loud'));
        $lines = $this->capture(function (): void {
            Logger::setLevel(Logger::WARN);
            Logger::log(Logger::INFO, 'LoggerTest', 'hidden info');
            Logger::log(Logger::WARN, 'LoggerTest', 'shown warning');
            Logger::log(Logger::DEBUG, 'LoggerTest', 'hidden debug');
        });
        self::assertStringNotContainsString('hidden', $lines);
        self::assertStringContainsString('[WARN ] [LoggerTest]', $lines);
    }

    /** Every message is redacted and bounded, and a request ID is appended while set. */
    public function testRedactsBoundsAndTagsRequests(): void
    {
        $lines = $this->capture(function (): void {
            Logger::setLevel(Logger::INFO);
            Logger::setRequestId('0b1f2c3d-aaaa-4bbb-8ccc-123456789abc');
            Logger::log(Logger::ERROR, 'LoggerTest', ['api_key' => 'sk-or-v1-0123456789abcdefABCDEF', 'body' => str_repeat('x', 9000)]);
            Logger::setRequestId('bad id with spaces');
            Logger::log(Logger::INFO, 'LoggerTest', 'untagged');
        });
        self::assertStringNotContainsString('0123456789abcdef', $lines);
        self::assertStringContainsString('[redacted]', $lines);
        self::assertMatchesRegularExpression('/ … \[\d+ more bytes\] \[request_id=0b1f2c3d-aaaa-4bbb-8ccc-123456789abc\]/', $lines);
        self::assertLessThan(Logger::MAX_MESSAGE_BYTES + 300, strlen(explode("\n", trim($lines))[0]));
        self::assertMatchesRegularExpression('/\] untagged$/m', $lines);
    }

    /** A survived failure is WARN, a failed game call is DEBUG, and a lost database is recognised through wrapping. */
    public function testSoftFailureLevelsAndConnectionDetection(): void
    {
        $lines = $this->capture(function (): void {
            Logger::setLevel(Logger::DEBUG);
            \Chim\Lib\SoftFailure::log('LoggerTest', 'Reading optional data', new \RuntimeException("boom\nsecond line"));
            \Chim\Lib\SoftFailure::log('LoggerTest', 'Asking the game', new \Chim\Managers\GameRpc\GameRpcException('not connected'));
        });
        self::assertStringContainsString('[WARN ] [LoggerTest]', $lines);
        self::assertStringContainsString('Reading optional data failed, continuing (RuntimeException): boom second line', $lines);
        self::assertStringContainsString('[DEBUG] [LoggerTest]', $lines);
        $lost = new \RuntimeException('wrapped', 0, new \PDOException('SQLSTATE[08006] connection failure'));
        $property = new \ReflectionProperty(\PDOException::class, 'code');
        $property->setValue($lost->getPrevious(), '08006');
        self::assertTrue(\Chim\Lib\UncaughtErrors::isConnectionFailure($lost));
        self::assertFalse(\Chim\Lib\UncaughtErrors::isConnectionFailure(new \RuntimeException('other')));
    }

    protected function tearDown(): void
    {
        Logger::setLevel(Logger::INFO);
        Logger::setRequestId(null);
    }

    /** Runs logging with the PHP error log pointed at a temporary file and returns what was written. */
    private function capture(callable $work): string
    {
        $sink = tempnam(sys_get_temp_dir(), 'chim-logger-');
        $previous = ini_set('error_log', (string) $sink);
        try {
            $work();
            return (string) file_get_contents((string) $sink);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink((string) $sink);
        }
    }
}
