# Skyrim VR

What `chim.dll` does on Skyrim VR 1.4.15 (SKSEVR), what it needs there, and what stays off. Nothing in
this guide replaces a headset test. For each candidate, use the
[VR release checklist](#vr-release-checklist). See [Not verified](#not-verified) for the limits of the offline checks.

## How VR is told apart

CommonLibSSE-NG is built with SE, AE and VR enabled, so one `chim.dll` loads on all three (its
`SKSEPlugin_Query` export is what SKSEVR asks for). `REL::Module::IsVR()` is the runtime switch.

On VR, every Address Library ID is looked up in the VR Address Library (`Data/SKSE/Plugins/version-1-4-15-0.csv`,
installed by the player), which maps SE IDs to VR addresses. An ID missing from that file stops the game
at the first use. CommonLib's own IDs were checked against the public VR database
(`alandtse/skyrim_vr_address_library`, `database.csv`): only three are missing
(`Actor::GetWarmthRating` 25834, the non-VR branch of `InventoryChanges::GetArmorInSlot` 15873, and the
AE-only `BSShaderTextureSet::Create` 107172), and this plugin calls none of them. The plugin's own IDs that
can run on VR are listed below with their VR status.

## What changes

| Feature | Before | Now on VR | What it needs |
| --- | --- | --- | --- |
| Player update hook | 1.6.1170 only | Installed on VR 1.4.15 | `PlayerCharacter` table slot 0xAF (0xAD on SE/AE) holding SE ID 39375. The verified VR slot holds 0x1406BEC10, the VR address of 39375. VR uses the input fallback for an occupied slot. Desktop can chain an existing hook. |
| Open mic, companion comments, combat barks, bound game calls, Toast release, narrator welcome, book readings, random and bored lines | Off on VR (no player update) | On | The player update hook or the VR input fallback. Each feature's own runtime gate still applies. |
| Smart Wait | Refused on VR | Offered | The hook, and `ToggleOpenSleepWaitMenu` (SE 51618, bit-identical in VR) and `CanSleepWait` (SE 39371). |
| Toast | Not offered on VR | Offered | `AIProcess::SetupSpecialIdle` (38290) and `Actor::CanUseIdle` (36224), both bit-identical in VR. |
| Named gestures | Skipped on VR | Played | The same two idle calls. |
| Player voice for menu choices | Refused on VR | Installed | `DialogueMenu` table slot 0x01 holding SE ID 50613. Read offline: slot 0x01 holds 0x1408A1870, the VR address of 50613. `MenuTopicManager` (514959) is in the VR database. |
| Pick up item | Not offered on VR | Offered | The nearby-item scan, which leaves out what the player holds (below). |
| Take held item | Not offered on VR | Offered when HIGGS is installed | The object in a VR hand (below). |
| Aimed-at reference (NPC keys, chat target, status HUD, NPC and settings pages, Item NPCs, Interact, spell targets) | Left controller only | Right controller, then headset, then left controller | `skyrim/Crosshair` (below). |

### The held object on VR

SE/AE keep one grab-key hold for the player (`PlayerCharacter::GetGrabbedRef`); CommonLib returns
nothing for it on VR, because VR holds objects in hands. Nearly every VR player who picks objects up does
it with HIGGS, which publishes a mod API for other plugins. `skyrim/PlayerGrab` asks HIGGS for it once at
`kPostPostLoad` (SKSE message `0xF9279A57` to the plugin `HIGGS`, revision 1) and reads
`GetGrabbedObject(isLeft)`, slot 8 of that API, which has kept its place since the API was published.
The reference is trusted only through its handle. Without HIGGS, nothing is held on VR: the held-item flag
is never sent, and the log says `vr_hands_unavailable reason=higgs_not_loaded`.

Take held item never pulls an object out of a HIGGS hand. When the NPC arrives and the item is still in
the hand, the player sees `Let go of <item> for <NPC>.`; the player update checks the hands, and the
take runs as usual once the hand lets go. After 8 seconds still holding it, the take ends as
`still_held`. A new line, the NPC leaving, combat or a load ends the wait, as they end a take.

Hold one distinct object to offer it. Two hands on the same object count as one.
With different objects in each hand, both remain visible to dialogue but neither is
offered for transfer. For voice, the same object must be the only one held at the
start of the take and when the request is prepared. Switching hands is fine.

### The aimed-at reference on VR

`CrosshairPickData` on VR keeps one target per device in the place of the flat game's three handles:
left controller at +0x04, right controller at +0x08 and headset at +0x0C. CommonLibSSE-NG exposes them as
`target[VR_DEVICE]`. `Crosshair::target` reads the right controller first, then the headset, then the left
controller on VR, and `target[0]` on SE/AE. No other field of that object is read.

## Orders and transactions on VR 1.4.15

Companion orders and schedules check the VR reference-alias functions (24523 and 24522) against
their function boundaries and register saves. Older VR libraries omit 24522, so clear uses its fixed
1.4.15 offset. Background Life does not opt into these VR helpers.
Trading, gold gifts, room rental and carriage or ferry hire use the native Yes/Cancel menu on VR.
Action and arrest questions use Skyrim's own menu even without a web overlay. Cancel comes first,
then Confirm for actions, or Submit and Resist for arrests. A choice within 400 ms of queuing cancels.
The message factory, interface strings and queue IDs must match the VR build. A refusal never grants permission.
If a question expires or is withdrawn, Skyrim may still display its box. A late answer has no effect.

In the headset, check every button with the overlay disabled. Repeat with the overlay enabled.
Try a load, a menu interruption and an action left open past 60 seconds. Check that stale answers do nothing.

Headset checks still needed: follow, wait, sit, sleep, release and a scheduled task across a load.
Check Yes and Cancel for each transaction, including cancellation by a load before answering.

## What stays off on VR, and why

- **Background vision, perception images and NPC-initiated Use Soul Gaze.** Only explicit
  player requests can capture the VR mirror.
- **Background Life local map capture.** It reads the flat renderer's local map target. Unchanged.
- **Better Facial Animations.** Its API reports VR as unsupported; the built-in lip sync's VR profile is used.
- **Other features pinned to 1.6.1170:** container item events, quest journal reads, quest milestones and
  objective comments, nearby equipped items, faction and spell reads. These check the bytes of the
  functions they call on 1.6.1170 and refuse any other runtime, VR included. Each would need the same
  byte check against SkyrimVR.exe before it is allowed there. This is the same as on SE 1.5.97.
- **Prisma UI views (chat, menus, pages).** These need the Prisma UI mod, which is built for the flat game;
  whether it draws in a headset is not known here. Push-to-talk and open mic do not need it.
## Microphone setup

Open Voice & Audio in the CHIM MCM. Refresh devices after connecting a headset.
Voice input selects the push-to-talk device and fallback for open mic. A separate open mic
device in CHIM Settings takes priority. Windows default follows the system recording device.
An explicitly chosen microphone stays selected while disconnected. Reconnect retries the
open mic stream and refreshes the list. Push-to-talk opens the chosen device for every take.
Test microphone shows the local peak for five seconds. No test audio is sent.
Select Calibrate open mic, then close the menu and follow the notifications.

With a supported proximity sensor, removing the headset suspends open mic and
discards unfinished speech. Three consecutive worn readings resume normal listening
unless manually muted or otherwise paused. Missing readings cannot clear an existing
headset pause. Headsets without sensor support still need manual mute.

NPC speech follows the default audio output. On VR, CHIM retries a failed output
every two seconds. Interrupted or missed lines do not automatically replay.
Check removal during speech, manual mute across removal, standby and a change
of audio output in a headset.

## Voice targeting

In Controls, choose Automatic (dominant hand, headset, other hand), Headset, Right hand,
Left hand or Conversation focus. Restart after changing these settings. An eligible actor
on another device can still answer when the preferred device points at scenery.
Focus falls back to the last accepted voice partner before searching for the nearest NPC.
A new load, connection or cell ends focus. A selected group limits who can answer.
During recording and transcription, the wrist shows the same initial listener and
additional group count as the optional notice. It resumes live targeting afterward. A spoken name
can still change the recipient. Object conversations and non-voice controls keep their own rules.

## Controller feedback

In Controls, enable haptics and choose pulse strength and hand. Restart after changing these options.
A short pulse means the microphone captured samples, two light pulses mean submission and three
mean recording failed. Cancel gives a longer pulse. Mute descends and unmute ascends.
Two strong pulses signal a question. A handover pulses the holding hand.
Open mic does not pulse for each utterance. Feedback requires a connected controller and the
game's OpenVR interface. Missing feedback never blocks the action.

## VR Status

VR Controls contains the headset bindings and preferences. VR Status reads the current runtime,
update path, integrations, microphone and initial listener. Refresh after changing devices.
Controller tests request a pulse on the chosen side. Verify the result by touch.
The microphone test stays local. Recognition shows the last known open mic configuration.

## Optional quick actions

The installer offers the preset as **Spell Wheel VR Preset (VR Only)** in its VR Controls step.
Install it alongside Spell Wheel VR. Keep the game focused and enable menu orbs. The preset reserves F13 through F23.
Check other mods for conflicts. An explicit CHIM binding takes priority over the corresponding orb.
Select Voice Chat twice to record and send. Cancel Reply discards a recording. Halt requires confirmation.
Reinstall without the preset and restart to disable it. VRIK is independent.

## Controller gestures

With the optional CHIM MCM and VRIK installed, assign CHIM actions in the VRIK gesture menu.
Voice Chat starts a recording and the next gesture submits it. Keep the game focused.
A bound push-to-talk button still uses hold and release. Open Mic requests listening for this session
if no button is bound, subject to the server settings. Repeat to mute or unmute.
Cancel Reply discards a take or stops the reply and associated pending actions. It can also
be bound separately in Controls. Halt AI Actions asks before stopping established orders.
Activate NPC, Interact, Chat, Menu, HUD and Narrator use existing CHIM commands.
Disable Gestures under [VR] and restart to ignore gesture events. No gestures are assigned automatically.

## Controls and voice setup

Bind push-to-talk in the MCM with a controller button. Open Utilities from the CHIM menu.
On VR 1.4.15, if another plugin owns the player update slot, CHIM leaves it alone. Look for
`player_update_hook_refused reason=slot_mismatch` followed by `player_update_fallback_installed source=vr_input`.
The first line names the module containing the slot address when available. A trampoline can show as `unknown`.

The fallback runs CHIM's player services once per input batch, including empty batches, after queued work.
Gameplay polling waits through pauses and loading screens. Without the VR input pump, update-dependent
features stay off. The fallback does not apply to unsupported runtimes or a failed hook write.

Background keyboard shortcuts are off by default. To use them when the desktop window
is unfocused, set `BackgroundKeyboard=1` under `[VR]` in `chim.ini`. A bound key can
then trigger CHIM, including recording, while typing in another program.

On a large load order the MCM can register before its pages appear. Let initialization
finish, then close and reopen the menu. Use **CHIM → Status → Export Game Voices**
to send available samples to your CHIM server without opening a headset overlay.
Wait for the final notification, then use TTS Studio to prepare voices. An existing
matching Inworld voice can be linked on first use without exporting a sample.

## Server

VR uses the same server as the desktop game. The server is told the same flags and objects on every runtime: `held_item` is still
`{rid, name}`, and the hand is only logged by the plugin.

## VR release checklist

Before each release, copy this record into the release PR or test notes. Use the candidate build
in a headset with controllers and a disposable save. Record **Pass**, **Fail** or **Not run** for
each row. For failures, include the steps and a log excerpt or recording. For skipped checks,
note what was missing. A build or log alone cannot confirm what the player saw or heard.

- Date and tester:
- Client build or commit and server version:
- VR runtime, headset and controllers:
- Modlist or profile, overlay state and save:

| Check | What to verify | Result | Evidence or notes |
| --- | --- | --- | --- |
| Main menu | Start the game. The menu appears and responds to controller input without freezing. | Not run | |
| Load | Load the test save. CHIM initializes and connects to the server. | Not run | |
| Conversation | Speak to an NPC. Listen in the headset for an audible reply that answers what you said. | Not run | |
| Companion orders | Ask an eligible companion to follow, then wait. Observe both changes in game. | Not run | |
| Action prompt | Read the question in the headset. Choose Cancel, then Confirm on a new prompt. Only the confirmed action runs, once. | Not run | |
| Trading | Cancel a purchase, then approve a new one. Check both gold and inventory. Only the approved trade changes them, once. | Not run | |
| Reload | After a confirmed action, reload the test save. Check that no old prompt returns and no action repeats. | Not run | |
| Normal update | Check for `player_update_hook_installed` without a fallback in the same session. | Not run | |
| Conflicting plugin | Run the steps below with a plugin that occupies the update slot. Record its name and the fallback log lines. | Not run | |

For the conflict run, look for `player_update_hook_refused reason=slot_mismatch` followed by
`player_update_fallback_installed source=vr_input`. Repeat a companion order and a confirmed trade.
With controllers idle, speak through open mic and listen for one reply. Pause, resume and reload.
Check that no action repeats. If the conflict cannot be reproduced, leave that row **Not run**.

## Not verified

Checked offline only: the two table slots above against
SkyrimVR.exe 1.4.15.0, and the Address Library IDs against the public VR database (not the copy a player
installs). Not checked: that the hooks fire, that HIGGS answers and reports hands as expected, that idles
play, that the menu voice reads the VR menu's list, the headset/controller target order, and every
feature that now runs from the player update on VR.

## VR Interface

Native subtitles remain the default. Directional adds the speaker and headset-relative
left, right or behind hints at line start. Disable names if the renderer adds them.
Size, background, placement and timing remain with the native subtitle renderer.
Test subtitles in VR Status runs locally for four seconds after closing the menu.
Check two NPCs, ambient dialogue, narration, interruption and save reload together.

## Wrist display

Opt in under VR Interface. Choose glance or always visible, then restart. Automatic uses
the non-dominant controller. Look down at the raised controller with its top facing you.
The display reads local voice state, the current target and server connection. Thinking
indicates a pending narrator turn. The normal HUD remains usable without overlay support.
Check both controller roles, tracking loss, menus, wheel clearance and reload in a headset.

The wrist shows **Waiting** after the server accepts a normal typed or spoken turn.
It uses the server's chosen responder when available. The wait ends on a reply,
cancellation, refusal, loss of the actor or connection, a load or the 45-second timeout.
**Speaking** shows the NPC linked to the playing audio. Unidentified audio shows **Voice**.

## Experimental gestures

Both switches start off under **VR Controls**. Restart after changing them.
They work independently of the wrist display. Stay still and face one nearby NPC.

- **Head Gestures** allows one silent response within 20 seconds of the start of an NPC's
  reply to you. After speech stops, nod twice or shake your head twice and look back at them.
- **Wave to Greet** needs HIGGS to check that both hands are empty. Raise one controller
  near eye level, hold briefly, then wave twice while looking at the NPC. Allow 30 seconds
  between greetings.

CHIM sends a short observation only when a gesture completes. Tracking samples stay local.
Gestures cannot press confirmation buttons. Menus, combat, recording, speech and a change
of target interrupt recognition. Headset accuracy and accidental triggers still need testing.

## Manual VR vision

Bind Soulgaze in Controls and keep the game window visible and focused. With Soulgaze
Gestures on, tap to store the current location, double-tap for a portrait, or hold
for an NPC comment. With gestures off, a press asks for a comment. The VRIK action
**CHIM Describe Scene** also asks for a comment. Open Chat from Spell Wheel VR to
use the existing capture buttons. The preset already uses every key from F13 to F23.
Unbinding Soulgaze disables these actions.

Scene and location requests send one image of Skyrim VR's own single-eye mirror
to the configured vision server. Anything drawn in the game window, including HUD
elements, may be visible. Gallery retention follows server settings. No monitor or
headset compositor is captured. A missing mirror setting, a mode other than 0 or 1,
a blank frame or a change of subject prevents the upload. Portraits are separate.

Headset checks still needed include both eye modes, orientation, overlays, dark scenes,
focus loss, a load during capture and compatibility with alternate VR runtimes.

## Character portraits

Install Phantasm separately for isolated head-and-shoulders portraits. Bind Soulgaze,
look at a managed NPC and double-tap with Soulgaze Gestures enabled, or use Update
Targeted NPC Portrait in chat. The existing vision connector describes the still.
Image storage follows the server gallery setting. Existing authored and locked
descriptions stay protected. VR does not display a live portrait texture.

Without the renderer, desktop retains window capture and VR declines the portrait.
A failed render never switches to a screenshot mid-request.
