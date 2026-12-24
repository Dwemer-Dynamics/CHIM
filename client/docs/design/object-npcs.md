# Object NPCs

Aim at one item, such as a skull on a table, and open the CHIM menu (or cast the **Make this an NPC** power, which opens it there). Under **Make this an NPC**, choose the item from the list, type a name and a short bio, optionally pick a voice or tick **Private**, then press **Make this an NPC**. The list offers the aimed item first, then up to 24 named items within about 15 m that pass the same binding rules, nearest first; items already object NPCs are left out. The item becomes a real NPC: the server registers it like any NPC, it hears the player and the events around it, other NPCs know it is there, and it builds memories across saves.

An object NPC is public, like any NPC, unless it is made **Private** (see below).

## Talking to it

- **Typed chat:** while the object is under the crosshair, held, or was the object the chat opened on, a typed line goes to it before any actor. The chat header names it.
- **Push-to-talk:** a press while the object is under the crosshair or held chooses it. Looking away afterwards does not matter; the line is sent while the same object is still within hearing or held.
- **Naming it:** see "Untargeted speech" below. Say "Skull, what do you know?" without aiming at anything, and the object can be chosen like a nearby NPC.
- **Nobody else near:** when no NPC can answer, a typed or spoken line goes to the nearest object NPC within hearing (or held). The chat header then names it.
- **Voice:** the reply plays from the object's position. While the player holds it, it plays from the player. The subtitle reads `Name: text`, and Recent Context shows the line under its name.
- The object has no face: no lip sync, expression, head tracking or vanilla voice mute.
- It is offered no action, also in Rechat.
- It takes part in Rechat like an NPC: see "Rechat" below.

## Private

**Private** keeps the object heard by the player only. Other NPCs never learn it exists:

- It is never listed in another NPC's `actors.present`, so no NPC sees it, hears it or answers it, and Rechat never captures it.
- A line to it marks every present actor `hears: false` and sends no companions, so the exchange stays out of their histories and out of followers' party view. It opens no Rechat and joins no shared conversation.
- The server applies the same rule when the listener is a private object NPC (`metadata.private`), whatever the plugin sent.
- It still sees the actors around it in its own prompt, hears the events around it, and can be named or picked in the Scene drawer by the player.

The choice is made at creation. After that the server owns it: see "Settings" below.

## Settings

The NPC editor shows an **Item** tab for an object NPC (`metadata.kind` `object`), and hides Sentiments, Background Life and Schedules, which never apply to an item; History shows no Recollections. The Item tab has two switches, saved with the NPC like any field:

- **Private** (`metadata.private`): see above.
- **Talk while carried** (`metadata.talk_while_carried`, absent means on). When off, a carried object is not present: it is not listed, never answers and never hears from the player's inventory. It talks again once it lies in the world.

A saved change reaches the game at once: the server pushes `{"type": "npc.settings", "character_id": id, "object_settings": {"private": bool, "talk_while_carried": bool}}` on the socket, and `ObjectNpcs::applySettings` puts the values in place of the saved ones. Every `npc.add.result` of an object NPC carries the same `npc.object_settings`, so a push missed while the game was not connected is caught up at the next registration. The plugin still sends `private` at creation; the server ignores it afterwards.

## Profile and portrait

The Scene drawer includes objects in hearing range. Choosing one targets typed and spoken lines. An aimed object takes priority over a held one. The biography worker fills missing profile text and one goal on creation, keeping the player's bio. For older objects run `php bin/object-profile.php CHARACTER_ID "item description"` from the server directory.

The registration check sets the display name on the exact reference with `SetDisplayName` (extra text data), including after cell and save loads. A saved reference whose server character was deleted restores its previous name on the next registration. With automatic portraits enabled, a nearby object without a portrait gets a still of its base model against the usual stars. The upload belongs to the reference.

## Voice

The **Voice** list offers **Random** (the default) and the generic vanilla voice types, such as Male Even-Toned or Female Commander; unique and creature voices are left out. A picked voice is sent as `voice_id` and stored as the NPC's `voiceid` on creation. With **Random**, the server chooses one game voice that the NPC's TTS connector speaks (its voice map or local samples) when it first registers the object. Either way the stored voice is kept, so the object always sounds the same. It is never voiced by race or gender.

## Name and identity

The name is locked: the plugin always sends the stored name, never the item's display name. The binding (`NarratorObject`) is `{ref_plugin, ref_id, base_plugin, base_id}`, one exact reference by plugin and local ID, or a persistent runtime (`FF`) reference by its full ID. Actors, stacks, non-persistent `FF` references and objects already bound are refused. Two identical copies stay two objects; only the bound one answers.

On creation the item plays a 2-second Soul Trap glow (Skyrim.esm's `SoulTrapFXShader`, `000506D7`; nothing plays when it is missing) and takes the NPC's name as its custom name (`SetDisplayName`).

## Carrying and dropping

Picking up an ordinary item deletes its world reference; the inventory keeps no link to it. The custom name does travel with the item, so it is the item's identity while carried:

- **Carried:** the player carries the object when the inventory holds exactly one single item of the bound base with the NPC's name (`ExtraTextDisplayData`). It is then held: always within hearing, it hears and speaks from the player. The older rule, the one count-1 entry whose reference handle names the bound reference, still counts too.
- **Dropped:** when the player drops an item of the base carrying the NPC's name (`TESContainerChangedEvent`), the NPC moves to the new reference. The entry keeps its original `binding` as its identity (the server's `rid` never changes) and stores the new reference as `moved`, a binding to a non-persistent `FF` reference that counts only while that reference still carries the NPC's name, so a reused ID never adopts another object. Dropping it where it came from (the original reference) clears `moved`.
- **Stored, sold or taken:** an object in a container or another inventory is not present until the player carries it again or it lies in the world.
- `ObjectNpcPresence.reference` is always the original reference (server identity, speech, targeting); `location` is the world reference it lies on now, 0 while carried.

On the server the object is an ordinary `core_npc`, linked through `core_npc_actor` by its plugin and refid (or `FF` rid). This deliberately uses the actor link for a non-actor reference: about 40 server files resolve NPCs through `ActorReferenceResolver`, and a separate object type would have to be taught to all of them. The server ReferenceResolver plan records the exception.

## Wire

`npc.add` (`server/managers/NpcRegistration/README.md` section 6) adds two fields to `npc`:

| Field | Value |
|---|---|
| `kind` | `"object"` |
| `bio` | The player's short bio, up to 2000 bytes, line breaks allowed. Sent on every registration; the server writes it on creation and later only fills an empty biography. |
| `private` | `true` for a private object (see "Private"); left out otherwise. Stored as `metadata.private` on the first registration only. |
| `voice_id` | The voice the player picked; left out for **Random**. Fills only an empty `voiceid`. |

`rid` is the object reference, `base_rid` its base, `plugin` the reference's plugin (none for `FF`), `name` the chosen name and `activation` `"manual"`. Class carries the base item name. A saved object also sends its character ID to verify its binding.

A line to the object is an ordinary `dialogue.request` with `routing.listener_rid` set to the object's rid. It carries `location`, `actors`, the player's text and the Rechat fields of a line to an NPC (`rechat_mode`, `rechat_audience` and the rest), but no listener inventory, condition snapshot, gear, factions or action offers. `routing.reason` is `crosshair` for an aimed, held or chat object, `chosen` for a Scene selection and `nearest` otherwise (named by the speech-target decision, or the fallback). Object NPCs within `[Context] ListenDistance`, or held, are added to `actors.present` (`is_creature` false) and to the witnesses of context events.

## Untargeted speech

A spoken line with nobody under the crosshair and nothing held goes through the speech-target decision (`server/api/v1/speech/target.php`, `SpeechTarget`: a name at the start of the line first, then a decision model; never a chat model). The candidate list is unchanged for actors. Present object NPCs are added after them:

- Each one within hearing (`DialogueRequests::MAX_LISTENER_DISTANCE`) or held, managed and registered in this session, is offered as `{id, name, distance}`. `id` is the object's rid, `name` its NPC name.
- Objects only fill places the actors left. They never push the list past 8 candidates, so a scene where the decision ran before still runs it.
- A group conversation offers its members only. Objects are never members, so none is offered then.
- One actor plus one object NPC is two candidates, so an untargeted spoken line there now waits for the decision (at most 2 seconds, as for two actors). This is what lets the player name the object.
- When the decision names the object, the line goes through the object path (`sendToObject`): positional voice, named subtitle and the reply watch.

**Actor-first default.** When the player names nobody, or the decision fails, the existing fallback stays: the nearest actor that can answer. An object answers an unnamed line only when no actor can. Typed lines do not use the speech-target decision; they keep crosshair, held object, the chat's own object, then nearest actor, then nearest object.

## Rechat

An object NPC hears and speaks in Rechat like an NPC. With Lydia and a skull NPC near the player, a line to either can lead to the other answering.

- **Opening:** a line to the object opens Rechat (`beginRechat` with the object as responder), the same as a line to an NPC. A line to an NPC captures the object NPCs in `actors.present` into `rechat_audience` too, up to the usual 8.
- **Side path:** the plugin's audience keeps actors by `ActorHandle`, as before. An object member is kept by its reference FormID and base instead (`RechatActor.object`). Its checks use `ObjectNpcs`: it can take part while it has the same registration and is present (loaded near the player, or held, when it hears and speaks from the player's position). Objects have no AI process, combat, sleep or head tracking, so none of those checks apply to them. Hearing is the same distance rule (`[Context] ListenDistance`) for both.
- **Follow-ups:** a follow-up to an object carries no voice state, perception, scene reading or action offers (no Rechat sleep or toast). The server already offers object NPCs no action.
- **Group conversations:** objects cannot be chosen as group members. While a group conversation is on, only its members answer; an object still hears, and a line to it opens no Rechat.
- **Server:** no server change was needed. Objects resolve as actors (`core_npc_actor`), so `DialogueRechat::resolve`, `rechatListeners` and `rechatAddresses` find them from `actors.present` and `rechat_audience`.

**Cancelling.** Rechat stays cancellable. A cell change, a new player line, Cancel reply and loading a game end it as before. An object member's unload, cell detach, or any container change of its base (picking it up, dropping it, storing it) stops its playing line and ends the exchange on the server (`dialogue.cancel` with `rechat_only`). Later lines of that chain are refused as stale and never play.

## Saves

The co-save record `ONPC` (version 1) holds a JSON list of `{binding, name, bio, character_id, previous_name, private, talk_while_carried, voice}`, plus `moved` for an object dropped after being carried, at most 32 entries. An entry without `private`, `talk_while_carried` or `voice`, from a save made before they existed, loads as public, talking while carried, with the voice the server already stored. A save made before an object became an NPC has no entry for it, so loading it leaves the item an ordinary item. When a load is ready, every entry whose exact reference resolves is registered again with `npc.add`; one that does not resolve yet is kept, never deleted, and registers the first time it is loaded near the player or held. An entry the server refuses before ever accepting it is dropped from the save; one it accepted before is kept through a failed request.

## Cancelling

A reply addressed to an object is watched until its first line ends or 120 seconds pass. The object unloading or leaving its cell, or any container change of its base (picking it up, dropping it, storing it), stops its playback and asks the server to drop pending replies. Cancel reply, a new player turn and loading a game cancel it as they do any reply.

## Limits (v1)

- No actions, lip sync, expressions or head tracking for the object.
- It cannot be a group-conversation member, so it never answers in Rechat while a group conversation is on.
- NPCs do not turn their heads to an object they speak to; they face the player.
- Any container change of the object's base, even of another copy, ends a Rechat exchange it is part of (the same rule as its direct reply).
- Binding by base type or stack is not supported, and an item given to an NPC is not followed.
- The name cannot be changed.
