# Coding standards for CHIM

The root [AGENTS.md](../AGENTS.md) applies. These instructions add the repository's coding standards.

## Required build and review checklist

1. Read [coding_standards.txt](coding_standards.txt) before implementation or review. It contains separate PHP and C++ sections; apply the relevant language section and general principles.
2. Inspect the current architecture, interfaces and existing changes before editing. Preserve unrelated work.
3. Follow the supplied standards in new code. Review changed code for purpose comments, method comments, naming, formatting, ownership, error handling and resource/thread safety as applicable.
4. Include a **Coding standards check** in the build/review result: rules checked, remaining violations or justified exceptions, and exact validation performed. Do not claim compliance from a successful build alone.

## C++ guidance

- Read the C++ Coding Principles section, including formatting, thread safety, ownership and game-thread requirements.
- New first-party code follows the supplied camelCase, UPPER_SNAKE_CASE, four-space and same-line brace rules. Existing naming differences are recorded gaps, not a reason to choose the standard again.
- Preserve external SDK overrides, entry points and protocol names. Do not reformat the supplied PrismaUI_API.h SDK header for style.
- Inspect the target's C++ version and build configuration. Respect Skyrim thread affinity, resource lifetimes, bounded queues and cancellation.
- Build affected targets when implementation changes. A successful build is not in-game verification; do not launch the game without authorization.

## Server answer limits

The plugin bounds every server answer it reads, for example `ConfigManagerView::MAX_SETTINGS`,
`MAX_PROFILES`, `MAX_OPTIONS` and `MAX_SCHEDULES`. An answer over a limit is refused whole, so the
window shows a load error even though the server answered 200.

- When a change makes the server list more items in an answer the plugin reads (settings, profiles,
  options, schedules or any other list), check the matching plugin limit in the same change. Keep at
  least double the current count as headroom, and raise the limit in a paired plugin PR when it is short.
- A refused or malformed read must write a log line naming the read, such as `config_read_failed`.
  Never add a silent failure path.
- Check: compare the live count with the limit, for example the length of `settings` in
  `GET /chim/api/v1/edit/npc/<id>/settings` against `MAX_SETTINGS`.

## Release packages

- Build every CHIM release installer with `-DCHIM_SKQE_W=<skqe-w.exe>`, so the `installer`
  target checks `CHIM.esp` and the staged scripts and assets before it writes the archive. See
  "Build the pictured installer" in [docs/build-and-deploy.md](docs/build-and-deploy.md).
- A refusal is fixed in the source, never bypassed by building without the setting. Report the
  skqe-w version used and its findings with the release.

## Scope and existing gaps

The supplied coding standards are kept in both `client/coding_standards.txt` and `server/coding-standards.txt`. Keep both copies synchronized when the standards change.

Keep external/API-required identifiers and wire formats stable. The suggested folder layout is guidance, not an instruction to move files automatically. Avoid mass formatting or architectural rewrites during unrelated feature work. Address existing gaps in focused changes and report deviations explicitly; these standards are already selected for new work.

Do not turn speculative review findings into permanent architectural rules. Never claim deployed, runtime-tested or in-game verified without matching evidence.

## Testing budget and shared test resources

These rules keep one change from blocking every other change on the same machine.

- **Targeted checks while working.** Lint the changed files and run only the tests for the
  code you touched, plus the quick smoke checks. Do not run the full test suite for each
  change on a development machine; the full suite runs in CI on the pull request.
- **Time budget.** No test or build command runs longer than 10 minutes. Wrap long runs in
  `timeout` (for example `timeout 10m <command>`), run them in the background, and stop and
  report if they run over. Never wait on an overrun because someone said to let it finish.
- **No full base-versus-branch comparisons.** If a test fails, rerun only the failing tests
  on the base branch to see whether the failure is new.
- **Own test database.** Use a test database only your run uses, created for the run and
  dropped afterwards. Never test against the live database or the live PostgreSQL port.
- **Shared locks have a lease.** When a shared test lock cannot be avoided, take it only for
  the command that needs it, cap that command with `timeout` (at most 15 minutes), and never
  hold it while idle, reviewing or waiting for something else.
- **Clean up before handing off.** Stop every server, worker or watcher you started, drop
  your test databases, release locks, and say so in the report.
- **Keep the suite small.** Add a test only for a real regression or high-risk behaviour that
  cannot be checked another way. Prefer removing duplicate or implementation-detail tests to
  adding more. Mark slow tests and leave them out of the default run.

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
