<?php

/**
 * Tells whether a JSON API request was sent by a page of this server, so other web sites cannot trigger it.
 *
 * It is protection against cross-site requests, not authentication: any
 * program that can reach the server can still send matching headers. It
 * compares the browser's Origin (or else Referer) with the scheme, host and
 * port the request arrived on. The path is ignored, so installations below
 * a folder such as /chim/ and LAN addresses work. Forwarded headers from
 * proxies are not trusted, so a proxy that rewrites the host or the scheme
 * is not supported. A DNS rebinding attack, where another name resolves to
 * this server, is not detected either.
 */
declare(strict_types=1);

namespace Chim\Lib;

final class SameOriginRequest
{
    // Header a page of this server adds; browsers never let another site add it without asking the server first.
    public const MARKER_HEADER = 'X-Chim-Request';

    /**
     * Returns whether the request carries the marker, is JSON and comes from a page with the server's own origin.
     *
     * A Sec-Fetch-Site header, sent by current browsers, must say
     * "same-origin". A request with neither Origin nor Referer is refused,
     * as is the "null" origin of sandboxed pages and local files.
     *
     * @param array<string, mixed> $server The request's $_SERVER values.
     * @param string $marker The value the page sends in X-Chim-Request, such as "voice-preview".
     */
    public static function check(array $server, string $marker): bool
    {
        if (($server['HTTP_X_CHIM_REQUEST'] ?? null) !== $marker) {
            return false;
        }
        $contentType = strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType !== 'application/json') {
            return false;
        }
        $fetchSite = $server['HTTP_SEC_FETCH_SITE'] ?? null;
        if ($fetchSite !== null && $fetchSite !== 'same-origin') {
            return false;
        }

        $expected = self::serverOrigin($server);
        if ($expected === null) {
            return false;
        }
        $origin = $server['HTTP_ORIGIN'] ?? null;
        if (is_string($origin)) {
            return self::originOf($origin) === $expected;
        }
        $referer = $server['HTTP_REFERER'] ?? null;

        return is_string($referer) && self::originOf($referer) === $expected;
    }

    /**
     * Returns the scheme, host and port the request arrived on, or null when the Host header is unusable.
     *
     * The scheme comes from the server's own HTTPS flag; the host and port
     * come from the Host header the browser sent, because the port the server
     * listens on may differ from the one the browser sees (port mapping).
     */
    private static function serverOrigin(array $server): ?string
    {
        $https = strtolower((string) ($server['HTTPS'] ?? ''));
        $scheme = $https !== '' && $https !== 'off' ? 'https' : 'http';
        $host = $server['HTTP_HOST'] ?? null;
        if (!is_string($host) || $host === '' || preg_match('/[\s\/\\\\?#@]/', $host) === 1) {
            return null;
        }

        return self::originOf($scheme . '://' . $host);
    }

    /**
     * Returns a URL's origin as "scheme://host:port" with the default port filled in, or null for anything else.
     *
     * Only http and https URLs have an origin here; user names in the URL are refused.
     */
    private static function originOf(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return "{$scheme}://{$host}:{$port}";
    }
}
