# Layout and plugin.json

What the mod holds, what the plugin folder holds, and every field of `plugin.json`. The
machine-readable form is [plugin.schema.json](plugin.schema.json). chim's manifest reader is the final
judge: `pack` runs it.

## The mod

A Skyrim mod looks like this ([skyrim.md](skyrim.md)). The `CHIM/Plugins/` folder is the same in every game.

```text
Data/
  MyMod.esp                       game half (optional)
  Scripts/MyModChim.pex           Papyrus (optional)
  Scripts/Source/MyModChim.psc    Papyrus source (optional)
  SKSE/Plugins/MyMod.dll          own SKSE DLL (optional)
  CHIM/Plugins/my-mod/            server half: one plugin folder
```

- A mod may ship more than one plugin folder. Each folder is one plugin.
- A mod with no game half is fine.
- Do **not** ship `CHIM_API.pex`. The CHIM mod ships it.
- Install the plugin as one MO2 or Vortex mod. Do not split a plugin folder across mods. Loose files
  directly in `CHIM/Plugins/` are ignored.

## The plugin folder

```text
my-mod/
  plugin.json        required: the manifest (below)
  src/               PHP classes, PSR-4, named in "autoload"
  migrations/        NNNN_name.sql, with optional NNNN_name.down.sql
  web/               the plugin's page and its files, served at /ui/plugin/<id>/web/
  ingame/            optional: the page the in-game Plugins window shows ("ingame_page")
  assets/            images and content files, served read-only at /ui/plugin/<id>/assets/
  vendor/            optional Composer packages, mapped in "autoload"
  README.md          optional; chim's admin API returns it
```

- Any other file or folder is allowed and uploaded with the rest. PHP may read it through `__DIR__`.
- The server runs on Linux, so paths are case-sensitive there. Write `require` paths exactly as the
  files are named.

### What the game skips

The game does not hash or upload:

- any path with a segment that starts with `.`, such as `.git/`;
- Windows links and junctions;
- files packed in a BSA (only loose files are seen);
- `checksums.sha256` at the folder root. That name is reserved for the file list the game makes.

### Limits

| Limit | Value | Over the limit |
|---|---|---|
| Plugins per game | 128 folders, in ASCII order | The rest are ignored and logged `plugin_ignored reason=too_many` |
| Files per plugin | 5,000 | `failed`, reason `too_large` |
| One file | 16 MiB | `failed`, reason `too_large` |
| Whole folder | 64 MiB | `failed`, reason `too_large` |
| `plugin.json` | 64 KiB | `failed`, reason `bad_manifest` |
| Path | 240 bytes, relative, `/` separators, UTF-8, no `..` | `failed`, reason `bad_layout` |
| Case | Two paths that differ only in letter case | `failed`, reason `bad_layout` |

### The id and the folder name

- The folder name must equal `id` in `plugin.json`. A folder that does not match is ignored and
  logged `plugin_ignored reason=name_mismatch`.
- A folder name that is no valid id is ignored and logged `plugin_ignored reason=bad_id`. Keep it
  to the `id` rules (at most 56 characters): the game lets names up to 64 through, and the server
  then refuses them as `bad_manifest`.
- The id never changes. A new id is a new plugin, with new data.

### File list and folder hash

You ship no checksum file. When Skyrim loads, the game hashes every file and builds a file list:

```text
3f0c…64 hex…  README.md
9b1d…64 hex…  plugin.json
c4e2…64 hex…  migrations/0001_create_log.sql
```

- One line per file: 64 lowercase hex digits, two spaces, the path with `/` separators.
- Sorted by path in byte order. LF line ends. UTF-8 without a byte-order mark.
- This is the `sha256sum` format. The SHA-256 of the whole list is the **folder hash**. Any change to
  any file gives a new folder hash, and the changed files are uploaded on the next connect.

`php bin/plugins.php pack <folder>` prints the list and the hash ([author-kit.md](author-kit.md#pack)).

### Two mods in one folder

Loose files from several mods merge into one `Data` folder. If two mods write into the same
`CHIM/Plugins/<id>/`, the game hashes and uploads the merged folder as one plugin. MO2's conflict
view is where the user sees it. A patch for someone else's plugin should be its own plugin, with
`requires` on the first.

## plugin.json

```json
{
  "$schema": "https://raw.githubusercontent.com/Dwemer-Dynamics/CHIM/dev/client/docs/plugins/plugin.schema.json",
  "id": "my-mod",
  "name": "My Mod",
  "version": "1.0.0",
  "description": "One sentence about what it does.",
  "api": "^1.0",
  "entry": "MyMod\\MyModPlugin",
  "autoload": {"psr-4": {"MyMod\\": "src/"}},
  "hooks": ["dialogue.context.sections"],
  "settings": {"prompt_line": {"type": "string", "default": "", "label": "Line Added To NPC Prompts"}},
  "page": {"title": "My Mod", "url": "web/index.php"}
}
```

General rules:

- One UTF-8 JSON object, at most 64 KiB.
- **Unknown fields are refused** at every level with a fixed field list. Every problem is reported
  together, so one pass fixes them all.
- A refused manifest shows as `failed`, reason `bad_manifest` ([sync.md](sync.md#states-and-reasons)).

| Field | Required | Rule |
|---|---|---|
| `$schema` | no | Ignored by chim. Lets editors find the schema ([author-kit.md](author-kit.md#schema-in-your-editor)). |
| `id` | yes | Lowercase letters and digits in words joined by single hyphens, starting with a letter, at most 56 characters. Equals the folder name. `skse`, `sync`, `upload`, `scan`, `catalog`, `releases` and `drafts` are reserved. |
| `games` | no | [Below](#games). Default `["skyrim"]`. |
| `name` | yes | 1 to 100 bytes of UTF-8 (a letter outside English takes 2 to 4). Shown on Server Plugins and in HUD lines. |
| `version` | yes | SemVer, such as `1.2.0`. |
| `description` | no | At most 500 bytes of UTF-8. |
| `authors` | no | A list, by convention of `{"name", "email", "url"}`. |
| `license` | no | At most 100 bytes of UTF-8. |
| `homepage` | no | Your GitHub repository, exactly `https://github.com/<owner>/<repo>` ([publishing](author-kit.md#publish)). |
| `image` | no | A `.png`, `.jpg`, `.jpeg`, `.webp` or `.gif` under `assets/`, at most 1 MiB, shown on Server Plugins. |
| `api` | yes | A version range of plugin API versions, such as `^1.0`. Keep the range the scaffold wrote. |
| `php` | no | A version range of the server's PHP version. |
| `entry` | with PHP | The fully qualified class that implements `PluginInterface`, inside an `autoload` namespace. Required when the plugin has `hooks`, `actions` or `workers`; a plugin that ships only content leaves it out ([actions.md](actions.md)). |
| `autoload` | with `entry` | Exactly `{"psr-4": {"Vendor\\Name\\": "src/"}}`. Prefixes end with `\`. `Chim\` is reserved. Folders must exist in the plugin. |
| `hooks` | no | Every hook the entry class uses ([server-api.md](server-api.md#hooks)). |
| `requires`, `suggests`, `conflicts` | no | [Below](#requires-suggests-and-conflicts). |
| `settings` | no | [Below](#settings). |
| `event_types` | no | [Below](#event_types). |
| `actions` | no | [Below](#actions). |
| `workers` | no | [Below](#workers). |
| `page` | no | [Below](#page). |
| `npc_tab` | no | [Below](#npc_tab). |
| `ingame_page` | no | [Below](#ingame_page). |
| `load_script` | no | [Below](#load_script). |
| `game_events` | no | [Below](#game_events). |
| `content` | no | [Below](#content). |

Version ranges work like Composer: `^1.0`, `~1.0`, `>=1.0 <2`, `1.0.0`, `*`, and alternatives joined
with `||`.

### Names derived from the id

| Name | Rule | `shrine-blessings` gives |
|---|---|---|
| Snake form | Hyphens become underscores | `shrine_blessings` |
| Own schema | `plugin_<snake>` | `plugin_shrine_blessings` (table `plugin_shrine_blessings.log`) |
| Event type | `plugin.<id>.<name>` | `plugin.shrine-blessings.prayed` |
| Route | `/api/v1/plugin/<id>/<path>` | `/api/v1/plugin/shrine-blessings/blessings` |
| Page | `/ui/plugin/<id>/web/<path>` | `/ui/plugin/shrine-blessings/web/index.php` |
| Mod event | `CHIM_Plugin_<snake>_<name>` | `CHIM_Plugin_shrine_blessings_blessed` |
| Log channel | `Plugin:<id>` | `Plugin:shrine-blessings` |

### games

The games the plugin is made for, by key:

```json
"games": ["skyrim"]
```

- Known keys: `skyrim`, `fallout4`. At least one, each once. Default `["skyrim"]`, so a plugin without
  the field is a Skyrim plugin.
- chim serves one game. A plugin whose `games` lacks it is not installed or enabled: state
  `incompatible`, reason `wrong_game` ([sync.md](sync.md#states-and-reasons)).
- What other games would need: [other-games.md](other-games.md).

### hooks

List every hook the entry class registers, and only those:

- A hook the code uses but the manifest leaves out stops the plugin when it loads, and fails `pack`.
- A hook listed but never used makes chim prepare its value for nothing. `pack` and `link` warn.
- `promptSection()` and `action()` use `dialogue.context.sections`.

### requires, suggests and conflicts

| Key | Rule |
|---|---|
| `requires.<id>` | Another plugin that must be enabled at a version in the range. It loads first. Needed to use its services. |
| `requires.game_files` | Game files that must be loaded, such as `"SomeMod.esp"`. Each ends in `.esp`, `.esm` or `.esl`; matched without case. At most 32. |
| `requires.script_extender` | Script extender plugins that must be loaded, by the names the script extender reports, not DLL file names. In Skyrim these are SKSE plugins. At most 16. |
| `requires.game_api_level` | The lowest `CHIM_API.GetApiLevel()` the game must have, 0 to 1000. Level 1 has everything documented now, so set it only for a function a later level adds. |
| `suggests.<id>` | An optional plugin. Missing, off or out of range never blocks this one. When present, it loads first. An id may not be in both `requires` and `suggests`. |
| `conflicts.<id>` | While that plugin is enabled at a version in the range, this one cannot be enabled. |

The game checks `game_files`, `script_extender` and `game_api_level` when it scans. A miss is state
`missing_game_file` or reason `needs_newer_game_api`, and the folder is not uploaded.

### settings

Each key is a setting name, lowercase snake_case, at most 64 characters.

| Field | Rule |
|---|---|
| `type` | `string`, `text`, `integer`, `number`, `boolean`, `enum`, `llm_connector`, `decision_connector`, `tts_connector`, `stt_connector`, `vision_connector` or `secret` |
| `default` | Required, of that type. A connector setting takes a connector id, `0` for the Global connector of its kind. An `enum` default is one of its `options`. |
| `label` | At most 60 characters, in Title Case ("Remember Blessings For (Game Hours)"). Default: the name in Title Case. |
| `description` | At most 300 characters, written as a sentence. Shown beside the setting. |
| `group` | The form section, at most 40 characters, in Title Case. Sections follow the order of their first setting. Default `General`. |
| `options` | For `enum`: the allowed values, 1 to 200 unique strings of at most 40 characters. |
| `option_labels` | For `enum`: the label shown for an option, by option, at most 60 characters each. Every key must be in `options`. Options without one show as they are. |
| `min`, `max` | For `integer` and `number`: the lowest and highest value, numbers of that type. The default must be in range; the form and the server refuse a value outside it. |
| `step` | For `integer` and `number`: the step of the form's control, above 0, a whole number for `integer`. Saves do not enforce it. |
| `max_length` | For `string`, `text` and `secret`: the longest value, 1 to 8000 characters. Default 500, 8000 and 4096. |
| `visible_if` | `{"setting": "<name>", "equals": <value>}` or `{"setting": "<name>", "in": [<values>]}`: show the setting only while another `boolean` or `enum` setting has that value. The other setting cannot be this one or have its own `visible_if`. A hidden setting keeps its value and is still checked on save. |
| `ingame` | `false` leaves the setting out of the in-game form only, for long text best edited in a browser. Default `true`. |
| `renamed_from` | Up to 8 old names of this setting, no longer declared. A value saved under an old name moves to the new name once, when it still fits; then the old key is dropped. |

#### One declaration, two forms

The `settings` in `plugin.json` are the only place you declare settings. The server lays them out once
([below](#the-settings-form-api)), and two places draw that layout:

- **Server Plugins** (`<ApiUrl>/ui/configuration?tab=serverplugins`): the **Settings** section of the
  plugin's card.
- **The in-game Plugins window** (CHIM menu > **Plugins**): **Settings** on the plugin's row. A plugin
  with an [`ingame_page`](#ingame_page) shows **Open** instead, and its own page replaces this form in
  game only.

Your `web/` page needs no settings form. It is for your plugin's own UI.

```json
"settings": {
  "mode": {"type": "enum", "default": "calm", "options": ["calm", "loud"],
    "option_labels": {"calm": "Calm", "loud": "Loud"}, "label": "Reply Mode", "group": "Replies"},
  "volume": {"type": "integer", "default": 5, "min": 0, "max": 10, "step": 1, "label": "Volume",
    "group": "Replies", "visible_if": {"setting": "mode", "equals": "loud"}},
  "notes": {"type": "text", "default": "", "max_length": 2000, "label": "Extra Notes",
    "description": "Added to every reply prompt.", "ingame": false},
  "api_key": {"type": "secret", "default": "", "label": "Service API Key", "group": "Service"},
  "reply_style": {"type": "string", "default": "short", "label": "Reply Style", "renamed_from": ["style"]}
}
```

Server Plugins shows the sections **Replies**, **General** (the settings without `group`) and
**Service**, in that order. The game leaves out `notes` (`ingame: false`), so its **General** starts at
**Reply Style** and comes last: **Replies**, **Service**, **General**.

| Setting | Server Plugins | In-game Plugins window |
|---|---|---|
| `mode` | A list showing **Calm** and **Loud** | The same list |
| `volume` | A number field with "From 0 to 10, in steps of 1.", shown only while `mode` is `loud` | A slider from 0 to 10 (it has `min`, `max` and `step`), shown only while `mode` is `loud` |
| `notes` | A text box of up to 2,000 characters, with its description | Not shown (`ingame: false`) |
| `api_key` | A password field with **Set** or **Not Set** and a **Clear** button | A password field with **Saved** or **Not Set** and a **Clear** button |
| `reply_style` | A text field. A value saved under `style` shows here | The same |

Both forms:

- show each `description` as help;
- send only the settings you changed;
- show the server's message under each refused setting (a per-field error), and save nothing then;
- reset to the default: **Reset To Default** on the web, **Default** per setting and **Reset All To
  Defaults** in game. They send `null`, so the default applies again, including a later new default.

**Secrets are write-only**, on the web and in game. A `secret` setting, such as an API key, needs
`"default": ""`. The server never sends a secret's value back,
only whether one is saved (`is_set`). Typing a value replaces it; **Clear** sends `null`. The game
never receives secrets, so `GetPluginSetting` reads `""` and the typed reads return their default.
Only PHP reads them, with `$context->setting($name)`.

**Two machines:** the in-game window saves over the game's own connection to the CHIM server, the
same one it already uses. It works when the server runs on another PC, a VM or WSL reached by its
LAN address.

How to read a setting in PHP, Papyrus and C++, and hear its change:
[game-api.md](game-api.md#plugin-status-and-settings). In PHP a save fires
`plugin.settings.changed` ([server-api.md](server-api.md#hooks)).

Saved values of settings a plugin no longer declares are removed when it is installed or upgraded,
and when chim rebuilds its plugin registry.

`pack` and `link` ([author-kit.md](author-kit.md#pack)) warn when a `label`, `group` or option label is
not in Title Case. The plugin still loads.

#### The settings form API

Every route works from any machine that reaches the server, so the game PC and the server can be
different machines.

- `GET /api/v1/plugins?fields=summary`: a short entry per plugin for the in-game Plugins window:
  `id`, `name`, `version`, `state`, `state_reason`, `enabled`, `image`, `has_settings` (the in-game
  form has a setting), `has_web_page`, `page`, `has_ingame_page`, `ingame_page` and `problem`.
- `GET /api/v1/plugins/<id>/settings?for=web|game`: `{plugin, sections, connectors}`. Each section
  is `{title, settings}`. Each setting carries `key`, `type`, `label`, `description`, `value`,
  `default`, `visible_if`, `ingame` and the rules of its type (`min`, `max`, `step`, `max_length`,
  `options` as `{value, label}`, `connector_kind`). A secret has `value: null` and `is_set`.
  `connectors` lists the choices for each connector kind the plugin uses. `for=game` leaves out
  `ingame: false` settings.
- `PATCH /api/v1/plugins/<id>/settings`: a JSON object of only the settings to change. `null` resets
  one to its default and clears a secret. Nothing is saved unless every value passes; otherwise the
  answer is 400 `{"error", "fields": {"<name>": "<message>"}}`. A 200 answer is the form, as GET
  gives it, plus `changed`: the settings whose value changed.
- `PATCH` settings and `POST` scan, enable, disable and uninstall need `Content-Type:
  application/json`, `X-Chim-Request: plugins` and an `Origin` (or `Referer`) equal to the address
  the request went to. Otherwise the answer is 403 `{"error": "invalid_origin"}`. This stops other
  web sites, not other machines. `bin/plugins.php` needs none of this.

### event_types

Context event types the game may send as `plugin.<id>.<name>`.

```json
"event_types": {
  "prayed": {
    "description": "The player prayed at a shrine.",
    "fields": {"deity": {"type": "string", "description": "The god of the shrine."}},
    "roles": ["worshipper"],
    "visible_to_npcs": true,
    "lifetime_hours": 48,
    "text_template": "{{worshipper}} prayed to {{deity}}."
  }
}
```

| Rule | Value |
|---|---|
| Name | Lowercase snake_case, at most 32 characters. At most 16 types. |
| `description` | Required, at most 500 bytes of UTF-8. |
| `fields` | At most 16. Each `{type, required, description, options}`; types `string`, `integer`, `number`, `boolean`, `enum` (needs `options`, 1 to 32 values). `text` is always there and is not declared. |
| `roles` | At most 8 lowercase words, such as `witness`. Every role you declare is required: each event needs at least one character with each of them, or the server refuses it (`plugin_event_refused`). Declare only the roles every event fills. |
| `visible_to_npcs` | Default `true`. |
| `lifetime_hours` | Above 0, at most 744. |
| `text_template` | Optional. Markdown of at most 500 characters. |

**`text_template`** lets the game send only the fields. When an event comes without `text`, chim writes
it from the template and stores it as the event's `text`, so the prompt shows it like any other line.
An event that sends `text` keeps its own. A template may use:

- `{{<field>}}`: a declared field. A boolean is written `true` or `false`; a missing optional field
  is written as nothing.
- `{{<role>}}`: the name of the character with that declared role.
- `{{player}}`: the player's name.

Any other placeholder refuses the manifest. A field cannot share its name with a role or `player`.

chim adds a boolean setting `include_<name>` (on by default) for each type: the user's switch for
showing it in prompts. Declare it yourself only to change its label; it must stay a boolean.

### actions

Every action registered with `$registrar->action()` needs an entry, keyed by its wire name. `{}` keeps
every default. At most 64.

```json
"actions": {
  "GrantBlessing": {
    "cooldown_seconds": 1800,
    "cooldown_scope": "actor",
    "available_to": ["npc", "follower"],
    "confirmation": "ask",
    "game": {"script": "ShrineBlessingsChim"}
  }
}
```

| Field | Default | Rule |
|---|---|---|
| `cooldown_seconds` | 0 | 0 to 86,400 real seconds. The action is not offered during it. |
| `cooldown_scope` | `actor` | `actor`: per acting NPC. `all`: one use hides it from everyone. |
| `available_to` | `["npc", "follower"]` | Who may be offered it: `npc`, `follower`, `narrator`. Only PHP actions take `narrator`; a content action always runs for the NPC whose line picked it. |
| `confirmation` | `none` | `ask`: the player sees Allow and Cancel in game first. The same values as content actions ([actions.md](actions.md), [skyrim.md](skyrim.md#player-confirmation)). |
| `game.script` | none | A Papyrus script with a global `OnChimAction` ([game-api.md](game-api.md#actions-run-in-game)). The action then runs in game after its server handler. |

An action's arguments, `target`, `item` and typed ones the model fills in, are declared in PHP by its
`ActionContract` ([server-api.md](server-api.md#actions)), not here.

### workers

Every worker registered with `$registrar->worker()` needs an entry, keyed by its name (lowercase words
joined by hyphens). `{}` keeps the defaults.

| Field | Rule |
|---|---|
| `interval_seconds` | 5 to 86,400. The worker runs on this interval, whatever its last run found. |
| `kind` | `scheduled` (default: short runs) or `persistent` (one long process the supervisor keeps running; no `interval_seconds`). |

### page

The plugin's one page, for its own UI. Server Plugins opens it with **Open**. In game, the Plugins
window's **Open <title> ↗** closes the window and opens it in the server browser while the plugin is
enabled. Settings belong in the manifest `settings`, not on this page.

| Field | Rule |
|---|---|
| `title` | Required, 1 to 60 characters. |
| `url` | A file or folder in `web/`, such as `web/index.php`. Default `web/` (its index file). |
| `icon` | One emoji. Default 🧩. |
| `frame` | `shell` (default): inside chim's page shell, under its page head. `none`: your page is the whole document. |

How to write the page: [server-api.md](server-api.md#pages).

### npc_tab

Your own tab in chim's NPC editor, after the core tabs and before Info. It shows a page from `web/` for
the open NPC. Use it for per-NPC data your plugin keeps, such as its `npcData()`.

| Field | Rule |
|---|---|
| `title` | Required, 1 to 30 characters. The tab's name. |
| `url` | Required. A file or folder in `web/`, such as `web/npc.php`. |
| `icon` | One emoji. Default 🧩. |

The page always sits in chim's page shell, without menus or page head, and gets the NPC as
`?character_id=<id>`. It saves through your own routes, never the editor's Save. How to write it:
[server-api.md](server-api.md#npc-editor-tab).

### ingame_page

An `.html` file in the plugin's `ingame/` folder, such as `"ingame/index.html"`. The in-game Plugins
window shows it for the plugin instead of the settings form: the plugin's row says **Open** instead of
**Settings**. Server Plugins still shows the settings form. The game loads the page from
`Data/CHIM/Plugins/<id>/ingame/` in your mod. The server only checks, in its uploaded copy, that the
file is there and stays inside `ingame/`. Use it when the plain form is not enough, for example to
show your own data next to the settings.

The page runs in a sandboxed frame inside the window. It reaches CHIM only through
`window.chimPlugin`, which CHIM's `plugin_bridge.js` adds. Include it with a path relative to your
page, for example from `ingame/index.html`:

```html
<script src="../../../../PrismaUI/views/CHIM/plugin_bridge.js"></script>
```

In this frame `window.chimPlugin` is the bridge below. On a `web/` page the same name holds
`api_base` instead ([author-kit.md](author-kit.md#call-your-routes-from-a-page)).

Every call returns a Promise and acts only for your plugin. A call that gets no answer in 60 seconds
resolves with `null`:

| Call | Answer |
|---|---|
| `getSettings()` | The in-game settings form as the window draws it, `{plugin, sections, connectors}`, or `null`. Each setting has `key`, `type`, `label`, `description`, `value` and `default`, plus `min`, `max`, `step`, `maxLength`, `options` (`{value, label}`), `connectorKind` and `visibleIf` (`{setting, in}`) where they apply. A secret has `isSet` and no value. |
| `saveSettings(values)` | Saves `{name: value}` of the changed settings; `null` resets one and clears a secret. `{outcome, error, fields, form}`: `outcome` is `saved`, `refused` (`fields` has a message per setting), `unknown`, `not_sent`, `busy` or `invalid`. |
| `callRoute(method, path, {query, body})` | Calls one of your routes with the rules of `CHIM_API.CallRoute`: `{httpStatus, routeStatus, body}`, `httpStatus` 0 when no answer came. |
| `back()` / `close()` | Returns to the plugin list / closes the window. |

Saves and route calls go through the game's own connection to the CHIM server, so the page works
when the server runs on another machine. Text entry uses the keyboard.

### load_script

A Papyrus script of your game half, 1 to 64 characters of `[A-Za-z0-9_]`, not starting with a digit:

```json
"load_script": "MyMod_Loader"
```

Once per game load or new game, while the plugin is enabled, the game calls the script's global
`Function OnChimGameLoaded()` with no arguments ([game-api.md](game-api.md#load-hook)). Ship the
script's `.pex` in your mod's `Scripts/` folder.

### game_events

chim's own happenings your game half wants to hear about, as mod events:

```json
"game_events": ["memory", "diary", "plan"]
```

| Name | Mod event | When |
|---|---|---|
| `memory` | `CHIM_MemoryAdded` | NPC memories were stored |
| `diary` | `CHIM_DiaryWritten` | A diary entry was written |
| `plan` | `CHIM_PlanFinished` | An NPC plan or NPC script ended |

While at least one enabled plugin lists a name, chim sends its event to the game once per happening,
for every Papyrus script that registered for it. No PHP is needed, so a game-only plugin can use it.
The arguments are in [game-api.md](game-api.md#mod-events). Server halves hear the same happenings through hooks
([server-api.md](server-api.md#hooks)).

### content

Data files under `assets/` that chim uses while the plugin is enabled. No PHP needed.

```json
"content": {"lore": "assets/lore.json", "bios": "assets/bios.json", "world_rules": "assets/world_rules.json",
            "prompt_fragments": "assets/prompt_fragments.json", "actions": "assets/actions.json",
            "asks": "assets/asks.json", "narrators": "assets/narrators.json",
            "scripts": "assets/scripts.json", "triggers": "assets/triggers.json"}
```

Each is a `.json` file under `assets/`, at most 2 MiB; an `asks` file at most 64 KiB and an `actions` file at most 256 KiB. They are listed below in that order.

- **`lore`:** Oghma articles,
  `{"articles": [{"topic", "basic_text", "basic_tags", "advanced_text", "advanced_tags"}]}`, at most
  500. A topic of a stock article adds to it; any other topic is its own article. A topic the user or
  another plugin already added to is skipped. Disabling the plugin removes them.
- **`bios`:** NPC biographies,
  `{"npcs": [{"plugin": "Skyrim.esm", "formid": "0001A694", "core": "…", "occupation": "…"}]}`, at most
  2,000. `plugin` is the game file and `formid` the [local form id](#form-ids) of the base NPC record. Text fields
  (each optional, at most 8,000 characters): `core`, `npc_static_bio`, `personality`, `occupation`,
  `appearance`, `speechstyle`. The prompt uses a field only where the NPC's own profile field is empty.
  Nothing is written into the profile.
- **`world_rules`:** World Oghma rules for your mod's quests, deaths and houses,
  `{"rules": [{"id", "label", "note", "trigger", "appends"}]}`, at most 500. Each rule has the format
  of the stock rules in `server/resources/oghma/updates/skyrim-vanilla-v1/rules.json`. Its `trigger`
  names your mod's records by game file and a [local form id](#form-ids) of exactly six hex digits; the `appends` add a
  line to existing Oghma articles, so ship those articles in `lore`.
  - Every `id` starts with your plugin id and a dot, such as `my-mod.quest-done`.
  - `label` (optional, at most 80 characters) names the event on the World State panel. Without one,
    the panel uses the `note`, then the `id`.
  - A rule whose trigger a stock rule already uses does not apply.
  - The rules show as **Plugin** on the World Oghma page, and your plugin gets its own World State
    card. The user can turn a rule off or replace it with their own version. Disabling the plugin
    removes its rules; appends already made stay.
  - A broken rule refuses the whole manifest, with the reason listed.

```json
{"rules": [
  {"id": "my-mod.temple-cleansed", "label": "Temple cleansed",
   "trigger": {"kind": "quest_stage", "plugin": "MyMod.esp", "form_id": "000D62", "editor_id": "MyModTempleQuest", "stage": 200},
   "appends": [{"topic": "my_mod_temple", "basic_text": "{{player}} cleansed the temple of its undead."}]}
]}
```

- **`prompt_fragments`:** prompt text without PHP, `{"fragments": [{"id", "anchor", "file",
  "when", "kinds"}]}`, at most 8. Each fragment is one Markdown file that prompts show as its own
  section. See [Prompt fragments](#prompt-fragments) below.
- **`actions`:** NPC actions run by your own Papyrus script, without PHP, `{"actions": [{"id",
  "description", "script", ...}]}`, at most 64, each with optional player-editable `settings` and
  typed `params` the model fills in. See [actions.md](actions.md).
- **`asks`:** questions your game script asks a model with `CHIM_API.Ask`
  ([game-api.md](game-api.md#plugin-routes-and-asks)), `{"asks": [...]}`, at most 32. Each ask has:
  - `name`: 1 to 32 lowercase letters, digits or `_`, starting with a letter.
  - `kind`: `talk` (a chat model writes a short text) or `decide` (CHIM's decision model picks one option).
  - `prompt`: a Markdown file under `assets/`, at most 8 KiB. `{{name}}` placeholders are filled from
    the args the game sends; an ask whose args leave a placeholder empty answers 400 `missing_arg`.
    A decide prompt must be at most 2,000 characters once filled.
  - `talk` only: `connector` (optional), the name of one of your `llm_connector` settings; without it,
    the Global dialogue connector answers. `max_words` (1 to 200, default 60) caps the answer.
  - `decide` only: `options`, `"yes_no"` (the default) or a list of 2 to 12 different one-line choices
    of at most 60 characters; `fallback` (optional), the option used when no decision model gives a
    usable answer, `"no"` for `yes_no` and the first choice otherwise.
  - Each plugin may ask 12 times a minute. A broken ask refuses the whole manifest.

```json
{"asks": [
  {"name": "worthy", "kind": "decide", "prompt": "assets/asks/worthy.md", "options": "yes_no"},
  {"name": "blessing", "kind": "talk", "prompt": "assets/asks/blessing.md", "connector": "blessing_model", "max_words": 40}
]}
```

`assets/asks/worthy.md`:

```markdown
The priest {{priest}} judges whether the player deserves the shrine's blessing.
Answer yes only if the player has done the shrine a service.
```

- **`narrators`:** private narrators the player can choose in CHIM chat,
  `{"narrators": [{"id", "name", "personality", "background", "style", "voice", "profile"}]}`, at most 8.
  - `id` is 1 to 41 lowercase letters, digits or `_`, unique in the file. `name` is required. The
    other fields are optional texts with the Narrators page limits (name 120, personality 4,000,
    background 8,000, style 4,000, voice 256 characters). `profile` is a profile name; an unknown name
    uses the server's default profile.
  - Each narrator is added to a playthrough the next time one of its saves loads, if it has room for
    another narrator (32 at most). It shows on the Narrators page and in CHIM chat like the player's
    own. The player can select it, edit it or retire it. Their edits stay: a new plugin version never
    changes a narrator already added.
  - Disabling the plugin, or removing a narrator from the file, retires it at the next load. Enabling
    the plugin again brings it back, unless the player retired it.
  - Uninstalling with **Delete data** retires them for good; older saves keep them, as with any
    retired narrator.

```json
{"narrators": [
  {"id": "temple_spirit", "name": "The Temple Spirit", "personality": "Calm and ancient.",
   "background": "A spirit bound to the temple of my mod.", "style": "Short, solemn sentences.", "voice": ""}
]}
```

- **`scripts`:** saved NPC scripts, `{"scripts": [{"name", "description", "params",
  "program"}]}`, as many as you need. Each has the format the CHIM assistant's `npc_script save` takes: the
  program is a list of script nodes and `{"param": "name"}` stands for an argument. Shapes, values
  (including role actors such as `{"role": "innkeeper"}`), nodes, triggers and limits are in
  [automations.md](automations.md).
  - `name` is 1 to 40 letters, digits, spaces, `_`, `'` or `-`, without a dot, unique in the file.
    CHIM saves it as `<plugin id>.<name>`, so it never meets a name the player or the assistant chose.
  - Each parameter needs a `default`. The program is checked with the defaults when the manifest is
    read; NPC and place names are checked again, against the game, each time the script runs.
  - The assistant lists and runs them like its own (`npc_script list`, `npc_script run` with `use`),
    but cannot change or delete them. Disabling the plugin hides them until it is enabled again.

```json
{"scripts": [
  {"name": "bless", "description": "A priest blesses the player.",
   "params": [{"name": "who", "type": "actor", "default": "Danica Pure-Spring"}],
   "program": [{"type": "say", "actor": {"param": "who"}, "text": "Kynareth guide you."}]}
]}
```

- **`triggers`:** what starts your scripts, `{"triggers": [{"script", "event",
  "filter", "args", "cooldown_minutes", "once"}]}`, as many as you need, in the format of `npc_trigger add`.
  - `script` names a script of your own `scripts` file by its name, without the plugin id.
  - `event` is `enter` (`{"place"}` or `{"place_type"}`), `dialogue` (`{"text"}`), `time` (`{"hour", "minute"}`),
    `combat_start`, `combat_end` or `sees` (`{"npc"}`). `args`, `cooldown_minutes` (game minutes, 0 to
    10080) and `once` are optional.
  - `event` can also be one of these (capability `trigger_events`):
    - `event`, `{"type", "where", "actor"}`: a context event of that type is recorded. `type` is a core
      type such as `location`, or a plugin type `plugin.<id>.<name>` (yours or another plugin's). The
      core types and their fields are listed in [automations.md](automations.md#core-event-types).
      There is no quest-completed event; the same section says how to send your own.
      `where` (optional) maps up to 5 declared payload fields to the value each must equal; text
      compares in any case. `actor` (optional) is an NPC that must be among the event's characters.
      A core type or field that does not exist refuses the manifest. Another plugin's type and fields
      are checked when the trigger is added to a playthrough; one that is not enabled is skipped then.
    - `memory` (`{"npc"}`), `diary` (`{"npc", "source"}`, `npc` may be `"player"`, `source` is
      `player`, `requested` or `wait`) and
      `script_finished` (`{"script", "status"}`). Every filter field is optional. In
      `script_finished`, `script` names another script of your own file; a trigger that watches its
      own script refuses the manifest.
  - An argument may put in a value of the event: `"{{npc}}"` passes it with its type, and text around a
    placeholder is kept, as in `"Welcome back, {{npc}}"`. The values are listed in
    [automations.md](automations.md#triggers).
  - Each trigger is added to a playthrough when the plugin is enabled and whenever a save loads. There
    is no limit on how many you ship. A trigger that names an NPC or place that playthrough does not
    know is skipped and logged, and tried again at the next load.
  - The assistant's `npc_trigger list` shows each one with your plugin's id. Removing one switches it
    off in that playthrough for good; your script stays. Disabling the plugin hides your triggers;
    enabling it brings them back as they were. A trigger you change in the file counts as a new one.
  - Uninstalling with **Delete data** deletes your scripts and their triggers in every playthrough.
  - A broken script or trigger refuses the whole manifest, with the reason and its path listed.

```json
{"triggers": [
  {"script": "bless", "event": "enter", "filter": {"place": "Temple of Kynareth"}, "cooldown_minutes": 1440}
]}
```

Saved NPC scripts and their triggers together are called **automations** (the assistant's tools call
them NPC scripts and triggers). Players see the ones your plugin ships on **Settings > Tools >
Automations** (filter **From plugins**), where they can switch a trigger on or off and run a script.

#### Prompt fragments

```json
{"fragments": [
  {"id": "shrine_lore", "anchor": "world", "file": "assets/prompt/shrine_lore.md",
   "when": {"allow_locations": ["Temple"], "hours_from": 6, "hours_to": 20}}
]}
```

| Key | Rule |
|---|---|
| `id` | Required. 1 to 32 lowercase letters, digits or `_`, starting with a letter. It is the section's name in the prompt, so pick a readable one. It cannot be a core section name. With your plugin id it makes `plugin_<snake id>__<id>`, which must stay within 80 characters, so a long plugin id needs a short fragment id. |
| `anchor` | The core section it follows, as for `promptSection()`: `world`, `character` (the default), `inventory`, `knowledge`, `memories`, `rumors`, `general_instructions`, `available_actions_list`, `nearby_actors`, `nearby_creatures`, `nearby_items`, `adventuring_party` or `points_of_interest`. |
| `file` | Required. A `.md` file under `assets/` of at most 1,200 characters. |
| `when` | Optional. The rules of [content actions](actions.md#rules), without `cooldown_seconds`. Without it the fragment shows on every dialogue line. No rule tests the type of place (`Inn`, `City`): `location_type` is only `interior` or `exterior`, and `allow_locations` matches place names. To act when the player arrives at any place of a type, use an `enter` trigger with `place_type` ([automations.md](automations.md#triggers)). |
| `kinds` | Optional. The [turn kinds](server-api.md#turn-kinds) the fragment goes into, such as `["player", "bored"]` or `["profile_update"]`. Without it: the full prompts of `player`, `rechat` and `plugin_turn`; a short plugin turn gets it only when `kinds` names `plugin_turn`. |

- The text may use `{{npc}}` (the answering NPC), `{{player}}` and `{{location}}`. Any other
  placeholder refuses the manifest.
- Fragments go into the prompts of the turn kinds in `kinds`, when their `when` rules pass for the
  answering NPC on that line. Background prompts (`bgl_conversation`, `bgl_thought`,
  `memory_summary`, `profile_update`) get a fragment only when `kinds` names them. They know no place or NPC state,
  so a `when` rule that needs one leaves the fragment out there.
- At most 1,200 characters of one plugin's fragments go into one prompt. Fragments are taken in file
  order; one that would pass the limit is left out.
- A fragment whose name another plugin section already uses on that line is left out.
- Each fragment is listed under **Plugins** in the Prompts Manager, so the user can change its wording
  or reset it to yours. Disabling the plugin removes the fragments and their entries.
- A broken fragment refuses the whole manifest, with the reason listed.

#### Form ids

A record of a game file is named by the file and its local form id: the record's hex form id without
the load order digits, written as 8 digits, such as `Skyrim.esm:0001A66E`.

- A normal plugin (`.esm`, `.esp`) keeps the low 6 digits: `0A01A66E` in load order slot `0A` is
  `0001A66E`.
- A light plugin (`.esl`, or an ESL-flagged `.esp`) keeps the low 3 digits: `FE012801` is `00000801`.
- Leading zeros may be left out. Script values (`{"form": ...}`) and `bios` also take a `0x` prefix;
  faction rules do not.
- `world_rules` triggers are the exception: exactly 6 digits (`01A66E`, or `000801` for a light plugin),
  as the stock rules write them.
- A form made while the game runs has no file. A script writes it as its whole id, `"0xFF000ABC"`.
- Events and Papyrus `GetFormID()` give the whole runtime form id as a number, load order digits
  included. Script values take that number as it is, with no file; nothing else does.

