<?php

/** Uses the Dashboard's local-owner boundary for masked Global key status and replacement. */
declare(strict_types=1);

namespace Chim\Lib;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class DashboardGlobalKeys
{
    private const ACCESS = '/var/www/html/Dwemer-Dashboard/lib/api_keys_access.php';
    private const SESSION_KEY = 'chim_dashboard_key_csrf';
    private const UUID = '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D';

    /** Issues a token only to browsers accepted by the installed Dashboard. */
    public static function token(array $server): string
    {
        if (!self::allowed($server, false) || !self::startSession(false)) {
            return '';
        }
        try {
            $token = $_SESSION[self::SESSION_KEY] ?? null;
            if (!is_string($token) || strlen($token) !== 64) {
                $token = $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
            }
            return $token;
        } finally {
            session_write_close();
        }
    }

    /** Uses a separate cookie for the CHIM page and releases the session before calling the helper. */
    private static function startSession(bool $readOnly): bool
    {
        session_name('ChimGlobalKeys');
        return session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict',
            'use_strict_mode' => true, 'read_and_close' => $readOnly]);
    }

    /** The same owner check applies to the rendered page and the JSON endpoint. */
    private static function allowed(array $server, bool $api): bool
    {
        if (!is_readable(self::ACCESS)) {
            return false;
        }
        require_once self::ACCESS;
        return \api_keys_local_request($server, $api);
    }

    /** Accepts masked status and key-only replacement, keeping edits under the owner's session. */
    public static function respond(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $reply = static function (int $status, string $outcome, array $data = []) use ($response): ResponseInterface {
            $body = ['ok' => $data !== [], 'outcome' => $outcome] + $data;
            $response->getBody()->write(json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            return $response->withStatus($status)->withHeader('Content-Type', 'application/json')
                ->withHeader('Cache-Control', 'no-store')->withHeader('X-Content-Type-Options', 'nosniff');
        };
        $server = $request->getServerParams();
        if (!self::allowed($server, true)) {
            return $reply(403, 'refused');
        }
        if (strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0])) !== 'application/json') {
            return $reply(400, 'invalid');
        }
        $raw = $request->getBody()->read(8193);
        $input = strlen($raw) <= 8192 ? json_decode($raw, true, 4) : null;
        unset($raw);
        if (!is_array($input) || !is_string($input['csrf'] ?? null) || strlen($input['csrf']) !== 64) {
            return $reply(400, 'invalid');
        }
        if (!self::startSession(true)) {
            return $reply(403, 'session');
        }
        $token = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_string($token) || !hash_equals($token, $input['csrf'])) {
            return $reply(403, 'session');
        }
        $op = $input['op'] ?? null;
        if ($op === 'status' && count($input) === 2) {
            $keys = self::status();
            return $keys === null ? $reply(200, 'unavailable') : $reply(200, 'listed', ['keys' => $keys]);
        }
        if ($op !== 'edit' || count($input) !== 5 || !is_string($input['key_id'] ?? null)
            || !preg_match(self::UUID, $input['key_id']) || !is_int($input['revision'] ?? null) || $input['revision'] < 1
            || !is_string($input['secret'] ?? null) || !preg_match('/^[\x21-\x7E]{1,4096}$/D', $input['secret'])) {
            return $reply(400, 'invalid');
        }
        $keys = self::status();
        if ($keys === null) {
            return $reply(200, 'unavailable');
        }
        foreach ($keys as $key) {
            if ($key['key_id'] !== $input['key_id']) {
                continue;
            }
            if ($key['revision'] !== $input['revision']) {
                return $reply(200, 'conflict');
            }
            try {
                $result = \api_keys_helper('edit', json_encode([
                    'key_id' => $key['key_id'], 'revision' => $key['revision'], 'label' => $key['label'], 'secret' => $input['secret'],
                ], JSON_THROW_ON_ERROR));
            } catch (\Throwable) {
                return $reply(200, 'unknown');
            } finally {
                unset($input);
            }
            if (($result['ok'] ?? false) === true && ($saved = self::view($result['key'] ?? null)) !== null
                && $saved['key_id'] === $key['key_id'] && $saved['provider'] === $key['provider']) {
                return $reply(200, ($result['outcome'] ?? null) === 'unchanged' ? 'unchanged' : 'updated', ['key' => $saved]);
            }
            $outcome = $result['outcome'] ?? null;
            return $reply(200, in_array($outcome, ['conflict', 'missing', 'invalid', 'busy', 'not_configured', 'unavailable'], true)
                ? $outcome : 'unknown');
        }
        return $reply(200, 'missing');
    }

    /** Lists the records admitted by the Dashboard helper without passing through other fields. */
    private static function status(): ?array
    {
        $result = \api_keys_helper('status', '');
        if (($result['ok'] ?? false) !== true || !is_array($result['keys'] ?? null)) {
            return null;
        }
        return array_values(array_filter(array_map(self::view(...), $result['keys'])));
    }

    /** Keeps at most the four-character tail from the expected Dashboard mask format. */
    private static function view(mixed $row): ?array
    {
        if (!is_array($row) || !is_string($row['key_id'] ?? null) || !preg_match(self::UUID, $row['key_id'])
            || !is_string($row['provider'] ?? null) || !preg_match('/^[a-z0-9_]{1,32}$/D', $row['provider'])
            || !is_string($row['label'] ?? null) || !is_int($row['revision'] ?? null) || $row['revision'] < 1) {
            return null;
        }
        $configured = ($row['configured'] ?? false) === true;
        $preview = $configured ? '********' : '';
        if ($configured && is_string($row['preview'] ?? null) && preg_match('/^.{4}\*{8}([^\p{C}]{4})$/usD', $row['preview'], $matches)) {
            $preview .= $matches[1];
        }
        return ['key_id' => $row['key_id'], 'provider' => $row['provider'], 'label' => $row['label'],
            'preview' => $preview, 'revision' => $row['revision'], 'configured' => $configured];
    }
}
