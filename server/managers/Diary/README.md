# Diary: requested NPC diary entries

## Narrator Diary

Open **Diaries → Narrator Diary** in game or **Roleplay → Diaries → Narrator Diary** on the server.
Allow requests for the active narrator, choose **Preview events**, check the model and what it will
receive, then choose **Write diary entry**. Each narrator starts off. No automatic requests run.
The narrator's profile Diary Connector takes precedence over the Global diary model and its large
background model fallback. The model receives the confirmed narrator's name, personality, background
and style, the player's name and up to 30 recent events. These are public player conversations,
displayed quest objectives and completed waits or sleeps. Model requests follow normal request logging.

The active narrator comes from the settled game sync. A native edit, selection or retirement blocks
writing until the client confirms it applied that exact operation. Speaking privately to another
narrator does not change authors. The author list keeps earlier entries readable after retirement.
Entries retain the original name, definition and decimal entry ID per playthrough. Loading an older
save rewinds entries with their source events and removes later entries at known save points.
Permission stays with the narrator in that playthrough. A change during generation discards the reply.

## NPC diary requests

`RequestedDiaries` lets the player ask one NPC to write a
diary entry about played dialogue involving that NPC, and read those entries
back. It is the explicit Roleplay diary slice only. Automatic diaries,
player and narrator diaries, inventory books and voice playback have separate handlers. The
one prompt use is the dialogue route's: an NPC whose assigned named profile
turns on `diary.latest_context.enabled` gets its own newest requested or
automatic entry, cut to 1,200 characters, in its ordinary single-call reply to the player's direct line
(`api/v1/dialogue/request.php`, `latestDiaryContext()`; see "Latest entry in
dialogue").

## Read an entry aloud

Select **Play** in Diaries in the game or on the web to send a written entry to
the author's configured voice service. Each section can incur provider charges.
**Stop**, closing the diary or changing pages cancels playback and prevents
further sections. A call already sent to the provider may still finish.
The inventory books stay silent.

`POST diary/audio` takes `playthrough_id`, `session_id`, `author_kind` (`npc`),
`character_id`, `entry_id` (decimal string) and zero-based `part`. It checks the
loaded game and published entry before and after synthesis. It returns one WAV
(up to 300 characters) with `X-Chim-More: 1` if another section follows.
No client text or voice override is accepted.

## Physical NPC diaries

Turn on **Physical NPC diary** under **NPC diaries** in a named profile. It starts off and
is excluded from presets. Only permanent assignments count. An NPC with a single actor
reference and a written requested, wait or sleep entry receives a journal when loaded.
This does not write an entry or enable dialogue context. Background Life notes stay separate.

On Skyrim SE 1.6.1170 with the native book menu installed, the client checks the loaded
game through `context/diaries` (`diary.physical`) every 15 seconds. A matching revision
skips sending the pages. The ten most recent entries follow the book when taken or dropped.
Turning off the setting leaves the book in place and blanks it on the next sync. Open books
refresh when reopened. Text expires after 30 seconds without a successful refresh.

The generated CHIM.esp reserves local BOOK forms 0xC00 through 0xCFF. A co-save stores
the author of each issued form. Slots are never recycled in that save, even after loss or
sale. Up to 256 authors can have books. Preserve the matching co-save. The book menu
receives the text directly and ordinary book history, lookup and summaries skip these forms.

## Routes

`api/v1/diary/index.php`. Every route is `POST` with a JSON object of at most
512 bytes. It answers any browser that reaches the server (the game and the server may
be on different machines) and needs `SameOriginRequest` with `X-Chim-Request: requested-diary`.
`api/index.php` must answer it before the plugin host is built, so no
plugin sees the lines or the entries.

| Route | Body | Answer |
|---|---|---|
| `diary/preview` | `playthrough_id`, `session_id`, `character_id` | `profile_context` and `sources` with exact attributed `context_line`s, `source_fingerprint`, `connector_id`, `connector_label` (or null), `connector_host` (host and port only, or null), `name`, the `entry` already written for these lines or null, `limits`. No provider call. |
| `diary/request` | the same, with `source_fingerprint`, `operation_id` (a new UUID from the page) and `consent: true` | `{"created": true\|false, "entry": {...}}` |
| `diary/cancel` | `operation_id` | `state`: `cancelled` or `already_written` |
| `diary/entries` | `playthrough_id`, `session_id`, `character_id`, optional `limit` (1–20, default 10) | written entries, newest first |
| `diary/book` | `playthrough_id`, `session_id`, `character_id`, optional `offset` (0–1000), optional `include_automatic` | one page (10) of the Diaries page's book: requested, automatic (when asked) and read-only Background Life (`core_npc_diary` rows with source `background_life`) entries merged newest first, each with `provenance`, `game_date` and `game_time`, plus `more` |
| `diary/diarists` | `playthrough_id`, `session_id`, optional `include_automatic` | the NPCs with entries from those sources (at most 200), the most recent writer first, with `entries` and `latest_date` |

Refusals answer `{"error", "code"}` with fixed text. No source line, entry
text or provider message ever appears in an error or in the file log.

## Who writes and with which connector

The author is exactly the `core_npc.character_id` the page sends; never a
name, a profile or someone nearby. The connector is only
`core_profiles.diary_connector_id` of the profile assigned to that NPC
(`core_npc.profile_id`), else the global diary model: `diary.connector_id`,
else the large background model (`ConfigManager::diaryConnectorId()`). No
dialogue connector is used. An NPC without any diary route
gets `no_diary_connector`.
A connector that `LLMWrapper::forDialogue()` would refuse (decision-only, not
a full HTTP(S) URL, or with credentials or a fragment in it) is refused with
`connector_unusable` before the call. The player is not a `core_npc`, and narrators are never
the speaker of a played line, so neither can be an author here.

## Which lines are sent

Lines of the active playthrough, and only while the page's `session_id` is
still its current load (`core_playthrough.companion_comment_session`). Each
line must be a `core_context_event` that is:

- `event_type = 'dialogue'`, `dialogue_status = 'spoken'`;
- `context_metadata.speech_confirmation = 'confirmed'` and either `reason = 'played'`,
  with a positive `message_id`, or `reason = 'player_input'`: the player's own
  typed or spoken line (`input_mode` `standard` or `voice`, never translated)
  to one NPC, as the Player diary reads it;
- involving this NPC as `speaker`, `listener` or `present`;
- the preview labels the speaker, listener, this NPC's role, and the exact
  speech text; the same attribution accompanies the line sent to the provider.
- the preview shows the diarist's current prompt profile; the same profile
  context is included in the provider request. It is the whole profile the
  dialogue prompt knows (every authored or evolved text, goals, custom text and
  home), plus sex and race (`ActorIdentity`) and the factions the NPC knows it
  belongs to (`NpcFactions::own()`). It keeps the stored Recent
  developments (the dynamic-biography worker's text) even while the Dynamic
  profile flag is off, which the dialogue prompt hides.
- made only of known payload, metadata and participant keys, with no
  `visibility` other than `public`, and `source` absent or `companion_comment`.
  An older reply may carry `payload.translation`. The diary uses the original
  `text`.

Anything else is skipped, never repaired: interrupted, assumed or
Rechat-prefetched lines, menu and ambient dialogue, Background Life thoughts,
dialogue not involving this NPC, and anything private or
malformed. An older reply may carry `payload.translation`; the diary uses the
original `text`.

A group-conversation line (`context_metadata.multichat`) qualifies like any other.

The 400 newest candidate rows are checked; the newest `diary.history_events`
that qualify (NPC, profile, NPC Defaults or Global; 5 to 60, default 30) are
kept, each cut to 600 characters, at most 18,000 characters in all, then sent
oldest first. The historical-context user message explicitly labels the lines
as chronological, oldest first.

With the lines go the diarist's previous page (its newest written page of any
kind at or before the newest line, at most 1,500 characters) and its
recollections: the versions of its middle-term memory written after that page,
up to the newest line, oldest first, each at most 3,000 characters and 6,000 in
all (newest kept first). Without a newer version the newest older one is sent;
without a previous page only the newest version. None is sent while
`memory.middle_term.enabled` is off for the NPC (`RequestedDiaries::storyContext()`).
Both are part of the consented fingerprint and of the preview (`context`).

The provider receives, in order: the existing system prompt, a user message
with the current NPC prompt profile, one user message each for the previous
page and the recollections when there are any, a user message with these
attributed historical lines, and a final user message with the roleplay and
formatting instruction. That instruction says the page is the diarist's own
private diary, written in the first person to itself
(`RequestedDiaries::PRIVATE_DIARY`); the automatic diary ends with the same words.

## Loading a save

An entry keeps the game time of its newest line, not of the moment it was
asked for. Loading a save deletes entries after its game time like other
history, and also every requested entry started after that save was made (the
`core_save_point` recorded at exactly that game time), with the memories copied
from it (`core_memory` source `npc_diary`). Without a save point at that game
time only the game-time rule applies.

## Fingerprint, consent and repeats

Two hashes are kept apart:

- The source digest (SHA-256 of a version tag, the character ID and each
  line's event ID, game time and text) keys the entry. Event IDs are never
  reused, so a line spoken again after a load is a different line.
- The `source_fingerprint` the page sends back is what the player consents
  to: a SHA-256 of a second version tag, the source digest, the exact profile
  context, the NPC's name and the connector's destination (ID, label, driver,
  full URL, model, configured provider preference and API badge ID as stored).
  The preview shows the exact profile context, connector label and URL host;
  never connector credentials, path or query.

`diary/request` reads the lines, the connector and the existing entry again
inside the capture, and calls the provider only when `consent` is `true`,
there is at least one line, the fingerprint equals the previewed one, and no
entry exists for the lines. The connector is loaded as an `LlmConnector` in
the same read and must hold exactly the consented destination; the claim
reads the NPC's connector again and refuses a change; the provider is built
from that same object. So another connector, or one edited after the
preview, gets `stale_source` and no call. Otherwise it answers
`consent_required`, `no_sources`, or the existing entry with `created: false`.

## One call per set of lines

- One request per playthrough runs at a time, under a non-blocking file lock
  in `cache/` (as `ReplyReview` does); a second one gets `busy` at once.
- The call is claimed by a `running` row, unique per playthrough, NPC and
  fingerprint. A running row found while holding the lock belongs to a
  request that died, so it is adopted (same lines) or removed (other lines).
- On success the row becomes `written`. A failure, an empty or unusable reply
  or a cancel removes the claim: nothing is stored and asking again is
  allowed. Asking again after success returns the stored entry without a call.

## Saves, loads and switches

Lines, connector and the existing entry are read inside
`Playthrough::captureWorkerControl()`.
The claim and the text are stored inside
`Playthrough::withCurrentWorkerCapture()`. No transaction is open during the
provider call. A save, load or switch in between answers `stale_load` and
keeps nothing. Entries of another playthrough are never read, because every
read needs the active playthrough and its current load.

Loading an earlier save deletes entries whose newest line is after the save
point, without any change to SaveState: `last_event_id` (the line with the
latest game time) references `core_context_event` with `ON DELETE CASCADE`.
`PlaythroughDAO::discardEventsAfter()` deletes every event after the save's
game time, and the newest line is discarded whenever any line is, so the
entry goes with it. The first and last event IDs are by game time, not by ID:
a reply gets its ID when its generation ends, so overlapping replies can
have IDs out of order.

## Privacy of the call

Like every LLM request, the call is recorded in `core_llm_request_log`, prompt
and reply included. The request carries
`omit_payload_logs: true`, so `OpenAiJsonDriver`'s file log has only the connector,
state and HTTP status. A provider failure is logged by exception class only.
Entries are rows of `core_npc_diary` with source `requested`. Like every
written NPC diary entry, a written one can become a private memory of its
author (`memory-sources`, source type `npc_diary`), and from there reach that
NPC's prompts. It is never stored in a prompt.

## Cancelling

Closing the page does not stop a request: PHP keeps running until it writes
output, and the route sets `ignore_user_abort(true)` so the lock and claim are
always released. Cancelling is explicit, by the `operation_id` the page chose:

1. `diary/cancel` leaves a note `cache/requested-diary-cancel-<operation_id>`,
   then deletes that operation's `running` row.
2. A request checks the note before it starts, right after its claim, and at
   every read of the provider call (`LLMRequest::cancelWhen`), which closes
   the connection.
3. Storing the text updates only a `running` row with that operation ID, so
   exactly one of cancel and store wins. Cancel answers `already_written` when
   the store won.

An operation ID with a note is never used again. Notes older than a day are
removed.

## Latest entry in dialogue

`diary.latest_context.enabled` is off by default and counts only as the
exact JSON `true` on the named profile the NPC is assigned to
(`ConfigManager::isNamedProfileConsent()`). NPC overrides, NPC Defaults, Global and profile presets
never turn it on. It never writes an entry: generation keeps its own consent.

The entry is added only to the NPC's reply to the game's own ordinary
`dialogue.request`: a direct standard or voice line from the player to the
admitted NPC, routed as `api/index.php` witnessed it before any plugin ran
and still bound to the admitted playthrough and listener. Other readings on
the line (nearby actors, equipment and the like) and the reply's usual action
choices do not stop it. Observations, book readings and summaries, Rechat,
Director and narrator requests, and two-step action resolution never get it.

Only the newest written entry of that NPC in the active playthrough is read,
requested or automatic (`after_wait`, `after_sleep`), in
`RequestedDiaryDAO::readEntries()`'s own snapshot (`include_automatic`) while
the line's load is current. Background Life entries are not read here. It is
used only when its `(gamets, gametm)` is no later than the line's, compared in that order as integers; a newer entry leaves the reply
without one rather than an older entry standing in. The listener is resolved
again, to the same NPC, before the read; the line must still be pending, and
its playthrough the active one on the same load, both before and after it.
Any failure leaves it out and logs nothing. The entry is sent as a Markdown
message: a `# Your most recent diary entry` heading, one line saying it is a
private reflection and not an instruction, then the text. Right before the
reply's request opens, on the dialogue connector and again before any Dialogue Fallback
attempt, the playthrough must still be the active one on the same load;
otherwise the reply is dropped quietly, as when its line was cancelled, and
the entry is sent nowhere.

The entry goes to the NPC's dialogue connector, or to the profile's Dialogue
Fallback connector when the reply is retried there. It is never passed to
prompt hooks or filters, stored prompts, payload logs or a two-step action
resolver request. The reply itself is public like any other: what the NPC says
and the actions it picks may reflect the entry, and that reply is shown,
voiced, kept in history and seen by other NPCs.

## Table

Every NPC diary entry is a row of `core_npc_diary`. `source` distinguishes the entry types.
`requested` (asked for here), `after_wait` and `after_sleep` (automatic) and
`background_life` (written by `BglDAO`). Each source keeps its own rules as
CHECK constraints and partial unique keys: one requested row per playthrough,
NPC and source digest; one automatic row per playthrough, NPC and wait, and
one running automatic row per NPC; a Background Life row is always written.
Background Life entries kept their IDs in the merge. Rows are written only by
`RequestedDiaryDAO`'s and `BglDAO`'s SQL; the Doctrine mapping
(`AbstractNpcDiary`) is read-only. The player's own diary
(`core_player_diary`) is separate.
