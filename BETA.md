# CHIM 4 Beta

> **Updating from CHIM 4.0.2 Beta?** Back up your saves, database and settings, then update both the server and the game client. You can keep your current playthrough.
>
> **First install or switching from CHIM (Legacy)?** Disable CHIM (Legacy) / AIAgent and start a new game with an empty CHIM database. Legacy and development saves are unsupported.

## What This Is

- CHIM is a new mod. It is not an update of CHIM (Legacy).
- It has two parts: the game plugin (Skyrim) and the CHIM server.
- This is a beta. Expect bugs, and back up your saves and database.

## Requirements

### Game

| Requirement | Required or Optional | What it does |
|---|---|---|
| Skyrim SE/AE 1.6.1170 | Required | The tested game version. Other versions are not supported. |
| SKSE64 (for 1.6.1170) | Required | Loads the CHIM plugin. |
| Address Library for SKSE Plugins | Required | Lets the plugin find game code. |
| Magelight UI 1.9.2+ **or** PrismaUI | Required (one of the two) | Draws every CHIM window. Without one, no CHIM window opens. Magelight UI is preferred: 1.10+ adds screen-reader support, 1.11+ adds the mod launcher, and only Magelight shows the loading-screen and main-menu panels. |
| SkyUI | Required | Shows the CHIM MCM. Every setting is also in CHIM Settings in game. |
| Phantasm | Optional | Automatic player and NPC portraits and outfit cards. |
| Better Facial Animations | Optional | Better facial animation (off by default, flat screen only). |
| DCMF | Optional | Line emotions on faces (off by default). Remove mfgfix.dll if you use it. |
| Animation Injector | Optional | Named gestures. |
| PapyrusUtil SE | Optional | Holds the NPC still during the vampire feed action. |

### Skyrim VR (Loads, Untested)

| Requirement | Required or Optional | What it does |
|---|---|---|
| Skyrim VR 1.4.15 | Required for VR | The VR game version. |
| SKSEVR | Required for VR | Loads the CHIM plugin. |
| VR Address Library | Required for VR | Lets the plugin find game code. |
| HIGGS | Optional | Take a held item, Wave to Greet. |
| VRIK | Optional | Gesture actions. |
| Spell Wheel VR + the "Spell Wheel VR Preset (VR Only)" installer option | Optional | CHIM actions on the spell wheel. |

### Server

| Requirement | Required or Optional | What it does |
|---|---|---|
| DwemerDistro, with CHIM on the Beta branch | Required (or a manual server) | Installs and runs the CHIM server. |
| Manual server: Debian 13, PHP 8.4+, PostgreSQL + pgvector, Apache 2.4+, Composer, ffmpeg | Required only without DwemerDistro | See [server/install.txt](server/install.txt). |
| OpenRouter API key | Required | All default dialogue, background, decision and vision models use OpenRouter. No key, no NPC dialogue. |
| MiniMe v2 | Optional | Better memory recall. Without it, recall uses text search. |
| Text to speech (audio.cpp/PocketTTS by default, or xtts, OmniVoice, Inworld, Cartesia, Deepgram) | Optional | NPC voices. Without it, replies show as timed text with lip sync. |
| Speech to text (Parakeet by default, or LocalWhisper, Deepgram, Inworld, OpenAI) | Optional | Push-to-talk and open mic. Typed chat works without it. |
| ACE-Step | Optional | Bard songs. |

## Install

1. Install or update DwemerDistro, then pick **CHIM** on the **Beta** branch in the launcher.
2. Disable or remove CHIM (Legacy) / AIAgent in your mod manager. Both MCMs are named CHIM and some
   files clash.
3. Install the CHIM ZIP as a new mod with MO2 or Vortex, and choose a theme. Never merge it into a
   legacy mod folder.
4. Start a new game.
5. If the server runs on another machine, set ApiUrl in CHIM Settings (see below).

### Manual Server Install

Use this instead of step 1 if you do not use DwemerDistro. Follow
[server/install.txt](server/install.txt) on a Debian 13 server.

## Settings File

- The game ZIP has no `chim.ini`. CHIM writes it the first time the game starts.
- After an update, CHIM adds new settings to it. It never changes your values.
- MO2: the file appears in the **Overwrite** folder. You can move it into its own mod, such as
  **CHIM Settings** (keep the path `SKSE/Plugins/chim.ini`).
- Vortex or manual install: `Data/SKSE/Plugins/chim.ini` in the game folder.
- The CHIM MCM and CHIM Settings in game save their changes to this file.

## Game PC and Server on Different Machines

Set the server address (`ApiUrl`) in CHIM Settings in game, or in `chim.ini` on the game PC:

```ini
[Connection]
ApiUrl=http://<server LAN IP>:8100/chim
```

Open the server UI from any browser at `http://<server LAN IP>:8100/chim/ui/`.

Anyone who can reach port 8100 has full control of CHIM. They can change any setting, use the API
keys saved in it and install server plugins, which run code on the server. Expose the port only on
a trusted network, bound and firewalled in the web server (see section 9 of
[server/install.txt](server/install.txt)).

## Updates

- Back up the database first.
- DwemerDistro: update CHIM from the launcher. It stays on the Beta branch and updates the
  database for you.
- Manual server: install the new server files by hand, then run `php bin/migrate.php` from the
  server folder.
- Game: install the new game ZIP over the CHIM mod.
- Coming from an earlier beta that installed `chim.ini` inside the CHIM mod folder? Move that
  file into its own mod (or MO2's Overwrite folder) first, so the update cannot replace it.

## Known Issues

- Skyrim VR is untested.
- CHIM does not detect a CHIM (Legacy) install yet. Remove it yourself.

## Support

Ask in the Dwemer Dynamics Discord: https://discord.gg/NDn9qud2ug

## Uninstall or Roll Back

1. Disable the CHIM mod in MO2 or Vortex.
2. Stop or uninstall CHIM in the DwemerDistro launcher (or stop the CHIM server services on a
   manual server).
3. Restore your database backup if needed.
4. Re-enable CHIM (Legacy) if you want it back.

Saves made with CHIM may report missing `CHIM.esp` records.

## Licence

GPL-3.0. See [LICENSE](LICENSE).
