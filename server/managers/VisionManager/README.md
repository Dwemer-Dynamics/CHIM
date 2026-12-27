# VisionManager

Background vision: the game sends a frame of its window now and then while the
player stands idle, and a few seconds after the player arrives at a place, and
the server describes what an NPC or the place looks like and keeps the text. A later reply reads the stored text from the database
and calls no provider.

## Store

`core_vision_description` (`VisionDescription`, `VisionDescriptionDAO`) holds
one row per subject:

| Subject | Key | Scope |
| --- | --- | --- |
| NPC appearance | `subject_kind = 'npc'`, `subject_id` = character_id | one playthrough |
| Location look | `subject_kind = 'location'`, `subject_id` = location catalog id | every playthrough (`playthrough_id = ''`) |

Each row has `description` (made from a frame), `authored` (written by an
author), `locked`, `gamets` (game time of the frame), `described_at`,
`attempted_at` and `session_id`.

- Prompts show `authored` while it has text, otherwise `description`.
- A described NPC look whose `gamets` is later than the request's game time is
  not shown: it belongs to a future the player loaded away from.
- A frame never changes `authored`, and never changes a locked row. The write
  is one statement guarded by `locked = false`, so a lock set during the
  provider call still wins.
- `putAuthored()` and `setLocked()` are for the editing page (not built here).

## Limits

`BackgroundVision::describe()` checks, in order, and calls the provider only
when all pass:

1. `vision.background.enabled` (off by default);
2. a vision connector is chosen (`NpcVision::connectorFor()`: the NPC's
   profile for an NPC, the default rule for a place);
3. the subject is not locked, has no authored text, and its last frame is older
   than its refresh time (`vision.background.npc_refresh_hours`,
   `vision.background.location_refresh_hours`, never under one hour). A place
   whose frames never gave a look waits only the hour;
4. `vision.background.interval_seconds` since the newest frame of any subject,
   except for a place that has no look yet, so the game can describe a place
   as the player arrives;
5. fewer than `vision.background.calls_per_hour` frames in the last real hour;
6. fewer than `vision.background.subjects_per_session` subjects this session.

The attempt is stamped before the call, so a failing provider counts like a
working one. Because one subject is never sent twice within an hour, the rows
stamped in the last hour are exactly the calls of that hour; no separate log
is kept.

Before the call, `Playthrough::captureWorkerControl()` captures the control
revision and checks that the frame's playthrough is active and its session is
the recorded load session; otherwise nothing is stamped or sent (`stale_load`).
The text is stored inside `Playthrough::withCurrentWorkerCapture()`, so a save,
a load (also of the same save) or a switch of playthrough, even away and back,
during the call drops the answer (`stale_load`). The attempt stays stamped and
counts like any other. No transaction is open during the call.

The model is told it may name only the server's own names of the registered
NPCs the game listed as in view, and must ignore interface text, subtitles and
anything written on screen. An answer of `UNSEEN` stores nothing.

## API

`GET /api/v1/vision/policy`:
`{"type":"vision.policy","enabled":bool,"has_connector":bool,"interval_seconds":int,"calls_per_hour":int,"subjects_per_session":int}`.
`enabled` is true only when `vision.background.enabled` is on **and** the default
vision connector rule (the one places use) chooses a connector, so the game
captures nothing that no connector could describe. `has_connector` says whether
that connector exists. With no default connector, background frames are off even
for NPCs whose own profile has a vision connector.

`POST /api/v1/vision/describe` with a JPEG and `X-Chim-Vision-Mode: background`
is a background frame. Other headers: `X-Chim-Playthrough-Id`,
`X-Chim-Session-Id` (UUIDs), `X-Chim-Subject` (`npc` or `location`),
`X-Chim-Subject-Rid`, `X-Chim-Visible-Rids` (up to 8 runtime ids, comma
separated) and `X-Chim-Gamets`, and optionally `X-Chim-Frame-Tm` (see
"Equipment changes" below). An NPC subject must be among the listed ones.
The session must be the load session the server recorded for the playthrough
on its last save or load; any other answers `409 {"error":"inactive_session"}`,
so a client cannot reset the per-session cap by sending a new session id.

Answers: `200 {"type":"vision.stored"}`, or `200 {"type":"vision.skipped",
"reason":..., "retry_after_seconds":int}` with reason `disabled`,
`no_connector`, `unknown_subject`, `locked`, `fresh`, `interval`, `hourly_cap`,
`session_cap`, `provider_failed`, `not_visible`, `stale_load`, `outdated_frame` or `outdated_answer`; `429` while another
background frame is described (its own lock, `cache/itt-background.lock`, so
Soulgaze is never busy because of it); `400`, `409`, `415` as for Soulgaze. The
text is never sent back.

`X-Chim-Vision-Mode: manual` is a frame the player asked for from the chat
window's Soulgaze menu: Capture Visual Description (`X-Chim-Subject: location`)
or Update Targeted NPC Portrait (`X-Chim-Subject: npc`, the NPC under the
crosshair). It sends the same headers as a background frame and is checked and
stored the same way (`ManualVision`), except that the background switch, the
interval, the hourly and per-session caps and the refresh times do not apply.
Locked rows and rows with authored text are still refused (`locked`), and one
subject waits `ManualVision::COOLDOWN_SECONDS` (20) between two manual frames
(`fresh`). It uses the key-press lock `cache/itt.lock`, so it never runs beside
Describe Scene. A stored answer is
`200 {"type":"vision.stored","subject":"location"|"npc","name":...}`; the text
is not sent back. The attempt is stamped like a background frame, so background
vision waits its refresh time after it; a manual refresh inside an hour
replaces that subject's stamp, so the hourly count can read one call low.

`GET /api/v1/vision/status?playthrough_id=<uuid>&location_rid=<rid>` tells the
chat window whether the player's location has a look a prompt would show:
`200 {"type":"vision.status","location":{"name":...,"stored":bool}}`, with
`location` null for a place the catalog does not know; `409
inactive_playthrough` when the playthrough is not the active one.

Without the mode header the request is the key-press Soulgaze observation,
unchanged.

`X-Chim-Vision-Mode: soulgaze_action` is the delivered `use_soulgaze` action.
It also sends `X-Chim-Action-Message-Id`, `X-Chim-Session-Id` and
`X-Chim-Chain-Id`, plus the existing playthrough and listener headers. The
server claims that exact delivered queue message once, after the origin, the
active load and `actions.use_soulgaze.authorized` are accepted, then uses the
same connector selection and `SceneDescription::describe` as the key-press
path. The captured load is checked again after the provider. A stale answer
is `409 {"error":"stale_load"}`. The claim is already spent if the provider
fails. A second claim is `409 {"error":"already_claimed"}`. The answer is
`200 {"type":"vision.description","text":...}` and does not enqueue dialogue.
Any other mode remains a background frame. The key-press lock is
`cache/itt.lock`, taken before the claim so a busy lock does not consume the
message.

## NPC Portrait Style

The game sends an NPC headshot followed by the full-body JPEG in one
`application/x-chim-portrait-pair` request to `vision/describe`. `X-Chim-Headshot-Bytes` gives the
first file's length. Each file is limited to 512 KiB. This applies to automatic and refreshed
portraits and targeted manual NPC renders. Window captures, players, items and older clients
still use one JPEG. Rendered pairs are saved together independently of the screenshot preference.

The NPC keeps the headshot ID. The headshot row has source `portrait` and names the full figure
in `parent_image_id`. Both remain available in the gallery. Only NPC display requests add
`?npc_portrait=1` to the file URL. The server resolves `vision.npc_portrait_style` on each such
request and redirects to the selected file. **Headshot** is the default and the fallback for a
missing full-body picture. Refresh a legacy portrait to capture both. Switching styles never
runs vision or rewrites a saved appearance. The full figure has extra sky on either side so
square cards can show it from head to feet.

## Auto NPC Portraits

`AutoPortraits` and the `auto-portraits` worker draw a styled copy of the headshot the game took of an NPC
(source `portrait`) with a Soulgaze gallery tool. Everything is off by default.

- **Who.** `vision.auto_portrait.mode`: `favorites` only favourite NPCs, `all` every NPC with a game headshot
  (favourites first, newest headshot first), `off` none. Objects are skipped. The settings page warns with the
  waiting count, the hourly limit and whether the tool is paid before it saves `all`.
- **How.** `vision.auto_portrait.tool` picks the gallery tool. `auto` (the default) follows the default vision
  connector's provider: `openrouter` uses OpenRouter Gemini, `openai` GPT Image, `local` and `llamacpp` ComfyUI, and
  no vision connector draws nothing. `none` draws nothing; `GalleryTools::run()` gets the
  art style from `vision.auto_portrait.style` (or `custom_prompt`) in place of its default restyle instruction. Every
  style, custom included, ends with a fixed instruction for a tasteful, fully clothed head-and-shoulders portrait of
  the same character. One NPC per worker run, one gallery tool at a time (`cache/gallery-tool.lock`, shared with the
  Soulgaze page) and at most `vision.auto_portrait.per_hour` per real hour (`cache/vision-auto-portraits.json`). A
  failed call waits 1, 2, 4… minutes; no key, no call.
- **Never over a chosen portrait.** The styled copy is stored as `reimagine` with the headshot as
  `parent_image_id`, and `core_npc_styled_portrait` links the headshot to it. `core_npc.portrait_image_id` is never
  changed, so appearance descriptions keep reading the headshot. Display requests (`?npc_portrait=1`) show the
  styled copy before the NPC Portrait Style choice, only while the NPC still shows that headshot; a chosen, uploaded
  or tool-made portrait has another ID and always wins. An upload or tool result is never styled.
- **Once.** Each headshot is styled at most once. Deleting the styled copy keeps its row with no image, so that NPC
  stays on its game portrait. A refreshed headshot is a new picture and can be styled again. Changing the style
  never redraws existing portraits.
- **Status.** `GET /api/v1/edit/gallery/auto-portraits` returns the mode, tool, whether its key is present, the
  hourly limit, the NPCs waiting for the current mode and for `all`, and the styled count.

## Appearance from portraits

`PortraitAppearance` fills an empty NPC `appearance` (the profile field in `core_npc`) from the automatic
headshot the game just rendered of that NPC (`X-Chim-Vision-Mode: portrait`, `api/v1/vision/portrait.php`).
The description covers visible physical features and excludes clothes, armour and carried items.
It writes no other store: the background look in `core_vision_description` is a separate, per-playthrough
description of how the NPC looks right now, and both can reach a prompt.

- **Who.** `vision.portrait_appearance.mode`: `created` only characters made in the Character Creator
  and placed in the game; `all` (default) every registered NPC except objects (their look comes from the object profile)
  and locked profiles, plus created characters; `off` none.
- **When.** Only right after the server stored a new portrait, and only while the appearance is empty, so a
  portrait refresh never describes an NPC that already has one. The plugin gets its answer first; the provider
  call runs afterwards with the NPC's vision connector (`NpcVision::connectorFor()`); no connector, no call.
- **Limit.** At most `vision.portrait_appearance.calls_per_hour` (20) provider calls per real hour, counted
  before the call (a failing call counts too) in `cache/vision-portrait-appearance.json`. An NPC over the limit
  keeps its empty appearance until its portrait is refreshed or someone writes it.
- **Never overwrites.** The text is written only while the appearance is still empty, checked under the NPC row
  lock in the same transaction as the write, so an appearance an author saved during the call is kept.
- Each attempt logs one `NpcPortraitApi` line with its outcome: `described`, `kept`, `disabled`,
  `no_connector`, `hourly_cap` or `empty_answer`.

## Equipment changes

A described NPC look goes out of date when the NPC changes what it wears. The
game reports only a change it has proved: a follower's worn difference in one
item exchange that the follower's own equip receipts explain exactly, sent
after that exchange's `equipment_changed` context facts were passed to the
game's event sender (whether its queue took them is not reported). Changes of
the player, item transfers alone, and anything ambiguous are never reported.
The context event carries no load session, so the report has its own route:

`POST /api/v1/vision/equipment` with
`{"type":"vision.equipment","playthrough_id":uuid,"session_id":uuid,"subject_rid":rid,"observed_tm":int}`.
`observed_tm` is the game's `gametm` when the exchange closed: real time in
nanoseconds on one clock that orders events within one load, not across loads.
The session must be the recorded load session, checked under the
active-playthrough lock a save or load waits for; otherwise
`409 {"error":"inactive_session"}` (or `inactive_playthrough`). Answers
`200 {"type":"vision.equipment","outcome":...}`:

- `recorded`: kept as the NPC's newest change of this load;
- `duplicate`: the same time was already kept; nothing changes;
- `out_of_order`: an older time than the one kept; nothing changes;
- `locked`: the row is locked or has authored text; nothing is kept;
- `not_needed`: there is no row and background vision is off; nothing is written;
- `unknown_subject`: the id is not a registered NPC.

Only what the check needs is kept on the NPC's row: `look_session_id`,
`equipment_tm` and `frame_tm`. A report of another load replaces the earlier
load's times. A report never calls a provider, never asks the game for a frame
and changes no limit: the look is described again only by an ordinary
background frame, after its refresh time and within every cap above.

A background frame may send `X-Chim-Frame-Tm`, its `gametm` just before it was
captured, on the same clock. In the load of a kept change:

- a frame taken at or before the change, or one without `X-Chim-Frame-Tm` (an
  older game), is refused with `outdated_frame` before anything is stamped or
  sent to a provider;
- a change kept while the provider answers refuses the answer in the same
  guarded write (`outdated_answer`; the provider ran, so the attempt is
  counted and the subject cools down, as for `provider_failed`);
- a frame taken after the change is stored and becomes the row's `frame_tm`; a
  frame older than the stored one of the same load is not stored;
- a stored frame without `X-Chim-Frame-Tm` clears `frame_tm`, so an older
  frame's time never vouches for its text.

A frame of another load starts that load's times afresh. Without any kept
change, frames with or without the header are described exactly as before.

`forPrompt()` skips an unlocked NPC's described look while the row's
`look_session_id` is the load session the server records for the playthrough,
a change is kept and no frame taken after it is stored. Authored text still
wins and a locked row still shows its look. Any other load, earlier or later,
shows the described look under the rules in "Store". A save made after the
change and loaded later therefore shows the earlier look again until a new
frame is described.

## Cancelling

A Soulgaze press, a menu or a load cancels the game's background request. Once
the server has stamped the attempt and called the provider, that call is not
stopped: it runs to its end (at most the vision driver's 12-second limit), its
text is stored only if the row is still unlocked and no save, load or switch
happened since the capture, and it counts against the hourly and per-session
caps like any other call.

## Privacy

The frame is the whole game window; the game hides its interface while taking
it, as for a Soulgaze key press. It is held in
memory only, never logged or written to disk, and dropped once described; only
the short text is stored.

## Item descriptions

`ItemVision` gives an item without a description one, once, so NPCs can talk
about any item, modded ones included: what it looks like, from a picture,
followed by what the game says it does. The text goes into the custom item
description table (`core_item_description_custom`) with `origin` `game` or
`picture`, never into the catalog table (`core_item_description`), which holds
only what the server ships. Every reader of item descriptions shows it: the
crosshair item, nearby loose items, equipped and inventory items.

- **Triggers.** The game asks about an item the player keeps under the
  crosshair for about a second, and, slowly in the background, about the items
  the player and up to 8 loaded NPCs within 1,500 units carry or wear, at most
  4 from each of them per scan so a full inventory never crowds the others out
  (`client/src/features/vision/ItemDescriptions`). Each item is asked about
  once per game start, one at a time, never in combat, menus or dialogue;
  background items also wait while an NPC speaks. Background asks are at least
  5 seconds apart, a background picture is followed by a 60-second pause, and
  at most 30 background pictures are drawn per game start.
- **Switch.** `vision.items.enabled` (default on) is the one switch, in the web
  Settings page and in the game's CHIM Settings (Vision tab, "Item
  descriptions"). Off: the server answers `disabled`, stores nothing, claims
  nothing and the worker calls nothing, so the game draws no pictures.
- **Identity.** The base form, keyed by canonical plugin and local FormID. The
  game sends `base_rid` and `base_plugin`; the key is decoded with the active
  load order exactly as for the crosshair item (`CrosshairDescription::baseKey`).
  A form made while the game runs (FF) has no key.
- **Only gaps are filled.** An item with an author's row (`origin` `manual` or
  `import`, even one without a description) or catalog text is never claimed,
  pictured or written. Only generation replaces a generated row; an author's
  row is final. Saving a generated row on the Descriptions page makes it
  `manual`, and a catalog import that describes the key removes CHIM's row so
  the catalog's text shows.
- **Game text first.** When the game has its own description of the item it is
  stored at once as it is (`origin` `game`), with no
  provider call, at most 120 items per real hour, so NPCs know what the item
  does right away.
- **Picture.** When the game can draw the item (`picture: true`) and a default
  vision connector exists (the rule places use), the server claims the item and
  answers `wanted`. The game draws the item alone with Phantasm
  (`RequestItemStill`, 512 × 512, transparent ground blended onto CHIM's star
  field) and sends it once. The server spends the claim and queues the picture
  in `cache/item-pictures/`; the answer never waits for the model. The
  `item-pictures` worker describes queued pictures one at a time: the model is
  told to describe only the item's look in the catalog's short style, or answer
  `UNSEEN`. The look is written in front of the game's text, if any
  (`origin` `picture`), only while the row still holds the text it had when
  the picture arrived.
- **Rows of game text only.** A `game` row is CHIM's own, not an
  author's or the catalog's, so it is claimed once for a picture like an item
  without text. The claim keeps the text, so readers show it meanwhile; a
  picture that gives no text leaves it as it was.
- **Limits.** The claim is the attempt: `created_at` is the claim time. At most
  `vision.items.calls_per_hour` (20) claims per real hour. The picture must
  arrive within two minutes and spends the claim when it is queued, so one
  claim is queued, and described, at most once. An item without text whose
  picture gave none, or never arrived, is claimed again after 24 real hours; an
  item with game text whose picture never arrived, too. A queued picture is
  dropped after 24 hours.
- **Without Phantasm** (or on VR) only the game's text is sent, and an item with
  none is never asked about, so no claim is wasted.
- **Saving.** While Phantasm draws (about half a second) it keeps an item-menu
  carrier open and the game refuses to save.

`POST /api/v1/vision/item` with
`{"type":"vision.item","base_rid","base_plugin","name","game_text"?,"picture"?}`
answers `200` with `outcome` `known`, `stored` (`source: game_text`), `wanted`
(with `plugin` and `baseid`, and `source: game_text` when the game's text was
just kept) or `skipped` (`reason` `disabled`, `no_connector`, `hourly_cap`,
`tried` or `unknown_item`, and `retry_after_seconds`). No provider is called.

`POST /api/v1/vision/describe` with a JPEG, `X-Chim-Vision-Mode: item`,
`X-Chim-Item-Plugin` and `X-Chim-Item-Baseid` (the key of the `wanted` answer)
answers `200` with `outcome` `queued`, or `skipped` (`reason` `disabled` or
`no_claim`), or `503` when the picture could not be queued. No provider is
called. The picture is kept only in the queue until it is described, and never
logged. The worker logs `item=<plugin>|<baseid> queued picture outcome=` with
`stored`, `not_visible`, `replaced`, `expired` or `malformed`.

Claim rows without text are invisible to prompts, to Create Character's
described items and to the Descriptions page. The Descriptions page labels
CHIM's rows with text as Generated (from a picture, or from game text), so
they never read as the shipped catalog; saving one there makes it the
author's. Item exports, imports and Reset cover only authored rows.

## Player portraits

The Player page and the in-game profile use the same playthrough record. The gallery keeps one
automatic `player` image and a separate optional selection for each character. The selection wins
over the latest render. Deleting a gallery file clears its references. Copies in Uploads, edited
pictures, selected portraits and originals referenced by gallery tools survive automatic replacement.
A failed upload leaves the previous portrait in place. Gallery space limits still apply.

- `GET /api/v1/edit/gallery/player/{playthrough_id}` returns the effective image ID, generated and
  pinned IDs, appearance signature, refresh flag and character details. Add `?thumbnail=1` to
  follow the current file or receive 204 when there is none.
- Same-origin POST with `X-Chim-Request: soulgaze-gallery` accepts `action` equal to `refresh`
  (active playthrough only), `automatic`, `choose`, `copy` or `describe`. The last three take
  `image_id`. Describe returns draft text and never edits the biography or appearance.
- The game sends a checked JPEG to `/api/v1/vision/describe` in mode `player-portrait` with
  `X-Chim-Playthrough-Id`, `X-Chim-Session-Id` and `X-Chim-Player-Signature`. The server checks
  the active session again when publishing the image. This path bypasses NPC registration and
  vision providers. It never advances the biography revision.

## Soulgaze gallery

`Gallery` and `GalleryTools` keep the pictures and videos behind the Roleplay > Soulgaze > Gallery page
(`core_soulgaze_image`, files in `cache/soulgaze-gallery/<image_id>.<ext>`, git-ignored).

- **What is kept.** With `vision.gallery.keep_images` on (default), every frame the player asked for is kept
  after it was described: the Soulgaze key's scene (`scene`), the chat menu's place capture (`capture`) and NPC
  capture (`portrait`, which also becomes that NPC's portrait, as the original double tap did), and the Use Soul
  Gaze action (`action`). Background frames are never kept. Keeping never refuses or delays a capture: a failure
  is logged and the capture goes on.
- **Portrait crop.** A kept NPC capture (`portrait`) is stored as its centred 3:4 area at full height
  (`ImagePreparation::portraitCrop`), like an ID photo: the NPC is under the crosshair and the sides are noise. The
  vision provider still gets the whole frame. A frame already 3:4 or narrower is kept as it is, and if cropping
  fails (no GD, unreadable JPEG) the whole frame is kept and a warning is logged.
- **Limits.** Types are read from the bytes (JPEG, PNG, WebP, MP4), never from a name. Pictures up to 20 MB,
  videos up to 100 MB, uploads up to 7 MB (the PHP body limit; the page re-encodes larger pictures to JPEG
  first). The whole gallery is capped by `vision.gallery.max_megabytes` (2048); a full gallery refuses new files.
- **Serving.** `GET /api/v1/gallery/file/<image_id>` serves a file to any browser that reaches the server, with
  the stored type, `nosniff` and single-range support.
- **Editing** (`/api/v1/edit/gallery`, see `api/v1/editing/gallery.php`): list and filter, upload, edit the
  description, delete (clears the portraits that used it), Use as NPC portrait (`core_npc.portrait_image_id`,
  shown on the NPC cards), Describe appearance (the NPC's vision connector writes the NPC's `appearance`),
  Lock as location description (a place capture's description becomes that place's authored, locked look).
  Describe appearance prepares JPEG, PNG or WebP pictures locally as JPEGs at most 512 KiB and 1280 pixels per
  side, without changing the gallery file. Conversion requires PHP GD with JPEG and source-format support;
  pictures to decode are limited to 16 megapixels and 16000 pixels per side. Videos are not supported.
  The resulting appearance also fills the picture's description in the editor; use Save to keep it in the gallery.
- **Tools** (`GalleryTools`): GPT Reimagine (OpenAI `gpt-image-1.5` edits), Replicate FLUX Kontext, OpenRouter
  Gemini (describe with `google/gemini-3.5-flash-lite`, then `google/gemini-3.1-flash-image`), Replicate
  FLUX.2 Klein, Replicate Grok Imagine and Animate (an OpenRouter director prompt, then Replicate
  `wan-video/wan-2.2-i2v-fast`). Keys: a local API badge labelled `openai`, `openrouter` or `replicate`, else
  the one global OpenAI or OpenRouter key the vision rule selects. One tool runs at a time, at most 280 s, and
  the result is a new gallery row whose parent is the source. These are paid calls; the page asks first.
- **Local ComfyUI**: the ComfyUI Skyrim Character tool uses `http://localhost:8188` on the CHIM server without an
  API key. It uploads the image to ComfyUI, submits `tools/comfyui-workflow/SkyrimCharacterConversionKlein9B.json`
  and retrieves the saved output. Node `76` is the input image, node `75:74` is the positive prompt and node `9`
  saves the result. The workflow prompt is retained; optional player notes and ITT traits are appended. ComfyUI
  must have the workflow's nodes and three model files installed. Its input and output copies remain in ComfyUI.
  The tool is selectable even when ComfyUI is stopped; a connection or execution failure is reported when run.
- **Distinctive traits.** With "Read distinctive traits first (ITT)" ticked (`{"traits": true}`), an image tool
  first asks the vision connector (the NPC's for an NPC picture, else the default rule's) for the features a
  restyle tends to lose: facial marks (freckles, moles, scars), skin tone (elves, Dunmer, Redguards, Orcs), eye
  colour and gaze, unusual lip colour (`GalleryTools::TRAITS_INSTRUCTION`). The answer is appended to the tool's
  prompt ("Keep these distinctive traits...") and returned as `traits`; `NONE` adds nothing. A missing connector or
  a failed reading stops before the paid tool is called. Animate ignores the flag.
- **Vision log.** Every vision call writes one `VisionCall` line (connector, driver, model, image size, time,
  outcome) to the server log; failures add the provider's HTTP status and error message. No image, prompt,
  answer or key is logged.
