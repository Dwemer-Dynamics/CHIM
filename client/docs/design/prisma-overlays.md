# CHIM status displays and the purchase dialog

> **Update (Info HUD):** the status card (`overlay`) and the mini HUD (`status_hud`) below are now one
> passive **Info HUD**, drawn by `status_hud.html` and owned by `StatusHudView`. It shows every fact
> either display showed (target and registration, server link, voice, open mic, LLM mode, profile),
> has one CHIM menu switch and starts on when `[Menu] ShowInfoHud=1`. `overlay.*` was removed, and
> so was Terminator View (`aiview.*`, `NpcView`). The sections below describe the earlier two-display
> design and are kept as history.

The gamepad refusals below describe the fallback path. With Magelight UI, Interact and
confirmations accept an enabled controller only when the host reports the specific view has
controller support and a connected pad. The Info HUD uses the passive HUD layer and
confirmations use the popup layer. PrismaUI keeps its existing ordering and input rules.

Four menus of the original CHIM were reviewed for CHIM: the status card (`overlay`), the mini
HUD (`status_hud`), the confirmation dialog (`confirmation`) and the item interaction window
(`item_interaction`). Three are implemented with what CHIM really knows; one is not offered.

Code: `src/ui/StatusHudView` (both status displays), `src/ui/ConfirmationView` (the dialog) and
the pages `overlay`, `status_hud` and `confirmation` (`.html`, `.css`, `.js`) in
`Data/PrismaUI/views/CHIM`. The look follows the original pages at donor commit `fc56996`.

The Master Menu toggles the two passive displays. The existing purchase path opens the
confirmation dialog. Native focus and gameplay remain to be verified on the rig.

## Checklist

| Original menu | CHIM | Shown or done | Left out, and why |
| --- | --- | --- | --- |
| `overlay` (CHIM Status card) | Implemented, passive | Crosshair actor and its registration, server link, voice playing, LLM mode, the target's profile | Active model, Compact Chat, profile slots, nearby agents: no source in CHIM (see below). Close button: a passive view cannot be clicked. |
| `status_hud` (mini HUD) | Implemented, passive | The same facts, as icon tiles, badges (with an LLM mode badge) and the target row (with the profile) | Thinking icon, model badge, focus badge: no source in CHIM. |
| `confirmation` | Implemented: purchase (one caller), arrest (UI only) and save rollback | Buy/Cancel for a confirmed purchase (`ConfirmedTrading`); Submit/Resist/Cancel through `openArrest()`; Later/Delete/Keep for an archived save rollback (`RollbackPrompt`, see below) | Any other question (gold transfer, AI action approval): CHIM has no such action. The arrest question has no caller yet; it decides nothing about crime or jail. |
| `item_interaction` | **Not implemented** | Nothing | Needs a trigger, a selection snapshot, a server route and an executor that do not exist (see below). |

## Status displays

### What is shown and where it comes from

The local facts are read on the game thread from state the plugin already holds. The LLM mode and
the target's profile come from the server, read by `StatusHudView::readServer()` through
`ApiClient` (never by the pages) on the `edit/` routes:
`GET /api/v1/edit/config/llm.conversation_mode`, then for a registered target
`GET /api/v1/edit/npc/<character>` and `GET /api/v1/edit/profile/<profile_id>`. A read starts only
when a display is shown, when it comes back from behind a game menu or a CHIM window (so a mode
changed in the chat's LLM Model shows on return), or when the registered target changes; never from the
500 ms poll alone, at most one at a time and one per 2 s. An answer of an earlier read, another
load or a closed display is dropped. Until an answer is known the pages show a dash.

| Field sent to the page | Source | Meaning |
| --- | --- | --- |
| `target.name` | `RE::CrosshairPickData` target, when it is an actor other than the player; `GetDisplayFullName()`, cut to 128 bytes | The name the game already shows the player |
| `target.registration` | `AgentRegistry::find()` by the actor's rid, accepted only when the record's `sessionId` is the current `LoadSession` (and, for a runtime FormID, the name still matches) | `active` (managed and AI-driven), `inactive` (managed, not AI-driven), `pending` (`npc.add` sent, no answer yet), `none` |
| `speaking` | `AudioManager::playingId() != 0` | A voice line is playing |
| `mode` | `llm.conversation_mode`, named from the setting's `modes` list (the server's chat modes) or Rotate | The name of the chat mode the chat's LLM Model shows; `null` while unknown or not listed |
| `profile` | The registered target's `profile_id`, then that profile's `label` cut to 64 bytes; `Default` for no profile of its own | The profile the NPC answers with; `null` without a registered target or while unknown |

The chat's LLM Model offers the same five words, Rotate last. Under `rotate`, an ordinary player exchange with an opted-in NPC uses one of its configured roles.
The switch defaults to Off in web Settings. Other dialogue uses Standard, and Rechat keeps the role chosen
for the exchange. The config read
does not list the accepted words, so an older server that does not know `rotate` refuses its save with 400 and
the menu says so; the four fixed modes save as before. A stored word outside the five still shows nothing on the
displays.

A state is `{"opening", "status": "shown" | "hidden", "facts"}`. Its only free text is the target
name, cut to 128 bytes, and the profile label, cut to 64 bytes, before JSON escaping; a page refuses
a state above 2048 characters. The pages show every value as text, validate the types, and hide
completely on anything unexpected. Page version 3 for both.

Privacy: no client id, session id, URL, character id, model name, prompt, chat text or setting
other than the LLM mode word reaches these pages. The pages contain no `fetch`, storage, timer or
outgoing call.

### Original fields that are left out

They are omitted, not faked. Each needs the following before it can be shown:

- **Thinking** icon: a plugin-side record of requests in flight per kind (dialogue, speech to
  text, voice), or a server status message. Today only individual features know their own request.
- **Active model / model slot**, **Compact Chat**, **profile slots**: the original read them from
  `chim_overlay.php` and `chim_status.php`. CHIM would need a server route that returns them for
  the current session, read through `ApiClient` by native code, not by the page. (The LLM mode and
  the target's profile are shown; see above.)
- **Active AI agents nearby**: the original used a spatial snapshot refreshed every 250 ms.
  CHIM has no such list; scanning the whole `AgentRegistry` would list agents of the session,
  not nearby ones, so it is not shown.
- **Hearing/distance text** of the target: needs the listener selection result of
  `DialogueRequests` exposed for a display.
- **Corner choice**: the original stored it in `localStorage`. CHIM pages store nothing; a
  corner setting would have to come from `chim.ini` through native code.

### Lifecycle

- **Show and hide.** `toggleOverlayFromMenu()` and `toggleStatusFromMenu()` first call
  `MasterMenuView::releaseFocus()` and do nothing unless the menu really owned focus. The two
  displays show the same facts, so showing one hides the other. Showing needs a compatible page of the newest load, a ready
  `LoadSession` and no blocking game menu; otherwise the player gets a notice.
- **No focus.** The views are never focused or unfocused, sit at order `-1` below the CHIM
  windows and use `pointer-events: none`. They register no listener.
- **Updates.** `poll()` runs on the player update. While nothing is shown it reads two flags.
  While shown it reads the game at most every 500 ms and sends a state only when it differs from
  the last one sent to that page. No timer, thread or event listener is added.
- **Masking.** While `ViewSupport::isGameMenuBlocking()` or `GameIsPaused()` holds, a shown
  display is cleared and hidden, and nothing is read. It returns with fresh values afterwards.
  The player update stops during a pause, so `onGameMenuChanged()` is what makes this immediate.
- **Load.** `onGameEnding()` closes both. `poll()` also closes both when the stored session is
  no longer the ready one. Nothing reopens by itself.
- **Page reload.** The new load is counted on PrismaUI's thread; the display is hidden, the new
  page is version-checked, and it stays off until the player turns it on again.
- **Stale work.** Each showing has an opening number; a page ignores a state of an earlier one.

## Purchase dialog

`ConfirmedTrading::present()` builds the same question as before and first offers it to
`ConfirmationView::open()`. Nothing else changed in trading: the offer binding, the `before`
snapshot, the fence, the two lifetimes, the session checks and `TradeTransfer` are untouched,
and the answer still enters through `ConfirmedTrading::queueAnswer()` and is carried out by
`answer()` on the next player update.

### When the dialog is used

`open()` returns false, showing nothing, and the game's Yes/Cancel box is used exactly as before
when any of these holds: PrismaUI is missing; the page is missing, not yet checked or of another
version; a gamepad is enabled (`BSInputDeviceManager::IsGamepadEnabled()`; the page has no
gamepad handling); the game is paused, a blocking game menu is open or any PrismaUI view has
focus; a dialog is already open; the epoch is not the game being played; PrismaUI refuses focus.
Every refusal happens before anything is shown, so the two are never on screen together. Once
the dialog was shown, a later failure cancels; it never falls back to the box.

Trading itself is still offered only on Skyrim SE 1.6.1170 (`ConfirmedTrading::install()`).

### Focus and keys

- Focus is `Focus(view, false, false)`: the game is not paused, because the purchase is carried
  out by the player update.
- Cancel has the focus when the dialog appears. Enter and Space press the focused button.
- Escape always cancels. Tab, Shift+Tab and the arrow keys stay inside Cancel, Buy and the
  header's close control (which also cancels). The gold request uses Give Gold in place of Buy.
  A click beside the panel keeps the focus.
- Buy and Give Gold are ignored for the first 400 ms to prevent an earlier click from confirming.

### One answer

- Each opening has a number. For purchase and payment, the page echoes it with
  `{"opening", "answer": "buy" | "give" | "cancel"}`. An NPC action question (`ConfirmationView::openAction`,
  used by attack, brawl and surrender) echoes `"confirm" | "cancel"`.
- The state native code sends is `{"opening", "status": "open", "kind": "purchase" | "payment" | "arrest" |
  "rollback" | "rollbackDelete" | "action" | "narrator" | "plugin" | "version" | "incompatible" | "pluginIssues" | "connection", "message"}` or `{"opening", "status": "closed"}`. The page shows nothing for an open state
  without a known kind. Page version `13` (`window.chimConfirmationVersion`,
  `ConfirmationView::PAGE_VERSION`). Earlier pages use the caller's native fallback.
- Connection, version and plugin warnings share one pausing, dismiss-only dialog. A connection
  failure waits for a free screen. Recovery withdraws only the connection warning and stays in chat.
- The page retires the opening before it sends, and native code retires it before it reports,
  so a double click or a late answer finds no dialog. An answer of an earlier page load, an
  earlier opening or an unknown value is logged and ignored.
- Native code unfocuses and hides the view first and only then calls `queueAnswer()`.
- Buying or giving gold only counts when the dialog still owns the
  screen (focus held, same page, same ready epoch, no game menu open or opened since `open()`,
  not paused). Otherwise it is reported as Cancel.
- `ConfirmedTrading::answer()` takes the proposal out before anything else, as before, so even a
  repeated report could not move anything twice.

### What closes the dialog without buying

| Event | Path | Player sees |
| --- | --- | --- |
| Cancel, Escape, close control | `onAnswer()` → `queueAnswer(cancel)` | "You declined. Nothing changed." |
| New line, Cancel reply, push-to-talk, disconnect | fence raised → `present()` → `dropProposal()` → `close()` | "That offer was withdrawn. Nothing changed." |
| 60 s without an answer | `present()` → `dropProposal("expired")` → `close()` | "...'s offer expired. Nothing changed." |
| Game menu opened | `onGameMenuChanged(name, true)` counts it at once and queues the close; `isAnswerable()` false → `dropProposal("interrupted")` | "That offer was withdrawn. Nothing changed." |
| Pause, lost focus | `isAnswerable()` false (each player update) → `dropProposal("interrupted")` | the same |
| Page reload | `onDomReady()` closes; `isAnswerable()` false | the same |
| Load or new game | `onGameEnding()` closes; the fence drops the proposal | nothing in the new game |

An interrupted dialog is closed for good: when the menu that covered it is gone, the purchase
cannot be applied.

### Game menus over the dialog

A menu can open and close again before the game thread looks, so the opening itself is what
counts, not what is on screen later:

- `onGameMenuChanged(menuName, opening)` runs on the menu listener's thread. For the opening of
  a listed game menu it raises the atomic count `menuInterruptions` at once and reads nothing
  else. Closings and all other menus are ignored.
- `open()` notes the count before its screen checks. `ownsScreen()` requires it unchanged, so
  from the moment of the event Buy is refused in `onAnswer()` and `isAnswerable()` is false,
  whether or not the menu is still open.
- The event also queues a game task that closes the dialog, which works while the game is
  paused. The task carries the count of its own event and closes only a dialog opened before
  it, so a late task cannot close a newer dialog.
- Listed menus: MessageBoxMenu, Console, Dialogue, Loading, Main, Inventory, Container, Barter,
  Gift, Magic, Favorites, Crafting, Journal, Map, Tween, Stats, LevelUp, Sleep/Wait,
  Lockpicking, Book, Training, Tutorial, RaceSex and Credits (`INTERRUPTING_MENUS` in
  `ConfirmationView.cpp`). `PrismaUI_FocusMenu`, which the dialog's own focus opens, the HUD
  and the cursor are not listed, so the dialog does not interrupt itself.

The earlier guard that treated a player update gap of more than one second as an interruption
is removed; a frame hitch no longer withdraws a purchase.

## Arrest question

The same view, the same single opening, focus, page check, menu count and closings as the
purchase dialog. Only the buttons, the title and the answer differ. It is UI only: it reads and
changes no crime gold, faction, jail, payment or server state; the caller decides what an answer
does.

```cpp
enum class ConfirmationView::ArrestAnswer { SUBMIT, RESIST, DISMISS };
using ArrestAnswerHandler = void (*)(std::uint64_t argToken, std::uint64_t argEpoch, ArrestAnswer argAnswer);
static bool ConfirmationView::openArrest(std::uint64_t argToken, std::uint64_t argEpoch,
                                         const std::string& argMessage, ArrestAnswerHandler argOnAnswer);
```

- **Refusal.** `openArrest()` returns false, showing nothing, in every case `open()` does (no
  PrismaUI or page, page not checked or of another version, gamepad enabled, paused, blocking
  menu or any focused view, a dialog already open, null handler, empty or over-long message,
  wrong epoch, focus refused). The caller then reports the helper as unavailable; there is no
  message-box fallback for an arrest.
- **While open.** The caller polls `isAnswerable(token)` and withdraws with `close(token)`, as
  trading does. Tokens of both callers share one space, so a caller must not pass a token
  another caller may use at the same time.
- **Page.** Title "Arrest", the caller's text as plain text, then Cancel, Submit and Resist.
  Submit has the accented look of Buy; Resist has the theme's danger tint
  (`--chim-danger-*`). The close control is labelled "Cancel".
- **Keys.** Cancel has the focus at opening, so Enter or Space with no move answers Dismiss.
  Escape, Cancel and the close control send `dismiss`. Tab, Shift+Tab and the arrows cycle
  Cancel, Submit, Resist and the close control; Buy is hidden and unreachable. Submit and
  Resist are ignored for the first 400 ms, like Buy.
- **Answers.** The page sends `"submit" | "resist" | "dismiss"`. Native code accepts only those
  three for an arrest opening (a `buy` or `cancel` for it, like any unknown or malformed answer,
  is logged and ignored and the dialog stays open). Submit or Resist counts only when clicked in
  the dialog's own game while it still owns the screen; otherwise it is reported as
  `DISMISS`. Every closing without an answer (withdrawn, interrupted, page reload, load) reports
  nothing, as for a purchase. The handler is called once, on the game thread, after the view
  gave its focus back.

## New Playthrough Detected

When loading an existing save with no CHIM playthrough record creates a fresh ID,
the server's save.restored reply replaces the usual Continuing line with a notice.
The notice waits for three seconds of clear gameplay. OK, Escape and close only
dismiss it. A missing view falls back to a HUD line. A newer load cancels it.
New games, stored or reused IDs and unreadable playthrough records skip the notice.

## Save rollback question

When a load (or, rarely, a save made earlier than recorded events) rewinds at least
`timeline.rollback_prompt_days` in-game days, chim moves the discarded events and memories into a
timeline branch and rewinds the live data before it answers `save/loaded` (or `save/created`). The
answer then carries `rollback: {branch_id, status, from_gamets, to_gamets, days, events, memories,
decision_path}` (chim `managers/SaveState/README.md`). Nothing waits for the player: the question
only decides whether the archive is kept.

`src/features/saves/RollbackPrompt` owns it. `SaveState` passes every 200 save answer to
`RollbackPrompt::parse()`, which ignores an answer without `rollback`, a malformed one, or one whose
`status` is not `pending`. The offer keeps the `LoadSession` of the load (for a later `save/created`,
the ready session), so it is dropped as soon as another game loads.

```cpp
enum class ConfirmationView::RollbackAnswer { KEEP, DISCARD, DISMISS }; // DELETE is a <Windows.h> macro
using RollbackAnswerHandler = void (*)(std::uint64_t argToken, std::uint64_t argEpoch, RollbackAnswer argAnswer);
static bool ConfirmationView::openRollback(Kind argKind, std::uint64_t argToken, std::uint64_t argEpoch,
                                           const std::string& argMessage, RollbackAnswerHandler argOnAnswer);
```

- **When.** `RollbackPrompt::poll()` runs after each player update, next to the narrator welcome. It
  asks once the world has been clear for 3 seconds: player 3D loaded, alive, not bleeding out and
  out of combat, movement and activation controls enabled, game not paused, none of the game menus
  whose opening interrupts the dialog (`ConfirmationView::isInterruptingMenuOpen()`: map, journal,
  lockpicking, book, sleep/wait, item menus and the rest of `INTERRUPTING_MENUS`) open, game in the
  foreground, chat and any other confirmation closed. An offer unanswered for 30 minutes is dropped,
  also while a message box is (or was) shown for it.
- **Dragon Break Warning** shows the time rewound and the archived event and memory counts.
  Decide Later has focus. Keep History keeps the archive. Delete History opens a separate
  Delete History? dialog with Cancel focused. Neither choice changes what NPCs remember.
- **Confirmation** uses a fresh opening and token. Only the second dialog accepts `confirmDelete`.
  The page ignores consequential clicks for the first 400 ms of each opening. Cancel, Escape
  and closing either prompt leave the archive pending. An interrupted confirmation starts
  over at the first question.
- **Fallback.** The game message box follows the same two steps, with the safe choice first.
- **Interruption.** A dialog that a game menu, pause or page reload takes away is asked again once
  the world is clear, at most three openings in all. Combat, death or bleedout that starts under the
  open dialog closes it without an answer and does not use up an opening.
- **Answer.** Keep or confirmed Delete posts `POST /api/v1/save/rollback-decision` with `{type:
  "save.rollback_decision", playthrough_id, branch_id, decision: "keep" | "delete"}` through
  `ApiClient`, tied to the load's epoch so a newer load withdraws it. It is sent once and never
  retried; `404`/`409` are logged. Later, Escape, the close control, an interrupted or expired
  question, or a new load send nothing: the server keeps a pending branch, and Control Panel >
  Playthrough Management > Other timelines can still answer it.

Not run in PrismaUI or the game yet.

## Item interaction: the free-text Interact

The free-text Interact lives in the Interact chooser (`InteractView`, `interact.html`). Its four parts are:

1. **A trigger.** The CHIM.esp lesser power `CHIM_InteractPower` (local 0x87E), the optional
   `[Interact] Key` in `chim.ini` (0 by default), and the CHIM menu's Interact entry all call the same
   `InteractView::openFromCurrentCrosshair()`. The power is added to the player while the server's
   `interact.config` says `enabled`, and removed when it does not or when a compatible server lacks
   `interact_plan`. Casting it is never reported as an ordinary spell cast.
2. **A selection snapshot bound to the session.** The target (crosshair, else scenery the camera points at
   within `interact.max_range`, else the player as "Yourself"), the Item picker row (base form, extra-data
   fingerprint, amount) and the Magic picker row are captured on the game thread with the run's
   `LoadSession`. The snapshot is at most 24 KiB.
3. **A server route.** `POST /api/v1/interact/plan` (chim) answers with a normal Interact run.
4. **A native executor per effect.** `InteractExecutors` runs each step once, on the captured reference
   only, and returns the evidence the receipt carries. See `plugin-actions.md`, "Free-text plans".

Focus and input suppression are the chooser's existing PrismaUI focus. It is released on close, Esc, a
load, a page reload, focus refusal and every interrupting game menu, and the chooser never opens over a
blocking Skyrim menu or with a gamepad active. The confirmed purchase above remains a separate feature.

## Integration

The following additions belong to files this change does not own.

**`CMakeLists.txt`**, with the other `src/ui` sources:

```
src/ui/StatusHudView.cpp src/ui/StatusHudView.h
src/ui/ConfirmationView.cpp src/ui/ConfirmationView.h
```

The nine page files are picked up from `Data` as they are.

**`src/skyrim/GameEvents.cpp`** (include `ui/StatusHudView.h` and `ui/ConfirmationView.h`):

- At `kDataLoaded`, after `NpcView::init();`:
  `StatusHudView::init(); ConfirmationView::init();`
- In the `SaveState::setEndingHandler` game-thread task, with the other views:
  `StatusHudView::onGameEnding(); ConfirmationView::onGameEnding();`
- In the player update, after `ConfirmedTrading::get().onPlayerUpdate(*argPlayer);`:
  `StatusHudView::poll(*argPlayer);`
- In the existing `RE::MenuOpenCloseEvent` callback, directly in the callback and for every
  event, opening and closing, not filtered and not deferred to a task:

  ```cpp
  StatusHudView::onGameMenuChanged();
  ConfirmationView::onGameMenuChanged(argEvent.menuName, argEvent.opening);
  ```

  `ConfirmationView` must get the name and the opening flag of the event as it was seen: it
  filters them itself and counts an interruption in the callback, before any task runs. Both
  calls read no game state there (an atomic count and a queued game task), so the callback's
  thread does not matter.

**`src/ui/MasterMenuView.cpp`**, in `onCommand()` beside `npcView`:

```cpp
} else if (action == "overlay") {
    StatusHudView::toggleOverlayFromMenu();
} else if (action == "statusHud") {
    StatusHudView::toggleStatusFromMenu();
```

with two buttons in the master menu page sending those actions. `sendState()` may add
`StatusHudView::isOverlayVisible()` and `isStatusVisible()` for the buttons' pressed state.

**Other inputs while the dialog owns focus:**

| Input | Today | Needed |
| --- | --- | --- |
| Chat key, Utilities key | `open()` refuses while `HasAnyActiveFocus()` | Nothing |
| Master menu, History, Terminator View, status displays | Reachable only through the chat or Utilities window | Nothing |
| Soulgaze (`Soulgaze::inputBlocked()`) | Not blocked; its line withdraws the purchase | Add `ConfirmationView::isVisible() \|\|` |
| Push-to-talk (`PushToTalk::inputBlocked()`) | Not blocked; an accepted press withdraws the purchase | Add `ConfirmationView::isVisible()` to the first check |
| NPC activation hotkey (`GameEvents.cpp`) | Checks `GameIsPaused()` only; the dialog does not pause the game, so the key still acts | Add a `ConfirmationView::isVisible()` guard beside the pause check |
| `ConfirmedTrading::present()` | Waits behind chat, Utilities, menu and History | Nothing; it opens no second question while one waits |

Without the three guards the key acts on the game behind a dialog. For Soulgaze and push-to-talk
the outcome is still safe (the purchase is withdrawn, never applied). `GameEvents.cpp` is not
owned by this change; the activation guard is left to its integration.

## Validation and limits

Checked for this change: `node --check` on the three new scripts, and a throwaway DOM-stub run
of them (one answer per opening, Cancel focus, Tab wrap, Escape, stale openings, invalid state
hides the display). No test file was added.

After the review corrections (menu interruption count, page check by echoed load, narrow
layout): `node --check` on the three scripts again, and a throwaway headless browser measurement
of the card and the mini HUD shown together with an 87-character target name. At 360x800,
390x844 and 579x800 the HUD sits in the bottom right corner, at 580x800 and 1920x1080 left of
the card; in all five the two do not overlap, the HUD is inside the view and the name is cut
inside the HUD.

A later headless browser run passed at 360 and 390 px width. These are synthetic browser
fixtures only: the pages were fed hand-made states in an ordinary browser, not in PrismaUI or
the game.

- Status displays: both shown with a long target name stay inside the view, the name stays
  inside its bounds and the two do not overlap.
- Purchase dialog: Cancel has the focus on opening; Enter presses the focused button; Escape
  cancels; a single Buy sends one answer and a double click sends no second one; a state of a
  stale opening is ignored; text is shown escaped, not as markup; Tab stays inside the dialog;
  clearing empties and hides it.

The pages add and use no server HTTP endpoint, so there was none to test.

Arrest question (2026-11-27): the DLL target `chim` built in an isolated x64 Release build
outside the worktree, and a headless Chrome run (Playwright) of `confirmation.html` with a stub
answer function passed 22 checks: page version 2; both kinds keep Cancel focused at opening;
Enter, Space, Escape, Cancel and the close control answer `cancel` or `dismiss`; the Tab and
arrow cycles of both kinds; Buy, Submit and Resist ignored inside 400 ms and sent once when
focused afterwards; no second answer after the first; stale closings and openings ignored;
missing or unknown kind, bad JSON, empty or long message and bad opening show nothing; at
1280x720, 360x640 and 320x480 the arrest controls stay inside the view, at least 32 px, without
overlap. The native answer mapping was reviewed, not run. Not run in PrismaUI or the game.

Not done, and not claimed:

- **Build.** The sources are not in `CMakeLists.txt` yet. Before the review corrections they
  compiled in an x64 Release build that was given the source list from outside the repository.
  A rebuild of the corrected sources was still running when this was written; no result is
  claimed for it.
- **No live tests.** Nothing was run against a live server or provider.
- **Not run in the game.** In particular these need a look on Skyrim SE 1.6.1170 with PrismaUI:
  that `HasFocus()` is true from the frame after `Focus(view, false, false)` (otherwise the
  dialog would close itself as interrupted); that the player update keeps running under that
  focus; that Escape, Tab and Enter reach the page; that the mini HUD's inline SVG icons render.
- The menu list holds the game's own menus. A pausing menu added by another mod is noticed
  only if the game is still paused, or the dialog's focus still lost, at the next player update;
  one that opens and closes between two updates is not seen. A pause without any menu likewise.
- A Buy refused as interrupted is reported as a decline, so the notice says "You declined".
- Terminator View's Settings panel uses the same top-right corner as the status card; shown
  together they overlap.
- `IsGamepadEnabled()` is true for any enabled gamepad, also one the player is not holding;
  those players keep the game's box.
- The displays stay on the last state for up to 500 ms.
