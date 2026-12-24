<?php

/**
 * Tests that SameOriginRequest accepts pages of the server itself, below a folder or on a LAN address, and refuses other sites.
 */
declare(strict_types=1);

namespace Chim\Tests\Lib;

use Chim\Lib\SameOriginRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SameOriginRequestTest extends TestCase
{
    // A browser request from the UI page at http://localhost/chim/ui/.
    private const PAGE_REQUEST = [
        'HTTP_HOST' => 'localhost',
        'HTTP_X_CHIM_REQUEST' => 'voice-preview',
        'CONTENT_TYPE' => 'application/json',
        'HTTP_SEC_FETCH_SITE' => 'same-origin',
        'HTTP_ORIGIN' => 'http://localhost',
        'HTTP_REFERER' => 'http://localhost/chim/ui/#entity/npc',
    ];

    /**
     * Returns request values that replace or remove (null) those of the page request, and whether it is accepted.
     *
     * @return array<string, array{0: array<string, string|null>, 1: bool}>
     */
    public static function requests(): array
    {
        return [
            'page below a folder' => [[], true],
            'LAN address and port' => [['HTTP_HOST' => '192.168.1.20:8080', 'HTTP_ORIGIN' => 'http://192.168.1.20:8080'], true],
            'default port written out' => [['HTTP_ORIGIN' => 'http://localhost:80'], true],
            'https' => [['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost'], true],
            'json with charset, older browser' => [['CONTENT_TYPE' => 'application/json; charset=utf-8', 'HTTP_SEC_FETCH_SITE' => null], true],
            'referer when origin is missing' => [['HTTP_ORIGIN' => null], true],
            'other port' => [['HTTP_ORIGIN' => 'http://localhost:8080'], false],
            'other scheme' => [['HTTP_ORIGIN' => 'https://localhost'], false],
            'other site' => [['HTTP_ORIGIN' => 'http://evil.example'], false],
            'other site referer' => [['HTTP_ORIGIN' => null, 'HTTP_REFERER' => 'http://evil.example/localhost'], false],
            'null origin' => [['HTTP_ORIGIN' => 'null'], false],
            'origin and referer missing' => [['HTTP_ORIGIN' => null, 'HTTP_REFERER' => null], false],
            'cross-site fetch' => [['HTTP_SEC_FETCH_SITE' => 'cross-site'], false],
            'same-site fetch' => [['HTTP_SEC_FETCH_SITE' => 'same-site'], false],
            'marker missing' => [['HTTP_X_CHIM_REQUEST' => null], false],
            'other marker' => [['HTTP_X_CHIM_REQUEST' => 'other'], false],
            'form post' => [['CONTENT_TYPE' => 'text/plain'], false],
            'host missing' => [['HTTP_HOST' => null], false],
            'forwarded host is ignored' => [['HTTP_X_FORWARDED_HOST' => 'evil.example', 'HTTP_ORIGIN' => 'http://evil.example'], false],
            'user name in origin' => [['HTTP_ORIGIN' => 'http://evil@localhost'], false],
        ];
    }

    /**
     * Only a JSON request with the marker, from a page with the server's own scheme, host and port, is accepted.
     *
     * @param array<string, string|null> $changes
     */
    #[DataProvider('requests')]
    public function testOnlyPagesOfTheServerAreAccepted(array $changes, bool $accepted): void
    {
        $server = array_filter(array_replace(self::PAGE_REQUEST, $changes), static fn (?string $value): bool => $value !== null);

        $this->assertSame($accepted, SameOriginRequest::check($server, 'voice-preview'));
    }
}
