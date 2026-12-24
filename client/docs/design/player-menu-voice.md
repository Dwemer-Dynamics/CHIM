# Player voice for dialogue-menu choices

`features/speech/MenuVoice` speaks the choice the player clicks in the vanilla dialogue menu with the
player's AI voice, before the NPC answers. The server half is chim's `PlayerMenuVoice`
(`player-voice/menu-prefetch`, `menu-line`, `menu-cancel`). Every setting lives on the server's Player
page: Voice my dialogue choices, wording, NPC answer timing, Skip goodbye choices and the wait for an
unready choice. There is no chim.ini or MCM setting.

## Hook

The vanilla flat menu, the vanilla VR menu and Better Dialogue Controls all end their click handler with
`GameDelegate.call("TopicClicked", [selectedEntry.topicIndex])`. The game registers that callback in
`DialogueMenu::Accept` (vtable slot 0x01). MenuVoice wraps Accept, lets the game register its callbacks
and puts its own handlers in front of `TopicClicked` and `SkipText`:

- A held click is handed to the game's own `TopicClicked` later, on the UI thread, with the same
  arguments, and only while the same menu and movie are open.
- `SkipText` is ignored while a click is held: the vanilla menu sends it for a second click in its
  `TOPIC_CLICKED` state, and no NPC line is playing yet.
- No dialoguemenu.swf replacement is needed, and menu replacers keep working while they still call
  `TopicClicked`.

The wrap is installed only on 1.6.1170 (flat) and Skyrim VR 1.4.15, and only when slot 0x01 still holds
the game's own Accept (Address Library ID 51507 on 1.6.1170; SE ID 50613 in the VR Address Library on VR,
which is the value slot 0x01 of SkyrimVR.exe's DialogueMenu table holds). Otherwise it logs
`menu_voice_hook_refused` and the menu works as before. The VR menu makes the same `TopicClicked` call.

## Flow

1. The menu opens: a new `chain_id`. After the list settles (300 ms), and again after every NPC line
   ends, the visible choices (up to 12, in menu order) are sent to `menu-prefetch` when they changed.
   The 202 answer says whether the feature is on and how the NPC waits.
2. A click is held only when that answer said the feature is on, the clicked choice can be read from
   `MenuTopicManager::dialogueList` at its `topicIndex`, every argument is a number and nothing else is
   speaking. Otherwise it goes to the game at once.
3. A gate thread asks `menu-line` for the choice. A `queued` line is asked again every 200 ms until the
   server's cold wait runs out; the first answer always gets up to 800 ms. Anything else releases the
   click unvoiced.
4. A ready line plays through SpeakerManager as a `PLAYER_ID` line with its own lip sync, the spoken
   words from the server (a reworded line moves the mouth for its own words) and no subtitle
   (`SpeechLine::hideSubtitle`; the choice is already on screen). `onPresentation` keeps it out of the
   chat history; the vanilla dialogue capture still records the menu text.
5. The click is released when the line ends (`finish`), 250 ms before the clip's end (`overlap`: the
   server's `duration_ms`, counted from when SpeakerManager reports the player speaking), or at once
   (`none`). A click is never held longer than 15 seconds. Releasing the click never stops the
   player's line; only dropping it (step 6, or another click) does.
6. Closing the menu, or a new menu instance, drops a held click, stops the player's line (its
   `playbackCurrent` turns false) and sends `menu-cancel`.

## Logs

`menu_voice_hook_installed`, `menu_voice_hook_refused`, `menu_voice_prefetch_refused`,
`menu_voice_click_passed`, `menu_voice_line_unvoiced`, `menu_voice_click_released reason=... held_ms=...`,
`menu_voice_click_dropped`, `menu_voice_release_dropped`.
