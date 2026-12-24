# PluginManager

Loads, runs and manages server plugins (the successor of the old `ext/`
plugins). Authors should read CHIM
[`client/docs/plugins/`](../../../client/docs/plugins/README.md); this page
describes how the host works.

## Pieces

| Class | Role |
| --- | --- |
| `Api\*` | The public API plugins program against: `PluginInterface`, `PluginRegistrar`, `PluginContext`, `InstallablePlugin`, `Hooks`, `PluginApi`. Everything else here is internal. |
| `ManifestReader`, `PluginManifest` | Read and check `plugin.json`, reporting every problem together (`InvalidManifestException`). |
| `VersionConstraint` | Composer-style SemVer ranges (`^`, `~`, `>=`, `||`...). |
| `PluginManager` | Lifecycle: `scan()`, `enable()`, `disable()`, `upgrade()`, `uninstall()`, `saveSettings()` (which fires `plugin.settings.changed` and pushes the changed names to the game) and `changeSettings()` (the same, answering the values), `settingsForm()`, `summaries()`, `describe()`, failure counting (`record()`), `rebuildRegistry()`, and for sync `installCopy()`, `markAbsent()` and `resume()`. Used by `bin/plugins.php` and `/api/v1/plugins`. |
| `PluginSettings`, `SettingsInvalidException` | The one place that checks, reads, saves and lays out a plugin's settings: `validate()` (a message per refused setting), `effective()` and `migrate()` (`renamed_from`), `form()` for the web and game forms, and `labelWarnings()` (Title Case) for `pack` and `link`. |
| `PluginRegistry` | The compiled `cache/plugins.php`: enabled plugins in load order with their hooks, autoload folders and settings, a `generation` the worker supervisor watches, and every known plugin's version, wire state and source for health. |
| `PluginSync`, `PluginSyncException` | Installing from the game mod: the sync answer, the file list and chunked file uploads into the plugin store, and the install request (`api/v1/plugins-sync.php`). |
| `PluginDrafts` | Content-only drafts the assistant builds through `/api/v1/plugins/drafts` in the store's `drafts/` folder: create, write `plugin.json` and `assets/*.json|*.md`, check with `ManifestReader`, link in place as source `studio`, export a mod zip, delete; copy the assistant's saved NPC scripts and triggers in (`fromLibrary`) and its scripts back out (`toLibrary`). |
| `PluginStatus` | Maps a row to the state, code and reason the game reads. |
| `PluginHost` | Called by core code: `filter($hook, $value)`, `notify($hook, $event)` and `defer($hook, $event)`; `deliver()` for the `plugin-events` worker; `worker()` for plugin workers. |
| `PluginEventQueue`, `DatabaseEventQueue` | Where `defer()` stores deferred events: `core_plugin_events`, through the `PluginEvent` system entity. |
| `GuardedWorker` | Wraps a plugin's worker so its exceptions count as plugin failures. |
| `HostStore`, `HostDatabase` | The context's data services: `core_plugin_store`, and SQL in its own `plugin_<snake>` schema. NPC data goes through `HostContext`. All of it reaches the database through the `PluginData` system entity. |
| `PluginSchemas` | The database side of plugins: schema names, the limited `chim_plugins` role plugin SQL runs as, statement timeouts, and the schema backup before migrations. |
| `PluginMigrator` | Checks and runs a plugin's `migrations/*.sql` (recorded in `core_plugin_migrations`) and undoes them on a full uninstall. |
| `PluginLoader` | Registers a plugin's PSR-4 autoloader and creates its entry class. |
| `PluginWebFolder` | Serves a plugin's `web` folder at `/ui/plugin/<id>/web/` for `ui/public/index.php`: keeps each path inside the folder, sends static files and runs PHP files with `Api\PluginWebRequest` and the context `PluginHost::contextOf()` returns. |
| `HostRegistrar`, `HostContext` | What one plugin receives while it registers. |
| `Api\Payload\*` | The immutable value of each hook. |

State is stored in `core_plugins` through the `Plugin` system entity.
Its `source` says where the active copy came from: `bundled` for a folder in
chim's `plugins/`, `mod` for a copy the game uploaded, which lives in the
plugin store (`/var/lib/chim/plugins/<id>/<folder hash>/`, or
`CHIM_PLUGIN_STORE`) and is named by `store_path` and `folder_hash`.
`dev` is a folder linked with `bin/plugins.php link`, and `studio` an
assistant draft in the store's `drafts/<id>/` (`PluginDrafts`); both run in
place, and sync and scan leave them alone.
`scan()` never touches `mod` rows; sync does. `user_disabled` keeps the
user's "off" across syncs, `state_reason` holds the reason code the game
shows, and `last_seen_at` the last sync that listed the plugin.

## Installing from the game mod

1. `POST /api/v1/plugins/sync` holds a database advisory lock. For each
   listed folder it reports the game's own error or missing plugins, resumes
   the active copy when the hash matches, keeps a newer bundled copy, and
   otherwise puts the id in `need` and opens `.incoming/<id>-<hash>/` for it.
   Every `mod` row the game did not list goes through `markAbsent()`: off with
   reason `absent`, data kept, or back to the bundled folder of the same id.
2. The game sends its generated file list, then the files chim lacks
   (`PluginSync::upload()`); files the active copy already holds with the
   same hash are copied.
3. The install request checks every hash, moves the copy into the store and
   calls `installCopy()`. That runs the older copy's undo files for a
   downgrade (refused without them), the migrations and `install()` or
   `upgrade()` in one transaction, then enables the plugin unless the user
   or chim switched it off. A failure leaves the previous copy active. The
   copy it replaced stays until the next switch, so work started on it can
   finish.

## How a hook runs

1. Core code calls `PluginHost::shared()->filter(Hooks::TTS_TEXT, $payload)`.
2. The host reads the compiled registry once per process. Plugins that did
   not declare the hook are not loaded at all.
3. The first time one of its hooks fires, a plugin's entry class is
   created and `register()` runs. Using a hook that is unknown, of the wrong
   kind, or missing from the manifest stops that plugin for the process.
4. Handlers run by priority (lower first), then load order (required
   plugins first), then registration order. Each runs in its own
   `try/catch`; a failed filter is skipped, a filter that returns another class
   is discarded, and handlers over 50 ms are logged. A filter, event or action
   over `PluginHost::SYNC_BUDGET_MS` (500 ms) counts as a failure, and
   the `llm()`, `tts()`, `stt()` and `vision()` calls throw inside one.
5. Each failure is logged and counted in `core_plugins`. Five failures in
   ten minutes switch the plugin to `auto_disabled` and rebuild the
   registry; the running process stops calling it immediately.

Routes under `/api/v1/plugin/<id>/` go to `PluginHost::handleRoute()`,
which loads that plugin only. API scripts read their body through
`Chim\Lib\RequestBody`, with the size limit `api/index.php` sets for the route.

Deferred events cannot be notified directly. `defer()` stores one row per
enabled plugin that declared the hook, without loading any plugin, and wakes
the `plugin-events` worker; that worker (`workers/PluginEvents`) delivers each row
with `deliver()`: delivered rows are deleted, failed ones wait 1, 2, 4…
minutes and are given up after 5 attempts, and rows of plugins that are no
longer enabled are dropped. `WorkerRegistry` lists plugin workers as
`<id>:<name>` from the compiled registry, and loads the plugin only when
one is created. The worker supervisor rereads that list whenever the
registry's generation changes. Actions are filters on `dialogue.context.sections` (adding to
the `actions` section). A provider is told through `execute()` after its
declared arguments check out; `invokeOfferedAction()` is the only call. A name that fails during
registration is dropped, and a failed `register()` drops every name that
plugin reserved.

## States

`disabled` (new plugins start here), `enabled`, `auto_disabled`,
`needs_upgrade` (the folder holds a newer version), `invalid` (bad manifest,
failed install, or an older version than installed), `incompatible` (another
API or PHP version), `missing` (folder removed). Only `disabled` and
`auto_disabled` can be enabled. A user's `disable` also sets
`user_disabled`; `enable` clears it. A plugin cannot be enabled before the
plugins it requires, nor disabled while an enabled plugin requires it.
These row states are server-internal. Authors see the states and reasons the
game reads, in [`sync.md`](../../../client/docs/plugins/sync.md#states-and-reasons).

## NPC data and tables

Plugin data on NPCs lives only in `core_npc.plugins_data`, one key per
plugin id. Save points copy the whole NPC row, so this column follows
saves and loads without plugin code. Each plugin's tables live in its own schema, `plugin_<snake>`, where
`<snake>` is the id with hyphens as underscores; ids are at most 56 characters so that name fits PostgreSQL's
63 bytes (`PluginApi::ID_PATTERN`, `PluginApi::MAX_ID_LENGTH`). "Delete data" drops the schema.

Plugin SQL (`HostDatabase`, migrations, undo files) goes through `PluginData::asPlugin()`: one transaction, or a
savepoint inside an open one, with `SET LOCAL` search path (plugin schema first), `statement_timeout`,
`chim.plugin_id` and, when usable, `ROLE chim_plugins`. Inside an open transaction they are put back before the
savepoint is released, and a failure rolls back to the savepoint, so core code never runs as the plugin role. The
role is `NOLOGIN`, owns the plugin schemas and has `USAGE` and `SELECT` on the core schema (plus default privileges
for core tables made later). Setup and Scan create and
join it when the database account may (`PluginSchemas::setUp()`); otherwise plugin SQL keeps the account's rights
and `PluginSchemas::status()` feeds the warning on Server Plugins and `plugin_database_guard` in `/api/v1/health/db`.
It guards against mistakes; plugin PHP is trusted and is not sandboxed. Each process checks whether the role is
usable again every 5 minutes, so long-lived workers pick up a role set up later.

chim's database backups (`BackupRunner`) include the plugin schemas, and both restore checks (`BackupImporter`,
`bin/chim-dbadmin`) accept `plugin_[a-z][a-z0-9_]*` besides `public`. A restore loads the dump as the application
role with `--no-owner --no-privileges`, so after its migrations chim-dbadmin runs `PluginSchemas::setUpInstalled()`:
the schemas go back to `chim_plugins` with the read and write grants. Row-level security, its policies and the
plugins_data trigger come back with the dump. If that step fails, Scan on Server Plugins does the same.

The write allowlist (granted again by `setUp()`) includes column `UPDATE` on
`core_npc.plugins_data`, where trigger `core_npc_plugins_data_guard` lets the role change only the
`chim.plugin_id` key; and `INSERT`/`UPDATE`/`DELETE` on `core_oghma_custom` rows whose `plugin_id` is that id,
enforced by row-level security (`core_oghma_custom_plugin_own`; the login owns the table and is not subject to
it). Rows the plugin's `content.lore` made (source `import`, `provenance.plugin` set) are left out
because lore sync would overwrite SQL changes. `core()->oghma()` (`Api/Core/OghmaWriter`) writes the same rows through `OghmaCustom`. Oghma prompt reads
(`OghmaArticleDAO::searchIndex()`, `findCombined()`) skip rows of plugins that are not enabled, and
`PluginData::purge()` deletes them. Grant a new table to plugin SQL only with a row or key guard like these.

Timeouts: `PluginSchemas::SYNC_TIMEOUT_MS` (routes, pages), `BACKGROUND_TIMEOUT_MS` (deferred events,
workers, `install()`/`upgrade()`/`uninstall()` steps) and `MIGRATION_TIMEOUT_MS`, plus `MIGRATION_LOCK_TIMEOUT_MS`
as `lock_timeout` for migration and undo SQL. In a hook the game waits on, `timeoutMs()` is what is left of
`PluginHost::SYNC_BUDGET_MS`, at least `MIN_HOOK_TIMEOUT_MS`. A statement stopped at its timeout is logged and counts
once as a plugin failure (`PluginHost::call()`, `GuardedWorker::run()`), even when the plugin caught the error.

`installCopy()` and `upgrade()` hold the advisory lock `chim.plugin_migrating.<id>` while they back up and migrate
(`whileMigrating()`); `record()` does not count failures while another session holds it, so an enabled plugin whose
hooks wait on its own locked tables is not switched off by its update. Core statements that touch rows a migration
locked still wait until the install transaction ends. `install()` and `upgrade()` run through `installStep()`, and
`HostContext` refuses `llm()`, `tts()`, `stt()`, `vision()` and `game()` inside it: the install transaction is for database work only.

Backups: before migrations or undo files change a schema with tables, `PluginSchemas::backup()` runs `pg_dump
--schema` into `<backup folder>/plugins/<id>/` (`CHIM_PLUGIN_BACKUPS`, or `plugins/` in `database_backup_directory`),
keeping the newest `KEEP_BACKUPS`. pg_dump runs under the sync lock, so it is stopped after
`BACKUP_TIMEOUT_SECONDS`. Without `pg_dump`, or after that, it writes the rows as COPY blocks (`.sql`). A backup that
fails is logged, kept in `<backup folder>/plugins/.failed.json` until the next good one, and shown on the plugin's
card (`backup_failed`); the install goes on. "Delete data" keeps the backups unless `delete_backups` is set too.

A factory reset (`DatabaseReset`) does not scan plugin schemas. Like a single save delete, it returns the deleted
playthroughs and `DatabaseBackupEditor` sends `playthrough.deleted` for each, so plugins delete their own rows.

`ConfigAccess::set()` writes the setting and its change record in one transaction. The other value writers
(`NpcEditor`, `NpcProfiles`, `PromptEditor`, `ActionEditor` and `ConfigAccess` overrides) record through
`PluginChanges`, whose `undoAll()` applies the same rules per change kind on uninstall. On uninstall, `undoAll()` keeps a
setting another plugin changed later (`PluginDataDAO::laterChange()`); when that plugin's change started from this
plugin's value, its record takes over this plugin's original value.

## Locking

Every method of `PluginManager` that changes `core_plugins` or rebuilds the
registry runs inside `PluginManager::withSyncLock()`, the database advisory
lock `SYNC_LOCK_KEY` that sync and install requests hold too. A nested call
in the same process reuses the lock. `record()` takes it only to switch a
plugin off. `upgrade()` and the data steps of `uninstall()` each run in one
transaction.

## Maintainer checklist

Files to touch when the plugin API grows. Add the CHANGELOG entry and keep the
two copies of the game API files byte-identical.

**A new hook**

1. `Api/Hooks.php`: the constant and its kind in `KINDS`; a deferred one also in `DEFERRED_PAYLOADS`.
2. `Api/Payload/`: its payload. A deferred payload has `toArray()` and a `fromArray()` that reads every
   field through `DeferredData`, so rows queued by an older chim still load.
3. The core call site: `PluginHost::shared()->filter()`, `notify()` or `defer()`.
4. `Api/PluginApi.php` `CAPABILITIES` when it is a new ability, and the `hooks` list in
   `client/docs/plugins/plugin.schema.json`.
5. `client/docs/plugins/server-api.md` (hook table) and `CHANGELOG.md`.

**A new content kind**

1. `ManifestReader.php` `CONTENT_KINDS` and its checks; `plugin.schema.json` `content`.
2. The class that loads it (like `PluginWorldRules`, `PluginNarrators`, `PluginScripts`) and where
   `PluginRegistry` compiles it and `rebuildRegistry()` syncs it.
3. `PluginDrafts` when the assistant's drafts may ship it.
4. `client/docs/plugins/layout.md` and `CHANGELOG.md`.

**A new game native**

1. `client/src/features/plugins/PluginApi.{h,cpp}` and `client/papyrus/Source/CHIM_API.psc`
   (copy to `client/docs/plugins/CHIM_API.psc`).
2. The C++ table: `ChimCppApi.{h,cpp}` and `client/src/features/plugins/CHIM_API.h` (copy to
   `client/docs/plugins/CHIM_API.h`); new entries go at the end of the table.
3. `PluginApi::API_LEVEL` once per release, the server route it calls if any, `game-api.md` and
   `CHANGELOG.md`.
