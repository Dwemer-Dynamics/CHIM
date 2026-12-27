# Agent instructions for CHIM

## CHIM 4 Repository

Use `Dwemer-Dynamics/CHIM` for both the client and server. Check the fetch and push URLs
with `git remote -v` before editing or publishing. Start development from a freshly fetched
`origin/unstable` and target `unstable` for feature PRs. If the remote resolves to a retired
copy, preserve the checkout and switch to the maintained repository.

This repository holds the CHIM client (`client/`) and server (`server/`). Read the root
`README.md` first, then `server/AGENT.md` for server work or `client/AGENTS.md` for client work.
Those files and their indexes apply in addition to this one.

## UI labels

Capitalize each word in server and game menu titles, tabs, settings and actions
(for example, `Oghma Map`). Keep acronyms and product spelling intact. Check the
rendered label without changing keys, user content or explanatory sentences.

## Portraits

Use the [CHIM portrait standard](server/ui/README.md#portrait-standard) in both the server UI
and the game menus. Check new portrait frames with a saved image and a fallback at the
smallest supported layout.

## Multi-machine setups: never limit a feature to this machine

CHIM must work when the game PC and the CHIM server are different machines (a second PC, a VM, WSL
reached by its LAN address). Every UI page and every route behind it must answer a browser on any
machine that can reach the server.

- Do not gate a feature on a loopback peer address, a `localhost`/`127.0.0.1`/`[::1]` Host header,
  the absence of proxy headers, or "a browser on the computer running CHIM". Do not add UI text
  such as "Only on this machine" or "localhost only".
- `Chim\Lib\LocalAccess::allows()` always returns true on purpose. Do not restore an address check
  in it or in a new helper, and do not strip `REMOTE_USER`/`AUTH_TYPE` to make a route "strictly
  local". Such checks were removed on 2026-12-15 because they broke diaries, TTS Studio, previews,
  editors and maps in two-machine setups.
- Cross-site protection stays: keep `SameOriginRequest` and the `X-Chim-Request` markers. They work
  from any address.
- Whoever wants to keep a server off a network protects it in the web server (bind address,
  firewall, login), not in CHIM code.
- The only loopback-only hops allowed are server-internal ones between processes on the server
  itself (PHP to notify-server's internal listener), never one a browser or the game makes.

## Navbar art: no people, real references

The server navbar background never shows people or humanoid figures, and its art is based on real
reference pictures of the game, not made up. See "UI conventions" in `server/ui/README.md`.
