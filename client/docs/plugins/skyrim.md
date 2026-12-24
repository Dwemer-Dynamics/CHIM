# Skyrim plugins

Everything on this page is Skyrim's: the mod's game files, Papyrus, SKSE and the scaffold. The core
docs ([layout.md](layout.md), [server-api.md](server-api.md), [sync.md](sync.md)) hold for any game.

A Skyrim plugin needs no `games` field: a manifest without it is made for `["skyrim"]`.

## The mod

A Skyrim plugin is one MO2 or Vortex mod. Its server half is a folder in `Data/CHIM/Plugins/<id>/`;
its game half is an ESP, Papyrus scripts or an SKSE DLL ([layout.md](layout.md#the-mod)).

| Piece | Where | Doc |
|---|---|---|
| ESP, ESM or ESL | `Data/` | Name the ones you need in `requires.game_files` ([layout.md](layout.md#requires-suggests-and-conflicts)). |
| Papyrus scripts | `Data/Scripts/` | Compile against [CHIM_API.psc](CHIM_API.psc); never ship `CHIM_API.pex` ([game-api.md](game-api.md)). |
| SKSE DLL | `Data/SKSE/Plugins/` | Include [CHIM_API.h](CHIM_API.h) ([game-api.md](game-api.md#c-api)). Name SKSE plugins you need in `requires.script_extender`. |

## Requirements the game checks

| Key | Skyrim meaning |
|---|---|
| `requires.game_files` | `.esp`, `.esm` and `.esl` files that must be loaded. |
| `requires.script_extender` | SKSE plugins that must be loaded, by the names SKSE reports. |
| `requires.game_api_level` | The lowest `CHIM_API.GetApiLevel()`. |

## Game half

| You want | Use | Doc |
|---|---|---|
| Send events, ask for turns, confirm with the player | `CHIM_API` Papyrus natives | [game-api.md](game-api.md) |
| Run an action in game | `game.script` with `OnChimAction` | [game-api.md](game-api.md#actions-run-in-game) |
| NPC actions without PHP | `content.actions` plus your script | [actions.md](actions.md) |
| A script that runs on every load | `load_script` | [layout.md](layout.md#load_script) |
| Hear chim's happenings | `game_events` mod events | [layout.md](layout.md#game_events), [game-api.md](game-api.md#mod-events) |
| An SKSE DLL instead of Papyrus | `ChimApiV1`, by `RE::Actor*` or by form id | [game-api.md](game-api.md#c-api) |

`CHIM_Ready` carries the game client id `chim` in `strArg`, so a script can tell CHIM apart from
other game clients.

## Player confirmation

The player sees CHIM's Allow and Cancel prompt (a Prisma window) before an action runs:

| Where | Value that asks first | Value that does not |
|---|---|---|
| PHP actions in `plugin.json` and content actions in `content.actions` | `ask` | `none` |

## Scaffold and build

`php bin/plugins.php new … --with papyrus` writes a Papyrus script, and `build.ps1` copies the plugin
into an MO2 mod folder and can compile the scripts ([author-kit.md](author-kit.md#new),
[author-kit.md](author-kit.md#buildps1)).
