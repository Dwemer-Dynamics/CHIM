<?php

/**
 * Talks to DwemerDistro Core's web client API (ddistro_api, kind "web"): the typed operations for the assistant's service
 * changes, and the unified DwemerDistro assistant (tools manifest, conversations and requests).
 *
 * Core provisions chim's bearer token in TOKEN_FILE (root:www-data 0640), or in LEGACY_TOKEN_FILE on a Core that
 * still names the product chim4. The token is read per call,
 * sent only in the Authorization header to the loopback API inside WSL, and never logged, stored or
 * returned. chim never sends a command, path or script: only {target, verb, branch?} to preview and
 * {receipt, plan_sha256} to apply, exactly as Core's preview showed them. When the token or endpoint is
 * missing, available() is false and the assistant stays read-only for distro changes.
 */
declare(strict_types=1);

namespace Chim\Managers\AssistantManager;

use RuntimeException;

final class CoreOperations
{
    public const BASE_URL = 'http://127.0.0.1:18423/v1';
    public const TOKEN_FILE = '/etc/dwemerdistro/assistant-clients/chim.token';
    // Read only while TOKEN_FILE is absent, until every install runs a Core that provisions chim.token.
    public const LEGACY_TOKEN_FILE = '/etc/dwemerdistro/assistant-clients/chim4.token';
    private const CACHE_SECONDS = 60;
    // Shared across requests so status polls do not call Core each time; holds no token, only the capability answer.
    private const CACHE_FILE = __DIR__ . '/../../cache/assistant-core-capabilities.json';

    /** @var array{at: float, value: array<string, mixed>|null}|null */
    private static ?array $capabilities = null;

    /** @var (\Closure(string, string, ?array<string, mixed>, float): array{status: int, body: string})|null Replaces HTTP in tests. */
    private static ?\Closure $transport = null;

    /**
     * Replaces the HTTP transport (tests only); null restores the real one.
     *
     * @param (\Closure(string, string, ?array<string, mixed>, float): array{status: int, body: string})|null $transport
     */
    public static function useTransport(?\Closure $transport): void
    {
        self::$transport = $transport;
        self::$capabilities = null;
    }

    /**
     * Returns whether Core offers chim typed operations (token present and capability reported).
     */
    public static function available(): bool
    {
        $capabilities = self::capabilities();

        return is_array($capabilities) && ($capabilities['kind'] ?? null) === 'web'
            && in_array('operations', is_array($capabilities['permissions'] ?? null) ? $capabilities['permissions'] : [], true);
    }

    /**
     * Returns a short reason when unavailable, for the status chip; null when available.
     */
    public static function unavailableReason(): ?string
    {
        if (self::$transport === null && !self::tokenReadable()) {
            return 'token_missing';
        }

        return self::available() ? null : 'endpoint_unavailable';
    }

    /**
     * Returns Core's capabilities for this client, cached for a minute; null when unreachable.
     *
     * @return array<string, mixed>|null
     */
    public static function capabilities(): ?array
    {
        if (self::$capabilities !== null && microtime(true) - self::$capabilities['at'] < self::CACHE_SECONDS) {
            return self::$capabilities['value'];
        }
        if (self::$transport === null && is_file(self::CACHE_FILE) && !is_link(self::CACHE_FILE)
            && time() - (int) @filemtime(self::CACHE_FILE) < self::CACHE_SECONDS) {
            $cached = json_decode((string) @file_get_contents(self::CACHE_FILE, false, null, 0, 65536), true);
            if (is_array($cached) && array_key_exists('value', $cached)) {
                self::$capabilities = ['at' => microtime(true), 'value' => is_array($cached['value']) ? $cached['value'] : null];

                return self::$capabilities['value'];
            }
        }
        $value = null;
        try {
            $answer = self::call('GET', '/capabilities', null, 3.0);
            $value = $answer['status'] === 200 ? json_decode($answer['body'], true) : null;
        } catch (RuntimeException) {
            $value = null;
        }
        self::$capabilities = ['at' => microtime(true), 'value' => is_array($value) ? $value : null];
        if (self::$transport === null) {
            $temporary = self::CACHE_FILE . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($temporary, json_encode(['value' => self::$capabilities['value']])) !== false) {
                @rename($temporary, self::CACHE_FILE);
            } else {
                @unlink($temporary);
            }
        }

        return self::$capabilities['value'];
    }

    /**
     * Lists the operation targets Core supports.
     *
     * @return array{targets: list<array<string, mixed>>, unsupported: list<mixed>}
     */
    public static function targets(): array
    {
        $decoded = self::json(self::call('GET', '/operations/targets', null, 20.0));

        return [
            'targets' => is_array($decoded['targets'] ?? null) ? array_values($decoded['targets']) : [],
            'unsupported' => is_array($decoded['unsupported'] ?? null) ? array_values($decoded['unsupported']) : [],
        ];
    }

    /**
     * Asks Core for a preview of one typed operation; nothing changes.
     *
     * @return array{receipt: string, plan_sha256: string, summary: list<string>, expires_at: string, impact: string}
     */
    public static function preview(string $target, string $verb, ?string $branch = null): array
    {
        $body = ['target' => $target, 'verb' => $verb] + ($branch === null ? [] : ['branch' => $branch]);
        $decoded = self::json(self::call('POST', '/operations/preview', $body, 120.0));
        if (!is_string($decoded['receipt'] ?? null) || !is_string($decoded['plan_sha256'] ?? null)) {
            throw new RuntimeException('core_preview_invalid');
        }

        return [
            'receipt' => $decoded['receipt'],
            'plan_sha256' => $decoded['plan_sha256'],
            'summary' => array_values(array_filter(is_array($decoded['summary'] ?? null) ? $decoded['summary'] : [], 'is_string')),
            'expires_at' => is_string($decoded['expires_at'] ?? null) ? $decoded['expires_at'] : '',
            'impact' => is_string($decoded['impact'] ?? null) ? $decoded['impact'] : '',
        ];
    }

    /**
     * Runs a previewed operation once and returns Core's verified outcome.
     *
     * @return array{state: string, verified: bool, summary: list<string>}
     */
    public static function apply(string $receipt, string $planSha256): array
    {
        $decoded = self::json(self::call('POST', '/operations/apply', ['receipt' => $receipt, 'plan_sha256' => $planSha256], 660.0));
        $state = is_string($decoded['state'] ?? null) ? $decoded['state'] : 'unknown';

        return [
            'state' => preg_match('/^[a-z_]{1,20}$/', $state) === 1 ? $state : 'unknown',
            'verified' => ($decoded['verified'] ?? false) === true,
            'summary' => array_values(array_filter(is_array($decoded['summary'] ?? null) ? $decoded['summary'] : [], 'is_string')),
        ];
    }

    /**
     * Registers CHIM's assistant tools and instructions with Core; returns the manifest revision. Core raises the
     * revision only when they change, so this is cheap to repeat.
     *
     * @param array{tools: list<array<string, mixed>>, instructions: string} $manifest
     */
    public static function registerTools(array $manifest): int
    {
        $decoded = self::json(self::call('POST', '/client/tools', $manifest, 20.0));

        return is_int($decoded['revision'] ?? null) ? $decoded['revision'] : throw new RuntimeException('core_tools_invalid');
    }

    /**
     * Opens a new Core conversation for this client and returns its id.
     */
    public static function createConversation(): string
    {
        $decoded = self::json(self::call('POST', '/conversations', [], 30.0));

        return is_string($decoded['id'] ?? null) ? $decoded['id'] : throw new RuntimeException('core_conversation_invalid');
    }

    /**
     * Submits one message to a Core conversation; an exact retry with the same key returns the same request.
     *
     * @return array{id: string, state: string}
     */
    public static function startRequest(string $conversationId, string $message, string $context, string $idempotencyKey): array
    {
        $body = ['message' => $message, 'context' => $context, 'idempotency_key' => $idempotencyKey];
        $decoded = self::json(self::call('POST', '/conversations/' . rawurlencode($conversationId) . '/requests', $body, 30.0));
        if (!is_string($decoded['id'] ?? null) || !is_string($decoded['state'] ?? null)) {
            throw new RuntimeException('core_request_invalid');
        }

        return ['id' => $decoded['id'], 'state' => $decoded['state']];
    }

    /**
     * Reads one Core request: its state and its answer so far.
     *
     * @return array{state: string, answer: string}
     */
    public static function request(string $requestId): array
    {
        $decoded = self::json(self::call('GET', '/requests/' . rawurlencode($requestId), null, 10.0));

        return [
            'state' => is_string($decoded['state'] ?? null) ? $decoded['state'] : 'outcome_unknown',
            'answer' => is_string($decoded['answer'] ?? null) ? $decoded['answer'] : '',
        ];
    }

    /**
     * Asks Core to cancel a request, best-effort.
     */
    public static function cancelRequest(string $requestId): void
    {
        self::call('POST', '/requests/' . rawurlencode($requestId) . '/cancel', [], 10.0);
    }

    /**
     * Returns whether a bearer token presented to CHIM is this client's own Core token (Core's tool callbacks).
     */
    public static function matchesToken(string $candidate): bool
    {
        try {
            return $candidate !== '' && hash_equals(self::token(), $candidate);
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Decodes a JSON answer or throws a short error code from Core's error envelope.
     *
     * @param array{status: int, body: string} $answer
     * @return array<string, mixed>
     */
    private static function json(array $answer): array
    {
        $decoded = json_decode($answer['body'], true);
        if ($answer['status'] >= 200 && $answer['status'] < 300 && is_array($decoded) && !isset($decoded['error'])) {
            return $decoded;
        }
        $error = $decoded['error'] ?? null;
        $code = is_array($error) ? ($error['code'] ?? 'failed') : (is_string($error) ? $error : 'failed');

        throw new RuntimeException('core_' . preg_replace('/[^a-z0-9_]/', '', strtolower((string) $code)));
    }

    /**
     * Sends one request to the loopback API with the private token.
     *
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: string}
     */
    private static function call(string $method, string $path, ?array $body, float $timeout): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($method, $path, $body, $timeout);
        }
        $token = self::token();
        $handle = curl_init(self::BASE_URL . $path);
        if ($handle === false) {
            throw new RuntimeException('core_unreachable');
        }
        $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => (int) ceil($timeout),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_CUSTOMREQUEST => $method,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            // Core takes only a JSON object; an empty body is {} rather than [].
            $options[CURLOPT_POSTFIELDS] = json_encode($body === [] ? new \stdClass() : $body, JSON_THROW_ON_ERROR);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($handle, $options);
        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if (!is_string($response)) {
            throw new RuntimeException('core_unreachable');
        }

        return ['status' => $status, 'body' => substr($response, 0, 1048576)];
    }

    /**
     * Returns whether a token file can be read by this process.
     */
    private static function tokenReadable(): bool
    {
        return self::tokenFile() !== null;
    }

    /**
     * Returns the token file this process can read: TOKEN_FILE, else LEGACY_TOKEN_FILE; null when neither.
     */
    private static function tokenFile(): ?string
    {
        foreach ([self::TOKEN_FILE, self::LEGACY_TOKEN_FILE] as $file) {
            if (is_file($file) && !is_link($file) && is_readable($file)) {
                return $file;
            }
        }

        return null;
    }

    /**
     * Reads the token; it never leaves this class except in the Authorization header.
     */
    private static function token(): string
    {
        $file = self::tokenFile();
        if ($file === null) {
            throw new RuntimeException('core_token_missing');
        }
        $token = trim((string) @file_get_contents($file, false, null, 0, 512));
        if (preg_match('/^[A-Za-z0-9_\-.]{16,256}$/', $token) !== 1) {
            throw new RuntimeException('core_token_invalid');
        }

        return $token;
    }
}
