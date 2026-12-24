<?php

/**
 * Tests that LocalAccess lets every client through, so CHIM works when the browser or the game is on another machine.
 */
declare(strict_types=1);

namespace Chim\Tests\Lib;

use Chim\Lib\LocalAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalAccessTest extends TestCase
{
    /**
     * Loopback, LAN, proxied and logged-in requests all pass: no feature is kept for "this machine".
     *
     * @param array<string, mixed> $server
     */
    #[DataProvider('requests')]
    public function testEveryRequestPasses(array $server): void
    {
        $this->assertTrue(LocalAccess::allows($server));
    }

    /**
     * Requests from the same machine and from other machines.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function requests(): array
    {
        return [
            'loopback' => [['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8081']],
            'LAN browser' => [['REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => '192.168.1.10:8081']],
            'LAN name' => [['REMOTE_ADDR' => '10.0.0.2', 'HTTP_HOST' => 'chim.lan']],
            'behind a proxy' => [['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'chim.lan', 'HTTP_X_FORWARDED_FOR' => '192.168.1.20']],
            'logged in' => [['REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => 'chim.lan', 'REMOTE_USER' => 'a', 'AUTH_TYPE' => 'Basic']],
            'nothing known' => [[]],
        ];
    }
}
