# Sample: Riverwood Hearth

A content-only plugin: a `plugin.json` and files under `assets/`, with no PHP, on plugin API 1.0.
Copy it to start your own.

```text
CHIM/Plugins/riverwood-hearth/
  plugin.json
  assets/prompt_fragments.json     one prompt fragment
  assets/prompt/riverwood_life.md  its text
  assets/asks.json                 one question for the decision model
  assets/asks/share_gossip.md      its prompt
  assets/scripts.json              two NPC scripts
  assets/triggers.json             the triggers that start them
```

## What it does

- **Prompt fragment:** while the player is in Riverwood, NPC prompts get a short note about village
  life after the `world` section ([layout.md](../../layout.md#prompt-fragments)).
- **Ask:** `share_gossip` asks CHIM's decision model whether an NPC would share gossip, yes or no. A
  game script calls it; nothing else does:

  ```papyrus
  CHIM_API.Ask("riverwood-hearth", "share_gossip", "{\"npc\": \"Gerdur\"}", "gossip-1")
  ```

  The answer comes back as the mod event `CHIM_AskAnswered`
  ([game-api.md](../../game-api.md#plugin-routes-and-asks)).
- **Automations:** when the player enters Riverwood, at most once a game day, the `welcome` script has
  Gerdur greet the player, and `home again` has the player's follower (`{"role": "follower"}`) walk up
  and say a word about the village. Without a follower nearby that run is skipped. Players see them on
  **Settings > Tools > Automations** (filter **From plugins**), where they can switch a trigger off or
  run a script.

Try it on a save that has already been to Riverwood and met Gerdur. The triggers name Riverwood and
Gerdur, so in a playthrough that does not know them yet they are not added: chim's log has
`plugin_trigger_skipped plugin=riverwood-hearth` with the reason. They are tried again at the next sync
or save load, once the playthrough knows the place and the NPC.

## Install

Put the `CHIM` folder in an MO2 or Vortex mod and start the game. CHIM uploads and enables the plugin
on connect. To try it without the game, link it in dev mode
([author-kit.md](../../author-kit.md#link-dev-mode)):

```text
php /opt/chim/bin/plugins.php link /mnt/c/<path>/riverwood-hearth/CHIM/Plugins/riverwood-hearth
```
