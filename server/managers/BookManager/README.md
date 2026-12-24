# BookManager

Keeps the books, notes and letters the player reads: the full text of each
book once in `core_book`, and every read as a `book.read` context event
recorded through the ContextManager.

## DLL request

`POST /api/v1/books/read`, sent when the book menu opens, whether the book
lies in the world or is in the player's inventory:

```json
{
  "type": "book.read",
  "playthrough_id": "3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77",
  "gamets": 123456789,
  "gametm": 987654321,
  "read_from": "world",
  "book": {
    "rid": "0001AFEF",
    "kind": "book",
    "title": "The Book of the Dragonborn",
    "content": "<p align=\"center\">The Book of the Dragonborn</p>...",
    "teaches_skill": "Speech"
  }
}
```

| Field | Required | Notes |
|---|---|---|
| `playthrough_id`, `gamets`, `gametm` | yes | As for context events. Only the active playthrough is accepted (`409 inactive_playthrough`). |
| `read_from` | yes | `world` (read where it lies) or `inventory`. |
| `party` | no | Followers near the player, as in context events (`[{"rid": ...}]`). |
| `book.rid` | yes | Runtime FormID of the book record (the base form, not the reference). It must match a plugin of the manifest. |
| `book.title` | yes | Title the game shows. |
| `book.content` | yes | Text as the game shows it, markup included; may be empty. At most 200,000 bytes; the body at most 256 KB. |
| `book.kind` | no | `book` (default) or `note` for notes, letters and scrolls. |
| `book.teaches_skill`, `book.teaches_spell` | no | Kept in the book's `metadata`. |

Answer `200`:

```json
{ "type": "book.read.recorded", "book_id": 12, "event_id": 40 }
```

`400` for an invalid request or a rid of no loaded plugin, `503` on a server
failure.

The read is recorded as this context event; the DLL sends no context event of
its own for it, and the `context/event` endpoint refuses `book.read`:

```json
{
  "event_type": "book.read",
  "characters_present": [{ "player": true, "role": "actor" }],
  "party": [{ "character_id": 7, "rid": "000A2C94" }],
  "payload": {
    "text": "Player read the book \"The Book of the Dragonborn\".",
    "description": "The player reads \"The Book of the Dragonborn\".",
    "title": "The Book of the Dragonborn",
    "kind": "book",
    "book_id": 12,
    "book_rid": "0001AFEF",
    "read_from": "world"
  }
}
```

The event carries the title and `book_id`, never the text, so prompts stay
short; the text is read from `core_book` when needed. `text` is the line the
dialogue history shows. Followers in `party` count as present, so their
dialogues can include the read. Whether reads reach a context at all is the
`context.include.book_read` setting, global, per profile and per NPC (see
[ConfigManager](../ConfigManager/README.md)).

## Book summary

While a book is open, the chat key asks the NPC who would answer a typed line
to summarize it. The game posts `dialogue/observe` with
`dialogue.input_mode: "book_summary"`, no `dialogue.text` or
`dialogue.observation`, and the open book's runtime FormID:

```json
{ "book_summary": { "rid": "0001AFEF" } }
```

The rest of the body is an ordinary scene request (as for Soulgaze). The text
is never taken from the request: `BookSummary` decodes the rid with the plugin
manifest and reads the book from `core_book`, stored when the book menu
opened (`books/read` goes first on the game's ordered queue). The plain text,
cut to its first 16,000 bytes, is the turn's `book_text` section, as untrusted
data, with a turn that asks for a summary in the NPC's own words. The reply
uses the NPC's dialogue language and aims for about 90 words, whatever the
ordinary word target is. As for every scene turn, no action is taken.

`400` when `book_summary.rid` is missing, matches no loaded plugin, names a
book never read, or the book has no text; a `dialogue.observation` with this
mode is refused too.

### Narrator book summary

An ordinary narrator definition may hold `books_only_narrator` (a boolean,
off when absent; "Only the Narrator can Summarize Books"). It follows the other
optional narrator settings: an edit that omits it keeps the previous
definition's value, an explicit `false` is kept as `false`, an object entry
refuses it. When the selected narrator's current definition has it, the game sends
the chat-key press as a private narrator `generate` instead of the NPC
`dialogue/observe` above:

```json
{ "action": "generate", "playthrough_id": "...", "session_id": "...", "operation_id": "...",
  "parent": "<applied token>", "narrator_id": "<selected narrator>",
  "book_summary": { "rid": "0001AFEF" } }
```

- `book_summary` has exactly `rid`, the canonical runtime FormID as for a
  narrator reading (`400` otherwise). It carries no `trigger`, `scene`,
  `commentary`, `object` or `book`, and is refused on every other action.
- Admission (`409`, before the operation is claimed) needs the session to be
  the playthrough's current load, the selected ordinary narrator of `parent`
  with `books_only_narrator` true and its profile, no companion passage
  pending for this load (the companion reading is left untouched), and the
  stored book: `BookSummary::narratorSummary()` reads only that rid, bounded
  like the NPC summary (16,000 bytes), and refuses a book never captured, of
  no loaded plugin or without text. A refusal never becomes an NPC summary.
- The prompt holds the narrator's definition, the title and the bounded text
  as untrusted data, and a request for about 55 words, so the line fits the
  private narrator audio. No private history, scene, background, NPC context
  or action enters it.
- The line enters the narrator's private history like any reply and may have
  private narrator audio in the narrator's configured voice. The child keeps
  the parent's narrator `book` reading unchanged, so the reading cadence is
  not moved. It is stored under the internal checkpoint action
  `book_summary`; the game still reads it with `reply`, which answers as for
  any narrator reply. The `generate` answer, a retry and `reply` all carry
  the parent's unchanged `book` object (`rid`, `status`) whenever the
  parent's reading is visible, exactly as `resolve` of the parent shows it,
  so the game can match the child to the applied parent. Nothing advances
  until the game applies the child after playback.
- One operation is one summary: a retry with the same body returns the
  committed line, and another body is refused. Like a reading item, it
  belongs to its load: admission, retry, publication and `reply` need the
  session to be the playthrough's current load, and a summary whose model call
  fails, or whose load ends before publication, releases its claim and leaves
  no checkpoint.

## Storage

- `core_book` holds each text once, shared by every playthrough. `source`
  and `source_key` identify it: `game` books use `<plugin>:<base_id>` (such
  as `skyrim.esm:0001AFEF`), so the same book is found again after a load
  order change. A changed text (a mod update) replaces the stored one.
- Reads have no table of their own: they are context events, so loading an
  earlier save removes the later ones like any event, while books stay.

`Book::getPlainText()` returns the text without the game's markup, for
prompts or memories that only need the words.

## Dynamic notes (not implemented)

Notes and letters written outside the game, for example by an NPC, are meant
to use the same `core_book` table with `source = dynamic`, their own
`source_key`, `kind = note`, and no `plugin` or `base_id`. Delivering one to
the player, its author and its playthrough are open questions for that
feature; the columns they need will be added with it.

## Companion reading

Ask the NPC you are speaking to to read a book by title. The game checks that
reader's inventory, then the player's, without opening a book or transferring
items. Matching uses the full title, with ASCII case ignored. When `action_item`
already starts with an exact form id, the server uses that id as well: `0x` and
one to eight hex digits, or exactly eight hex digits, then a colon and a
non-empty title. The id is sent as `base_rid`, eight uppercase digits and no
`0x`. `00000000` is refused and is not looked up by title. Any other item is
still the title alone. A match in the reader's inventory takes precedence.
Distinct forms with the same title in the inventory being searched are ambiguous.
The server uses an ID only when the request already supplies it.
An empty item does not search by title. A reading already attached to the same
character on this load continues from its current passage. Otherwise the lookup
sends the player line admitted for this request as `title`, together with
optional `query` true, and only when that line is non-blank and at most 512
bytes. The line is not shortened, and a form id inside it is not taken out.
The answer is read only when it echoes `query` true. An older client may
exact-match the whole line and will not choose a different book; without the
echo, nothing is read. A title or base id the reply already supplied is never
sent as a query.
The NPC reads using their dialogue voice. By default they comment after every three passages.
Use the book settings to turn comments off or choose one to ten passages
between comments. Settings apply when the companion starts or explicitly
resumes, using the reader's NPC, profile, and global settings in that order.
The effective values are kept with the reading, so later setting changes wait
for the next start or explicit resume.

Passages, intro and comment lines all use the reader's dialogue voice and its
own NPC voice filter; there is no separate audiobook filter. Passages are read
as the existing server passages: there is no donor-style line segmentation.

Speaking or typing pauses the reading. Ask the same NPC to continue, stop, or
read a different named book. The server resumes from the last passage whose
audio finished. A missed or interrupted report can replay a passage. A load
clears the reading, while an ordinary save leaves it alone.

The paired client implements the game-thread `book.lookup` RPC and reports a
session with each `dialogue.spoken` and `dialogue.cancel` call. A title lookup
sends `session_id`, `reader` and `title`. An exact id also sends optional
`base_rid`. The client matches that title and base id, still only among books
the reader or the player holds, and reports the same result shape as before.
`book.rid` must be that same id or the server will not read the returned book.
A query lookup sends that required `title` plus `query` true, and the result
echoes `query` true. When the player's line names no book ("can you read it?"),
the query answers `missing`; the title the reply model wrote in `action_item`
is then looked up once as an exact title (with its id when it gave one). The
game still reads it only from the reader's or the player's inventory, and the
model's title never becomes a reply field.
An older client ignores `base_rid`; the read can still succeed when the one
title match comes back with that id. The server
keeps one bounded book snapshot and one pending passage per playthrough.
Confirmed progress is recorded every three passages and flushed at a pause
or at the end of the book, regardless of the comment settings.
Passage text travels with speech. Context stores only the title and the
confirmed ranges, and a discussion receives a short excerpt already heard.

Starting or explicitly resuming a book pins the NPC's dialogue model and voice
connector IDs for the reading. Automatic continuation keeps those selections
even if the profile changes. A comment on a reading that stored no model still
uses connector 1 until an explicit resume. That is only the book comment, not
an NPC dialogue route.

## Narrator book reading

The selected ordinary narrator can read the open,
already captured book aloud in private. `NarratorBookSequence` orders the
reading; `NarratorCheckpoints` carries it in the existing private narrator
checkpoint. There is no new table, timer or queue.

### Request

The game sends an ordinary narrator `generate` (`POST /api/v1/narrator/checkpoint`,
answered `202` and then read with `reply`) with one extra field:

```json
{ "action": "generate", "playthrough_id": "...", "session_id": "...", "operation_id": "...",
  "parent": "<applied token>", "narrator_id": "<selected narrator>",
  "book": { "rid": "0001AFEF", "op": "start" } }
```

- `book.rid` is the open book's runtime FormID exactly as the game writes it
  (eight upper-case hexadecimal digits); a missing, null or non-canonical rid
  is refused (`400`). It is resolved like the book summary
  (`BookSummary::storedBook()`): the load order, then the text stored in
  `core_book` when the book menu opened. The text is never taken from the request.
- `book.op` is `start`, `next` or `resume`. `book` has exactly these two fields.
- A book request carries no `trigger`, `scene`, `commentary` or `object`, and
  `book` is refused on every other action (`400`).

`start` continues the reading in the parent checkpoint when it is the same
narrator, under the same definition, of the same book, with unchanged text, and
still reading (for example after a load, or an item that was cancelled). It
begins a new reading when there is none, it belongs to another narrator,
definition or book, the text changed, or it finished. The book is matched by
its `core_book` ID, not the rid, so a runtime FormID remapped by a load still
finds its reading, which keeps the mode and batch size it started with. A
reading that waits after a `stop` comment is resumed by `start` as by `resume`,
so a game that lost the waiting status can go on; the game normally sends
`resume`. `next` and `resume` only continue the parent's reading; `resume`
needs it to be waiting and `next` needs it to be reading, so `next` never
passes a wait. Every `op` is refused (`409`) while a companion reading has a
passage pending for this load, which leaves the companion reading untouched. A
missing book, a rid of no loaded plugin, a book without text or a refused
state answers `409` before the operation is claimed.

The usual narrator checks still apply: the active playthrough, the parent
checkpoint, the selected narrator and its definition and profile, one claim per
operation, and the same retry rules. Like a welcome, a book item belongs to the
load that asked for it: its `session_id` must be the playthrough's current load
when it is admitted or retried, when it is published and when its `reply` is
read, so work from an earlier load is refused even after it completed. A book
item whose model call fails, or whose load ends before publication, releases
its claim and leaves no checkpoint.

### Items and the checkpoint

Each request produces one item, the next of the reading:

- **Line.** The book's exact text, without calling the model. It does not enter
  the narrator's private history.
- **Comment.** After each batch, a `NarratorReply` on the lines already heard in
  that batch only (at most their last 2,000 bytes), with the narrator's
  definition and the book title. No dialogue history, scene or player background
  enters that prompt, and it asks the model not to guess at later text.
- **End.** After the last line, a closing remark built the same way.

A comment and the end are ordinary narrator lines in the private history.
Every item may have private narrator audio, as any reply.

The child checkpoint's manifest holds `book` {rid, state}, where state is the
sequence's `toArray()` after the item (no book words). The server keeps no
other pointer to the current line: the game applies the child only after the
item has played (or its text completed), so applying it is what confirms the
item. A cancelled or lost item leaves the parent applied, and the next request
gets the same item again. A load restores the saved checkpoint, so the reading
continues from there on a fresh `start` or `resume`.

### Answers

`reply` of a book child answers as any narrator reply (`narrator_id`, `reply`,
`audio`, the manifest) plus:

```json
{ "book": { "rid": "0001AFEF", "status": "reading" } }
```

`status` is `reading` (the game may send `next`), `waiting` (after a `stop`
comment, the game sends `resume`, or `start` of the same book) or `finished`.
A book child is one whose reading differs from its parent's; an ordinary child
that only carries the reading over is answered as before. The line of a child is
read again from `core_book` and checked against the parent's state, so a
changed text makes `reply` fail rather than return a different line.

`resolve` adds the same `book` object when the manifest's reading belongs to
the selected narrator under its current definition. Other answers do not.

### Settings

An ordinary narrator definition may hold `book_mode` (`auto` or `stop`,
`auto` when absent) and `book_lines_per_batch` (a whole number from 1 to
9007199254740991, the largest a browser number holds exactly, 8 when absent). They are separate from every companion reading setting. An
edit that omits them keeps the previous definition's values, as for the
welcome settings; an object entry refuses them. A reading freezes the
mode and batch size of the definition it started under.

### Sequence

- **Lines.** The plain text (`Book::getPlainText()`) is split into paragraphs,
  then sentences, then words for a sentence over 240 bytes. The same text
  always gives the same numbered lines. Lines are read exactly as split.
- **Cadence.** `auto` (default) or `stop`, with 8 lines per batch by default
  (any positive whole number here; the settings cap it, see above). This is separate from every companion reading
  setting. After each batch, the narrator comments once on lines already heard
  in that batch, never a later line. `auto` then continues, and `stop` waits
  for `resume()`. When the last line ends a batch, the end replaces the
  comment.
- **Progress.** `next()` returns the current line, comment or end with a key
  and a digest, and changes nothing. Asking again returns the same item, so a
  cancelled or lost item is replayed. `accept()` counts only a `completed`
  report with the same key and digest. Audio is optional, so a completed
  text-only item also counts. A repeated, stale, cancelled or foreign report
  confirms nothing.
- **Frozen at start.** `start()` fixes the book ID, the text hash, the line
  count, the narrator and definition IDs, the mode, the batch size, and a new
  reading ID for that admission. All are part of every digest.
- **State.** `toArray()` is small and holds no book words. It is meant to
  travel in the existing private narrator checkpoint. `restore()` rebuilds the
  lines from the book's current text. It refuses a damaged or inconsistent
  state, and refuses the reading when the text hash changed.

`NarratorCheckpoints` owns the load, session, operation and parent checkpoint
checks, the narrator selection check and delivery. It calls `accept()` itself
when it admits an item, to compute the child's state; the game confirms that
state by applying the child, not with a report. The title and the narrator's
settings are read by `NarratorCheckpoints`, not stored here.

`core_book` keeps one row per book. A changed text (a mod update) overwrites
the stored content, with no older version kept. A reading therefore keeps only
the text hash: after a change, `restore()` refuses it and the player starts the
book again. Keeping a copy of the text in each checkpoint would let an old
reading continue, but it would repeat up to 200,000 bytes in every save point.

## Letter pages

`LetterPage` draws a letter in handwriting for `POST /api/v1/books/letter-page` (`{title, text}`). The
answer holds a transparent PNG as base64 (`png`), drawn three times larger than the `width` and `height`
the game shows it at. The whole text goes on one page, because a note in the game has no second one:
the writing gets smaller until it fits. `422` means the letter cannot be drawn (an alphabet the font
lacks, or far too much text) and the game shows its plain text. Nothing is stored. The page and the font
(Gloria Hallelujah, SIL Open Font License) are in `resources/letters/`; it needs PHP GD with FreeType.
When the look changes, raise `PAGE_VERSION` in the plugin's `BglLetterNotes.h`, or letters already drawn
keep the old one.
