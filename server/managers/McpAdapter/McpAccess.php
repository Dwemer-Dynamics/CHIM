<?php

/**
 * Decides whether a request may reach the MCP endpoint at all, before its body is read.
 *
 * The endpoint is off by default. When it is on it answers any caller that reaches the server, from any
 * machine (LocalAccess is open), and refuses web pages of other sites.
 */
declare(strict_types=1);

namespace Chim\Managers\McpAdapter;

use Chim\Lib\LocalAccess;

final class McpAccess
{
    // One JSON-RPC message is small; a larger body is refused before it is parsed.
    public const MAX_BODY_BYTES = 65536;

    /**
     * Returns why the request is refused, or null when it may go on.
     *
     * A switched-off endpoint answers like a route that does not exist. Then
     * come the caller's address, the page it was sent from, the method and
     * the body type, in that order, so an outsider learns nothing more.
     *
     * @param array<string, mixed> $server The request's $_SERVER values.
     * @return array{status: int, error: string, allow?: string}|null
     */
    public static function refusal(array $server, bool $enabled): ?array
    {
        if (!$enabled) {
            return ['status' => 404, 'error' => 'Route not found'];
        }
        if (!LocalAccess::allows($server)) {
            return ['status' => 403, 'error' => 'forbidden'];
        }
        if (!self::originAllowed($server)) {
            return ['status' => 403, 'error' => 'invalid_origin'];
        }
        if (($server['REQUEST_METHOD'] ?? null) !== 'POST') {
            // No event stream and no sessions are offered, so GET and DELETE have nothing to do.
            return ['status' => 405, 'error' => 'Method not allowed. Use POST.', 'allow' => 'POST'];
        }
        $contentType = strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType !== 'application/json') {
            return ['status' => 415, 'error' => 'The request body must be application/json.'];
        }

        return null;
    }

    /**
     * Returns whether the request was not sent by a web page of another site.
     *
     * An agent that is not a browser sends no Origin. A browser always names
     * the page's origin on a POST, and only the address the request arrived
     * on is accepted, the same comparison SameOriginRequest makes.
     *
     * @param array<string, mixed> $server
     */
    private static function originAllowed(array $server): bool
    {
        $fetchSite = $server['HTTP_SEC_FETCH_SITE'] ?? null;
        if ($fetchSite !== null && !in_array($fetchSite, ['same-origin', 'none'], true)) {
            return false;
        }
        if (!array_key_exists('HTTP_ORIGIN', $server)) {
            return true;
        }
        $origin = $server['HTTP_ORIGIN'];
        $host = $server['HTTP_HOST'] ?? null;
        if (!is_string($origin) || !is_string($host) || $host === '') {
            return false;
        }
        $https = strtolower((string) ($server['HTTPS'] ?? ''));
        $scheme = $https !== '' && $https !== 'off' ? 'https' : 'http';

        return strtolower($origin) === $scheme . '://' . strtolower($host);
    }
}
