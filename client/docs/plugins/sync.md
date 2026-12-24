# Sync and lifecycle

How CHIM installs, updates and removes plugins, and what the player sees. Sync protocol 1.

When Skyrim connects, `chim.dll` tells chim which game it is, and which plugin folders the game has. chim asks for the
files it lacks, installs each plugin, runs its migrations and turns it on. **Sync is always full:** a
plugin that came from a mod and is missing from the game is turned off.

## Lifecycle

| What happens | Result |
|---|---|
| Mod added | Uploaded, installed, migrated and enabled on the next connect |
| Mod updated | Changed files uploaded, new migrations run, `upgrade($from)` called. Requests already running finish on the old copy. |
| Mod rolled back to an older version | The newer copy's `.down.sql` files run for the migrations the older one lacks. A missing `.down.sql` refuses it (`cannot_downgrade`) and the newer copy keeps running. |
| Mod removed | Turned off at the next connect (reason `absent`). Data kept. Scripts still loaded get `CHIM_PluginRemoved` once; the removed mod's own scripts went with it. |
| Mod returns | Turned on again. No data lost. |
| User turns it off on Server Plugins | Stays off. Sync never turns it on. A new version is still installed. |
| chim switches it off (5 failures in 10 minutes) | Stays off (`auto_disabled`) until the user turns it on. |
| User uninstalls it on Server Plugins | Removed. With "also delete its data": `uninstall()`, every `.down.sql`, and its `plugin_<snake>` schema dropped. If the mod is still installed, the next connect installs it again, so Server Plugins suggests Disable instead. |
| chim redeployed | Untouched: installed copies live outside chim's code, in `/var/lib/chim/plugins/<id>/<folder hash>/`. |
| MO2 profile switched | Sync follows the profile that connected last. Each copy is uploaded once, so switching back uploads nothing unless files changed. |

The game scans the folders once per game session. A file changed while Skyrim runs is seen after a
restart. For fast edits, use dev mode ([author-kit.md](author-kit.md#link-dev-mode)).

## Steps

```text
data loaded      scan Data/CHIM/Plugins/*/, hash every file, build each file list (background thread)
connected        GET /api/v1/health shows capabilities.plugin_sync
                 POST /api/v1/plugins/sync                       {id, version, folder_hash, files, size, missing, error} per folder
answer.need      for each id the server needs:
                   PUT .../upload/<id>/<hash>?path=checksums.sha256   the file list; answer: the files the server lacks
                   PUT .../upload/<id>/<hash>?path=<file>&offset=<n>  each file, in 1 MiB chunks
                   POST .../upload/<id>/<hash>/install                the final status
problems         POST /api/v1/plugins/sync/problem               one per folder that failed after the sync
done             status cache, notices (dialog, HUD or log), CHIM_PluginsReady (not after a failed sync)
```

- The scan reads `plugin.json`, checks the [layout and limits](layout.md#limits), checks
  `requires.game_files`, `requires.script_extender` and `requires.game_api_level`, and builds the
  [file list and folder hash](layout.md#file-list-and-folder-hash). File hashes are cached in
  `chim_plugin_hashes.json` in the SKSE log folder.
- The sync request also sends `game_api` and `game_api_level`, plus `game` (the game key, `skyrim`)
  and `host` (the game client id, `chim`). A request without them counts as `skyrim` and `chim`.
- A `game` chim does not serve refuses the whole sync with HTTP 409, error `wrong_game`. The game
  shows the failed-sync line.
- A folder with a scan problem is reported, not uploaded. A copy already running keeps running.
- A copy chim refused once (bad manifest, newer `api`, failed install, refused downgrade) is
  remembered by its folder hash, so it is not uploaded again until something changes.
- Without the `plugin_sync` capability there is no sync: every plugin is `incompatible` (code 4) with
  reason `server_too_old`.

## What the player sees

A sync where every plugin runs shows nothing in game. Its summary (`CHIM: 3 plugins running.`) and the
installed and updated lines go to chim.dll's log only.

- **Plugins that cannot run here** (`incompatible`, `missing_game_file`, or `failed` with
  `needs_newer_game_api`) open one dialog: `1 plugin needs attention.` or `<n> plugins need
  attention.`, then the reason's line for up to 5 of them, `<n> more` for the rest, and `Open Plugins
  in the CHIM menu for details.` Only when the dialog cannot open do these lines go to the HUD.
- **Other problems** (`failed` with another reason) show on the HUD: the summary, such as
  `CHIM: 3 plugins running, 1 needs attention.`, then one line per plugin, at most 5. More become
  `CHIM: <n> more plugin messages - see Plugins in the CHIM menu`.
- **A failed sync** shows `CHIM: plugin sync failed, it will retry on the next connect.` on the HUD.

### Lines

| When | Line | Where |
|---|---|---|
| Installed | `<name> <version> installed` | Log |
| Another version ran before | `<name> updated to <version>` | Log |
| A problem | The reason's line in [States and reasons](#states-and-reasons) | Dialog or HUD, as above |

- `<name>` is the manifest `name`, or the id.
- A plugin that runs as before, waits, or was turned off by the user gets no line.
- Each line shows once per game session.
- "Updated to" needs the version that ran before. The game keeps it in `chim_plugins_installed.json`
  in the SKSE log folder. The removals it already announced are in `chim_plugins_removed.json` there.
- Status changes outside a sync (the user turns a plugin off, chim switches one off) arrive as a
  `plugins.status` push. The game shows a line only for `failed`.
- A settings save, on Server Plugins or in the in-game Plugins window, pushes the enabled plugin's new
  values (never secrets) the same way. The game then sends `CHIM_Plugin_<snake id>_SettingsChanged`
  ([game-api.md](game-api.md#hear-a-settings-change)).

### Server Plugins

The Server Plugins page in chim lists every plugin with its version, state, source (`Game mod`,
`Bundled`, `Dev (linked folder)`), last error and the problems the game reported for its folder. A
folder that never installed gets a "Not installed" card. **Open** shows the plugin's page, and
**Settings** its settings form.

### The in-game Plugins window

**Plugins** in the CHIM menu lists the same plugins with their state. A player can switch one on or
off, change its settings (**Settings**), open its own in-game page (**Open**, for an
[`ingame_page`](layout.md#ingame_page)) or open its web page in the server browser. Every request
goes over the game's own connection to the CHIM server, so it works when the server is on another
machine.

## States and reasons

A plugin's state shows in three places, with different words for the same thing:

- **Server Plugins:** a state label on the card (nothing while it runs), the reason under it, and the
  last error.
- **chim's API:** `state` and `state_reason` in `GET /api/v1/plugins` and `php bin/plugins.php list`
  (chim's own states, `PluginState`).
- **The game:** the wire state and its code from `CHIM_API.GetPluginStatus`, the `state` in
  `/api/v1/health` `plugins`, and the game's line. The game has fewer states than chim, so several chim
  states share one wire state.

| Server Plugins | API `state` | Game state (code) | Meaning | What to do |
|---|---|---|---|---|
| (no label) | `enabled` | `enabled` (2) | Running | Nothing |
| Disabled | `disabled` | `disabled` (0), or `user_disabled` (3) with reason `user` | Not running. The reason says why; without one it is new and waits to be turned on, or its problem went away. | Turn it on, or see the reason |
| Disabled after errors | `auto_disabled` | `failed` (5), reason `auto_disabled` | Switched off after 5 failures in 10 minutes | Fix the last error, then turn it on |
| Stopped: folder changed | `needs_upgrade` | `pending` (1) | A bundled or manual folder holds a newer version that is not installed yet | Run the upgrade (`php bin/plugins.php upgrade <id>`) |
| Invalid | `invalid` | `failed` (5), reason `bad_manifest`, `install_failed` or `migration_failed` | Its `plugin.json` was refused, its install or a migration failed, or its folder holds an older version than the installed one | Read the last error; fix the plugin or the folder |
| Incompatible | `incompatible` | `incompatible` (4), or `missing_game_file` (6) | It cannot run here as it is | See the reason |
| Folder missing | `missing` | `disabled` (0) | A bundled folder was removed; its settings are kept | Put the folder back, or uninstall |
| Not installed (card) | none: only `problems` | `failed` (5) or `missing_game_file` (6) | The game found a problem before uploading it | See the reason |
| (none) | none | `pending` (1), reason `upload_needed` | Waiting for the game to upload it | Nothing |
| (none) | none | (unknown) 0 | Not in this game and not on the server | Install the mod |

Every reason, where it can appear, the label under the state on Server Plugins and the game's line
(in the dialog or on the HUD, as [above](#what-the-player-sees)):

| Reason | Game state | Server Plugins label | Game line | Meaning and fix |
|---|---|---|---|---|
| `user` | `user_disabled` | Switched off by you (not shown on the card) | none | The user turned it off. Sticky: sync never turns it on. |
| `absent` | `disabled` | Mod not installed | none | Not in the last sync. Install the mod again; it comes back with its data. |
| `unlinked` | `disabled` | Unlinked; waiting for the game mod | none | Dev mode ended and no other copy took over. Link again or install the mod. |
| `auto_disabled` | `failed` | Switched off after errors | `<name> was switched off after repeated errors - see Plugins in the CHIM menu` | 5 failures in 10 minutes. Fix the last error, then turn it on. |
| `bad_manifest` | `failed` | Bad manifest | `<name> could not be installed - see Plugins in the CHIM menu` | `plugin.json` refused; every problem is listed. Fix the manifest. |
| `bad_layout` | `failed` | Bad folder layout | as `bad_manifest` | A bad path, or paths that differ only in case ([layout.md](layout.md#limits)). |
| `too_large` | `failed` | Too large | as `bad_manifest` | Over a [limit](layout.md#limits). |
| `upload_failed` | `failed` | Upload failed | as `bad_manifest` | The upload stopped. Restart Skyrim to try again. |
| `install_failed`, `migration_failed` | `failed` | Install failed, Migration failed | as `bad_manifest` | `install()`, `upgrade()` or a migration threw; a previous copy stays active. Fix the error shown. |
| `needs_newer_game_api` | `failed` | Needs a newer CHIM game mod | `<name> — Update your CHIM mod.` | `requires.game_api_level` is above the game's level. Update CHIM in the mod manager. |
| `missing_game_file` | `missing_game_file` | Needs a game file | `<name> — Missing required mod (<file>, <file>, <file> and <n> more)` | A file of `requires.game_files` or `requires.script_extender` is not loaded. Enable it. |
| `server_too_old` | `incompatible` (4) | This server is too old for plugins: update DwemerDistro | `<name> — Update CHIM in DwemerDistro.` | The server has no plugin sync. Only the game reports it. |
| `needs_newer_server_api` | `incompatible` | Needs a newer server | as `server_too_old` | `api` is above the server's plugin API, or `php` does not match. Update DwemerDistro. |
| `built_for_older_plugin_api` | `incompatible` | Built for an older plugin API: update the plugin | `<name> — Update this plugin.` | `api` names an older major than the server's. Update the mod. |
| `missing_plugin` | `incompatible` | Needs another plugin | `<name> — Missing a required plugin.` | A plugin in `requires` is not enabled at a matching version. It starts by itself once that one runs. |
| `conflict` | `incompatible` | Conflicts with another plugin | `<name> — Plugin conflict.` | A plugin in `conflicts` is enabled. Turn one of them off. |
| `wrong_game` | `incompatible` | Made for another game | `<name> — Made for another game.` | `games` does not list the game this chim serves. |
| `cannot_downgrade` | `incompatible` | Cannot go back to an older version | `<name> — Install the latest version of this plugin.` | A downgrade needs a `.down.sql` the newer copy lacks. The newer copy keeps running. |
| `upload_needed` | `pending` | Waiting for Skyrim to send its files | none | Waiting for the upload. |

A reason not in this table shows on Server Plugins as its code. In the game, any other `incompatible`
reason shows `<name> — Incompatible with this server.`, any other `failed` one `<name> could not be
installed - see Plugins in the CHIM menu`, and `missing_game_file` without names `<name> — Missing
required mod.`

## Same id from two places

| Case | Winner |
|---|---|
| Bundled in chim's `plugins/` and from a mod | The higher version; on a tie the mod copy |
| Linked in dev mode and from a mod | The linked copy. Sync never uploads over it. |
| In two mods | One merged folder ([layout.md](layout.md#two-mods-in-one-folder)) |

## Health

`GET /api/v1/health` has `server.capabilities.plugin_sync`, `plugin_game` and
`plugin_turn_requests`; `plugin_api` with the version; and `plugins`: `{"<id>": {version, state,
source}}`.

## Send All Factions (CHIM MCM)

Not a plugin feature, but it shares the connect: the MCM Status page has **Send All Factions**. It
sends every faction of the load order to chim's Factions page in batches of 200, so the player can
name, describe or hide a faction before meeting its members. It never overwrites the user's names,
descriptions or visibility.

- After a load, `chim.dll` asks the server once and runs the export by itself when the server never
  had a complete one or the load order changed. `[Utilities] AutoSyncFactions=0` in `chim.ini` turns
  that off; the MCM button works either way.
- A load stops an automatic export quietly; a manual one keeps going.
- Details: [../design/faction-export.md](../design/faction-export.md).
