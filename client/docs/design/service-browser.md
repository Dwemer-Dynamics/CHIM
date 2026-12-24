# Server browser

This slice supplies a local browser shell for a fixed set of the configured
server's existing pages: Server Home, Background Life, the narrator and player diaries, the Player page,
the configuration pages the CHIM Settings window links to, and a plugin's own web page. Those are the
server's own pages, not native CHIM windows (Diaries, Plugins and CHIM Settings are native windows,
`DiariesView`, `PluginsView` and `ConfigManagerView`, that link to them); the packaged debugger is not
offered. Background Life has a native page too (`docs/design/background-life.md`); its Open On Server and
History links open the server's page here.

## Supported destinations

`BrowserView::Page` is the allow-list. Each value maps to one fixed path below
the configured HTTP base, as chim routes it in `ui/public/index.php`:

| Page | Path | Opened from |
| --- | --- | --- |
| `HOME` | `/ui/` | CHIM menu > Server Home |
| `PLAYER` | `/ui/configuration?tab=player&ingame=1&playthrough=<id>` | CHIM menu > Player |
| `BACKGROUND_LIFE` | `/ui/?section=roleplay&tab=backgroundlife` | Background Life page > Open On Server |
| `BACKGROUND_LIFE_HISTORY` | `/ui/?section=roleplay&tab=backgroundlife&bgl_tab=history` | Background Life page > History > Open history on server |
| `NARRATOR_DIARY` | `/ui/?section=roleplay&tab=diaries#narrator/<playthrough>/<session>` | Diaries window > Narrator Diary |
| `PLAYER_DIARY` | `/ui/configuration?tab=player&ingame=1&diary=1&playthrough=<id>` | Diaries window > My Diary |
| `MODELS` | `/ui/configuration?tab=settings&settings_tab=global-connectors` | CHIM Settings > Open On Web: Models, or Edit On Web on a connector or `llm.` setting |
| `SETTINGS` | `/ui/configuration?tab=settings` | CHIM Settings > Edit On Web on another global setting |
| `PROFILES` | `/ui/configuration?tab=profiles`, with `&profile=<id>` for the profile on screen | CHIM Settings > Open On Web: Profiles, or Edit On Web on a profile setting |
| `NARRATORS` | `/ui/configuration?tab=narration` | CHIM Settings > Open On Web: Narrators |
| `PROMPTS` | `/ui/configuration?tab=prompts` | CHIM Settings > Open On Web: Prompts |
| `NPCS` | `/ui/configuration?tab=npc#entity/npc`, with `/<id>` for the NPC on screen | CHIM Settings > Edit On Web or Delete On Web on an NPC |
| `PLUGIN_PAGE` | `/ui/plugin/<id>/web/<file>?chim_embed=1` | Plugins window > Open <page title> (`openPluginPage`; the path is the server's own `page.path` from its plugin list, checked by `isPluginPagePath`) |

The native code adds the loaded playthrough (and, for the narrator diary, the session) to the player and
diary pages, and the record on screen to NPCs and Profiles. CHIM Settings sends only a named destination
(`models`, `profiles`, `narrators`, `prompts`, `npcs` or `settings`), never a URL.

`openFromMenu(page)` first takes focus from the CHIM menu. `openAfterHandoff(page)`
is for a window that already closed itself after checking that it owned the
keyboard (Background Life). Both then wait, in checks on the game thread every
50 ms for up to 2 seconds, until the pause and focus of the closed menu have
lifted; a game menu or another CHIM window opening meanwhile, a load, or a
newer request drops the open. Neither accepts a path: an action name that is not on
the list is ignored by the calling menu, and `browser.js` refuses any URL whose
path and query after `/ui/` are not on its own copy of the list before it creates a frame:
the 12 fixed pages in `PAGES` (after it strips the playthrough, session and record parts above)
and the `PLUGIN_PAGE` pattern.
A trailing `/api/v1` is removed from the base, matching the native API client.
Credentials, query strings, fragments, encoded separators, dot segments and
invalid ports are refused. No address is accepted from the page. No server URL
or private content is logged by this module.

The existing server page remains responsible for its data, validation, saves and
navigation. The local shell does not read its DOM, duplicate its API or grant it
a native command listener.

## Appearance and close behavior

The original CHIM browser at donor commit `fc56996b5cb2189a20f103b5bce289486558f391`
created a remote view and injected an 80% by 80% window with content scaled to
80%. Its packaged `browser.html` was never opened. This shell follows the
reachable window's proportions, orange trim and scaling. It reserves a strip
for Close and a privacy notice so navigation cannot remove or cover them.
Below 900 pixels it uses 96% width and unscaled content for readable controls.

Close always opens a local confirmation, with Keep open focused. Cancelling
preserves the same remote document and its drafts. Confirmation sends the exact
opening receipt to native code; only a matching native close clears the frame.
Escape in the local shell opens or cancels that confirmation. Escape inside a
cross-origin page cannot reach the shell; use the persistent Close button.

The frame is absent before opening and removed on close. No private content or
draft is cached in local storage. Game ending forcibly clears it and discards
unsaved drafts. This does not cancel or roll back server saves already submitted.
The server's own conflict and unknown-outcome rules still apply.

The frame sandbox permits scripts, same-origin server API calls, forms and
dialogs. Popups, top-level navigation and downloads are not enabled. A link can
navigate the embedded frame to another origin. Use a normal browser for file
exports or links that open a new window.
This is a limited in-game access surface, not full web-browser parity.

## Required integration hooks

The shared integration owner must apply these together:

1. Add `src/ui/BrowserView.cpp` and `.h` to the plugin target in CMakeLists.
2. Include BrowserView in GameEvents; initialize with the other Prisma views
   and call `onGameEnding()` from the existing game-ending/load invalidation path.
3. Add menu actions for each page, calling `openFromMenu(page)` from the CHIM
   menu or `openAfterHandoff(page)` from a window that closed itself. Update the
   paired page versions.
4. Include `BrowserView::isVisible()` wherever existing modal-view admission
   checks prevent competing input, particularly ConfirmedTrading.
5. Package `browser.html`, `browser.css`, `browser.js` through the existing Data
   copy. No new shortcut, configuration key, route or database change is needed.

Do not add a Debugger control or any page outside the list. Native iframe loading, typing, scrolling, sandbox enforcement, modal
dialogs, focus release and game-load teardown still require game validation.
Desktop browser receipts are simulated and cannot establish those behaviors.

## Remaining native page prerequisites

The server pages above stand in for the original's native windows. A native
CHIM window for each still needs:

| Original page | Missing current service |
| --- | --- |
| diaries.html | Owned durable entries and generation; exact author/playthrough identity; bounded people/entries/content reads; save/load visibility and revision rules. Entry audio separately needs content-version cache identity, cost and cancellation. Memory summaries are not diaries. |
| quest_manager.html | Authored quest representation, validation, generation/activation runner, stable quest/actor/playthrough identity, progress reads, cancellation and recovery. The private dialogue-bound journal observation is not a public quest catalog. |
| background_life.html | Enrollment/scheduler, actual activity/letters producer, scoped history, actor tracking/map calibration, spawn/delivery acknowledgements and recovery. Rumors are served by Dynamic Oghma (Add Rumor, lifetimes, rewind). |
| debugger.html | Allowlisted byte-bounded redacted diagnostic reads and explicit timing provenance. The donor packaged page has no shipped caller; its Logs shortcut opens the remote control panel instead. |

The service browser does not modify the memory, diary or worker owners' systems.
