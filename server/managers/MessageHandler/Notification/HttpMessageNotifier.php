<?php

/**
 * Sends message notifications to notify-server's internal HTTP endpoint.
 *
 * The address comes from configuration. Requests have a
 * short time limit, so a stopped notify-server delays completion by at most
 * that long; the message stays stored and is announced again later.
 */
declare(strict_types=1);

namespace Chim\Managers\MessageHandler\Notification;

use Chim\Managers\MessageHandler\Message\MessageException;
use Chim\Managers\MessageHandler\Message\MessageNotification;

final class HttpMessageNotifier implements MessageNotifierInterface
{
    private const NOTIFY_PATH = '/notify';
    private const MAX_RESPONSE_BYTES = 65536;

    /**
     * Checks the endpoint URL and the time limit.
     *
     * @throws MessageException When the URL or time limit is unusable.
     */
    public function __construct(
        private readonly string $url,
        private readonly float $timeoutSeconds = 2.0,
    ) {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            throw new MessageException('The notify-server URL must be an http or https URL with a host.');
        }
        if ($timeoutSeconds <= 0) {
            throw new MessageException('The notification time limit must be positive.');
        }
    }

    /**
     * Creates the notifier from the application setting "internal_api".
     *
     * @param array<string, mixed> $config
     * @throws MessageException When the setting is missing.
     */
    public static function fromConfig(array $config): self
    {
        $baseUrl = $config['internal_api'] ?? null;
        if (!is_string($baseUrl) || $baseUrl === '') {
            throw new MessageException('internal_api is not set in config/config.inc.php.');
        }

        return new self(rtrim($baseUrl, '/') . self::NOTIFY_PATH);
    }

    /**
     * Posts the notification and returns the number of WebSocket clients notify-server passed it to.
     *
     * @throws MessageException When notify-server cannot be reached, rejects the request, or answers unexpectedly.
     */
    public function notify(MessageNotification $notification): int
    {
        return $this->post($notification->toArray());
    }

    /**
     * Posts a direct notification; notify-server delivers it as {"type":"notification","data":...}.
     *
     * @param array<string, mixed> $data
     * @throws MessageException When notify-server cannot be reached, rejects the request, or answers unexpectedly.
     */
    public function push(array $data): int
    {
        return $this->post(['message' => $data]);
    }

    /**
     * Sends one JSON body to notify-server and returns the number of clients it reached.
     *
     * @param array<string, mixed> $request
     * @throws MessageException When notify-server cannot be reached, rejects the request, or answers unexpectedly.
     */
    private function post(array $request): int
    {
        $body = json_encode($request, JSON_THROW_ON_ERROR);
        $response = '';
        $handle = curl_init($this->url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ceil($this->timeoutSeconds * 1000),
            CURLOPT_TIMEOUT_MS => (int) ceil($this->timeoutSeconds * 1000),
            // Collect the answer ourselves so an unexpectedly large reply is cut off.
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    return 0;
                }
                $response .= $chunk;

                return strlen($chunk);
            },
        ]);
        $succeeded = curl_exec($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if ($succeeded === false) {
            throw new MessageException("notify-server could not be reached: {$error}");
        }
        if ($status !== 200) {
            throw new MessageException("notify-server answered HTTP {$status}.");
        }

        $answer = json_decode($response, true);
        if (!is_array($answer) || ($answer['ok'] ?? false) !== true || !is_int($answer['sent'] ?? null)) {
            throw new MessageException('notify-server gave an unexpected answer.');
        }

        return $answer['sent'];
    }
}
