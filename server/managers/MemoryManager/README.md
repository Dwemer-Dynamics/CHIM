# MemoryManager

`MemoryManager` fills the `memories` section of a dialogue prompt and recalls
long-term memories (`core_memory`) that fit the conversation. It uses the
MiniMe service ([abeiro/minimev2](https://github.com/abeiro/minimev2)) when
it is enabled, and full-text search alone when it is not.

## The memories section

In this order:

1. The latest version of the NPC's Recollections (internally middle-term) that does not reach past the line's
   game time (written by the `middle-term` worker). It is included when
   `memory.middle_term.enabled` is missing or on for that NPC. An explicit
   false at the NPC, its profile, the NPC defaults profile or global leaves
   it out. The stored summaries stay.
1b. With the standard history, the memories that fill the gap between that
   summary and the first history line: the newest
   `memory.gap_memories.limit` (default 2, 0 to 10, every scope; 0 adds none)
   of the NPC's scene episodes after the summary's key (all of them before
   the history when there is no summary) and before the history, oldest
   first. They are chosen as Compact Chat's scene episodes are (the NPC saw
   the whole window, no event of it is in the history, not a memory already
   recalled), and the recall after the reply does not carry them again. In
   Compact Chat they are left out, since its scene episodes fill that gap.
2. The memory recalled after the NPC's previous reply: only the latest
   `memory.recall` context event of that NPC. Older recalls are never added,
   so a wrong recall cannot keep feeding itself.
3. The memories found for the player's line, at most `memory.recall.limit`.

When the answering NPC's `context.prompt_excluded_sections` lists
`character.middle_term_memory`, the dialogue route passes
`includeMiddleTermMemory: false` and part 1 is not read for that prompt; parts
2 and 3 and the recall after the reply are unchanged. `promptMemoryCoverage()`
then reports no digest (`digestEnd` -1) and keeps the recalled IDs, so Compact
Chat scene episodes are chosen as if the NPC had no summary yet.

## Flow of a `dialogue.request`

All of it runs after the DLL already has its HTTP answer.

1. Voice input skips MiniMe and uses text search without a query embedding.
   For typed input, `intentFor()` sends the player's line to MiniMe's
   `/memory-trigger` and `/embed` in parallel, within a 400 ms budget. A
   caller may pass a tighter remaining limit or a longer background timeout.
   A call that fails, times out or answers `INVALID` counts as no answer.
   MiniMe is not called while it is off. An embedding must match the bundled
   model’s 384-value format.
2. The prompt is built. The NPC's memories are searched for the player's
   line unless `/memory-trigger` said `NO_TRIGGER`. Only lines ending in `.` or `!`
   without a `?` can skip retrieval. Questions, unpunctuated speech and lines
   without an answer still search. MiniMe does not decide actions.
   Without an embedding the search uses full-text ranking.
3. After the reply has reached the game, `recallAfterReply()` searches again
   with the player's line and the reply. Voice uses text search again.
   Other turns request a fresh embedding when MiniMe is on. The best memory
   at or above the post threshold that the prompt did not already have is
   recorded as a `memory.recall` context event of that NPC, with payload
   `{memory_id, text, memory_gamets, score}`. Its next line shows it (step 2 of
   the section above); other NPCs never see it.

`memory.recall` events follow the timeline like every context event (loading
an earlier save removes them), they are not history lines, the game cannot
send them, and the `memory-context` worker does not summarize them.

## Search and score

Only memories the NPC remembers are searched: shared memories that list it,
and its own private ones, of the same playthrough, up to the line's game time
and older than the first history line in the prompt (those are already told).

The candidates are the 20 best by vector distance and the 20 best by
full-text rank. The same query includes up to five more matches per signal
with importance at least 0.8, removing duplicates. The prompt limit stays
the same. Each candidate gets a score from 0 to 1:

- with a compatible `minime-384` vector: `0.7 × cosine similarity + 0.3 × full-text rank`,
  compared with 0.45 before the LLM call or 0.65 after the reply;
- with a missing or differently tagged vector: the full-text rank, compared with 0.55.

Older memories are harder to pull. Each cutoff rises by 0.01 for every
Fibonacci number of game days (1, 2, 3, 5, 8, 13, 21, 34, 55, 89) the
memory's age has passed, up to +0.10 at 89 days and never above 0.95, so a
weak match from long ago stays out while a strong one still comes back. The
tiers grow further apart, so memories fade quickly in the first days and
slowly after. The age is divided by `0.5 + importance`, like the recency
bonus: an important memory reaches each tier later, a minor one sooner. Age
is counted from the scene's game time (`MemoryManager::agePenalty()`).

| Age at importance 0.5 | under 1 day | 1 | 3 | 7 | 14 | 30 | 60 | 89+ |
|---|---|---|---|---|---|---|---|---|
| Cutoff before the reply | 0.45 | 0.46 | 0.48 | 0.49 | 0.51 | 0.52 | 0.54 | 0.55 |

On every search, age penalties taper from full at importance 0.5 to zero
at 0.90. A defining memory still needs a relevant match. Before a reply,
if multiple hybrid matches above 0.5 importance qualify, those below 0.55
only survive if they lead that group by at least 0.08 in rank. This keeps
several similar events from qualifying on the same weak clues.

If nothing passes the ordinary cutoff, the leading hybrid match needs 0.30
plus its age penalty and a lead of 0.08 (0.06 for defining memories).
When nothing else passes, a paraphrase can qualify when the
closest vector match has importance at least 0.7, cosine similarity at least
0.30 and a cosine lead of 0.08.

If the leading hybrid match passes and has importance below 0.5, keep at
most one additional major event (importance 0.8 or above) with hybrid
score at least 0.4, similarity at least 0.35 and rank within 0.08 of the
leader or better. Highest similarity wins this comparison. These exceptions
apply only to the search before a reply.

Before a reply, candidates scoring at least 0.30 can also gain 0.10 for a
single matching emotion in the player's line and 0.10 for a named catalogue
location. Matching both adds another 0.05. The adjusted score is capped at
1 and checked against the usual cutoff. The current mood and current place
remain separate ranking bonuses. Common English negations disable this boost.

For a memory without a location ID, a matching emotion is required before
using a tag as a place. Both the question and summary must use the exact
tag after a location preposition such as "in" or "at". The player's name
and exact NPC names are excluded from this fallback.

The 0.45 cutoff and the 0.01 step were chosen with `tests/memory-eval.php`
(a year of memories with graded questions): against 0.55 with no age rise
they answered 23 of 39 questions instead of 21, with the same share of
unrelated memories; the clear best match (floor 0.30, margin 0.08) raised that
to 29, with no wrong memory and fewer unrelated ones.

These cutoffs are fixed. Rows still stored under the old
`memory.recall.threshold`, `memory.recall.post_threshold`,
`memory.recall.trigger_floor` and `memory.fts.threshold` keys are ignored.

The full-text query matches any meaningful word of the text (`word:* | word`,
words of three letters or more, common English and Spanish words and words
about remembering itself left out). The NPC's resolved reply language selects
the search dictionary. English uses `english` for both the query and the
weighted text and tags, so "testing" can find "tested". Other configured
languages keep `simple`. When the language remains automatic, lines with
letters outside A-Z use `simple`. Other lines use English. This heuristic can
misclassify unaccented text. Words of four letters or more also match longer
forms (`farm:*` finds "farms" and "farmer"). The listening NPC's name and the player's name are
left out too: nearly all of that NPC's memories contain them, so they would
raise every candidate alike. The rank is `ts_rank_cd(..., 32)`, which is 0 to
1; the memory text counts more than its tags.

Every search logs its five best candidates with both signals at DEBUG level
(`MemoryManager`).

## Audit of each dialogue request

`api/v1/dialogue/request.php` calls `auditRequest()` on the request's
manager, and every memory search of that request then writes one row to
`core_memory_recall_audit` (`MemoryRecallAudit`, `MemoryRecallAuditDAO`). A
manager without that call (previews, Group Willingness, tests, the scripts)
writes nothing. Lines without player text (Rechat follow-ups, observations)
make no search and so no row, and a journal-grounded reply skips the
`after_reply` search.

| Column | Holds |
| --- | --- |
| `request_id`, `chain_id` | The server's request ID (as in `core_dialogue_request.request_id` and `core_llm_request_log.correlation_id`) and the chain. |
| `playthrough_id`, `character_id`, `gamets` | Whose memories, in which playthrough, at which game time. Rows go with a deleted or reset playthrough; loading an earlier save keeps them. |
| `phase` | `prompt` (before the LLM call) or `after_reply` (the recall for the next line). |
| `input_mode`, `query_text` | `standard`, `voice`... and the searched text: the player's line, or the line and the reply. |
| `minime` | `status`: `asked`, `off` (MiniMe disabled or without URL), `voice` (voice input skips it), `blank_line`, `failed`, `not_used` or `not_asked`. When asked: `trigger` (the label MiniMe gave), `memory_trigger` (the decision used: false only for a finished statement), `trigger_overridden` (NO_TRIGGER on a question or unpunctuated line), `embedding`, `prefetched` and `calls`: per endpoint its `ms`, `status` (`answered`, `invalid`, `failed`), `error` and `label`. |
| `search` | `searched` false when no search ran; otherwise `mode` (`hybrid` or `fulltext`), `fts_query`, `dictionary`, `cutoff` (0.45 or 0.65), `fts_cutoff`, `newest_gamets`, `excluded_ids` (memories already in the prompt) and the `scene`. |
| `outcome`, `reason` | `found`, `none`, `skipped`, `disabled` or `failed`, and a sentence saying why: nothing to search with, no candidate (and why), the best candidate's score against its cutoff and age rise, candidates dropped as unclear, NO_TRIGGER, `memory.recall.enabled` off, or the limit that cut the passing memories. |
| `memory_ids` | The memories the prompt got (a carried recall first) or the one carried to the next line. |
| `candidate_count`, `candidates` | All candidates and the ten best by rank with `score`, `threshold`, `passes`, `passed_by` (`cutoff`, `clear_best`, `paraphrase`, `major_event`, `cue`), `dropped` (`shared_clues`), `rank`, `similarity`, `text_rank`, `age_penalty`, `importance` and a 160-character excerpt. |
| `search_ms`, `error_message` | How long the search and scoring took, and the error of a failed search. |

`bin/log-maintenance.php` deletes rows older than
`llm_request_log_retention_days`, like the request logs. To read one request:

```sql
SELECT phase, outcome, reason, minime->>'trigger' AS trigger, memory_ids, search_ms
FROM core_memory_recall_audit WHERE request_id = '<request id>' ORDER BY id;
```

## Order of the memories that pass

Rank is the relevance score plus the six weighted bonuses below. It selects
the strongest qualifying memories up to the prompt limit and helps decide
whether a major event can compete with a routine lead. Equal ranks prefer
the more recent event.

Stored `memory.recall.weight.*` rows are ignored.

| Bonus | Weight | Value |
| --- | --- | --- |
| recency | 0.10 | 1 for a memory of this moment, halving every 30 game days. The half-life is multiplied by `0.5 + importance`, so an important memory fades more slowly. A stored half-life is ignored. |
| people | 0.10 | 0.5 with one NPC of the scene in the memory, 0.75 with two, 0.875 with three, and so on. The NPC who remembers does not count. |
| place | 0.05 | 1 when the memory happened at the line's location, 0.5 in another place of the same hold (`core_location.hold_location_id`). The holds are read in one query when the scene has a location. |
| emotion | 0.05 | 1 when the memory's emotion is the mood of the NPC's newest reply in the prompt's history, mapped onto the emotion list (see below). |
| importance | 0.20 | The memory's importance. |
| reinforcement | 0.10 | One active follow-up window earns half the bonus, two earn 75%, three earn 87.5%. |

A verified follow-up refreshes the age used for recall and ranking. The
original event date and authored importance stay intact. Multiple episodes from the same source window count once. An optional
`reinforces_id` link on the later episode. Forgetting or rewinding that
episode removes its contribution. Retrieval itself never writes a link.

The scene comes with the `MemoryRecallQuery`: the request's `locationId`, its
`sceneCharacterIds` (the other placed NPCs of the scene) and the mood of the
NPC's newest own line in the selected history. `recallAfterReply()` orders
its candidates for the scene of the prompt just built, with the mood of the
reply itself as the current mood when the reply gave one, so the memory it
carries to the next line is chosen the same way.

## Fields of a memory

Each memory has an `emotion` (one of `Memory::EMOTIONS`, or empty), an
`importance` from 0 to 1 and a `memory_type` (one of `Memory::TYPES`). The
`memory-context` worker asks the LLM for them with each episode. Copied
entries and memories stored before these columns keep the defaults: no
emotion, importance 0.5 and type `experience`. The edit API can change the
three fields, for example to raise the importance of a memory an NPC must not
forget; it accepts only an emotion of `Memory::EMOTIONS` or `''`, a type of
`Memory::TYPES` and an importance from 0 to 1.

A dialogue reply keeps its free emotion word (voices and expressions use it),
so the reply format is unchanged. `Memory::emotionOf()` maps such a word onto
`Memory::EMOTIONS`: the word itself when it is on the list, else a small
synonym map (`irritated`, `annoyed` and `furious` count as `angry`, `anxious`
as `worried`, and so on), else no emotion. `neutral`, the reply's usual word,
is no emotion on purpose. The same mapping reads the memory worker's answer,
so both sides of the emotion bonus use one list.

Copied entries also come from meetings with the player and meetups between NPCs
(`ScheduleManager/ScheduleOutcome.php`): source_type `schedule_outcome`,
source_key `{schedule_id}:{travel_starts_at}:{arrives_at}:{ends_at}:{destination_location_id}:{character_id}`,
one private memory per appointment for the NPC that waited (for a meetup, one for each NPC), written with the
outcome on the schedule row and an `editor.event` to the same NPC. When that
memory already exists, no second event is written. Loading an earlier save deletes it with the
other memories after the save point, and the meeting is decided again.

## Time labels

Each memory in the prompt starts with how long before the line it happened,
in game days: `- (earlier today) ...`, `- (about 3 days ago) ...`,
`- (over a year ago) ...` (`NarrativeText::ago()`). The Recollections summary
is labelled with the time of the last memory it includes. A stored
`memory.recall.time_labels` value is ignored. History timestamps stay on
`context.exact_timestamps` and `context.rough_timestamps`.

## Storage

The `core_memory` table requires pgvector and includes

- `search_fts`, a `tsvector` PostgreSQL generates from `text` and `tags`;
- `embedding_384` (`vector`), with `embedding_model` and `embedded_at`. The
  `memory-embedding` worker fills `embedding_384` for `minime-384` only,
  from the memory's text followed by a `Tags:` line when it has tags
  (`Memory::embeddingInput()`).
- a GIN index on `search_fts` and an HNSW index on `embedding_384`.
  A second GIN index supports English word forms. The recall benchmark
  uses the same text and tag input as the embedding worker by default.

These columns are not mapped on the entity; only `MemoryDAO` reads and writes
them.

`emotion`, `importance` and `memory_type` are mapped on the entity.

## Editing and forgetting

`MemoryEditor` is the only writer of existing memories outside the workers
(the generic `/edit/memory` entity is read-only). The Memories page and the
MCP `memory_update` tool use it through `/edit/memory-edits/{playthrough}`.

- **Forget** sets `status = 'forgotten'`.
  `rememberedBy()` and the individual-bank branch of `bankRecallSql()` only
  match active memories, so a forgotten memory is never recalled, carried
  after a reply, read by the Recollections worker or shown in Compact Chat
  history, and the embedding worker skips it. The row stays on purpose:
  `memory-context` continues after the newest stored window and
  `memory-sources` copies only entries with no row, so deleting it would
  make a worker write it again.
- **Edit** changes text, tags, emotion, importance and type at the expected
  `revision`. New text or tags clear `embedding_384`,
  `embedding_model` and `embedded_at`, so the memory is embedded again;
  `search_fts` follows the text. A text change also disconnects incoming
  and outgoing follow-ups in the same audit. Undo restores these links
  unless a linked row changed or the new wording gained a follow-up.
- **Clear an NPC** forgets its private memories and takes it off shared ones
  (a shared memory nobody remembers any more is forgotten).
- **Forget all** forgets every remembered memory of the playthrough.
- **Undo** puts back one change if none of its memories changed since.

**Sync now and digests** (`MemorySync`): Sync now only writes the memory
workers' wake signals (`WorkerWake`), so the supervisor runs the chain at
once; the workers do only what is missing, so repeating it costs nothing. The
page shows each worker's `pendingUnits()` and whether the supervisor
heartbeat is fresh. Rebuild all removes every stored version of the recollections
of one NPC at the witnessed latest key (`MemoryRecordDAO::clearAllDigests()`,
the removed texts go to the audit as entity `digest`) and wakes the
Recollections worker. Both serve the active playthrough only.

Each change writes one `core_edit_audit` row (entity `memory`) with every
memory's changed fields before and after and its new revision. Private
memories are in-fiction and are shown and edited in full.

## Trying the search

`tests/search-memory.php` runs this same search from the command line and
prints every candidate with its rank, score, threshold, similarity, full-text
rank and each bonus, marking the ones the prompt would take, and how long each
step took (each MiniMe call apart). It only reads.

```text
php tests/search-memory.php Lydia dragon Whiterun     # as before the LLM call
php tests/search-memory.php Lydia dragon --after-reply # with the post threshold
php tests/search-memory.php 12 dragon --no-minime      # full-text rank only
php tests/search-memory.php Lydia --list               # the memories Lydia remembers
php tests/search-memory.php Lydia dragon --location=41 --with=12,15 --mood=angry
```

`--location`, `--with` and `--mood` give the scene the bonuses are computed
for, and `--now=<gamets>` the moment (default: the playthrough's newest
event).

The NPC is a name (exact, else part of it, ignoring case) or a
`character_id`; `--at=<gamets>` limits the memories to a game time and
`--playthrough=<id>` searches another playthrough than the active one.
