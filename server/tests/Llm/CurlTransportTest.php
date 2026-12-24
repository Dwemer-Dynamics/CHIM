<?php

/**
 * Tests the drivers over real HTTP with cURL, against a local server that imitates a provider.
 */
declare(strict_types=1);

namespace Chim\Tests\Llm;

use Chim\Drivers\Llm\DriverSettings;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Llm\Drivers\OpenRouterJsonDriver;
use Chim\Drivers\Llm\Exception\DriverRequestException;
use Chim\Drivers\Llm\Exception\DriverTimeoutException;
use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Drivers\Llm\Http\CurlTransport;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\Response\DialogueResponseParser;
use Chim\Drivers\Llm\StreamState;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CurlTransportTest extends TestCase
{
    private const API_KEY = 'sk-or-v1-integration-secret';
    private const MESSAGES = [['role' => 'user', 'content' => 'Hello.']];

    /** @var resource|null */
    private static $serverProcess = null;
    private static string $baseUrl;

    /**
     * Starts PHP's built-in web server on a free local port.
     */
    public static function setUpBeforeClass(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        self::$baseUrl = "http://{$address}";

        self::$serverProcess = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=0', '-S', $address, __DIR__ . '/fixtures/stream-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );

        // Wait until the server accepts connections.
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $socket = @stream_socket_client("tcp://{$address}", $errorCode, $errorMessage, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(20000);
        }

        throw new RuntimeException("The test server did not start on {$address}.");
    }

    /**
     * Stops the test server.
     */
    public static function tearDownAfterClass(): void
    {
        if (self::$serverProcess !== null) {
            proc_terminate(self::$serverProcess);
            proc_close(self::$serverProcess);
        }
    }

    /**
     * A reply delivered in many small network pieces is decoded and validated, also after a pause.
     */
    public function testStreamedDialogueOverHttp(): void
    {
        $driver = $this->driver('/stream');
        $stream = $driver->open(LLMRequest::forDialogue(self::MESSAGES, new DialogueResponseParser()));
        // Unrelated work; the reply keeps arriving in the background.
        usleep(50000);

        $message = '';
        $steps = 0;
        while (!$stream->isComplete()) {
            $message .= $driver->process($stream)->getFragment('message');
            $steps++;
        }
        $driver->close($stream);

        $this->assertSame(StreamState::Completed, $stream->getState());
        $this->assertSame('Xana', $stream->getResponse()->getField('character'));
        $this->assertSame($stream->getResponse()->getField('message'), $message);
        $this->assertSame(180, $stream->getResponse()->getUsage()['total_tokens']);
        $this->assertGreaterThan(1, $steps);
    }

    /**
     * A fast request returns the whole reply over HTTP.
     */
    public function testFastRequestOverHttp(): void
    {
        $response = $this->driver('/complete')->fastRequest(LLMRequest::forText(self::MESSAGES));

        $this->assertSame('Plain text.', $response->content);
        $this->assertSame('gen-3', $response->envelope['id']);
    }

    /**
     * The real key sent in the Authorization header never reaches the error message.
     */
    public function testHttpErrorIsRedacted(): void
    {
        $driver = $this->driver('/unauthorized');
        $stream = $driver->open(new LLMRequest(self::MESSAGES));

        try {
            while (!$stream->isComplete()) {
                $driver->process($stream);
            }
            $this->fail('The HTTP error should have been reported.');
        } catch (DriverRequestException $exception) {
            $this->assertSame(401, $exception->getHttpStatus());
            $this->assertStringContainsString('Rejected Bearer [redacted]', $exception->getMessage());
            $this->assertStringNotContainsString(self::API_KEY, $exception->getMessage());
        }
    }

    /**
     * A reply larger than the size limit is cut off before it is buffered.
     */
    public function testResponseSizeLimit(): void
    {
        $driver = $this->driver('/large');
        $stream = $driver->open(new LLMRequest(self::MESSAGES, maxResponseBytes: 20000));

        $this->expectException(DriverRequestException::class);
        $this->expectExceptionMessageIsOrContains('exceeded the size limit of 20000 bytes');
        while (!$stream->isComplete()) {
            $driver->process($stream);
        }
    }

    /**
     * A provider that goes quiet is timed out quickly instead of blocking the caller.
     */
    public function testIdleServerTimesOut(): void
    {
        $driver = $this->driver('/stall');
        $stream = $driver->open(new LLMRequest(self::MESSAGES, readTimeout: 0.3));
        $startedAt = microtime(true);

        try {
            while (!$stream->isComplete()) {
                $driver->process($stream);
            }
            $this->fail('The request should have timed out.');
        } catch (DriverTimeoutException) {
        }

        $this->assertLessThan(1.5, microtime(true) - $startedAt);
        $this->assertSame(StreamState::Failed, $stream->getState());
        $driver->close($stream);
    }

    /**
     * A total time limit reached by cURL is reported as a timeout, not as a general request failure.
     */
    public function testCurlTotalTimeoutIsReportedAsTimeout(): void
    {
        $driver = $this->driver('/stall');
        $stream = $driver->open(new LLMRequest(self::MESSAGES, readTimeout: 30.0, totalTimeout: 0.5));

        try {
            while (!$stream->isComplete()) {
                $driver->process($stream);
            }
            $this->fail('The request should have timed out.');
        } catch (DriverTimeoutException $exception) {
            // The message comes from cURL's own limit, which starts before the driver's.
            $this->assertStringContainsString('failed: The request timed out', $exception->getMessage());
        }

        $this->assertSame(StreamState::Failed, $stream->getState());
        $driver->close($stream);
    }

    /**
     * A decision goes over real HTTP to a loopback decisions endpoint, and a stalled one stops at its limit.
     */
    public function testDecisionModelOverHttp(): void
    {
        $driver = $this->decisionDriver('/api/alpha/decisions');
        $criteria = ['o1' => 'Lydia answers.', 'o2' => 'Faendal answers.'];
        // The built-in server is single-threaded and may still be serving an earlier test's stall.
        $probabilities = $driver->choose('{"player_line":"Faendal?"}', 'Decide who answers.', $criteria, 8.0, 4096);
        $this->assertSame(['o1' => 0.0, 'o2' => 1.0], $probabilities);

        $startedAt = microtime(true);
        try {
            $this->decisionDriver('/api/alpha/decisions?stall=1')->choose('{}', 'Decide who answers.', $criteria, 0.3, 4096);
            $this->fail('The decision should have timed out.');
        } catch (DriverTimeoutException) {
            $this->assertLessThan(2.0, microtime(true) - $startedAt);
        }
    }

    /**
     * A NanoGPT-shaped decisions reply passes the strict checks, and a malformed one is refused, not guessed.
     */
    public function testNanoGptShapedDecisionReplyOverHttp(): void
    {
        $criteria = ['o1' => 'Lydia answers.', 'o2' => 'Faendal answers.'];
        $probabilities = $this->decisionDriver('/api/v1/decisions')->choose('{"player_line":"Lydia?"}', 'Decide who answers.', $criteria, 8.0, 4096);
        $this->assertSame(['o1' => 0.98, 'o2' => 0.02], $probabilities);

        $this->expectException(ResponseParseException::class);
        $this->decisionDriver('/api/v1/decisions?malformed=1')->choose('{"player_line":"Lydia?"}', 'Decide who answers.', $criteria, 8.0, 4096);
    }

    /**
     * Creates a decision model driver that talks to the given route of the test server.
     */
    private function decisionDriver(string $route): DecisionModelDriver
    {
        return new DecisionModelDriver(new DriverSettings(
            driver: 'openrouterjson',
            url: self::$baseUrl . $route,
            model: DecisionModelDriver::MODEL,
            apiKey: self::API_KEY,
        ), new CurlTransport());
    }

    /**
     * Creates an OpenRouter driver that talks to the given route of the test server.
     */
    private function driver(string $route): OpenRouterJsonDriver
    {
        $settings = new DriverSettings(
            driver: 'openrouterjson',
            url: self::$baseUrl . $route,
            model: 'google/gemini-2.5-flash',
            apiKey: self::API_KEY,
            jsonSchema: true,
        );

        return new OpenRouterJsonDriver($settings, new CurlTransport());
    }
}
