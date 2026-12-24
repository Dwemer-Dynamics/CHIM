# Other games

CHIM serves Skyrim today. The plugin API is shaped so that another game, or another game client for
Skyrim, can use it later without breaking plugins made now. Nothing on this page beyond Skyrim is
implemented yet.

## Words

| Word | Meaning |
|---|---|
| Game | The game a plugin is made for, by key: `skyrim`, `fallout4`. Plugins list theirs in `games`. |
| Game client | The mod in the game that talks to chim. CHIM's `chim.dll` is `chim`. |
| Game profile | chim's constants for one game (`GameProfile` on the server). |

## What is game-neutral

| Piece | Notes |
|---|---|
| `plugin.json` | Every field except those listed under "What is Skyrim's" below. `games` says which games a plugin is for. |
| Server half | PHP, hooks, services, routes, pages, workers and own tables ([server-api.md](server-api.md)). Plugins name NPCs by chim character id, never by game form. |
| Content | Lore, biographies, world rules, prompt fragments, narrators, asks, scripts and triggers ([layout.md](layout.md#content)). |
| Sync | The game sends `game` and `host`; chim refuses a game it does not serve and plugins made for another ([sync.md](sync.md)). |
| Folder | `Data/CHIM/Plugins/<id>/` in every game. |
| C++ table | `ChimApiV1` has form-id entries next to the `RE::` pointer ones, so a game client that does not use CommonLibSSE can offer the same table ([game-api.md](game-api.md#form-id-entries)). |

## What is Skyrim's

| Piece | Skyrim | Doc |
|---|---|---|
| Game half | Papyrus `CHIM_API`, SKSE DLLs, ESPs | [skyrim.md](skyrim.md) |
| `requires.game_files` | `.esp`, `.esm`, `.esl` | [layout.md](layout.md#requires-suggests-and-conflicts) |
| `requires.script_extender` | SKSE plugins | [layout.md](layout.md#requires-suggests-and-conflicts) |
| `load_script`, `game.script` | Papyrus script names | [layout.md](layout.md#load_script) |
| Mod events | `RegisterForModEvent` | [game-api.md](game-api.md#mod-events) |
| Player confirmation | CHIM's Prisma Allow and Cancel prompt | [skyrim.md](skyrim.md#player-confirmation) |

## What a new game needs (planned, not implemented)

1. **A game profile on the server.** A subclass of `GameProfile` next to `SkyrimProfile`, added to
   `GameProfile::profileFor()`: the player's form, the main game file for form examples, the calls an
   NPC script uses for "sees the player" and "in combat", the calls scripts may never make, the
   child-race test, the calendar and the game's name in messages. The server's `config.inc.php` then
   sets `'game' => '<key>'`.
2. **A game client.** It scans `Data/CHIM/Plugins/`, sends the sync with its own `game` and `host`,
   checks `requires.game_files` and `requires.script_extender` against what the game loaded, and
   answers chim's pushes (actions, turns, letters, mod events) with its own forms, such as the note a
   letter is written on.
3. **Natives for the game's script language.** The same functions as `CHIM_API`, with the game's own
   types.
4. **A mod-event mapping.** Fallout 4, for example, would deliver CHIM's mod events through its own
   script events (`CustomEvent`) with an F4SE plugin as the native side. Names and arguments stay
   those of [game-api.md](game-api.md#mod-events).
5. **Docs.** A page like [skyrim.md](skyrim.md) for the new game.

A plugin made for several games lists them all in `games` and keeps one server half; each game's
half ships in that game's mod.
