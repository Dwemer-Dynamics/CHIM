<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="assets/readme/chim-title-dark.png">
    <img src="assets/readme/chim-title-light.png" alt="CHIM" height="96">
  </picture>
</p>

<p align="center"><b>AI Framework for Skyrim.</b></p>

<p align="center">
  <a href="https://github.com/Dwemer-Dynamics/CHIM/releases"><img src="https://img.shields.io/github/v/release/Dwemer-Dynamics/CHIM?include_prereleases&style=for-the-badge&label=Download%20CHIM&color=d98f40" alt="Download CHIM"></a>
  <a href="https://discord.gg/NDn9qud2ug"><img src="https://img.shields.io/badge/Discord-Join-5865F2?style=for-the-badge&logo=discord&logoColor=white" alt="Discord"></a>
  <a href="https://www.patreon.com/DwemerDynamics"><img src="https://img.shields.io/badge/Patreon-Support-F96854?style=for-the-badge&logo=patreon&logoColor=white" alt="Patreon"></a>
</p>

<p align="center">
  <a href="https://github.com/Dwemer-Dynamics/DwemerDistro-Installer/releases/latest"><img src="assets/readme/download-dwemerdistro.png" alt="Download DwemerDistro" width="440"></a>
</p>

> [!IMPORTANT]
> **Updating from CHIM 4.0.2 Beta?** Back up your saves, database and settings, then update both the server and the game client. You can keep your current playthrough.
>
> **First install or switching from CHIM (Legacy)?** Disable CHIM (Legacy) / AIAgent and start a new game with an empty CHIM database. Legacy and development saves are unsupported. If you used CHIM (Legacy), back up and clear the `CHIM/FaceSlots` folder beside the SKSE folder under My Games.

## What is CHIM?

CHIM is an AI roleplay mod for Skyrim. NPCs talk with you by voice or text, remember what happened and act on what you say. They keep living their lives when you are not watching.

- **NPCs talk.** Type in the chat, or use push-to-talk or open mic. Talk to one NPC or a group of up to three.
- **They remember you.** NPCs keep memories and diaries, and their feelings about you change over time.
- **NPCs act, not just talk.** They can follow you, wait, sit, trade, take a bounty and more, from the conversation.
- **The world keeps living.** With Background Life, NPCs think, write diaries and letters, and go about their day when you are elsewhere.
- **Make your own characters.** Create new NPCs in game, or turn an item into an NPC.
- **Your AI, your rules.** Use OpenRouter, tune everything in CHIM Settings in game or in the server pages, and add server plugins.

## Get started

You need Skyrim Special Edition or Anniversary Edition 1.6.1170 on Windows. Skyrim VR loads but is untested.

1. **Install [DwemerDistro](https://github.com/Dwemer-Dynamics/DwemerDistro-Installer/releases/latest).** It runs the CHIM server. In the launcher, pick **CHIM** on the **Beta** branch.
2. **Set up your AI.** Open the CHIM server page. In **Quickstart**, click **Connect OpenRouter**, paste an [OpenRouter](https://openrouter.ai/) key and click **Save Setup**.
3. **Install the required mods:** SKSE64, Address Library for SKSE Plugins, Magelight UI 1.9.2+ (or PrismaUI) and SkyUI. The full list, with the optional mods, is in [BETA.md](BETA.md#requirements).
4. **Install CHIM.** Download the latest beta from [Releases](https://github.com/Dwemer-Dynamics/CHIM/releases) and install it as a new mod with MO2 or Vortex. Never merge it into a CHIM (Legacy) mod folder.
5. **Play.** Start a new game. If the server runs on another machine, set **ApiUrl** in CHIM Settings.

## Help

- [Beta notes](BETA.md): settings file, two-machine setups, updates, known issues and uninstall.
- Still stuck? Ask in [Discord](https://discord.gg/NDn9qud2ug).

<details>
<summary><b>For developers</b></summary>

This repository holds both halves of CHIM: the Skyrim game plugin in `client/` and the server in `server/`.

For AI assistants and coding agents, start with [AGENTS.md](AGENTS.md).

CHIM is an AI Framework for Skyrim. This repository holds both halves:

| Folder | Holds |
| --- | --- |
| [`client/`](client/) | The SKSE game plugin (`chim.dll`), its Papyrus scripts, `CHIM.esp`, `chim.ini` and build files. Start with [client/README.md](client/README.md). |
| [`server/`](server/) | The PHP server the plugin talks to, served at `http://<host>:8100/chim/`. Start with [server/README.md](server/README.md). |

The [CHIM port map](server/install.txt) reserves TCP 8100 through 8109. The game and browser use 8100, including `/chim/ws`. The WebSocket backend (8101) and notification API (8102) stay internal. Ports 8103 through 8109 are reserved for future CHIM services.

Each folder has its own `AGENTS.md` (or `AGENT.md`), coding standards and `.gitignore`. DwemerDistro installs only `server/` into the WSL server.

Client and server change together: a plugin change that needs a new server route lands in the same pull request.

Beta notes are in [BETA.md](BETA.md).

</details>

## Shout-Out: SKQE

CHIM is built on [SKQE, the Skyrim Query Engine](https://github.com/cecell/skyrim-query-engine) by cecell, and it is awesome.

- **Inside CHIM:** SKQE reads your load order's navmeshes and load doors, so Background Life NPCs can find their way around Skyrim.
- **Behind every release:** its checker, `skqe-w`, inspects `CHIM.esp` and the Papyrus scripts before we ship, so problems are caught before they reach your game.

If you make Skyrim mods, give it a look.

## License

CHIM, both `client/` and `server/`, is licensed under the GNU General Public License, version 3. See [LICENSE](LICENSE).
Authors are listed in [CREDITS.md](CREDITS.md). Third-party work is listed in
[client/THIRD_PARTY_NOTICES.md](client/THIRD_PARTY_NOTICES.md) and [server/THIRD_PARTY_NOTICES.md](server/THIRD_PARTY_NOTICES.md).

<p align="center"><a href="https://dwemerdynamics.com"><sub>A Dwemer Dynamics project</sub></a></p>
