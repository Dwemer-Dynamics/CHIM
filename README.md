<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="assets/readme/chim-title-dark.png">
    <img src="assets/readme/chim-title-light.png" alt="CHIM" height="96">
  </picture>
</p>

<p align="center"><b>AI Framework for Skyrim and Skyrim VR.</b></p>

<p align="center">
  <a href="https://www.nexusmods.com/skyrimspecialedition/mods/126330?tab=files"><img src="https://img.shields.io/badge/Download%20CHIM-Nexus%20Mods-d98f40?style=for-the-badge" alt="Download CHIM on Nexus Mods"></a>
  <a href="https://dwemerdynamics.com/chim/installation/"><img src="https://img.shields.io/badge/Install%20guide-dwemerdynamics.com-555?style=for-the-badge" alt="Install guide"></a>
  <a href="https://discord.gg/NDn9qud2ug"><img src="https://img.shields.io/badge/Discord-Join-5865F2?style=for-the-badge&logo=discord&logoColor=white" alt="Discord"></a>
  <a href="https://www.patreon.com/DwemerDynamics"><img src="https://img.shields.io/badge/Patreon-Support-F96854?style=for-the-badge&logo=patreon&logoColor=white" alt="Patreon"></a>
</p>

<p align="center">
  <a href="https://github.com/Dwemer-Dynamics/DwemerDistro-Installer/releases/latest"><img src="assets/readme/download-dwemerdistro.png" alt="Download DwemerDistro" width="440"></a>
</p>

## What is CHIM?

CHIM is a powerful AI roleplay mod for Skyrim and Skyrim VR. Any NPC can talk with you by voice or text, remember you and act on what you say. They know the world around them and keep living their lives when you are not watching.

- **Every NPC can talk.** Vanilla NPCs, modded NPCs, followers and even creatures, alone or in group conversations.
- **They remember you.** NPCs build memories, diaries and relationships, and change their view of you over time.
- **NPCs act, not just talk.** They can trade, follow, move, fight and start vanilla quests from the conversation.
- **The world keeps living.** With Background Life, NPCs write letters, spread rumors, work and travel when you are elsewhere.
- **Your AI, your rules.** Use OpenRouter or another cloud service, or run a local model in DwemerDistro. Tune it all from the in-game Settings hub.

## Get started

You need Skyrim Special Edition, Anniversary Edition or VR on Windows.

1. **Install [DwemerDistro](https://github.com/Dwemer-Dynamics/DwemerDistro-Installer/releases/latest).** It runs the CHIM server. Follow the [install guide](https://dwemerdynamics.com/chim/installation/) or the [video guide](https://www.youtube.com/watch?v=Sf0m0FIUZuw).
2. **Install the CHIM server.** In the DwemerDistro **Quickstart**, click **Update Distro**, select **CHIM**, click **Install Selected Mods**, then **Continue to Start Server**.
3. **Set up your AI.** On the **Mods** page, click **CHIM Webpage**. In the web Quickstart, paste an [OpenRouter](https://openrouter.ai/) key, pick your voice services and click **Save and Continue**.
4. **Install the required mods.** Follow the [required mods list](https://dwemerdynamics.com/chim/installation/#SkyrimAIAgentModSetup). Skyrim VR has [its own list](https://dwemerdynamics.com/chim/installation/#SkyrimVRRequirements).
5. **Install CHIM and play.** Download the **AIAgent** file from [Nexus Mods](https://www.nexusmods.com/skyrimspecialedition/mods/126330?tab=files), install it with your mod manager near the bottom of your load order, then start Skyrim.

## Help

- [FAQ](https://dwemerdynamics.com/chim/faq/)
- [Log files and debugging](https://dwemerdynamics.com/chim/log-files-and-debugging/)
- [Linux setup](https://dwemerdynamics.com/chim/linux-setup-guide/) and [remote hosting](https://dwemerdynamics.com/chim/remote-hosting-guide/)
- Still stuck? Ask in [Discord](https://discord.gg/NDn9qud2ug).

<details>
<summary><b>For developers</b></summary>

This is the Skyrim client for CHIM: the SKSE plugin and the AIAgent mod. It talks to [HerikaServer](https://github.com/Dwemer-Dynamics/HerikaServer).

### Build and agent guidance

For AI assistants and coding agents, start with [AGENTS.md](AGENTS.md), then the [agent guide](AIAgent/docs/CHIM/agent-guide.md), [building guide](AIAgent/docs/CHIM/building.md), or [custom plugins guide](AIAgent/docs/CHIM/custom-plugins.md). These guides ship in the mod as `docs/CHIM/`; the server has its own [instructions](https://github.com/Dwemer-Dynamics/HerikaServer/blob/unstable/AGENTS.md).

CHIM is the unified monorepo-facing home for the Skyrim client mod assets and the native SKSE plugin that power the CHIM and Herika stack.

This repo replaces the split source-of-truth model that previously lived across:

- `aiagent-aiff` for the client mod, Papyrus, PrismaUI, interface files, and packaged assets
- `HerikaAI-NG` for the native plugin that builds `AIAgent.dll`

### Repository Layout

- `AIAgent/`
  - Former `aiagent-aiff` content.
  - Contains the ESP, Papyrus source and compiled scripts, PrismaUI, interface files, optional patches, SKSE payloads, and packaged client assets.
- `Plugin/`
  - Former `HerikaAI-NG` content.
  - Contains the native C++ plugin sources, CMake presets, build output, and the code that produces `AIAgent.dll`.

### Build and Deploy

For a standalone clone, use the [building guide](AIAgent/docs/CHIM/building.md). The wrapper commands below belong to the maintainer's parent monorepo and are not shipped in this repository.

From the monorepo root:

```powershell
git submodule update --init --recursive
.\scripts\build-chim-plugin.ps1
.\scripts\deploy.ps1
```

`build-chim-plugin.ps1` now builds from `CHIM/Plugin`.

The native plugin uses pinned CommonLibSSE-NG and SkyrimScripting submodules to retain one-DLL support for Skyrim SE, AE, and VR. Skyrim 1.7.104 requires SKSE 2.3.1 and Address Library All in One v13 or newer.

`deploy.ps1` now sources CHIM client assets and Papyrus files from `CHIM/AIAgent`, and sources the plugin build from `CHIM/Plugin`.

Runtime deploy destinations remain the same as before, so local installs and HerikaServer deploys do not need to change.

### Source Of Truth

For CHIM and Herika-related builds and deploys inside this monorepo:

- use `CHIM/AIAgent` instead of `aiagent-aiff`
- use `CHIM/Plugin` instead of `HerikaAI-NG`

The old top-level repos can remain as legacy references during migration, but the active deployment pipeline now targets `CHIM`.

### PR Submissions

Building AI systems is complex, and changes can unintentionally affect other connected systems. Before opening a pull request, follow the repository PR template and make sure the change has been discussed with either `RANGROO` or `tyler.maister` in Discord. When adding new features, prefer making them optional or toggleable where practical.

</details>

## License

See [LICENSE](LICENSE).

<p align="center"><a href="https://dwemerdynamics.com"><sub>A Dwemer Dynamics project</sub></a></p>
