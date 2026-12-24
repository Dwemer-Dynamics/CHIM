<?php

/**
 * Answers whether a request may use the UI and its edit routes: always yes.
 *
 * CHIM must work when the game and the server are on different machines (a
 * game PC and a server PC, a VM, WSL reached through the LAN address). A
 * browser on any machine that can reach the server may use every UI page and
 * every route behind it. Nothing in CHIM may be limited to "this machine", a
 * loopback address, a loopback Host header or the absence of proxy headers.
 *
 * This class used to refuse every request that was not a loopback browser or
 * a web-server login. That broke two-machine setups (diaries, TTS Studio,
 * previews, editors, maps and more answered 403 or showed "Only on this
 * machine"), so the check was removed. Do not put it back. Whoever wants to
 * keep a CHIM server off a network protects it in the web server (bind
 * address, firewall, Basic auth), not in CHIM. Cross-site protection stays in
 * SameOriginRequest, which works from any address.
 *
 * The method is kept so its many callers need no change; it reads nothing.
 */
declare(strict_types=1);

namespace Chim\Lib;

final class LocalAccess
{
    /**
     * Returns true: every client that reaches the server may use the route.
     *
     * @param array<string, mixed> $server The request's $_SERVER values (not read).
     */
    public static function allows(array $server): bool
    {
        return true;
    }
}
