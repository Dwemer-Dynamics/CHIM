# CHIM plugins

Plugin API 1.0, game API level 1. These docs are private for now.

**New here? Start with a tutorial.** Each one builds a working plugin from an empty folder to a mod in
MO2:

1. [A content-only plugin](tutorials/1-content-only.md): lore, prompt text and an automation where
   a companion sits down when the player makes camp. No PHP.
2. [PHP and Papyrus](tutorials/2-php-and-papyrus.md): an action with typed arguments, its Papyrus
   handler, a settings page and a tab in the NPC editor.
3. [A language plugin](tutorials/3-translation.md): NPCs and the narrator answer in another language,
   with a word list for quick fixes.

A CHIM plugin is a normal game mod that adds behaviour to CHIM. CHIM serves Skyrim today, so a
plugin is a Skyrim mod; the core of the API is shaped for other games later ([other-games.md](other-games.md)).
It has two halves:

- **Server half (required):** a folder in `Data/CHIM/Plugins/<id>/` with `plugin.json` plus PHP
  and/or content files under `assets/`. A content-only plugin needs no PHP. When Skyrim connects, CHIM
  uploads the folder to the CHIM server (chim), which installs it, runs its database migrations and
  turns it on. It runs inside chim, so it can change prompts, make NPCs speak, add actions and keep
  data.
- **Game half (optional):** an ESP, Papyrus scripts or an SKSE DLL that call `CHIM_API`, the game API
  in `chim.dll`.

"Plugin" always means this whole mod. Skyrim's own `.esp`, `.esm` and `.esl` files are called
**game files** here.

## Read these

Core (any game):

| Doc | What it covers |
|---|---|
| This page | What a plugin is, the version numbers and a quick start |
| [layout.md](layout.md) | The plugin folder and every field of `plugin.json` ([plugin.schema.json](plugin.schema.json)), including content and automations |
| [server-api.md](server-api.md) | The PHP API: one way per job, hooks and services |
| [automations.md](automations.md) | NPC scripts and triggers: shapes, nodes, triggers, roles and limits |
| [sync.md](sync.md) | How CHIM installs, updates and removes plugins, and what the player sees |
| [author-kit.md](author-kit.md) | `new`, `link`, `pack`, tests and publishing |
| [other-games.md](other-games.md) | What is game-neutral, and what a new game would need |
| [CHANGELOG.md](CHANGELOG.md) | What changed in each plugin API version |

Skyrim:

| Doc | What it covers |
|---|---|
| [skyrim.md](skyrim.md) | The Skyrim mod: ESP, Papyrus, SKSE, requirements and player confirmation |
| [game-api.md](game-api.md) | `CHIM_API` for Papyrus and C++, mod events and the Interact chooser |
| [actions.md](actions.md) | NPC actions from `content.actions`, run by your own Papyrus script, without PHP |

A finished example is [examples/shrine-blessings](examples/shrine-blessings/README.md): both halves,
a prompt section, an event, a turn the game asks for, an action run in game and a page.
[examples/riverwood-hearth](examples/riverwood-hearth/README.md) is a content-only plugin with no PHP.
[examples/camp-rest](examples/camp-rest/README.md) is Tutorial 1's plugin: content plus a tiny Papyrus
bridge.

## Which piece do I need?

| You want | Use | Doc |
|---|---|---|
| Lore, NPC biographies or world rules | `content.lore`, `content.bios`, `content.world_rules` | [layout.md](layout.md#content) |
| Prompt text | `content.prompt_fragments` | [layout.md](layout.md#prompt-fragments) |
| NPC actions | `content.actions` plus your Papyrus script | [actions.md](actions.md) |
| A game half in Skyrim (Papyrus, SKSE, ESP) | `CHIM_API` | [skyrim.md](skyrim.md), [game-api.md](game-api.md) |
| A model's answer for your game script | `content.asks` plus `CHIM_API.Ask` | [layout.md](layout.md#content), [game-api.md](game-api.md#plugin-routes-and-asks) |
| Private narrators | `content.narrators` | [layout.md](layout.md#content) |
| Automations (NPC scripts and the triggers that start them) | `content.scripts`, `content.triggers` | [layout.md](layout.md#content) |
| Read what happened: spoken lines, books, quests, diaries, memories, events | PHP `core()` readers | [server-api.md](server-api.md#core-data) |
| Change chim's data: NPC profiles, memories, event hides and notes, a few chim switches | PHP `core()` writers | [server-api.md](server-api.md#change-chims-data) |
| Your own data on an NPC, saved with the game | PHP `npcData()` / `setNpcData()` | [server-api.md](server-api.md#data) |
| Oghma lore your plugin writes while it runs | PHP `core()->oghma()` | [server-api.md](server-api.md#change-chims-data) |
| Settings the player changes on Server Plugins and in the in-game Plugins window | Manifest `settings`: one declaration draws both forms | [layout.md](layout.md#one-declaration-two-forms), [game-api.md](game-api.md#read-a-setting) |
| A page of your own on Server Plugins | Manifest `page` | [server-api.md](server-api.md#pages), [Tutorial 2](tutorials/2-php-and-papyrus.md#5-the-plugin-page) |
| A page of your own in the in-game Plugins window | Manifest `ingame_page` and `window.chimPlugin` | [layout.md](layout.md#ingame_page), [shrine-blessings](examples/shrine-blessings/README.md) |
| A tab in the NPC editor, with per-NPC data | Manifest `npc_tab`, your own routes and `npcData()` | [server-api.md](server-api.md#npc-editor-tab), [author-kit.md](author-kit.md#call-your-routes-from-a-page), [Tutorial 2](tutorials/2-php-and-papyrus.md#6-the-npc-editor-tab) |
| Rewrite NPC reply lines: translation, censoring, a speech style | PHP `dialogue.reply.text` filter | [server-api.md](server-api.md#rewrite-reply-lines), [Tutorial 3](tutorials/3-translation.md) |
| Tell CHIM what happened in your mod, and start automations from it | Manifest `event_types` plus `CHIM_API.SendContextEvent`, and an `event` trigger | [game-api.md](game-api.md#events-and-turns), [Tutorial 1](tutorials/1-content-only.md#6-the-papyrus-bridge) |
| Pass another mod's SKSE mod events to CHIM | Your own Papyrus `RegisterForModEvent` that calls `CHIM_API.SendContextEvent` | [game-api.md](game-api.md#pass-another-mods-events-to-chim) |
| Make an NPC say something when your game script asks | `CHIM_API.RequestTurn` plus a PHP `plugin.turn.requested` filter, or `CHIM_API.CallRoute` to a route that calls `game()->say()` | [server-api.md](server-api.md#make-an-npc-speak-from-the-game) |
| Anything more: own data, routes, pages, workers, hooks | PHP (`entry` and `hooks`) | [server-api.md](server-api.md) |

Content files need no PHP. Start with content, and add PHP only for what content cannot do.

## Version numbers

You need two numbers:

| Number | What you write |
|---|---|
| Plugin API | `"api": "^1.0.0"` in `plugin.json`, as the scaffold writes it. Keep that range. A server whose plugin API is outside the range does not load the plugin. |
| Game API level | 1 now, with every function in [game-api.md](game-api.md). Set `requires.game_api_level` in `plugin.json`, or check `CHIM_API.GetApiLevel()`, only for a function a later level adds. |

Your own `version` in `plugin.json` is your release number. Raise it for every release.

`CHIM_API.GetApiVersion()` returns 1, as in the C++ struct name `ChimApiV1`. It is the interface
number and changes only when the game API breaks.

## Quick start

All commands run in the DwemerDistro WSL distro, where chim lives at `/opt/chim`:

```text
wsl -d DwemerAI4Skyrim3
```

1. **Write the skeleton.** Pick the parts you need (see [author-kit.md](author-kit.md#new)):

   ```text
   php /opt/chim/bin/plugins.php new my-mod --with section,page /mnt/c/Mods
   ```

   This writes `/mnt/c/Mods/my-mod/CHIM/Plugins/my-mod/` with `plugin.json`, an entry class and a page.
   The parts are `section`, `action`, `page`, `npc_tab`, `event`, `worker` and `papyrus`.

2. **Fill in `plugin.json`.** Set `name`, `description`, `version` and `homepage`. Keep the `api`
   range the scaffold wrote. List in `hooks` every hook your code uses.

   A plugin that only ships content skips the PHP steps: copy
   [examples/riverwood-hearth](examples/riverwood-hearth/README.md), change its files, link it
   (step 4) and ship the folder in your mod's `CHIM/Plugins/` ([layout.md](layout.md#the-mod)).

3. **Write the handler.** The entry class registers what the plugin does. This adds one line to
   every NPC prompt:

   ```php
   public function register(PluginRegistrar $registrar): void {
       $context = $registrar->context();
       $registrar->promptSection('my_mod', fn (ContextSectionsPayload $turn): array => [
           (string) $context->setting('prompt_line'),
       ], after: 'world');
   }
   ```

4. **Run it without packing.** Dev mode runs the folder in place, so edits show on the next request:

   ```text
   php /opt/chim/bin/plugins.php link /mnt/c/Mods/my-mod/CHIM/Plugins/my-mod
   ```

   Open **Settings > Tools > Server Plugins** in chim (`<ApiUrl>/ui/configuration?tab=serverplugins`,
   where `<ApiUrl>` is `ApiUrl` in `Data\SKSE\Plugins\chim.ini`). Your plugin is listed as
   **Dev (linked folder)**. **Open** shows your page. Files under `assets/` need
   `php /opt/chim/bin/plugins.php rebuild` after a change ([what reloads](author-kit.md#link-dev-mode)).

5. **Build the mod.** From Windows, `build.ps1` checks the folder with `pack` and copies it into an
   MO2 mod folder:

   ```text
   .\build.ps1 -ModFolder "<MO2 folder>\mods\My Mod"
   ```

   Run `php /opt/chim/bin/plugins.php unlink my-mod`, enable the mod in MO2 and start Skyrim. CHIM
   uploads and enables the plugin on connect.

## Rules that hold everywhere

- **One way per job.** [server-api.md](server-api.md#one-way-per-job) lists it. Nothing else is
  supported.
- **Plugins are trusted.** The server half runs inside chim's PHP process with full access.
- **The id never changes.** A new id is a new plugin with new data.
- **Character ids, not names.** The server API names NPCs by chim character id. Find one with
  `core()->npcs()->byRid()` or `byName()`.
- **Saves rewind.** `saveStore()` and `npcData()` follow saves by themselves. Your own tables do not:
  remove what a loaded save made untrue on `save.loaded`.
- **Never ship `CHIM_API.pex`.** The CHIM mod ships it. Compile against
  [CHIM_API.psc](CHIM_API.psc).

## Names

Each kind of name has its own style. Use these, and the checks never refuse a name.

| Name | Style | Rule | Example |
|---|---|---|---|
| Plugin id and its folder | kebab-case | Lowercase words joined by `-`, at most 56 characters. The folder is named after the id. | `camp-rest` |
| Worker | kebab-case | At most 64 characters | `camp-rest-tidy` |
| Setting | snake_case | Starts with a letter, at most 64 characters | `remember_hours` |
| Event type | snake_case | At most 32 characters; sent as `plugin.<id>.<name>` | `camp_made` → `plugin.camp-rest.camp_made` |
| Event field, event role | snake_case | At most 32 characters; a field is never `text`, a role has no digits | `seat`, `companion` |
| Prompt section, prompt fragment | snake_case | Fragments at most 32 characters, sections 64; never a core section name | `camp_rest_road` |
| Ask, narrator id | snake_case | Asks at most 32 characters, narrators 41 | `share_gossip` |
| Typed action argument | snake_case | At most 32 characters, never `settings` | `duration` |
| PHP action (manifest `actions` key) | PascalCase | Letters, digits and `_`, at most 64. The model writes this name. | `PlayTune` |
| Content action id | snake_case | At most 41 characters. The model sees `<id with - as _>_<id>`. | `heal` → `my_mod_heal` |
| Actor state key | `<id>.<name>` | The name is snake_case, at most 32 characters | `camp-rest.resting` |
| Mod event from the server | `CHIM_Plugin_<snake id>_<name>` | You pass only the snake_case name, at most 32 characters | `CHIM_Plugin_camp_rest_tune_done` |
| World rule id | `<id>.<name>` | Starts with your id and a dot | `my-mod.temple-cleansed` |
| Saved NPC script | Words | 1 to 40 letters, digits, spaces, `_`, `'` or `-`, no dot; runs as `<id>.<name>` | `rest at camp` |
| PHP namespace | PascalCase | From the id; never starts with `Chim\` | `CampRest\` |
| Papyrus script | PascalCase | By custom `<PascalCase id>Chim` | `CampRestChim` |

Names chim derives from the id, such as the database schema `plugin_<snake id>` and the route
`/api/v1/plugin/<id>/`, are in [layout.md](layout.md#names-derived-from-the-id).

## Words used here

| Word | Meaning |
|---|---|
| CHIM | The Skyrim mod: `chim.dll`, its ESP, scripts and in-game windows. |
| Game client | The mod in the game that talks to chim. CHIM's `chim.dll` is `chim`. |
| `chim.dll` | CHIM's SKSE plugin. It hosts `CHIM_API` and talks to the server. |
| chim | The CHIM server, where server halves run. |
| rid | An actor's in-game reference id. The server API uses chim character ids instead. |
| gamets | The game time stamp chim stores with events and memories. |
| Rechat | NPCs talking on among themselves after a line, without the player. |
| Oghma | chim's lore library that NPCs draw knowledge from. |
| Director Mode | Scenes among several NPCs that a Director model plans. |
| BGL | Background Life: NPCs going about their day on their own. |
| Prisma | CHIM's in-game windows, such as Allow and Cancel questions. |
| Automation | A saved NPC script and the trigger that starts it. The assistant's tools say "NPC script" and "trigger". |
