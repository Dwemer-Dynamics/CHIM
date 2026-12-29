# CHIM (SKSE plugin)

See [character asset packs](docs/character-assets/README.md) for the working Trail Trader outfit, the face template and instructions for importing inventory through Items.

Ask a [bard](../server/managers/Bard/README.md) for a song in normal typed or voice dialogue.

`chim.dll` is a 64-bit SKSE plugin for Skyrim built on CommonLibSSE-NG. The project is being
rebuilt from scratch. Source layout:

| Folder | Holds |
| --- | --- |
| `src/plugin.cpp` | Entry point: starts the modules in order |
| `src/core/` | Code shared by the whole plugin: settings (`chim.ini`), the log and `AgentRegistry` (known NPCs) |
| `src/audio/` | Voice playback: `AudioManager` (XAudio2 on its own thread) and `WavData`; `Microphone` (WASAPI recording for push-to-talk) |
| `src/net/` | Server communication: `ApiClient` (HTTP API) and `ServerSocket` (WebSocket) |
| `src/ui/` | Web page views, drawn by Magelight UI when it is installed (1.9.2 or later) and otherwise by PrismaUI, through `UiHost`: `ChatView` (the chat window), `UtilitiesView` (tools such as the voice export, [docs/design/voice-export.md](docs/design/voice-export.md), and the location export, [docs/design/location-export.md](docs/design/location-export.md)), `MasterMenuView` (the CHIM menu, opened from the title of the chat or of the Utilities window) and the PrismaUI SDK header |
| `src/skyrim/` | Game engine integration: `GameEvents` holds every event subscription, `Papyrus` the native functions offered to scripts (`papyrus/Source/CHIM_Functions.psc`) |
| `src/features/` | One folder per feature, such as `references/ReferenceResolver` (plugin manifest and `rid`) , `npcs/NpcRegistration`, `saves/SaveState` , `context/ContextEvents`, `speech/SpeakerManager` (with `LipSync`) , `voices/VoiceExport`, `locations/LocationExport` and `factions/FactionExport` ([docs/design/faction-export.md](docs/design/faction-export.md)) |

Qualified runtimes: Skyrim 1.6.1170 and Skyrim VR 1.4.15 (with the VR Address Library). What runs on VR, what it
needs (HIGGS for held objects) and what stays off there is in [docs/design/vr.md](docs/design/vr.md).

Threads: only `src/skyrim/` and the features it calls touch engine objects, on the game thread.
Network work runs on the `ApiClient` and `ServerSocket` worker threads.

Open the CHIM menu by selecting the title in Chat or Utilities (mouse or keyboard), or with
`[Menu] ToggleKey` in `chim.ini` (unbound by default). It offers Chat, Interact, Create Character,
Item NPC, Diaries, Background Life, Custom Location, Utilities, Server Home (the server home page
in the in-game browser), Plugins, the Recent Context switch for the passive Context Window and the
Info HUD switch (On or Off; `[Menu] ShowInfoHud` turns it on at startup). **Player** and
**Settings** sit in its header, and the footer shows the plugin version. A compact tip beside the
control under the mouse or with keyboard focus repeats the footer help in the CHIM menu and
Utilities. Escape closes to gameplay. `[Chat] ContextKey` (unbound by default)
shows or hides the Context Window during play. The Chat and Utilities shortcuts still open their
own windows.

A tap of `[Menu] ToggleKey` while looking at an NPC opens the NPC wheel instead: a ring of that
NPC's actions (Talk, Interact, Write Diary, Other, Background Life and Profile) around a card with
their name, portrait and CHIM state. For a living NPC whose AI is off, **Activate** replaces
**Talk** at the top. Select it to enable CHIM and return to the game. Once activation succeeds,
open the wheel again to talk.
Select **Write Diary** to send that character's profile and recent dialogue to the diary model
and return to the game. Read the result in **Diaries**. This works independently of Auto Diary
and reuses an entry for the same conversation.
**Other** opens a second wheel for the same NPC. **Wait Here** and **Follow Me** give the same
orders as chat. **Update NPC** queues a forced dynamic profile refresh even with few new events.
It still respects locked and disabled profiles. **Back** or Escape returns to the main wheel.
Holding the key for 0.3 seconds or more always opens the full menu, and the wheel's All CHIM options button switches to it. VR keeps the
full menu.

- [Daily NPC schedules](docs/design/npc-schedule.md)
- [NPC voice playback indoors and outdoors](docs/design/speech.md)
- Build and deploy: [docs/build-and-deploy.md](docs/build-and-deploy.md).
- [Bounded Rechat](docs/design/bounded-rechat.md).
- Choosing up to three NPCs in the chat for a group conversation: [docs/design/group-conversations.md](docs/design/group-conversations.md).
- [Post-combat companion comments](docs/design/companion-comments.md).
- Turning one item into a real NPC with Make this an NPC: [docs/design/object-npcs.md](docs/design/object-npcs.md).
- What the NPC is doing, who is around and how the player looks, sent with every request that asks an NPC to speak: [docs/design/scene-observation.md](docs/design/scene-observation.md).
- Follow, Wait, Sit and Release orders for the NPC the player speaks to, with their records and limits: [docs/design/companion-orders.md](docs/design/companion-orders.md).
- Two-step inspect, look-around, own-inventory check, companion-order outcomes, and the optional Add Bounty or Pay Bounty comment, when a direct line asks and the action message opts in: [docs/design/dialogue-actions.md](docs/design/dialogue-actions.md).
- Load-scoped Papyrus plugin actions and the unconnected player entry that can start one of them: [docs/design/plugin-actions.md](docs/design/plugin-actions.md).
- Buying one item from the NPC the player speaks to, after a Yes/Cancel box: [docs/design/confirmed-trading.md](docs/design/confirmed-trading.md).
- CHIM status displays and the purchase dialog: [docs/design/prisma-overlays.md](docs/design/prisma-overlays.md).
- The shared look of the CHIM pages and how to make a theme pack: [docs/design/prisma-themes.md](docs/design/prisma-themes.md).
- Push-to-talk speech input: [docs/design/push-to-talk.md](docs/design/push-to-talk.md).
- One named gesture on an ordinary NPC reply: [docs/design/named-gestures.md](docs/design/named-gestures.md).
- Health, stamina and magicka sent with a player line: [docs/design/condition-snapshot.md](docs/design/condition-snapshot.md).
- The server build and protocol check behind `getChimServerVersion()`: [docs/design/server-version-handshake.md](docs/design/server-version-handshake.md).
- Watched quest stages and deaths reported for the server's dynamic lore: [docs/design/quest-milestones.md](docs/design/quest-milestones.md).
- Putting an item from the inventory straight into the player's hands (`[Inventory] GrabKey`, prototype): [docs/design/inventory-grab.md](docs/design/inventory-grab.md).
- Bard songs (design draft): [docs/design/bard-songs.md](docs/design/bard-songs.md).

Save and load sessions: each load or new game starts a new local load epoch (`core/LoadEpoch`) and,
once the load is set up, a new random `session_id` (`saves/SaveState`). The chat and NPC registration
are ready at once; nothing waits for a server answer. Starting the new epoch withdraws every queued
request of the old game, stops its speech and push-to-talk take, and drops late answers of the old
game. `save/created` and `save/loaded` are plain messages sent in order with `type`,
`playthrough_id`, `gamets` and the `session_id` (a save made before any session sends none); the
plugin never waits for them or reads them back. One exception: when the `save/loaded` of the game
being played, or a new game's `save/created`, cannot reach the server at all (server down), it is
sent again when the server link comes back, before anything else the reconnect sends
(`save_state_resend` in the log). Any other lost save message (an error answer, a full queue, a later
`save/created`) is not replayed, so the server's timeline can stay behind the game until a later save
or load is delivered.

Every save and every load also sends an optional `player` object: the character's `name`, the race
display name (`race`), `level`, the current location's display name (`location`) and the SKSE save
name (`save_file`). Text is cut to 64, 64, 128 and 256 bytes on a UTF-8 boundary, and a value that
cannot be read is left out. The `save/created` sent at the start of a new game has none, because the
character is only named in character creation; the first save after that carries it. It carries
`"new_game": true` instead, so the server records no save point for a save that does not exist. After a
successful `save/loaded` the game shows "Continuing <name>" ("your game" when the name is unknown).
A save without a stored playthrough ID (made before playthrough IDs existed, or a test save made
without the plugin) gets an ID made from its save file name (`playthrough_from_save` in the log), so
loading the same save file again, even after the game restarts, keeps one playthrough.


A load that rewinds at least `timeline.rollback_prompt_days` in-game days (server setting, default 1)
is archived by the server as another timeline before it answers; the `save/loaded` (or `save/created`)
answer then carries a `rollback` object. Once the game world is clear, `saves/RollbackPrompt` asks
"You went back N days. X events and Y memories happened after this save. Keep them as another
timeline, or delete them?" in the confirmation dialog (or the game's message box when the dialog
cannot open) and posts Keep or Delete to `POST /api/v1/save/rollback-decision`. Later, a closed or an
ignored question sends nothing: the archive stays pending, which keeps it, and can be answered on the
Control Panel (Playthrough Management > Other timelines). See `docs/design/prisma-overlays.md`.

`dialogue.request` and `npc.add` carry the `session_id` of the session the work began in, copied when
the line was typed, push-to-talk started or the NPC was sent, never replaced by a later session. The
server echoes it in every `dialogue.result` (player lines, NPC and narrator replies) and in every
`npc.add.result`. The plugin drops a result whose `session_id` is not the session of the epoch it was
fetched or received in, before anything is spoken, shown, reported or stored. A dialogue line is never
resent.

Each `npc.add` attempt also carries a new random top-level `request_id` (a lowercase UUID), and the
NPC keeps only the `request_id` of its last attempt. The server requires it and echoes it exactly,
top-level, in every `npc.add.result`, also a `rejected` or `failed` one. A result or HTTP answer is
applied only while its `session_id` and `request_id` are both the NPC's last attempt, so an older
attempt, or the request of an earlier run-time (FF) actor that used the same FormID, never changes the
newer one, including its manual activation notice. A result without a valid `request_id` is ignored.
An `npc.add` that the request queue refused, or one withdrawn before it was sent, never reached the
server; it is sent again when the session starts or the socket reconnects, with its `previous_name` if
it was a rename. An `npc.add` that was sent but whose outcome is unknown (no answer, a 5xx, or a
result lost while the socket was down) is not sent again automatically: the server may already have
applied it. Its own late result still settles it, and the manual activation key sends a new request.
An HTTP 4xx answer or a `rejected` or `failed` result is final for that NPC this session, unless the
player activates it manually.

A typed line stays in the chat box until the plugin reports it was queued for the server (not that the
server answered); a line refused because no session is ready, nobody can listen or the queue is full
is kept with a status line and is only sent again when the player presses Send. Each line has a page
id and a growing request number, so a repeated or late line is never sent twice; if its outcome was
lost, reopening the chat asks for it again without resending. The chat page must be the matching CHIM
version (it is checked before the chat opens).

The `message_available` WebSocket frame itself carries no session: the message is fetched for the
session ready when the frame arrives, and its payload's `session_id` decides. Server `rpc.request`
calls (`actor.inventory.get` with `{plugin, refid}` or `{rid}`) carry no session either; they read the
game being played when they run and are refused with `not_in_game` if a load started meanwhile.

Client and server must be updated together: this client needs a chim server that requires and echoes
`session_id` and the `npc.add` `request_id` (the chim #38 change, which removed
`GET /api/v1/save/state`, `GET /api/v1/npc/receipt` and the guarded save and registration bodies).
- New client with an older server: `dialogue.request` is refused with `409 origin_required` (the
  player is told to update both), and `npc.add.result` without `session_id` or `request_id` is
  ignored, so NPCs stay unregistered. Save messages may be refused on a database that used guarded saves.
- Older client with the new server: the older client waits for `GET /api/v1/save/state`, which no
  longer exists, so it never becomes ready and sends no dialogue.

Not verified in game or against a live server.

## CHIM windows

CHIM prefers Magelight UI 1.9.2 or newer and falls back to PrismaUI. Install either one.
With Magelight UI 1.11.0 or newer, choose CHIM from the mod launcher (Page Up by default).
Existing hotkeys and the title buttons still work when the launcher is disabled.

On a flat display with Magelight UI main-menu support enabled, open CHIM from the launcher
or press the configured menu key at the title screen. The connection panel checks the running
server's API, reports its version and socket status, and lets you save new API or socket
addresses. Check again tests the current connection. Restart the game to use saved changes.
When a connection fails with `Failed to write connection`, CHIM tests the network inside Skyrim.
If a program loaded into the game (a game booster, per-game VPN, overlay, antivirus game protection
or Steam emulator) blocks it, the connection warning says so and names the module when it can.
`chim.log` records the result as `network_self_test`.
Character, playthrough and gameplay controls remain available only in the game.

With Magelight UI 1.10 or newer and a listening screen reader, CHIM announces the chat target,
incoming NPC lines in visible chat or Recent Context, NPC profiles, diary pages and connection
or settings problems. Use Up and Down or Home and End on menu buttons and diary authors.
Enter selects the focused author. The keys still edit text normally in address fields.

On supported flat-screen loading screens, a small passive CHIM panel shows the socket state
when loading began and whether plugins were syncing or a session was starting or ready.
It needs loading-screen pages and the page thread enabled. It disappears when loading ends.
PrismaUI keeps the existing windows without this overlay.

- On a flat display, use the left stick to move the cursor and the bottom face button to click.
  The CHIM menu, Settings, Utilities, Diaries and Background Life start with directional navigation
  when the page helper is available. Click the right stick to switch between directional or key input
  and the cursor. The highlighted control has a gold outline in directional mode. Confirmations start with
  directional selection on the safe choice. The right face button backs out.
  If the host cannot use the controller, Interact and confirmations keep their previous fallback.
- In VR, use existing controller bindings to open windows. Interactive panels recenter on focus.
  The Info HUD follows your head. Recent Context shares the interactive chat view.
  To toggle the CHIM menu with left Grip plus left stick click, set `MenuChord=1` under `[VR]`
  in chim.ini before starting the game. For chat use right Grip plus right stick click
  (`ChatChord=1`). For Utilities use left Grip plus X (`UtilitiesChord=1`). All three are opt-in.
  Under the same section, `PanelDistance` (0.6 to 3 metres), `PanelOffset` (-0.5 to 0.5 metres
  vertically) and `PanelScale` (0.5 to 1.5 times the usual width) apply to interactive panels.
  Defaults are 1.2, 0 and 1. Set `PlaceAtGaze=1` to place panels where you look on focus
  and keep them there until reopened. Leave it at 0 for gentle follow. Restart after editing.
- Magelight UI can play opening and closing sounds, tint the pointer and theme the VR keyboard.
  Confirmation questions are announced when a screen reader is listening. The flat-screen menu
  can paint before first use. A display resize updates the scale and HUD bounds without reopening pages.
  A failed document gets one reload attempt. Reopen the window to try your action again.
  If the renderer shuts down, restart the game to restore the UI.
- On flat displays the initial scale is 125% at 1440p and 175% at 2160p when the width permits.
  The passive Info HUD occupies a narrow strip at the top right.
- With player updates or input dispatch available, Diaries, Background Life and the server browser can sleep after one minute hidden,
  Utilities after two and Settings after three. Opening a sleeping page waits up to five seconds
  for a compatible document. Escape cancels the pending opening. Exports continue while hidden.

## Conversation continuity

Every typed or push-to-talk line still starts its own cancellable `chain_id`. It also carries a
`conversation_id` (a lowercase UUID) that groups the lines of one ordinary player conversation, so
the server can rank the earlier exchanges of that conversation higher in the NPC's history.
`DialogueRequests::sendTo` keeps the ID on the game thread, in memory only, for the current load
session (local epoch and `session_id`), WebSocket connection epoch and player cell. A load, new game,
reconnect or cell change starts a new conversation; there is no idle timeout and nothing is saved.
With no connection or cell, or off the game thread, the line is sent without one. Soulgaze scenes,
narrator turns and companion comments never carry it. A Rechat follow-up inherits the root line's ID
on the server; the plugin does not send it with `dialogue.rechat`. An older server ignores the field.

Not verified in game or against a live server.

## Soulgaze

Set a free DirectInput keyboard code in the local `chim.ini`. The default is disabled, and
`Key=0` also disables the chat window's Soulgaze menu.

```ini
[Soulgaze]
Key=34
Gestures=1
```

With `Gestures=1` (the default) the key works by gesture:

| Gesture | What it does |
| --- | --- |
| Tap | Stores a look of your current location (the chat menu's Capture Visual Description). |
| Double-tap (within 0.35 s) | Stores a look of the NPC under your crosshair (Update Targeted NPC Portrait). |
| Hold (0.7 s) | The NPC who would answer now comments on the scene, as described below. |

A tap acts 0.35 s after release, once no second press came. Stored looks are listed, edited, locked
and forgotten on the server's Roleplay > Soulgaze page. With `Gestures=0` every press describes the
scene at once, as before.

With a ready Skyrim SE/AE session, look toward a nearby CHIM NPC and hold the key (or press it once
with `Gestures=0`). The client sends one JPEG from the foreground Skyrim window to the configured chim
vision connector. Skyrim's own interface (HUD, compass, crosshair, subtitles: what the console's
`tm` toggles) is hidden for about a fifth of a second around the capture and comes back by itself;
this applies to the Soulgaze key, the chat menu captures and the Use Soul Gaze action. If you had
already hidden it with `tm`, it stays hidden. When the actor renderer is unavailable, an NPC portrait
capture (double-tap or Update Targeted NPC Portrait) also narrows the field of view to 60 for that moment (as `fov 60` did in the
original plugin) so the NPC fills more of the frame, then puts your own field of view back; a
field of view already at or below 60 is left alone. Other overlays (Steam, ENB, other mods' windows) can
still appear in that frame. Use windowed or borderless mode and close any overlays you do not want
to share.

When the actor renderer is available, automatic NPC portraits, refreshes and targeted Soulgaze
captures take a headshot and a full-body picture together. In the server's **Settings → World & Lore →
Portrait Appearance**, use **NPC Portrait Style** to show **Headshot** (default) or **Full Body**.
The next portrait load uses the selected picture. Refresh an older single portrait to get both.
Appearance descriptions use the headshot in either style. Player and item pictures are unchanged.

With accelerated Magelight UI, an NPC portrait accepted by the gallery also supplies a
192 × 256 local texture. The next chat with that target, Diaries, Background Life and NPC
cards and profiles use the captured portrait. Up to eight recent portraits stay in memory
until a load or revert. There is no continuous camera feed or extra capture. PrismaUI,
older servers and unavailable textures retain the existing gallery or race art where provided.
The screenshot stays in memory on the client. The NPC comments on the scene through
normal dialogue and voice delivery. Loading, changing the target or cell before the
description returns, and cancelling the turn discard the pending client result.

## Player profile and portraits

Open **Player** beside **Settings** in the CHIM menu header. Character, Voice & dialogue and Diary
share the web Player editor in the in-game browser. **My diary** in Diaries goes straight to
the Diary tab. The editor opens the loaded playthrough. Saving a biography, appearance, speech
style or sharing preference affects that character. Voice settings apply across playthroughs.

With Phantasm and the existing `[Vision] AutoPortraits` switch enabled, CHIM checks the
player's race, face, hair and visible equipment during gameplay. A changed look gets ten seconds
to settle. An unchanged save keeps its picture. Closing the character editor also triggers an update. Some
cosmetic overlays are invisible to these checks. Use **Refresh portrait** after changing one,
then return to gameplay. A manual request works with automatic updates off. Combat, menus,
a pause and another capture defer it. The game checks the server for requests every 20 seconds.

The game composites Phantasm's still over the same sky as NPC portraits. No screenshot or
vision model is needed. If Phantasm is unavailable, a gallery selection or saved picture still
works. **Gallery** pins a picture until **Restore automatic**. **Save a copy** keeps a separate
picture in Soulgaze uploads. **Describe appearance** sends a picture to the configured vision
provider only after confirmation. Review the result, use it in the draft and save the character
to keep it. This optional action can incur provider charges.

## Use Soul Gaze action

Off unless both the local permission and the connected server allow it. This does not change the
Soulgaze key above, and it does not change `[Vision] Background`.

```ini
[Vision]
UseSoulGaze=1
```

The default in `chim.ini` is `UseSoulGaze=0`. On an original typed or spoken line, while the server
health capability `use_soulgaze` is the JSON boolean `true`, the plugin sends `"use_soulgaze": 1`
and freezes the listener handle, the listener cell, the player cell, the load and the chain. Rechat
and every other request leave the flag off. The server's `dialogue.action` must come back with
`result.use_soulgaze` set to the JSON boolean `true`. The plugin then takes one Skyrim window frame
with the same capture the Soulgaze key uses, and posts it to `/api/v1/vision/describe` with
`X-Chim-Vision-Mode: soulgaze_action` plus the action, session, chain, playthrough and listener
headers. The same handle, cells, load, chain and permission are checked again before the frame,
immediately before the upload, and before the action receipt is applied. Push-to-talk, loading, a
menu, or a newer direct line cancels it. The returned description queues one bound scene response.

VR is unchanged: there is still no proven headset capture. The original CHIM VR path used the game
screenshot rather than the HD swap-chain hook, and that hook was not installed in VR. This plugin
does not guess those renderer offsets and does not capture the desktop or a monitor.

Not verified in game or against a live server.

## Background vision

Off by default. With both switches on, the plugin sends a frame of the game window now and
then, so the server can describe what NPCs and places look like and use that text in later
replies without waiting for an image call.

```ini
[Vision]
Background=1
```

The server must also have `vision.background.enabled` on and a default vision connector; the plugin asks it
(`GET /api/v1/vision/policy`) when a game is ready and every 10 minutes. An older server
without that route keeps it off.

Every 5 seconds the game thread checks whether a frame may be taken: a game is ready, the window
is in front, no menu, CHIM window or loading screen is open, the game is not paused or frozen, the
player's movement and looking controls are enabled (scripted fades and cutscenes take them away),
the free camera is off, the player is not in combat, neither the player nor the camera has moved or
turned for 10 seconds, and the current cell was entered more than 10 seconds ago. Any menu opening
cancels a frame in flight, and a server answer that background vision is off or has no connector
stops further frames until the policy is read again. The subject is the nearest registered NPC within 600 units that was not yet
described this session, otherwise the current location. The frame lists the registered NPCs in
the camera's view with a clear line of sight (at most 8). One frame at a time; a Soulgaze press
cancels a frame in flight and Soulgaze always goes first. The plugin follows the server's
interval and caps, and the server enforces them again.

Arrivals: when the player enters a location not yet done this session, the place gets one frame
4 seconds after the arrival and the last cell change, before any NPC. The player may be moving;
every other check above still applies. The frame skips the interval (the server skips it too for
a place with no look yet) but keeps the hourly and session caps and any wait the last answer
asked for. A place the server already has a fresh look of answers `fresh` and is not sent to a
provider.

The frame is the whole window. Skyrim's interface is hidden for a moment while it is taken, as
for a Soulgaze key press. It stays in memory, is sent once and is never written to disk. Not
available in VR.

Not verified in game or against a live server.

## Book summary

While a book, note or letter is open, press the chat key. Instead of opening the chat, the NPC who
would answer a typed line (the one under the crosshair, or else the nearest one) summarizes the book.
The plugin sends `dialogue/observe` with `input_mode: "book_summary"` and `book_summary.rid`, the
book's runtime FormID; the server reads the text it stored when the book menu opened. The summary is
heard while the book stays open. A refusal (no game ready, nobody near, a server that does not know
the book) shows as a notification or in the chat log. Needs a chim server with book summaries.

Not verified in game or against a live server.

See [NPC spell awareness](docs/npc-spell-awareness.md) for the direct dialogue spell capture and rollout order.
See [Guard bounty awareness](docs/guard-bounty-awareness.md) for typed guard dialogue and its rollout order.

## Player respeech presentation

Ordinary typed and voice requests advertise player_presentation_receipt: 1.
When a server returns a marked player_line, DialogueResults correlates the
report with the originating load epoch, session, request, chain and message.
SpeakerManager reports audio backend completion and subtitle dispatch
separately through the existing dialogue.spoken route. A missing or uncertain
observation stays unknown. The original player entry remains the only chat
row for the marked rendering. This does not change ordinary NPC or legacy
player playback reporting. Server settings control whether a rewrite is
requested, and Player TTS remains independent.

### Optional dialogue audio

Voice is optional for NPC replies, Rechat, companion comments, book reading, narrators
and Item NPCs. Missing or failed audio uses timed text while preserving the same
input, actor, reading-chain, session and load cancellation checks. The speaker's mouth
still moves during timed text, with lip sync spread over the text's reading time. Long private replies
are paged in the HUD cue, at most 160 bytes per page and split at word boundaries; with audio the pages
follow the audio's progress, and audio longer than 30 seconds is replaced by timed text pages. Text completion is distinct from confirmed audio
output; it does not create voice-sample or relationship audio evidence. The matching server
must also support text fallback for companion comments, books and private replies.
