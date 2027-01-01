# Configuration UI

## Portrait standard

Use rounded rectangles for character portraits, including initials and fallback art.
The reference NPC and narrator card uses a 168 × 176 px portrait with 24 px corners.
On narrow cards, keep the aspect ratio and limit the portrait to 45% of the content width
so names and fields can wrap. Editor headers use 68 × 72 px with 10 px corners.

Keep compact lists and game controls at their existing scale. For smaller portraits, use
a corner radius of about one seventh of the shorter side, capped at 24 px. Clip the image
and its background to the same frame. Keep faces in proportion and preserve the shape of
surrounding controls such as the NPC wheel. This rule applies to portraits, not scene art.

## CHIM shell and NPC list

`/ui/` and `/ui/configuration?tab=npc` open the CHIM-branded configuration
shell and paged NPC cards. The cards read `/api/v1/edit/npc` and open the
existing editor through `#entity/npc/{character_id}`. Search and offset are
kept in the fragment query for Back, Cancel and reload. On screens at least
1024px wide, a plain click or Enter on a card opens that editor in a dialog
over the same list; Close, Escape, Back, Save and Delete return to the list in
place with the card focused. Direct links, reloads, Create, modified clicks
and narrower screens keep the full-page editor. Names never identify
records. Card flags are read-only; editing remains in the existing form.
The card shows the stored voice, profile ID and a shortened Oghma tag preview.
Race and gender are not separate NPC columns in the edit API, so this slice
uses the original generic portrait rather than deriving them from names.

In an NPC's Background Life tab, the On/Off switch controls roster enrollment.
Schedule, Control, Economy, Relation and Job can each be changed independently or
set to Inherit. These settings save immediately for the NPC across playthroughs,
separately from the main NPC Save; the displayed choices and their labels come from
the server (`json_schema.enum` and `enumNames`). Job Item (`bgl.job_item`, what a
miner or farmer brings back) is a plain text field with its own Save Job Item
button; it is not checked here, since the server looks the name up in the game
when it pays a shift. An empty field removes the NPC's own value.
Home Place is a search box over the location catalog (`assets/location-picker.js`,
`GET /api/v1/edit/locations?q=`). It offers the places `bgl.home` accepts: game
locations, and custom ones typed City, Town or Home that lie in another location;
places hidden from prompts are left out. The setting stores the name, so places
sharing a name appear once, as the one the server takes. Save Home refuses a typed
name the list does not have, and stores it as typed when the list cannot be read.

The configuration groups, font and card styling are adapted from the CHIM
UI. Both shells open with one top bar (`components/top-nav.twig`): the logo
(CHIM Home), three menus from `nav.menus` in `ui/nav.php` (**Roleplay**: Playthrough (Home,
Player, Events and the other pages of one playthrough), then Characters and Places & Lore;
**Settings**: Settings (Common, Models, Conversations, Context & Memory, World & Lore, Profiles), Tools (Prompts Manager, Server Plugins, Automations),
Plugins (the UI pages of enabled plugins, `/ui/plugin/<id>/<page>`, shown only
when one exists) and AI & Voice; **Control Panel**: Diagnostics, Monitoring and Data & Tools), their titles
in the CHIM title face with an icon, and left of the logo the assistant's own
title (its icon and name, larger and glowing), which opens its chat panel under it. **Distro Home**, a link out
to the DwemerDistro dashboard on port 8081 of the same host, is on the Home page
only. Each menu lists its pages
with their icons, its sections side by side; one opens at a time and Escape or an
outside click closes it, and double-clicking a menu title opens its first page
(`assets/top-nav.js`). Under the bar, a row shows the
pages of the current page's menu, one box per section; on Roleplay pages it shows
only the section that holds the page (`components/chim-nav.twig`). The pages of the Settings menu show one **Settings
bar** there instead (`components/settings-nav.twig`, `assets/settings-shell.css`),
in the top bar's format: every section of the menu side by side under a small
heading, the current page underlined in orange, and a Search button at the right
end. When the pages do not fit, they scroll sideways. Below 1000px the menus fold into one **Pages** menu.

**Search** (Ctrl K or Cmd K on any page of the HerikaServer shell, or the
Settings bar's Search button; `components/settings-search.twig`,
`assets/settings-search.js`) finds settings, pages, connectors, prompts,
plugins, profiles and NPCs, and opens the one chosen; it changes nothing. Pages
come from `ui/nav.php`. The first time it opens it reads the setting names and
places from `settings.js` (`ChimSettings.catalog`), the settings and their saved
values from `/api/v1/edit` and `/api/v1/edit/config`, the connector lists, the
prompt catalog and the installed plugins; profiles and NPCs are asked of the
server while typing. A setting found on the Settings page opens in place through
its row link (`#setting-global-<key>`), which keeps unsaved drafts; other
results are links that page's unsaved-changes guard still checks. The legacy Narration position is the Narrators
page of the Roleplay menu's Characters section (see Narrators below), a working page. The
legacy Action Editor position now opens the read-only
Action Catalog, and the Prompts Manager position opens the Prompts Manager
(see below).
Bare `/ui/` and `/ui/?section=home` open Home; `?section=roleplay` and
`?section=control` open their own hubs (see the sections below). Hub
destinations without a CHIM contract show an **Unavailable in CHIM** panel
naming the missing contract, and their tab links carry the same word for
assistive technology. Any other section value falls back to the Configuration
shell. The router names the page's tab (`nav_current`) and its menu
(`nav_menu`); the top bar and the row under it mark both.
All supported entity editors remain in **All records · existing
editor**, including profiles, global settings and connector configuration; its
first placeholder is "Loading NPCs…" only where the URL opens NPCs and a
generic "Loading records…" (or "Loading player…") elsewhere.
TTS Studio keeps its separate existing page. No legacy bulk mutation, import,
gallery or history-restore controls are added by the shell.

### Shared shell contract

There are two shells. Almost every page extends `herika-shell.twig`, the
HerikaServer pilot shell, with `title`, `styles`, `section_navigation`,
`content` and `scripts` blocks; its `.herika-embed#main-content` (with
`tabindex="-1"` for the skip link) is the scrolling frame that holds the page.
Only CHIM NPCs (`?tab=npc`) and `/entity/*` still extend the older
`shell.twig` (`title`, `styles`, `navigation`, `content` and `scripts`
blocks), through `app.twig`; Player uses `app.twig` with the pilot shell.
Supply `ui_base_path` (without trailing slash); the existing editor also uses
`api_base_path` and `api_root_path`. The router supplies `current_section`
(`home`, `roleplay`, `control` or `configuration`); pages that omit it are
treated as Configuration. It also supplies `nav_current` and `nav_menu` for the
top bar menus and the row under them. Shared CSS/JS
is loaded through the explicit asset allowlist in `ui/public/index.php`. The
current configuration tab opens a dedicated page or the existing editor. Hash
entity routes remain supported. The router also supplies `config_tab`, the
Configuration tab its URL opens (`ttscfg` for TTS Studio and Pronunciations;
none for `/entity/*`), so the shell marks that tab and its group with `active`
and `aria-current="page"` before any script runs. Page scripts may mark it
again, and the existing editor corrects it when a legacy `#entity/...` hash
opens another entity.

The pilot shell loads the HerikaServer stylesheets copied under
`assets/herika/` (see its `PROVENANCE.md`); they paint the dark surfaces,
headers and controls. Of those files only `shell-pilot.css` is chim's own, so
shared chim rules go there and page stylesheets keep their own layout.

`chim-shell.css` and `app.css` belong to `shell.twig`. `chim-shell.css` owns
its dark presentation: the donor `--chim-*` colour tokens, the `#171717` page
background with 15px body text, off-white page titles, one focus ring and the
bordered `.content` frame. `app.css` owns its control primitives (neutral
buttons, green save/commit actions, accent `.btn-primary`, red destructive
actions, 36px inputs, dialogs and the `.error`/`.success` callouts), with
zero-specificity `:where()` element rules; Player also loads it for the editor
pieces it shares with `/entity/*`.

### Page shell (required for every page)

Every Configuration, Roleplay and Control Panel page uses one page shell, owned
by `assets/page-shell.css`. Both shells load that file last.

- **Gutters and top spacing belong to the frame.** The scrolling frame
  (`.herika-embed`, or `main.content` in `shell.twig`) carries 10% side
  margins on desktop, 4% below 1200px and 10px at 760px and below, plus one
  10px top spacing. A page root adds no horizontal padding, side margin,
  centring or `max-width` of its own, and never sets its own top padding. Inner
  pieces may still limit their own width (a form column, a reading measure).
- **One header bar.** Every page opens with `components/ui.twig`
  `page_head(title, note, opts)` (`.chim-page-head`): the page name in the
  title font, a one-line purpose, and optional actions at the right end
  (`actions_html`; pass `focusable: true` when a script focuses the h1). Do not
  add big centred banners, separate `.page-title` headings or hidden h1s. A
  header that a script renders uses the same classes (`page-header
  chim-page-head`, `chim-page-head-title`, `chim-page-head-note`,
  `chim-page-head-actions`). The purpose line is short and accurate; longer
  guidance goes below the bar as lead text.
- **Where the bar goes.** It is the first thing in the page, on every page.
  The seven Global Settings categories are pages of the Settings menu, so Settings,
  Profiles, Narrators and Player open with the bar too. On TTS pages the
  Connectors/Studio switch sits inside the bar.
- **New tabs.** A Control Panel tab adds its purpose line to `control_notes`
  in `control.twig`; a Roleplay tab adds it to `roleplay_notes` in
  `roleplay.twig`.
- **Home** is the one exception: it keeps its own dashboard hero inside the
  gutters.

Check a new or changed page at 1920px and 390px wide. The header should sit at
10% of the frame on each side at desktop width, and the page should never
scroll sideways on a phone.

### UI conventions

- Match page titles to navigation. Capitalize each word in headings, tabs,
  settings, labels and actions, including short words as in `Reset To Default`.
  Preserve acronyms and product spelling. Keep help and messages in sentence
  case and leave user content and stored values unchanged. Use one `h1` per
  page and `h2` and `h3` for sections.
- Buttons follow the one family in `assets/buttons.css` (see "Buttons" below).
  Green is only for buttons that save, create or upload a change. Red is only
  for risky actions (delete, reset, wipe). Search, filter, refresh, export,
  preview, test and paging buttons use the neutral secondary style, and Cancel
  is always neutral.
- Emoji appear only in navigation: the hub navigation and section tab rows.
  Titles, headings, buttons and badges have none.
- The document title is `Page · CHIM`, for example `API Keys · CHIM`; tabs that
  are separate pages (Roleplay, Control Panel) each name their own tab.
- The navbar background shows no people. Its art may show landscapes,
  buildings, animals and creatures such as dragons, but no humans, elves,
  giants, trolls, riders or other humanoid figures, however small.
- Navbar art is drawn from real reference pictures of the game (screenshots,
  official concept art, game assets), never invented from a text prompt alone.
  A Skyrim dragon must look like one: wings that are its front limbs, two hind
  legs, a horned head. List the reference sources next to the art file.

### Buttons

Every page shares one button family, `assets/buttons.css`, with its colours and
sizes as `--chim-btn-*` tokens in `assets/css/tokens.css`. Both shells load it
after the page styles. Pick a button by what it does:

| Role | Class | Use |
| --- | --- | --- |
| Primary (green) | `btn-save` | The one main commit of a header, card or dialog: Save, Create, Upload, Apply changes. |
| Secondary (grey) | `btn-secondary`, or none | Everything else that acts: Export, Test, Search, Apply filter, Refresh, paging, Cancel. |
| Danger (red) | `btn-danger` | Only actions that destroy or reset. The confirm button names the thing ("Delete save"). |
| Ghost | `btn-linklike` | Repeated row actions such as View and Copy, so tables stay calm. |
| Selected | `aria-pressed="true"`, `aria-current` or `.active` | The chosen letter, filter or view in a group: accent outline, never a fill that reads as Save. |

- Sizes: default 36px; small 30px (`btn-sm`, Control Panel `btn-base`, filter
  letters); large 44px (`btn-lg`). They match the input heights. Server Logs'
  inline Trace and Copy tools are the one micro size, as ghost buttons.
- One radius (6px), one weight (600) and one focus ring for every button. Page
  CSS sets only layout (margin, width, flex), never a button's colour or type.
- A submit button is grey unless its class names a role, so give a real save
  `btn-save`.
- Footers put Cancel and secondary actions first and the primary or danger
  button last.
- A header with more actions than fit uses the More menu (`.chim-more`, as in
  the NPC editor): the common actions stay visible, the rest go in the menu,
  and risky ones sit after a rule in red text.

This slice makes no provider requests and changes no database schema or API.
It must also work below an installation prefix, e.g.
`/chim/ui/configuration?tab=npc#entity/npc/1`.

This directory contains the Slim/Twig configuration UI for CHIM.
The UI is available at `/ui/` below the application path, for example
`http://127.0.0.1:8100/chim/ui/`.

The Settings tab opens Global settings at `/ui/configuration?tab=settings`.
Global has seven categories (the `settings_tab` keys stay as they were, so old
links work): **Models** (`global-connectors`), **Voice** (`voice`),
**Conversation** (`prompt-rechat`), **Context** (`context-knowledge`),
**Memory** (`ai-memory`), **World** (`world`) and **Lore** (`lore`). `settings.js`
holds where each setting goes (`placement`), its plain label (`labels`) and its
plain description (`descriptionText`); the server keeps its fuller description
for the API and the assistant. Settings most players never change are marked
advanced (`advancedSettings`) and stay hidden on Global behind the **More settings** button of their
section; a Search or row link to one opens that section. Short
related rows (event checklists, rumor tables) share a compact card
(`compactGroups`). Settings edited elsewhere or not by players (NPC-only Background Life rules, the open mic microphone and
calibration the game sets, test-only modes and storage caps) have no row
(`unlistedSettings`). The **Prompt sections** list is the one control for the
first-meeting note, player identity, power awareness, nearby and listener
factions, ground items and active quests. Six old `context.include.*` switches for
those parts are retired.
Settings are Global first: every ordinary setting is edited once, as Global,
in its own category, and there is no NPC Defaults tab, switch or badge.
Named profiles are optional and hold only their differences from Global; an
NPC can still have its own overrides. Each setting resolves in this order:
the NPC's own setting, its profile, a kept NPC exception (below), Global, then
the built-in default. **Find a setting** on Global and Profiles searches
setting names, keys and descriptions across every category. Choosing a result
opens its category in place and focuses the row; it never edits or saves
anything.

Context holds the settings that change how big an NPC's dialogue prompt gets. Its last card, Prompt preview
(`context-preview.js`), shows the prompt one NPC would get now, unsaved drafts included, with estimated sizes
(characters / 4) on the card, the Context cards and the Prompt sections tiles. It asks
`POST /api/v1/context/prompt-preview` (`PromptPreview`), which writes nothing and calls no model; what the game
sees at the moment of a line comes from that NPC's last real dialogue prompt.

Rechat Limit, Rechat Chance, Idle NPC speech chance and
Dynamic biography fields, once profile only, now have a Global row too. With
no Global value saved they read exactly as before; a profile's own value (0
and an empty list included) still wins. Dynamic profile fields offer
Personality, Occupation, Speech Style, Goals, Core and Appearance (the first
four by default); they are rewritten from what the NPC lived, never the
Backstory.

The NPC editor shows **Dynamic Profile** as a choice: Inherit from Profile
(empty, stored as NULL), Yes (1) or No (0). Inherit follows **Dynamic profile
for NPCs** (`biography.dynamic.npc_default`) of the Profile, then NPC defaults,
then Global; that setting sits in the Biographies section of Global, Profiles
and NPC defaults. The NPC list icon and the "Dynamic profile" filter still
show only NPCs set to Yes.

The NPC editor's Roleplay tab has a **Dynamic profile (generated)** section.
It reads `GET /api/v1/edit/npc/{id}/biography/dynamic` and shows each
evolved value with the authored one under it, the recent developments, the
game date of the last update and "Queued since HH:MM" while a request waits.
**Update profile now** (`.../biography/dynamic/refresh`) is disabled, with
the server's reason under it, when the global switch is off, Dynamic Profile
is 0, the profile is locked, the NPC is inactive or has no actor, no model is
chosen or no fields are picked. **Revert last update**
(`.../biography/dynamic/revert`) asks for confirmation and sends the revision
it read. Both send `X-Chim-Request: biography-refresh`. Under the values,
**Prompts of the last update** lists a "View prompt" disclosure per call (each
field asked, and the recent developments); opening one reads
`.../biography/dynamic/prompts` once and shows the system and user messages
sent and the model's answer.

Rechat Limit and Rechat Chance are sliders (0 to 10 follow-ups, 0 to 100%)
paired with a compact number field, as in HerikaServer's profile editor.
Each follows the other: moving the slider writes the field, and typing a
whole number in range moves the slider. Typing is not clamped while you
edit; a blank, fractional or out-of-range entry is flagged under the row,
leaves the slider where it was and is refused at Save All, so it is never
saved. Unset reads Not set (the game's limit, or 100%) with the field
blank and stays distinct from 0. A key toward the end the thumb already
sits at still chooses that end. A limit above 10 saved before the slider is
shown as saved and sent back unchanged until the slider or field is edited;
the stored range (0 to 1000) is unchanged.

In Unprompted speech, each occasional comment has one chance slider (0 to
100%, 0 is off) and no separate switch: After-fight comments, Overheard
conversation remarks and Quest comments, next to Idle chatter chance. They
show on Global, Profiles, NPC defaults and NPCs, like the switches they
replaced. How often NPCs react to events uses the same slider but scales each
event's own chance (50 as set per event), so its caption reads "1× each event's
chance". In Per-event chance and wait, the overheard row has only a wait; its
chance is the Overheard conversation remarks slider, and the row greys out at 0.

Settings edits the Global chat connector rows directly. An assigned profile can override them.

**Kept NPC exceptions.** The protected record that held NPC Defaults (fixed
role `npc_defaults`, ID from `npc_defaults_profile_id` in `GET /config`, else
`llm_routing.npc_defaults_profile_id`) is kept, and the server still reads its
values for NPCs whose own settings and profile leave a setting unset. The page
reads it with `GET /profile/{id}/settings` and shows each stored value under
the Global row it overrides, with its exact value (Off, 0 and blank
included); a value whose setting has no row here, such as the diary wording
edited in Prompts Manager, is listed in a **Kept NPC exceptions** card with a
link to its page. An invalid stored value says it is skipped. Private NPC
Thoughts and the named-profile Latest diary context consent are never read
from this record, so they are not shown. **Use Global** stages removing the
exception; **Copy to Global** stages the Global row to the kept value and
removes the exception only after that Global value is saved, so those NPCs
keep their value; **Keep exception** undoes either. Save All removes it with
the existing revision-checked `PATCH /profile/{id}/settings/{key}`; a value
changed after the page read it is refused with a 409 and kept. Nothing is
copied or removed without that choice. If the record cannot be read, an alert
says the exceptions are not shown.

The record's historical `prompt` column is not shown, read or written by
Settings; removing an exception never touches it. Shared roleplay guidance
(Prompt & Rechat) and each NPC's own prompt are edited as before.

**NPC diaries.** Prompt & Rechat ends with an NPC diaries card holding the
Global row of the automatic diary after a wait: **Automatic NPC diary cooldown
(seconds)** (`diary.cooldown_seconds`; range and default from the schema; a
failed attempt counts). Its wording (`diary.prompt`) has no Settings row,
visible or hidden, for Global or a named profile: Prompts Manager is its only
editor, and the card links straight to it
(`tab=prompts&prompt=wait_npc_diary`) as the Global and named-profile wording.
Presets and transfers keep the value server-side as before. The card only
links to the other controls owned elsewhere: the per-NPC Auto Diary settings
(Edit NPC → General → Auto diary), the Diary Connector and the
named-profile Include Latest Diary Entry (Profiles), and the Player diary
(Player). No runtime behaviour, default or line cap changes.

**Diary Connector.** In Profiles → Connector Selection, choose the language
model connector and select **Save All**. NPC diaries use their assigned
profile's connector when set. Player diaries use the Global diary model.
Choosing **None** clears that profile's diary connector. Changing the
connector can require fresh player diary consent; automatic NPC diaries
follow the new connector while Auto Diary stays On.

**Private NPC Thoughts** (`dialogue.private_thoughts.enabled`, Off by default)
is an ordinary Global row in Prompt & Rechat → Dialogue; on a named profile it
sits in the same group right after Include Latest Diary Entry. The NPC's own
value wins, then its assigned named profile, then Global; NPC Defaults (the
kept record) are never read
for it. A cleared profile row therefore names Global or the built-in default as
its inherited value, never a kept NPC exception, and the Global page lists no
kept exception for it. Edit NPC → General shows **Private NPC Thoughts**
(Inherit, On or Off) right after Auto Greeting, with the same Metadata draft,
settings GET and Save as Auto Greeting; it appears only once that read reports
the setting. Off is saved as an explicit false, so the NPC stays off when its
profile or Global is On. Heard thoughts appear inline as subtle italic subtext
under their spoken NPC lines on **Roleplay → Events** (fetched in one batch via
`GET /api/v1/edit/context-event/private-thoughts?playthrough_id=...&ids=...`,
with a **Private Thoughts** toolbar toggle) as well as in the event's **View**
dialog.

Old links keep working. `tab=settings&scope=npc` (the retired NPC page) and
`profile=default` open Global Settings, in the category named by
`settings_tab` or the old `profile_tab`; `#setting-profile-<key>` opens the
same setting's Global row. The retired `#npc-default-prompt` anchor no longer
names a control, so such a link just opens its `settings_tab` category.
`scope=profile` links still open Profiles. The stage-direction cleanup row
that sat on the NPC page is in Prompt & Rechat → Inline narration.

The dedicated Profiles page (`/ui/configuration?tab=profiles`) manages named
profiles, presets and assignment rules (assignment still happens only when an
NPC registers, in rule order). Profile search and the profile actions sit
above the profile list. **Differences from Global** lists only the settings
this profile saves. **+ Add override** lists the settings that follow Global,
each with **Add override**; **Use Global** stages removing an override until
**Save All**. An override shows the value it replaces. A saved override equal
to that value stays stored and is marked **Same as Global** (or Same as
built-in), because a later Global edit would not move it. Scope and profile
links offer Save All, Discard and Cancel for drafts. Browser Back uses the
browser's unsaved-page warning. Existing profile links retain their selection
and category. The protected record is not listed; `profile=<its id>` shows a
pointer to Global Settings, where its kept exceptions are shown. The generic editors remain at
`/ui/entity/profile` and `/ui/entity/config`.

**Starter profiles** (beside Assignment rules, `assets/profile-starters.js`) opens a
dialog that previews the shipped starter (today only Companion): its changes in
plain words, its rule with the number of NPCs met it catches, and what happens
to the follower profile. **Create** sends the preview's revision, so a change
made meanwhile is refused and the preview read again. The result offers **Apply
to existing NPCs…**, which opens the Assignment rules dialog on that list.
**Remove starter profiles…** asks first, then lists what it deleted and kept.
Closing after a change refreshes the profile list. Quickstart's saved summary
links to `configuration?tab=profiles&starters=1`, which opens the dialog once.

The NPC editor's Info tab shows the NPC's saved profile and voice connector.
An NPC without an assigned profile uses Global settings.
Use the Profile control on General to change the assignment.

The NPC editor's General tab has a **Context Selections** card for
`context.prompt_excluded_sections`. It uses the first saved list from the NPC,
its assigned Profile, any saved NPC Defaults exception, then Global.
The built-in default leaves every eligible section on. A checked section
is included when available. Clearing a checkbox omits it. **Inherit** removes
the NPC's list, while saving with every box checked keeps an explicit empty
list. The ordinary **Save** applies the choice to this NPC's dialogue and Rechat.

Open **Create Character** in the in-game CHIM master menu with Magelight UI
or PrismaUI. Start a character or paste a version 1.0 export under **Import
character JSON**. Save the character before choosing **Spawn character**.
In **Basic**, describe a character or leave the prompt blank for a random
draft. Review the result before choosing **Save character** or **Save & Spawn**.
Switch to **Advanced** for manual editing, saved profiles, JSON import, voice,
goals, inventory and placement. Optional AI tools let you regenerate individual
sections and lock fields. Both modes share one draft, prompt and set of locks.

Generation sends the idea, current location, relevant fixed details and a
shortlist of catalog choices to the configured biography model. It falls back
to the large background model, then Characters & World. Manual creation works
without a model. **Save & Spawn** saves first. If placement fails, retry from
the saved profile. The web editor still supports **Import Bio** for existing NPCs.

The profile sidebar searches and pages 50 records by ID. Previous/Next preserve the open
editor and all drafts; record links and `profile_offset` retain the list page
on reload. Profiles have no slots: CHIM Chat's Profile menu lists every
profile by name.

Settings rows save independently with the existing expected-value/revision
checks. Save All sends only changed rows; it reports partial success and keeps
failed drafts. An unknown write outcome blocks retries until the user reloads
to inspect the saved values. Unsaved changes register the browser's leave-page
warning. A successful save refreshes connector summaries without replacing
other draft controls. Profile name, prompt, TTS and ITT fields retain
the existing API's lack of revision checks; only changed fields are sent.
A named profile's Profile Prompt has a **No prompt saved** checkbox, ticked
when the saved prompt is null. Ticking it stages null (the text is set aside
and the textarea disabled); unticking restores that text, or stages an
explicit empty prompt. A line under the field shows the saved and any unsaved
state (no prompt, an empty prompt, or this profile's own prompt) without
describing a prompt taken from elsewhere; Save All sends `prompt` only when
the staged value differs, so null and an empty prompt stay distinct.

Global Settings has no named presets, import or export. Profile Import, Export
and Clone copy the saved name, prompt, six active connector selections and
valid behavior overrides. Slot, default flags and other metadata stay local. Import requires explicit
mapping to this server's connectors; IDs from a file are never selected
automatically. Files use the CHIM format and are limited to 256 KiB. Provider
keys are not transferred. A profile create with an unknown outcome cannot be
retried from that dialog; check the saved profile list first.

This is an initial settings adapter, not full legacy parity. Preset and
provider-test dialogs are not ported here; profile deletion has its own
guarded confirmation.

## Shared keys and connector readiness

TTS Studio uses the same branded shell and AI & Voice tab strip. Its existing
sample library, playback, SHA-256 replacement confirmation, upload and explicit
audition flows retain their existing API and client. Legacy cloud sync, batch
cloning and fallback-voice administration are not supplied by this shell change.

Dedicated AI & Voice pages use the original hub tab URLs: `llm`, `ttscfg`,
`sttcfg`, `ittcfg`, and `keys`. Connector lists are paged and searchable;
selecting a record uses its ID in the URL. No connector is selected on the
initial list page. New records and selected records use separate edit forms.
The existing `/ui/entity/*` editors remain reachable.
Legacy entity-hash links on these hub URLs open that existing editor with the
requested entity and record instead of silently selecting a different record.

Connector forms get driver choices from their runtime wrappers. They retain
an unsupported saved driver visibly instead of choosing another one. Shared
key selectors show existing IDs, labels and presence only. Core and model
options use the edit schema; provider controls edit individual metadata keys,
including existing form descriptions, while Metadata JSON remains available.
Unchanged fields are omitted from saves. Metadata is one field: concurrent
edits have the existing API's last-write-wins behavior, with no new revision
check. An unknown write outcome blocks retries until reload and inspection.

The API Keys page renames labels without resending their key. Replacing a
stored key requires selecting Replace stored key and entering the replacement.
Blank input keeps the stored key. A new record is created only with Save.
Successful writes clear the credential draft; unknown outcomes keep it and
block retries. No existing key characters or fragments are shown or exported.
Show reveals only the new credential draft typed on this page, never a saved key.
This page currently uses explicit saves. Saved LLM and TTS connectors have
Clone and Delete, and a CSV transfer script is loaded for connector pages. Legacy preset grouping and
autosave and provider-specific lookup remain port work outside OpenRouter. In
the LLM editor, focusing Model or Provider reads OpenRouter's public catalog
from the browser without a key, cookie or referrer. A selection fills the field.
Each saved connector's test runs inline on its Test tab (no dialog). Opening
the tab contacts no provider; the LLM test only reads the saved connector's
availability and revision there, and sends one bounded request only after
Run test is selected. All four tests share one Request / Result layout and
status words. When another test holds the shared lock (429), the result says
Busy and that nothing was sent. Nothing is retried automatically; choose Run
test again.

A new connector's form offers a **Named setup** list: DwemerDistro LLM Studio
(local), Nano-GPT and Ploofy for LLM connectors; DwemerDistro LLM Studio (local
vision) and Nano-GPT vision for ITT connectors; Deepgram for STT connectors.
Choosing one fills only the driver, endpoint URL, a name when none was typed,
and for LLM connectors Enforce JSON and JSON Schema set to 0 (turn them on once
the chosen model is known to support them); Deepgram also gets `nova-3` when no
model is set. The model and the shared key are always chosen by hand. A shared
key already picked in the draft is cleared when the setup changes the endpoint
URL, so a key chosen for one provider is never sent to another; it is kept only
when the endpoint stays exactly the same. Nothing is looked up from the
provider, and nothing is saved until Save. Saved
connectors, defaults and assignments are never changed by a setup, and editing
a saved connector shows no setup list. Setups whose driver this server does not
run are not offered.

STT connector forms show Model, Language and Vocabulary, plus any other
stored provider keys. Speech input uses a fixed server time limit, so the form
has no time-limit field. A `timeout_seconds` key left in older metadata is not
shown as a field, and it is removed whenever the metadata is saved.
Other metadata keys are kept.

Save a provider key once under **API keys**. Each connector's **Shared API key**
picker references that existing record; it shows the label, ID and whether a key
is stored. It never displays key characters, copies credentials, guesses a key
from a label, or switches to another record when the selected one is empty.
Existing presets that point at an empty record must be explicitly reassigned to
the intended populated key. No migration changes users' credential references.

Global settings, NPC settings and profile settings show effective dialogue,
voice, vision and speech-input connectors, with their source and configuration
status. Global STT and player-TTS selectors list existing connectors. The player
voice retains its saved selection while disabled. The primary profile model is
used for dialogue; other model slots are not automatic dialogue failover.

**Configuration valid; provider not tested** means the stored configuration
passes local checks. Viewing these pages does not call providers, generate audio,
test credits or validate model/voice availability. Missing or empty keys and
invalid settings remain visible instead of selecting a fallback. Connector-form
status describes saved values; save and reopen to check a draft. Saving a global
setting refreshes its connector summary without discarding other setting drafts.

## Architecture

- Slim provides the UI routes and front controller.
- Twig renders the shared HTML shell.
- The browser client reads entity metadata from `GET /api/v1/edit`.
- All list, read, create, update, and delete operations use `/api/v1/edit`.
- The UI does not create database connections or access Doctrine entities.
- Viewing a playthrough shows its player background in its own panel, saved
  through `/api/v1/edit/playthrough/{id}/background` with a revision check.
  Clearing asks first. A conflict shows the saved text next to yours, and
  never overwrites it unless you confirm. When a save gets no answer, its
  outcome stays unknown: nothing is retried, and Check saved text shows what
  is saved now without settling the original request's outcome. Loading that
  text or issuing a new revision-checked save requires a confirmed choice,
  even when the observed text matches. Unsafe numeric revisions are refused
  by the browser. NPC dialogue does not consume this background yet.
  Untouched text is never sent; text you
  edit is sent with LF line breaks, as the browser keeps them.
- Server settings are grouped by the configuration registry. Saved profiles
  and NPCs have a behavior settings panel with Override and Inherit controls,
  the effective value, and its source. NPCs also show the model, voice,
  vision, and speech input selected by their saved configuration. These
  displays use no provider calls. A profile's primary model, voice, and
  vision are selected in the existing profile record form.
- TTS Studio (`/ui/tts-studio`, the AI & Voice tab, also linked from the
  existing-editor expander) is a separate page with
  its own script (`assets/tts-studio.js`) that uses `/api/v1/tts/studio*`,
  not the edit API. It lists the voice samples, plays one, replaces one with
  a single WAV file of up to 4 MiB after a confirmation naming the SHA-256 being
  overwritten (the server refuses with 409 when that SHA-256 is no longer
  stored; the library is then loaded again), uploads a first sample for a
  new voice ID (shown and sent in the
  stored form, as `VoiceSampleCache::normalizeVoiceId()` gives it: lower case,
  `_` for spaces, no `.wav`), and auditions a short line on a chosen
  connector only when Audition is pressed. The audition uses the connector's
  own voice mapping for the voice ID, or the sample when the connector uses
  samples; it is not guaranteed to sound like the sample. Writes send
  `X-Chim-Request: tts-studio`. A library read still pending when an upload
  starts is dropped, and Reload during an upload waits for it, so the list
  never shows a sample from before the write; the library is loaded again
  once the upload settles. There is no cloning, bulk upload, delete or
  settings editing here.

The UI derives the API path from the current application path, so it remains
compatible with installations hosted below `/chim/` or another path prefix.

## Local development

Install the PHP dependencies from the repository root:

```sh
composer install
```

With the project's normal Apache configuration, open `/ui/`. For a quick
local smoke test, run the repository root through PHP's development server:

```sh
php -S 127.0.0.1:8098 index.php
```

Then open `http://127.0.0.1:8098/ui/`.

## Voice preview

`assets/voice-preview.js` (with `assets/voice-preview.css`) adds a Voice preview
panel to an NPC record: `window.ChimVoicePreview.mount(container, {apiRoot,
characterId, voiceFilterControl})`, and `unmount()` when the record is left. It shows the NPC's saved
connector, voice and sample status from `GET /api/v1/tts/voice-preview`, and
speaks a line of up to 300 characters only when Preview is pressed; each press
may be charged by the provider. Stop stops waiting and playback, but the
provider may still finish the line. Unsaved form changes are not previewed,
except the voice filter: choosing one in the panel only auditions it and
leaves the form as it is. **Apply to form** writes the choice into the
record's `voicefilter` field (an exact filter ID typed there is chosen in the
panel too), and the record's Save stores it in `core_npc.voicefilter`, the
only filter field the UI sends. Save sends `voicefilter` only when the field
was set by Apply or differs from what the record showed when opened (typing in
the field drops an earlier Apply), so a filter saved meanwhile
elsewhere, or a stored value that is not a filter ID, is kept; an emptied
field is sent as `null`, which clears the filter. The panel needs the same
access as the preview API (any browser that reaches the server).
See [`api/v1/tts/README.md`](../api/v1/tts/README.md).

### LLM routing

Under Chat models, Configuration shows Active chat mode and the four default
profile slots. The profile editor uses those same fields. Choose an active
mode for new dialogue or set a connector for one slot. Inherit clears a slot
and lets the resolver use the Global or Standard fallback.

Background models shows the Default background model and the Default model
for Decisions and Characters & World. Task connectors also has a Size group
with Small (`llm.background.small_connector_id`) and Large
(`llm.background.large_connector_id`) when the catalog lists them. A fresh
database assigns Gemini 3.1 Flash Lite to Small and DeepSeek V4 Pro to Large.
An explicit task connector or Off setting takes precedence over a group default.

Settings > Connectors has one Decisions card. Its Decisions connector,
`llm.decisions_connector_id`, is the global decision model used by Director orders and NPC
action decisions. An empty or failed decision model uses Small background. Director text keeps its Director chat model under
Task connectors. A collapsed Overrides disclosure holds the per-feature pickers:
Scene classification and its connector (empty uses the Decisions connector),
Quest Engine (Off saves an explicit 0; empty uses the Decisions connector once
the server declares no default, otherwise Off stays the only empty choice), STT
targeting (empty is local targeting only) and Oghma routing (empty is built-in
matching only). Decision pickers list only decision connectors: the server's list
keyed by the setting, else the general LLM list filtered by the decision models. A
stored ID that is not a listed decision connector stays selected, is named
"not a decision model" and the row says "Choose a decision connector."; nothing is replaced or
saved until the user chooses. Settings import maps these connectors like the
other connector settings and skips retired settings from older exports.
Decisions uses a fixed server time limit, so Settings has no Decision time
limit row, and Settings import skips `decisions.timeout_ms` as a retired
setting. The Decisions switch and confidence floor are unchanged.

### Player

Configuration > Player opens the active playthrough's bio and global player
voice settings. Use the Playthrough selector for another timeline, or the
Playthroughs entity editor for the full paged list.

### Narrators

Narrators is the narrator directory; its URLs keep `tab=narration`.
`?tab=narration` opens the newest playthrough's directory, `&playthrough=<uuid>` names one, `&entity=<uuid>` opens
a narrator's own page and `&entity=new`
starts a new narrator, each with Narrators marked in the Roleplay menu. Unknown or malformed
IDs show "not found" instead of another record. The directory has cards only;
the editor is a full page with General (name, profile, voice, the
Off-by-default shared-history switch and what it sends to the AI provider),
Roleplay, Automatic lines (welcome, random, bored and quest comments; the quest
comment cooldown is labelled as the one cooldown NPC and narrator comments
share, read from the selected narrator), Books and Prompts (the seven prompt
texts) tabs, a sticky Save and a breadcrumb back. A dot marks only the tab with
unsaved changes. An optional setting the narrator does not store yet is sent
only once it differs from its default. A save keeps the revision check, and a
create sends a `request_id` that an exact retry repeats.

The Behaviour tab's "Narrator actions" card holds one switch,
`narrator_actions_enabled` (on by default). Off keeps every narrator action from
this narrator even when the Actions page has them on; on leaves the Actions page
to decide. The card links to Configuration → Actions, which owns which actions
exist, their caps and the global switch. It reads `GET /edit/action-metadata`
once per page and says "Narrator actions are off globally on the Actions page"
when every narrator-scoped action is off there; the switch stays editable.

Delivery: when Skyrim has reported a checkpoint for the playthrough, the
"Send to the last checkpoint Skyrim reported" checkbox is ticked when the
editor opens, so Save targets it; unticking keeps a chim draft, which
"Send draft to last checkpoint…" can send later, and a draft applied on
another branch offers "Reapply to last checkpoint…". With no checkpoint
reported yet, a save applies the next time a save of that playthrough loads
(chip "Next load"). A narrator shows "Confirmed by Skyrim" only when the last
reported checkpoint holds exactly its saved settings; every confirmed sync
makes a narrator without a pending change mirror that checkpoint.

The narrator the last reported checkpoint had selected carries "Selected in
last load" and is named in "Choose who narrates"; selection is saved per save
and changed in CHIM Chat, never here. Before any load is reported the
built-in narrator carries "Lead Voice". Retire… (asked first; not for
the built-in narrator) hides a narrator, frees its place in the 32-narrator
cap, and leaves it out of the branch at the next load; older saves keep it.
Retired narrators are hidden unless "Show retired" is ticked, and open
read-only. When Global connectors only is on, the profile hint says the
narrator uses the Global connectors. The Voice ID is the narrator's own voice,
and the voice preview's filter is preview-only.
The shipped The Narrator carries a small "Built-in" label. Before any
playthrough exists the directory shows it as a read-only preview card, and
`&entity=default` opens its preview page, with nothing to save. Once a
playthrough is known its built-in narrator is an ordinary record, listed first
and edited like any other, and `&entity=default` opens that record. The page
never adds a built-in narrator the server did not send. Old
`?tab=narrators` URLs redirect here with the same arguments.

**Inline narration** is a Global Settings card, Prompt & Rechat → Inline
narration, saved with that page's Save All and leave-page guard and found by
Find a setting. **NPC replies** holds NPC stage directions
(`dialogue.inline_narration.mode`: Off, Subtitles only, NPC voice, Narrator
voice), Clean up NPC emotes (`…strip_npc_marks`) and Include stage directions
in dialogue history (`…preserve_in_context`). **Player speech** holds Marked
\*text\* in your voice (`player.input_asterisks`) and Stage directions in
generated speech (`player.respeech_stage_directions`). They are ordinary
Global rows with the same keys, defaults, Reset and revision-checked
`PATCH /config/{key}`; Off and false are saved values. A value the protected
NPC Defaults record still keeps for one of them is shown under its row, with
Use Global and Copy to Global. **Clean up NPC emotes** is Global only and
on by default. Open **More settings** in **How NPCs reply** under **Conversations** to see it in
**Stage directions**. The card links the shared Inline narration instructions and, when the
prompt catalog lists them, the Narrator voice and NPC voice prompts in Prompts
Manager, and says which one the chosen mode uses; Prompts Manager links back
to `?tab=settings&settings_tab=prompt-rechat#narration-inline`.

Old links still open the card: `?tab=narration#narration-inline` and
`?tab=narration#setting-global-<key>` (the retired Narration card) are
forwarded by the Narrators page, and old Player links
(`?tab=player#player-voice-player-input-asterisks` and
`#player-voice-player-respeech-stage-directions`) open the matching Global
row. The Player Voice card links to the card. Global Settings never links
back to either page, so no forward can loop.

### Oghma Infinium

The Oghma page separates supplied articles from authored additions. Search or
open a topic, then edit only your own basic/advanced text and tags. Supplied
text stays read-only.

### Assignment rules

Profiles > Assignment rules opens the dialog that chooses which profile a new
NPC gets the first time it is met. Left, the follower profile and the ladder of
rules down to "Otherwise Global"; right, the selected rule as one sentence
(Basic) or its exact fields (Advanced), with a live preview of the NPCs it
catches. "Apply to existing NPCs" lists exactly what would change and can be
undone. Under 760 px the panes swap with "← All rules"; at 480 px and below the
dialog fills the screen. See [the rules](../managers/NpcRegistration/profile-rules.md).

### New profiles

Profiles > New creates a blank New Profile and opens it for editing. Creation
checks unsaved edits and blocks duplicate/uncertain submissions. Import/Clone
creation dialogs stay open during writes.

### Control Panel

Audio & Image Cache shows file names, sizes and modification times for published
audio on the server. It reads only the top level of the audio cache, examines at
most 2,000 entries and shows up to 300 files. An incomplete listing may omit
files newer than the displayed rows. Voice samples are managed in TTS Studio.
Audio playback and the image gallery require separate asset-serving contracts.

The branded menu opens Control Panel with Request Logs selected, as does any
missing or unknown `tab`. The eight tabs keep the donor order in the donor's
grouped strip (Diagnostics, Monitoring, Data & Tools), the same strip as
Configuration and Roleplay, so Server Logs is still first, at
`/ui/?section=control&tab=srvlogs`. It is one read-only log viewer. It opens on
All logs: every chosen log (server events, application, PHP, PHP-FPM, Apache
errors, and optionally Apache access) merged into one timeline, each line tagged
with its log, read in one request; Load older reads only the log the merge is
waiting for. Or pick one log (a journal view or a runtime log), a
time range and the levels, and search the message text; matches are highlighted.
Only the selected log is read, newest first, up to the chosen row count. Live
shows new lines at the top every few seconds while the page is visible and
pauses itself after 15 minutes without activity; lines that arrive while the
list is scrolled wait behind a "new lines" button. Collapse repeats folds
identical consecutive lines into one row with a count. Wrap, UTC or local time,
Previous/Next error (N and Shift+N), Copy on each row and Download .txt are in
the toolbar. PHP stack traces open under their entry. Runtime messages are
shown after the server redacts credentials. Trace on a request, chain or
session ID searches the whole journal once (also `?id=`); request log and queue
IDs link to those tabs. The address keeps the log, search, levels and range.
**Diagnose** opens a side panel where you can ask what is wrong. The assistant
uses the background model from Settings > Models. It reads the logs and recent
LLM requests (read-only) and answers with the evidence and next steps; "Checked"
lists what it read, with links that open those logs. **Ask** on a row attaches
that line. "Explain the errors in view" attaches the errors shown. Nothing is
sent until you ask, and each question appears in Request Logs.
Request Logs remains available for model payloads.
A tab that starts no group joins the group before it. Request Logs
has a read-only table and request/result payload dialogs. Other tabs identify
their unfinished contracts; Clear Log remains unavailable.

Response Queue is also available in Control Panel. It inspects stored messages
without consuming delivery. View includes the original request, response payload,
timestamps and notification state.

The former Latency tab is retired. Its bookmarks
(`/ui/?section=control&tab=latency`) redirect to Request Logs.

### Roleplay Events

Roleplay opens Events (`?section=roleplay&tab=events`) with the active playthrough selected.
Old bookmarks redirect to Events with their filters and selected record intact. Choose another
playthrough to inspect its own events. **Hide event type** excludes a type from
paged and live results across saves in this browser. Use **Show** to restore a
type or **Show all types** to clear several. Recording, AI history, direct links
and Delete latest are unaffected. View includes the full record; names are
current catalog labels and game time uses the server formatter. Other Roleplay
destinations and unsupported event operations remain explicit gaps.

### Shell browser evidence

The integrated shell has real-browser checks for donor tab dimensions/fonts,
header emblem size, responsive wrapping and NPC card/detail routing against an
isolated database. Those measurements describe the earlier tab labels.

### Integration status

Seven UI lanes are merged into `unstable`: #269 (Settings), #270 (knowledge),
#271, #273, #274, #275 and #276. Each lane had its own browser checks before
merge. The shell follow-up was also checked across the combined UI against
disposable PostgreSQL data in Edge at 1440, 768 and 390 pixels. That pass
covered page rendering, navigation, keyboard focus, reload and history,
representative loading and failure states, and read-only Settings inheritance
and overrides. Phase 2 (#272) remains a draft.

### Roleplay Memories

Memories shows stored long-term records in a selected playthrough. Filter by
public/private owner, participant, text/tags or source; View opens full literal
text and provenance under those same filters. IDs retain full precision. The
page is read-only: Edit/Delete/Sync need separate native contracts.

### Roleplay Background Life

Background Life lists the NPCs on the Background Life roster of the active
playthrough: their modes, where and when they were last seen, their last run
and a Run now button (`POST /api/v1/bgl/run`, `X-Chim-Request: bgl-run`);
a driven NPC also gets Re-send and Release (`POST /api/v1/bgl/drive`,
`X-Chim-Request: bgl-drive`). Every NPC has an Inception form that plants a
thought its next run follows and queues that run (`POST /api/v1/bgl/inception`,
`X-Chim-Request: bgl-inception`); the planted thought shows under it until a
run uses it.
Below it, the journal shows their thoughts, diary entries and letters, newest
first; a click on a name filters it. Data comes from `GET /api/v1/bgl/journal`.
See `managers/BglManager/README.md`.

### Items

Configuration → Items browses supplied items and custom overrides
by plugin/local base FormID. Search, A–Z, custom-only filtering and paging keep
the current selection. Add/Edit reads the current saved revision before changing
names, descriptions and tags. Supplied records stay read-only. Blank custom
descriptions use the stock text. Character creation can use a plugin and ID alone.

Import UTF-8 CSV (`plugin,baseid,name,description,tags`) or native JSON, review
every affected row and replacements, then confirm one atomic apply. Export
Custom CSV or JSON downloads the complete custom set; JSON preserves nulls.
Reset requires a complete JSON backup download request and explicit confirmation.
Legacy four-column exports and creator files with `form_id` work too.
Omitted columns preserve existing values. Transfers are capped at 2,000 rows
and 4 MiB without partial results.

### Animations

Configuration → Animations lists shipped Skyrim gestures. Search and category
filters apply together. The Enabled switch controls whether chim can offer the
category and select that variant. Record details identify the idle CHIM asks
Skyrim to play.

### Action Catalog

Configuration → Action Catalog (`/ui/configuration?tab=actions`, GET only) is
server-rendered by `action-catalog.twig` from `ActionCatalog::read()`. It lists
the built-in actions as the prompt classes define them and the actions each
installed plugin's manifest declares (`provides.actions`), with owners,
same-ID claims and per-turn conditions. It reads `core_plugins` rows and
manifests only; it never runs the plugin host, hooks or providers, and it
cannot tell whether an action is registered or offered to an NPC on a turn.
A failed plugin read shows an alert while built-ins stay listed. One toolbar
holds search, a status filter (All, On, Off, Changed, Built-in, Plugin),
category chips with counts, and **Test an NPC**. `action-catalog.js` groups the
rows by category and filters them locally; without JavaScript every entry is
shown in one list. The page edits the metadata and offer rules of every built-in
and plugin content action (a plugin's `content.actions`); the donor editor's
other write operations remain out of scope.
The Narrator group's switches and caps are global; one narrator can still have
narrator actions off on its Narrators page (Behaviour tab).

Each row has an on/off switch that saves at once
(`PUT /edit/action-metadata/{owner}/{id}` with `expected_revision`), and each
category header's switch turns every shown action of that category on or off in
one `POST /edit/action-metadata/batch` with fresh revisions. Clicking a row opens
the editor: **Text** (label, summary, description, result message), **Behaviour**
(on/off, Ask before doing this where it applies, category, the action's typed
values such as the price cap or a content action's plugin settings, and its
cooldown) and **When offered** (name and
faction lists and the context rules). One **Save** writes the metadata and then
the offer policy at the revision the first write returned, because both share one
row revision; **Reset to default** resets both. Read-only details (wire name,
owner, inputs, confirmation family, plugin facts) sit under **Advanced**.
Advanced shows plain names (ID, owner such as Core, Companion orders, NPC Plans
or Narrator, where it is used, outcome, confirmation); the code's own names, the
game flag and migration IDs sit in a collapsed **Technical** fold.
A switched-on action that another setting still holds back (`ActionCatalog::needs()`:
Soulgaze, a music service, the per-NPC Background Life return-home
setting) shows **Not offered yet** or **Needs an NPC setting** and an "Also needs"
line with a link. When no dedicated model, Small background or action fallback is
usable, or decisions are switched off (`ActionCatalog::choosing()`), a notice at the
top says no actions will be chosen. Settings and connector rows are read; no
connector is called. The Narrator group links to the Narrators page.
A content action has no Delete: disable or uninstall its plugin. **Test an NPC** opens
the offer preview, which names the rule that hid an action on the recorded turn.
Interact recipes sit in a collapsed panel at the bottom.

A plugin declaration carries no metadata projection, because the page render
never starts the plugin host. Opening its editor reads
`GET /api/v1/edit/action-metadata` once per page (local browsers only; the route
loads enabled plugins' registrations, never dialogue hooks, provider
descriptions, handlers or models). A failed read is not cached: the editor shows
the error and **Try again**. The section then matches the exact owner (manifest
id, such as `rumor-desk`) and case-sensitive action ID (such as `TellSecret`):

- an accepted projection shows the same editor with the accepted owner and ID,
  enabled, label, description, summary and each typed value the provider
  declares (boolean, integer or string, with the server's bounds). Writes use
  `PUT /edit/action-metadata/{owner}/{id}` or `…/reset` with
  `expected_revision` and `X-Chim-Request: action-metadata`, as for built-ins;
- a saved row the list reports under `unowned` (`missing_owner`) shows a
  read-only notice with its revision: no accepted provider owns it in that
  server process, so it is not applied and cannot be edited or reset here;
- otherwise a read-only notice says no accepted provider published editable
  metadata for that ID.

A stored row whose owner has no declaration on this page is not listed.

### Prompts Manager

Configuration → Prompts Manager (`/ui/configuration?tab=prompts`) is
server-rendered by `prompts-manager.twig` from `PromptTemplateCatalog::catalog()`
and served with `prompts-manager.js` and `prompts-manager.css`. Search by
feature, name, key or variable. The detail pane shows shipped text where
available, explains prompts composed at runtime and links to the relevant
settings or editor. Private runtime content stays out of the catalog.

Select a prompt to see **Default Prompt** and **Custom Prompt** together.
**Save** applies the custom wording and **Clear** restores the default.
Preview with sample values, previous wording and fixed instructions open
on demand. The wait-triggered diary edits the existing configuration value
for Global or a named profile; a wording kept on the protected record is
offered as **Kept NPC exception** so it can be reviewed or cleared. Shared Prompt head is in
Global Settings. NPC, profile and narrator wording uses its own editor.

**Export CSV** downloads `CHIM_prompts.csv` in UTF-8. Keep the header
`id,name,default_prompt,custom_prompt` and edit only `custom_prompt`. Keep the original
default so CHIM can detect outdated packs. You can remove rows you do not need.
**Import CSV** previews changes and saves the checked rows together. Blank or
unchanged wording leaves saved prompts alone. The file covers editable defaults
and active custom replacements. Fixed instructions, token limits, old additions,
inactive overrides and profile settings stay separate.

For automatic import, put `<Pack>_prompts.csv` directly in `Data/CHIM/` (4 MiB maximum).
CHIM skips unchanged files. A changed file can update its own previous wording
until someone edits or clears it. Use the manual preview to replace those edits.

The revisioned wording API is at `api_root_path` + `/prompt-templates`.
Saved first-meeting additions retain their original scope until edited or
reset. A subpath install serves the page at
`/chim/ui/configuration?tab=prompts` and the API at `/chim/api/v1/prompt-templates`.

### Locations

Roleplay → Places & Lore → Locations (`/ui/configuration?tab=locations`)
renders `locations.twig` with `locations.js`/`locations.css`, both served from
the asset allowlist. The tab link carries no `#entity/…` fragment; the page
keeps its own state in the query (`location_kind`, `location_offset`,
`location`). It browses the game catalog read-only and edits only a named
place's name and radius through `api_base_path` + `/locations`, which
`api/index.php` answers before any plugin hook and before the generic edit
route (see [LocationManager](../managers/LocationManager/README.md#location-editor-api)).
At the document root the page is `/ui/configuration?tab=locations` and calls
`/api/v1/edit/locations`; under a subpath install it is
`/chim/ui/configuration?tab=locations` and calls `/chim/api/v1/edit/locations`.

### Oghma catalog management

Oghma Infinium → Catalog Management opens the fixed bundled catalog's status and
sync page. Page load reads status only. Review validates the package and shows
its version, checksums, complete counts and custom-only collisions; collisions
are paged 50 at a time with links to the exact authored topics. Confirmation
enables one digest-bound sync only when it is supported and needed. Matching
packages are a no-op. Stale reviews require a fresh review; unknown outcomes
block further syncs until reload while still allowing a status refresh.

Authored additions stay unchanged. Factory replacement/hiding and authored
metadata/dynamic quest actions remain explicit compatibility blockers under the
user-approved CHIM model. Existing browsing and author forms keep their own
page/script.

### Authored Oghma transfers and recovery

Oghma Infinium → Authored Transfers & Recovery opens a separate management page.
It makes no data request on entry. Export downloads complete native JSON as
original text; Import / Recovery sends the original UTF-8 file to native
validation, then shows normalized topics/text/tags, kind/source, exact provenance
JSON and timestamps in 50-row pages. Only the returned normalized document and
review digest are applied. Matching rows keep their saved timestamps; an
unchanged-only file needs no apply. Conflicting rows are never overwritten.

Authored list/editor removal links carry the exact topic and preserve the
existing dirty-draft navigation guard. Review one or all authored removals,
request the exact backup download, check you have the file, then explicitly
confirm permanent removal. Recovery uses the same reviewed native import.
Supplied articles stay unchanged. Stale reviews require a new review; uncertain
results block further writes until reload, with read-only export still available.
Native documents support 5,000 rows/16 MiB, without partial transfers. Compatible
legacy conversion is described below; whole-article replacement CSV stays blocked.

Expand Convert a Legacy Oghma File on the authored management page. Choose Legacy
JSON or Named-column CSV explicitly, then review the UTF-8 file (64 MiB/20,000
rows). Conversion writes no data. The result shows unchanged/addition/review
counts and full JSON rows in pages of 50, preserving exact provenance digits.
Download complete additions and human-review files as original server text.
When rows need human review, request that download before explicitly choosing
to review only the compatible additions for native import. This opens the
existing native preview; applying still requires its separate confirmation.
Oversized native additions remain downloadable intact, with import disabled.

### Home world blocks

Home opens on the playthrough's world, not on server status. Under the active
playthrough it shows the Background Life board (the same `ChimBglMap` map and
roster panel as the Background Life page), the latest Adventure log chapter
beside Recent dialogue, then rumors, the Civil War holds (Dynamic Oghma World
State), the newest Background Life letter, Soulgaze picture and bard song.
`assets/home-world.js` draws them from the GETs their own pages use
(`bgl/maps`, `bgl/map`, `bgl/journal`, `event-calendar`, `oghma-updates`,
`gallery`, `music/songs`) and their own markup and CSS (`roleplay.css`,
`knowledge.css`). Each block stays hidden until it has something to show, and
opening Home calls no AI provider and asks nothing of the game. Service status is one
ribbon under the cards; shortcuts moved into "More stats & tools".

**Test Reply Models** sends an empty JSON object to `POST health/llm` with the
`reply-models` request marker. It checks the global dialogue mode, rotation,
backup and enabled decision routes in parallel. Shared connectors run once.
Reopening the report costs no requests. The single-model GET is unchanged.

### Home Detected Mods

Home → CHIM Stats → Detected Mods shows the server's latest recorded full/light
plugin load order in pages of 50. The count excludes retained plugins with empty
recorded prefixes; those rows are counted separately. Refresh restarts at the
first page. This is a read-only, server-wide manifest viewer, independent of the
active playthrough and game liveness.

### Home Locations

Home → CHIM Stats → Locations browses shared game/curated locations plus player
locations in the selected playthrough, 50 at a time. With no active playthrough,
only shared locations are shown. Game identities use plugin/local FormID;
curated/player places use catalog IDs. This read-only list does not validate or
trigger travel.
