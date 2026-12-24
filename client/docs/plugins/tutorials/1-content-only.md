# Tutorial 1: a content-only plugin

You build **Camp Rest**: camp lore, a line of prompt text, and an automation. When the player makes
camp, their companion sits on a camp seat, says a word, rests for an hour and stands up.

The plugin has no PHP. The only code is a tiny Papyrus bridge in your own mod. The finished files are
in [examples/camp-rest](../examples/camp-rest/README.md).

You need:

- CHIM with its server in the DwemerDistro WSL distro (`DwemerAI4Skyrim3`), where chim lives at `/opt/chim`.
- The Creation Kit, for your ESP and the Papyrus compiler.
- Mod Organizer 2 (MO2).

## 1. Make the folder

The plugin id is `camp-rest`. The folder must have the same name.

```text
CampRest/                              your mod, anywhere on Windows, such as C:\Mods\CampRest
  CHIM/Plugins/camp-rest/
    plugin.json
    assets/lore.json
    assets/prompt_fragments.json
    assets/prompt/camp_rest_road.md
    assets/scripts.json
    assets/triggers.json
  Scripts/Source/CampRestChim.psc
  CampRest.esp                         made in the Creation Kit
```

## 2. Write plugin.json

```json
{
  "$schema": "https://raw.githubusercontent.com/Dwemer-Dynamics/CHIM/dev/client/docs/plugins/plugin.schema.json",
  "id": "camp-rest",
  "name": "Camp Rest",
  "version": "1.0.0",
  "description": "Camp lore, a prompt note about life on the road, and a companion who sits down when the player makes camp.",
  "api": "^1.0",
  "requires": {
    "game_files": ["CampRest.esp"]
  },
  "event_types": {
    "camp_made": {
      "description": "The player made camp, and a companion should sit down to rest.",
      "fields": {
        "seat": {"type": "integer", "required": true, "description": "Form id of the seat the companion sits on."}
      },
      "roles": ["companion"],
      "visible_to_npcs": true,
      "lifetime_hours": 8
    }
  },
  "content": {
    "lore": "assets/lore.json",
    "prompt_fragments": "assets/prompt_fragments.json",
    "scripts": "assets/scripts.json",
    "triggers": "assets/triggers.json"
  }
}
```

- `event_types.camp_made` declares the event your bridge sends. Its full name is
  `plugin.camp-rest.camp_made`. CHIM refuses an event type the manifest does not declare.
- `roles` names the actors the event carries. Here it carries one: the `companion`.
- `fields.seat` is the seat's form id, a whole number.
- `requires.game_files` keeps the plugin off when `CampRest.esp` is not loaded.

Every field is in [layout.md](../layout.md).

## 3. Add lore

`assets/lore.json` adds one Oghma article. NPCs who know the topic can draw on it.

```json
{"articles": [
  {"topic": "camp_rest_road_camps",
   "basic_text": "Travellers in Skyrim make camp by the road at dusk: a fire, a bedroll and a stool or log to sit on. Bandits rarely attack a camp with a fire burning and a sword at hand.",
   "basic_tags": "common"}
]}
```

- A topic is lowercase letters, digits, `_`, `'` and `-`. Start it with your plugin's name so it
  never meets another mod's topic.
- `basic_tags` says who knows it. `common` means everyone.

## 4. Add prompt text

`assets/prompt_fragments.json` adds a short section to NPC prompts, after the `world` section:

```json
{"fragments": [
  {"id": "camp_rest_road", "anchor": "world", "file": "assets/prompt/camp_rest_road.md"}
]}
```

`assets/prompt/camp_rest_road.md`:

```markdown
{{player}} travels the roads of Skyrim and often makes camp in the wild. {{npc}} knows camp life:
keeping the fire small, taking turns on watch and resting while they can.
```

- `{{npc}}`, `{{player}}` and `{{location}}` are the only placeholders.
- At most 1,200 characters. Without `kinds`, the fragment goes into the player's own talk, Rechat
  and plugin turns ([layout.md](../layout.md#prompt-fragments)).
- Players can change the wording in **Settings > Tools > Prompts Manager**.

## 5. Add the automation

An automation is a saved NPC script plus the trigger that starts it.

`assets/scripts.json`:

```json
{"scripts": [
  {"name": "rest at camp", "description": "A companion sits on the camp seat, says a word, rests an hour and stands up.",
   "params": [
     {"name": "who", "type": "actor", "default": {"role": "follower"}},
     {"name": "seat", "type": "form", "default": "CampRest.esp:0x000D62"}],
   "program": [
     {"type": "sit", "actor": {"param": "who"}, "furniture": {"param": "seat"}},
     {"type": "say", "actor": {"param": "who"}, "mode": "improvise", "text": "Say one short thing about resting at camp."},
     {"type": "wait", "minutes": 60},
     {"type": "stand", "actor": {"param": "who"}}]}
]}
```

- `sit` walks the NPC to the furniture and sits it down. The seat must be furniture with a free
  **sitting** marker: a chair, bench, stool or camp seat. A campfire or a bedroll is not a seat, and
  `sit` fails on it (`not_seated`).
- The NPC stays seated, also while it talks, until `stand` or the end of the script.
- `wait` with `minutes` counts game minutes.
- Every parameter needs a `default`. CHIM checks the program with the defaults when it reads the
  plugin. The trigger below fills in the real values.

`assets/triggers.json`:

```json
{"triggers": [
  {"script": "rest at camp", "event": "event",
   "filter": {"type": "plugin.camp-rest.camp_made"},
   "args": {"who": "{{actor.companion}}", "seat": "{{seat}}"},
   "cooldown_minutes": 60}
]}
```

- `"event": "event"` fires when a context event of that `type` is recorded. This needs the
  **`trigger_events`** capability: the server's way of saying it can start automations from any
  context event. Every CHIM server with plugin API 1.0 has it; you can see it in
  `GET /api/v1/health` under `plugin_api.capabilities`. You declare nothing for it.
- `{{actor.companion}}` is the event's actor with the role `companion`. Alone in an actor argument it
  is that exact NPC, so two NPCs with one name stay apart.
- `{{seat}}` is the event's `seat` field. A form parameter takes a whole form id number as it is.
- `cooldown_minutes` stops it firing again within a game hour.

Shapes, nodes and every trigger are in [automations.md](../automations.md).

## 6. The Papyrus bridge

A content file cannot hear your ESP. Skyrim has no "made camp" event either: your mod decides what
making camp means. So your mod tells CHIM, with one call to `CHIM_API.SendContextEvent`.

`Scripts/Source/CampRestChim.psc`:

```papyrus
Scriptname CampRestChim Hidden
{Game half of Camp Rest: tells CHIM the player made camp. Call CampMade from your own camp code.}

; Records the context event plugin.camp-rest.camp_made, which starts the "rest at camp" automation.
; akCompanion sits on akSeat: furniture with a free sitting marker (a chair, bench, stool or camp seat, not a
; campfire or bedroll), loaded near the player. Returns True when sent; a refusal is logged on the server as
; plugin_event_refused.
Bool Function CampMade(Actor akCompanion, ObjectReference akSeat) Global
    If !akCompanion || !akSeat
        Return False
    EndIf
    Actor[] actors = new Actor[1]
    actors[0] = akCompanion
    String[] roles = new String[1]
    roles[0] = "companion"
    String text = "The player made camp, and " + akCompanion.GetDisplayName() + " sat down to rest."
    Return CHIM_API.SendContextEvent("plugin.camp-rest.camp_made", actors, roles, "{\"text\":\"" + text + "\",\"seat\":" + akSeat.GetFormID() + "}")
EndFunction
```

- `actors` and `roles` have the same length. The role must be one of the event's `roles`.
- The payload is JSON with a `text`, plus the declared fields. A name with a `"` in it would break
  the JSON, so keep names you build in plain.

Call it from your own camp code. For example, a quest script that places a camp stool:

```papyrus
Scriptname MyCampSetup extends Quest

Furniture Property CampStool Auto
ReferenceAlias Property Companion Auto

Function MakeCamp()
    ObjectReference stool = Game.GetPlayer().PlaceAtMe(CampStool)
    CampRestChim.CampMade(Companion.GetActorReference(), stool)
EndFunction
```

Compile both against `CHIM_API.psc` ([where to get it](../author-kit.md#get-the-api-files)):

```text
"<Skyrim>\Papyrus Compiler\PapyrusCompiler.exe" Scripts\Source\CampRestChim.psc -f=TESV_Papyrus_Flags.flg -i="Scripts\Source;<CHIM mod folder>\Source\Scripts;<Skyrim>\Data\Scripts\Source;<Skyrim>\Data\Source\Scripts" -o=Scripts
```

Never ship `CHIM_API.pex`. CHIM ships it.

## 7. Check the folder

In the WSL distro:

```text
wsl -d DwemerAI4Skyrim3
php /opt/chim/bin/plugins.php pack /mnt/c/Mods/CampRest/CHIM/Plugins/camp-rest
```

`pack` reads the folder the way the game will. It prints the file list and a JSON line. A problem
fails it with the reason. `"warnings": []` means all is well.

## 8. Run it in dev mode

```text
php /opt/chim/bin/plugins.php link /mnt/c/Mods/CampRest/CHIM/Plugins/camp-rest
```

chim now runs the plugin from your folder. What reloads while it is linked:

| You change | It shows |
|---|---|
| `plugin.json` | On the next request. chim links the folder again by itself. |
| A file under `assets/` (lore, prompt fragments, scripts, triggers, asks, narrators, bios, world rules, content actions) | Only after `php /opt/chim/bin/plugins.php rebuild`, or `link` again. chim reads these files once, when it links. |
| A `.php` file | On the next request |
| A `.psc` script | After you compile it and load a save |

A prompt fragment whose wording a player changed in the Prompts Manager keeps that wording. **Reset**
there brings back your file's text.

## 9. Install it in MO2

1. In MO2, make an empty mod: **Create empty mod**, named `Camp Rest`.
2. Copy into that mod folder: the `CHIM` folder, `Scripts\CampRestChim.pex` (and your caller's
   `.pex`) into `Scripts\`, and `CampRest.esp`.
3. Tick the mod in MO2's left pane and `CampRest.esp` in the right pane.
4. Stop dev mode, so the game's copy runs: `php /opt/chim/bin/plugins.php unlink camp-rest`.
5. Start Skyrim through SKSE in MO2. When the game connects, CHIM uploads the plugin and turns it on.

## 10. Check it is on

Open **Settings > Tools > Server Plugins** in CHIM's web page. The address is the `ApiUrl` from
`Data\SKSE\Plugins\chim.ini` plus `/ui/configuration?tab=serverplugins`, such as
`http://192.168.1.20:8100/chim/ui/configuration?tab=serverplugins`. Use the server's own address
from any machine on your network.

- The card says **Enabled**. If it says you switched it off, switch it on.
- **Problems** lists anything wrong with the folder.
- **Settings > Tools > Automations** (filter **From plugins**) shows the trigger. You can switch it
  off or run the script there.

## 11. Test it and read the logs

Have a follower with you, make camp, and watch the companion sit down.

| Log | Where | Look for |
|---|---|---|
| chim's log | `/opt/chim-runtime/log/php-errors.log` in WSL, or the **Application** view of Server Logs (`<ApiUrl>/ui/?section=control&tab=srvlogs`) | `[Plugins]` lines, `plugin_event_refused plugin=camp-rest`, `npc_trigger_skipped` with the reason, `plugin_trigger_skipped plugin=camp-rest` (a shipped trigger that names an NPC or place this playthrough does not know yet; it is tried again at the next sync or save load) |
| `chim.dll` log | `Documents\My Games\Skyrim Special Edition\SKSE\chim.log` (`Skyrim VR` or `Skyrim Special Edition GOG` for those games) | `plugin_scanned id=camp-rest`, `plugin_sync_done` |
| Papyrus log | `Documents\My Games\Skyrim Special Edition\Logs\Script\Papyrus.0.log`, with `bEnableLogging=1` under `[Papyrus]` in `Skyrim.ini` | Errors in your scripts |

In WSL:

```text
grep -E 'camp-rest|npc_trigger|plugin_trigger|\[Plugins\]' /opt/chim-runtime/log/php-errors.log | tail -20
```

The trigger's **Recent runs** on the Automations page also says when it started or why it was skipped.

Next: [Tutorial 2](2-php-and-papyrus.md) adds PHP, an action with arguments and an NPC editor tab.
