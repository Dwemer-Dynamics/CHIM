# ListenerManager

`ListenerRouter` decides who each line of an NPC reply is spoken to. The
dialogue endpoint (`api/v1/dialogue/request.php`, `replySegments()`) calls it
once the LLM reply is validated.

It splits one reply among listeners; it does not keep a conversation across
exchanges. An explicit group conversation narrows only who may answer a Rechat
turn, not who a line is spoken to.

`ReplyChunker` cuts the reply first and asks the router about each sentence.
See [Long replies](#long-replies).

## Listener group

The LLM's `listener` field names who the NPC talks to. It may name several
actors: `"Lydia, Faendal and Varek"`, `"Lydia y Varek"` (separators: `,` `;`
`&` `/` `+` `and` `y` `e`). Each name is matched, without case, to an actor of
the request by full name or first name ("Faendal" matches "Faendal the
Archer"): the player (`dialogue.speaker_name`), `actors.present` and
`actors.companions`. An alias (below) is accepted as a name too. Unknown
names and the speaking NPC are left out; the order of the field is the
rotation order. When nothing matches, the group is the player alone.

## Rules

1. **Single listener.** Every line goes to that listener.
2. **Rotation.** With two or more listeners the reply is split into sentences
   (at `.` `!` `?` `…`), and sentence N goes to listener N modulo the group
   size.
3. **Explicit name.** A sentence that names a listener of the group (full or
   first name, as a whole word, without case) goes to that listener instead.
   When it names several, the first one in the sentence wins. Names of actors
   outside the group do not change the listener.
4. **Alias.** A sentence that contains one of the responding NPC's nicknames
   for the player counts as naming the player, when the player is in the
   group.

Consecutive sentences with the same listener are joined, so each segment is
one `dialogue.result` message: its own TTS audio, its own
`speech.listener_rid` / `result.listener`, and `result.segment`
(`{"index": 0, "count": 3}`). All segment messages share the request's
`origin_request_id`, and the DLL speaks them in order.

## Aliases

Aliases are the nicknames the speaking NPC uses for the player; they only
ever point at the player. They are a list under the `player_aliases` key of
the JSON `metadata` of the NPC's profile (`core_profiles.metadata`) and of the
NPC itself (`core_npc.metadata`):

```json
{"player_aliases": ["my love", "mi amor"]}
```

The profile's aliases apply to every NPC of that profile, and the NPC's own
are added to them. Each alias is 1 to 100 printable characters; other entries
are skipped. `ListenerAliases::forNpc()` reads them.

Set them with SQL, keeping the other metadata keys:

```sql
UPDATE core_profiles
SET metadata = COALESCE(metadata, '{}'::jsonb) || '{"player_aliases": ["my love"]}'::jsonb
WHERE id = 1;

UPDATE core_npc
SET metadata = COALESCE(metadata, '{}'::jsonb) || '{"player_aliases": ["mi amor"]}'::jsonb
WHERE character_id = 42;
```

## Long replies

`ReplyChunker` cuts a reply while the LLM is still writing it. Each line gets
its own voice request and its own `dialogue.result`, so the first line can
play before the model has finished. A short reply stays one line. A Rechat
reply is cut the same way, while it arrives only for a game that sends
`rechat_streaming: true`.

The numbers in these rules are the defaults of the
[line limits](#line-limits), and the marks of [other scripts](#other-scripts)
count as well.

1. The first line closes at the first complete sentence end of any kind
   (`.` `!` `?` `…`, with any closing quotes or brackets) once the line has at
   least 15 characters and a letter or digit. "Ok." alone waits for more words;
   a whole reply shorter than that is one line, said when the reply ends.
   Only such a first line may go out before the reply is complete
   (`firstLineMayGoEarly()`): one closed for another listener, by the limit
   or at a cut keeps its place, but the dialogue endpoint then sends the
   whole validated reply as one batch.
2. Every later line closes at a period or ellipsis (`.` `…`) once it has at
   least 120 characters. `!` and `?` do not close a later line by length.
3. A line never grows past 200 characters when it can be closed at a sentence
   end of any kind. A single sentence longer than that is cut at the last `,`
   `;` `:` or long dash inside the limit, or at the first one after it when
   there is none inside. A cut needs at least 30 characters before it, and a
   sentence with no such punctuation waits for its end. The first line is
   never such a cut made early: a long first sentence is cut only once its end
   has arrived.
4. A sentence for another listener starts a new line, whatever its length: "Varek, look at this. Lydia, be on guard." is two lines.
5. A sentence end counts only once the next word has started, so the last
   sentence of a reply always comes out when the reply ends. A cut also needs
   a letter or digit after it. The period of a title or initials
   (`Mr.` `Mrs.` `Ms.` `Dr.` `St.` `Jr.` `Sr.` `Prof.` `e.g.` ..., `J.`,
   `J.R.R.`) and a decimal point (`3.5`) never end a sentence. An ellipsis
   (`...` `…`) before a lowercase word is a pause inside the sentence
   ("It's nothing... just tired"), so a line never starts mid-sentence there.

The words are never changed or dropped: text received in pieces split
anywhere gives the same lines as the whole text.

### Line limits

The four numbers above are ReplyChunker's built-in lengths. The dialogue
route passes `new ReplyLineLimits()` (those lengths) into `ReplyChunker` for
live incremental lines and for the finished reply. Callers and tests may
still pass other `ReplyLineLimits`. A minimum set above the cap counts as
the cap.

| Length | Characters | Rule |
| --- | --- | --- |
| First line minimum | 15 | 1 |
| Later line minimum | 120 | 2 |
| Line cap | 200 | 3 |
| Shortest cut inside a sentence | 30 | 3 |

The limits count characters in every script. A Rechat reply still joins
everything past its line limit into the last line. Stored
`dialogue.lines.first_min_characters`, `dialogue.lines.later_min_characters`,
`dialogue.lines.max_characters` and `dialogue.lines.min_cut_characters`
values are not read.

### Other scripts

The marks are recognised in the text itself, whatever `dialogue.reply_language`
says:

| Script | Full stop (rules 1 and 2) | Question, exclamation (rule 1) | Space needed after |
| --- | --- | --- | --- |
| Latin | `.` `…` | `!` `?` | yes |
| Japanese, Chinese | `。` `｡` | `！` `？` | no |
| Devanagari and other Indic scripts | `।` `॥` | | yes |
| Arabic, Urdu | `۔` | `؟` | yes |

- A wide mark ends its sentence once the next word has started. Marks and
  closing brackets right after it (`？！`, `。」`) stay with that sentence.
- Sentences that had no space between them are joined into a line without
  one.
- An ellipsis inside a sentence written without spaces (`あの……すみません`)
  does not end it.
- A long sentence (rule 3) is also cut at `、` `，` `；` `：`, with or
  without a space after them, and at the Arabic `،` `؛` before a space.
- The closing marks `」` `』` `〉` `》` `】` `〕` `〗` `〙` `）` `］` `｝` `＂` `＇`
  stay with their sentence, like quotes and brackets.
- A quote closed by a bracket and followed by the quoting particle `と` or
  `って` (`「はい。」と言った。`) does not end a sentence there: the words after it
  report the quote. Any other word after the bracket starts a new sentence,
  so a sentence that itself starts with `と` (`とにかく`) stays joined to the
  quote before it.

Speech starts once the LLM has written `character`, `listener`, `emotion` and
`emotion_intensity`, plus `action` when the turn can act or restyle the
player's line. These short fields come before `message` in the answer format.
While the reply is being written, `result.segment.count` is `null`. The last
lines wait until the whole reply is validated and carry the real count, so
the final line is the one with `index + 1 == count`.

The whole reply is cut after it is validated, instead of while it arrives,
when a plugin uses `dialogue.reply.parsed` (not run for Rechat
follow-ups) or `dialogue.listener.resolved`, when a journal
reading applies, when Rechat is active without `rechat_streaming`, when
`action` starts a book, a sale or (in single-call mode) a companion order, or
when the model did not write those fields before the message.
