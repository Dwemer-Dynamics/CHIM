<?php

/**
 * Tests HttpMessageNotifier over real HTTP against a local stand-in for notify-server,
 * and the notification checks that notify-server relies on.
 */
declare(strict_types=1);

namespace Chim\Tests\MessageHandler;

use Chim\Managers\MessageHandler\Message\MessageException;
use Chim\Managers\MessageHandler\Message\MessageNotification;
use Chim\Managers\MessageHandler\Notification\HttpMessageNotifier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class HttpMessageNotifierTest extends TestCase
{
    private const REQUEST_ID = '0f8fad5b-d9cb-469f-a165-70867728950e';

    /** @var resource|null */
    private static $serverProcess = null;
    private static string $baseUrl;

    /**
     * Starts PHP's built-in web server with the notify-server stand-in on a free local port.
     */
    public static function setUpBeforeClass(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        self::$baseUrl = "http://{$address}";

        self::$serverProcess = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/fixtures/notify-server-stub.php'],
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
     * Stops the web server.
     */
    public static function tearDownAfterClass(): void
    {
        if (self::$serverProcess !== null) {
            proc_terminate(self::$serverProcess);
            proc_close(self::$serverProcess);
            self::$serverProcess = null;
        }
    }

    /**
     * A valid notification returns the number of clients reached.
     */
    public function testNotificationIsDelivered(): void
    {
        $notifier = new HttpMessageNotifier(self::$baseUrl . '/notify');

        $this->assertSame(1, $notifier->notify($this->createNotification()));
    }

    /**
     * The address is read from the application settings.
     */
    public function testSettingsAreReadFromConfig(): void
    {
        $notifier = HttpMessageNotifier::fromConfig(['internal_api' => self::$baseUrl . '/']);

        $this->assertSame(1, $notifier->notify($this->createNotification()));
    }

    /**
     * A rejected request is reported with its HTTP status.
     */
    public function testRejectedRequestIsReported(): void
    {
        $notifier = new HttpMessageNotifier(self::$baseUrl . '/notify-missing', 2.0);

        $this->expectException(MessageException::class);
        $this->expectExceptionMessageIsOrContains('notify-server answered HTTP 404.');

        $notifier->notify($this->createNotification());
    }

    /**
     * Lists failure situations with part of the expected explanation.
     *
     * @return array<string, array{string, float, string}>
     */
    public static function failures(): array
    {
        return [
            'unexpected answer' => ['/notify-broken', 2.0, 'unexpected answer'],
            'too slow' => ['/notify-slow', 0.5, 'could not be reached'],
        ];
    }

    /**
     * Unexpected answers and timeouts become MessageException.
     */
    #[DataProvider('failures')]
    public function testFailuresAreReported(string $path, float $timeout, string $expectedMessage): void
    {
        $notifier = new HttpMessageNotifier(self::$baseUrl . $path, $timeout);

        $this->expectException(MessageException::class);
        $this->expectExceptionMessageIsOrContains($expectedMessage);

        $notifier->notify($this->createNotification());
    }

    /**
     * A stopped notify-server is reported quickly.
     */
    public function testStoppedServerIsReported(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $unusedAddress = stream_socket_get_name($probe, false);
        fclose($probe);
        $notifier = new HttpMessageNotifier("http://{$unusedAddress}/notify", 1.0);

        $this->expectException(MessageException::class);
        $this->expectExceptionMessageIsOrContains('could not be reached');

        $notifier->notify($this->createNotification());
    }

    /**
     * Unusable settings are refused when the notifier is created.
     */
    public function testUnusableSettingsAreRefused(): void
    {
        $attempts = [
            fn () => new HttpMessageNotifier('ftp://127.0.0.1/notify'),
            fn () => new HttpMessageNotifier('not a url'),
            fn () => new HttpMessageNotifier(self::$baseUrl . '/notify', 0.0),
            fn () => HttpMessageNotifier::fromConfig([]),
        ];

        foreach ($attempts as $index => $attempt) {
            try {
                $attempt();
                $this->fail("Attempt {$index} was accepted.");
            } catch (MessageException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Lists notification bodies notify-server must refuse.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidNotifications(): array
    {
        $valid = ['type' => 'message_available', 'message_id' => 5, 'message_type' => 'dialogue', 'request_id' => self::REQUEST_ID];

        return [
            'extra field' => [$valid + ['payload' => ['text' => 'hi']]],
            'wrong type' => [['type' => 'other'] + $valid],
            'text id' => [['message_id' => '5'] + $valid],
            'zero id' => [['message_id' => 0] + $valid],
            'bad message type' => [['message_type' => '<script>'] + $valid],
            'bad request id' => [['request_id' => 'request-abc'] + $valid],
            'missing field' => [array_diff_key($valid, ['request_id' => true])],
        ];
    }

    /**
     * Notifications are checked field by field before notify-server relays them.
     *
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidNotifications')]
    public function testInvalidNotificationsAreRefused(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);

        MessageNotification::fromArray($data);
    }

    /**
     * A valid notification is read back unchanged.
     */
    public function testValidNotificationRoundTrips(): void
    {
        $notification = $this->createNotification();

        $this->assertSame($notification->toArray(), MessageNotification::fromArray($notification->toArray())->toArray());
    }

    /**
     * Creates a notification for message 42.
     */
    private function createNotification(): MessageNotification
    {
        return new MessageNotification(42, 'dialogue', self::REQUEST_ID);
    }
}
