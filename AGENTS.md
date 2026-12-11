# CHIM Agent Notes

## Start here

- This repository owns CHIM's Skyrim client: `Plugin/` builds the SKSE (Skyrim Script Extender) DLL; `AIAgent/` is the installable mod payload.
- Read the [agent guide](AIAgent/docs/CHIM/agent-guide.md) for source locations, configuration and diagnostics, [building guide](AIAgent/docs/CHIM/building.md) before building, and [custom plugins guide](AIAgent/docs/CHIM/custom-plugins.md) before adding an integration.
- The backend is [HerikaServer](https://github.com/Dwemer-Dynamics/HerikaServer). Provider credentials, prompts, memory and database changes belong there, not in the client.
- Inspect the checkout's branch, changes and nearest instructions first. Open source PRs against `unstable` unless directed otherwise; preserve unrelated edits and keep generated DLLs, PEX files and archives out of source PRs.
- Installed files are not a complete build checkout. Match the installed version to its source revision before diagnosing behavior from newer code.
- Preserve saves, user configuration and load order. Building, deploying and testing in Skyrim are separate operations; report which actually ran.
- The canonical offline guides live in `AIAgent/docs/CHIM/`. Update them in place and retain the FOMOD required-folder entry; do not create a second copy of their content.

## Paired settings and input

- The in-game Settings hub must stay aligned with the HerikaServer Global Settings, Profiles, and CHIM NPC APIs.
- When HerikaServer adds, removes, renames, or changes a Global Settings/Profile field, update and validate `AIAgent/PrismaUI/views/CHIM/config_manager.*` in the paired change.
- Keep CHIM NPC editing routed through the existing `npc_manager.*` view and `chim_npc_manager.php` API instead of creating a second editor.
- Validate keyboard capture is enabled only while an editable control owns focus and is released when the Settings hub closes or switches tabs.

## Releases

- Every push or merge to `dev` publishes a beta GitHub pre-release. Every push or merge to `main` publishes a normal release. That push or merge authorizes its release.
- Assets are drop-in mod-manager ZIPs with one `CHIM/` top folder and a `.sha256`: `CHIM_X.Y.Z_BETA.zip` for betas, `CHIM.zip` for releases.
- Release notes list only player-facing changes. Dwemer maintainers follow the `dwemer-plugin-release` skill.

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
