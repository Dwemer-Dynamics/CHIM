# tests/

The subfolders hold the PHPUnit suites (see `phpunit.xml`), which never call
real AI providers. The scripts at the root of this folder are manual tools:
each one exercises a real part of the system (database, LLM, TTS,
notify-server, the game) so you can see it working or inspect what it does.

Run every script from the project directory, for example
`php tests/search-memory.php Lydia dragon`. Most of them read
`config/config.inc.php` and use the real database. An `<npc>` argument is a
`character_id` or an NPC name.

`bootstrap.php` is not a tool: it is the PHPUnit bootstrap, which clears the
configured player name so the tests see "Player".

## PostgreSQL test database

Most suites use an in-memory SQLite database. The tests that need PostgreSQL
(through `SaveState/Support/PostgresTestSchema.php`) use a dedicated test
database named by the `CHIM_TEST_DATABASE_URL` environment variable, never
the database in `config/config.inc.php`. Each test creates a `chim_test_*`
schema there and drops it afterwards. An interrupted run can leave schemas
behind, and the repeated create and drop grows the system catalogs, so keep
this database apart from real data and recreate it when it gets large.

Those tests are skipped, with a message saying so, when:

- `CHIM_TEST_DATABASE_URL` is unset or malformed;
- it names the same database as `config/config.inc.php`;
- it points at the same PostgreSQL server (host and port) as `config/config.inc.php`
  or the installed `/opt/chim/config/config.inc.php`.

The last rule keeps test churn off the live server: every test database
created, migrated and dropped there goes through the live server's
write-ahead log and checkpoints. Set `CHIM_TEST_SHARE_LIVE_SERVER=1` to
run on the live server anyway.

To set one up, give the tests their own PostgreSQL cluster (here on port
5433) and an empty database owned by a role that may create schemas, with the
`vector` extension installed in `public` by the administrator. Every PostgreSQL
fixture builds the release schema, which requires pgvector. Only the dedicated
test database should be used for this setup.

```
sudo pg_createcluster 17 test --port 5433 --start
sudo -u postgres createuser -p 5433 --pwprompt chim_test
sudo -u postgres createdb -p 5433 --owner=chim_test chim_test
sudo -u postgres psql -p 5433 -d chim_test -c 'CREATE EXTENSION IF NOT EXISTS vector'
```

Then run PHPUnit with the variable set:

```
CHIM_TEST_DATABASE_URL='postgresql://chim_test:secret@127.0.0.1:5433/chim_test' vendor/bin/phpunit
```

Percent-encode special characters in the user name and password. Add
`?sslmode=require` to use SSL; the default is `disable`. To start clean,
drop only the dedicated test database, then recreate it with its extension.

```
sudo -u postgres dropdb -p 5433 chim_test
sudo -u postgres createdb -p 5433 --owner=chim_test chim_test
sudo -u postgres psql -p 5433 -d chim_test -c 'CREATE EXTENSION vector WITH SCHEMA public'
```

## Dialogue turn harness

`Dialogue/DialogueTurnHarnessTest.php` runs whole player-to-NPC turns through
the real `api/index.php` and `api/v1/dialogue/request.php`, each in its own PHP
process, on a seeded PostgreSQL test schema. Every service the turn calls is a
local fake (`Dialogue/Support/fake-world.php`, PHP's built-in server): the
dialogue model's SSE stream, decision model, the voice provider (PocketTTS), MiniMe,
notify-server and the game's `/rpc` reads. The fake logs each call with its
timing, and marks each announced line delivered, as the game does when it
fetches it. Its scenarios: a three-line reply, the player's own voice (slow,
and ready while the reply is prepared), a two-step action, the four schedule replies (create, update, cancel, resume), a Cheat Mode direction, a reply cancelled while it streams, and a failing voice
provider.

It needs `CHIM_TEST_DATABASE_URL`, Linux, and a tree **without**
`config/config.inc.php`: it writes its own for the run and removes it after,
and skips itself where one exists. A run takes about 10 seconds:

```
CHIM_TEST_DATABASE_URL='postgresql://...@127.0.0.1:5433/chim_test' timeout 10m vendor/bin/phpunit tests/Dialogue/DialogueTurnHarnessTest.php
```

To show a change made only for speed leaves the turn as it was, run the same
test file on a base tree and on the branch tree, each with its own
`CHIM_TURN_SNAPSHOT_DIR`, and compare:

```
CHIM_TURN_SNAPSHOT_DIR=/tmp/turn-base   ... vendor/bin/phpunit tests/Dialogue/DialogueTurnHarnessTest.php   # base tree
CHIM_TURN_SNAPSHOT_DIR=/tmp/turn-branch ... vendor/bin/phpunit tests/Dialogue/DialogueTurnHarnessTest.php   # branch tree
diff -r -x '*.timings.json' /tmp/turn-base /tmp/turn-branch
```

Each `<scenario>.json` holds the exact LLM request bodies, the services called,
what the voice provider was asked to say, and every queued message (type,
status, text, speaker, listener, line position, whether it has audio, any
action). Each `<scenario>.timings.json` holds when each call ran and when each
line was ready, in milliseconds from the turn's start, to measure the gain. A
new scenario is one more test calling `DialogueTurnHarness::run()`; its doc
comment lists the scenario keys.

## What each script needs

| Script | Database | LLM | TTS | notify-server | Apache | Game | Writes |
|---|---|---|---|---|---|---|---|
| `diary-request.php` | yes | yes | | | | | diary entry and LLM log |
| `dialogue-context-example.php` | yes | | | | | | no |
| `dialogue-request-example.php` | | | | | yes | | through the API |
| `expression-lines.php` | yes | | `--voice` | yes | yes | yes | queued messages only⁴ |
| `global-context-report-example.php` | yes | yes¹ | | | | | LLM log only |
| `llm-dialogue-queue-example.php` | yes | yes | yes | yes | | | yes |
| `llm-request-example.php` | yes | yes | | | | | LLM log only |
| `llm-request.php` | yes | `replay` | | | | | `replay` only |
| `llm-response-explain.php` | yes | yes | | | | | LLM log only |
| `llm-transaction-example.php` | yes | yes | | | | | LLM log only |
| `message-queue-example.php` | yes | | | yes | yes | | yes |
| `npc-inventory-example.php` | yes | | | `--source=game` | | `--source=game` | no |
| `npc-profile-generator-example.php` | yes | yes | | | | | yes² |
| `search-memory.php` | yes | | | | | | no |
| `sentiments-recalculate.php` | yes | yes³ | | | | | LLM log and cache³; snapshots with `--write` |
| `tts-connector-update-example.php` | yes | | | | | | **yes** |
| `tts-request-example.php` | yes | | yes | | | | audio file |

¹ Not with `--no-llm`. ² Not with `--dry-run`. ³ Not with `--dry-run`; answers already in the cache are not asked again.
⁴ No dialogue event: memories, history and sentiments never see the lines. `--dry-run` needs nothing but PHP.

### expression-lines.php

```
php tests/expression-lines.php "Lydia" [--only=happy,sarcastic] [--gap=1.5] [--voice] [--dry-run]
```

Makes one NPC say about twenty test lines, each with a different mood and `emotion_intensity` (the eight
expressions at several strengths, synonyms such as `sarcastic`, `smug`, `worried` and `slightly annoyed`, a
game expression name, and an unknown mood), so the face can be checked by eye. The NPC must be loaded near the
player: the game is asked for its runtime FormID. Each line is an ordinary `npc_reply` with the
`speech.expression` the server resolves (`SpeechExpression`), and each line says what the face should do. The
lines go one at a time, `--gap` seconds apart; `--voice` voices them with the NPC's TTS voice for lip sync.
With DCMF Emotions on, the plugin sends DCMF the mood word instead. `--dry-run` only prints the lines and
their resolved expressions.

### sentiments-recalculate.php

```
php tests/sentiments-recalculate.php --from="Lydia" --to=player --limit=0
```

Recalculates the sentiments (trial) of one NPC, or of every NPC that talked with the player, from
the start of a save, like the proof of concept's `skyrim_dialogue_sentiment_test.php --from= --to=`. It uses the same
reading, player name, decision connector and each NPC's sentiment settings (printed first) as the `sentiments` worker. It prints each evaluated item with the
feelings it moved and the labels when they change, the final vector and labels, the real requests, cache reads and
their logged cost, and writes an HTML report (default `<temp>/chim-sentiments/`). `--to` accepts only the player for
now. `--dry-run` answers neutrally offline; `--no-cache` skips the temporary cache; `--write` replaces the stored
snapshots of each NPC with the result; `--playthrough=UUID` picks another save. See
[SentimentManager](../managers/SentimentManager/README.md).

### diary-request.php

```
php tests/diary-request.php "Lydia"
```

Resolves a character name (or ID), reports its inherited Auto Diary settings,
and stops if Auto Diary is off. An active game load and eligible spoken dialogue
are required. The script previews the profile, dialogue and Diary Connector and
asks for consent before sending them to a real provider and storing a page.
It returns an existing page instead of making a duplicate call.

This is the manual requested-diary flow, not a simulated wait: unlike the
wait-diary worker it uses requested-diary sources and instructions, and does
not require the wait or nearby switches. Those switches are shown for
diagnostics only.

## Context and dialogue

### dialogue-context-example.php

Prints the context and the messages a dialogue request would send to the LLM
for one NPC, without calling the LLM or writing anything. Useful to see what
the prompt looks like.

```
php tests/dialogue-context-example.php <npc> [--gamets=N] [--gametm=N]
    [--location="The Bannered Mare"] [--player=Varek] [--text="Hello"]
```

- `<npc>`: the NPC (required).
- `--gamets`, `--gametm`: game time of the request. By default, the latest
  recorded event of the active playthrough.
- `--location`: location name to put in the request.
- `--text`: a player line to add, as if the player said it to the NPC.
- `--player`: name of the speaker of `--text` (default `Player`).

### dialogue-request-example.php

Sends one fixed `dialogue.request` payload (Tonhir the Merchant in The
Bannered Mare) to the dialogue API, with a new `session_id` each run, as the
DLL does after each load. Needs Apache running.

```
php tests/dialogue-request-example.php [--api=http://localhost:8100/chim/api/v1] [--playthrough=<uuid>]
```

- `--api`: base URL of the API (default `http://localhost:8100/chim/api/v1`).
- `--playthrough`: playthrough UUID. It must be the active one, or the API
  answers 409 `inactive_playthrough`.

### global-context-report-example.php

Checks that game events are being captured. Reads the newest events of the
active playthrough for every NPC, with no scoring, prints them with a list of
problems found in the data, then asks a real LLM to report what happened.

```
php tests/global-context-report-example.php [--limit=100] [--connector=1] [--no-llm]
```

- `--limit`: how many events to read (default 100).
- `--connector`: LLM connector id (default 1).
- `--no-llm`: only print the events and the problems; nothing is sent or written.

## LLM

### llm-request-example.php

Sends one hard-coded dialogue request (Xana talking about Whiterun) through
LLM connector #1, streams the message as it arrives, then prints the validated
reply. No parameters.

```
php tests/llm-request-example.php
```

### llm-transaction-example.php

Asks LLM connector #0 to turn a sentence about a trade into a JSON object
(seller, buyer, item, quantity, price) and prints it. Shows how to use a custom
`ResponseParser` with a JSON schema, without streaming. No parameters.

```
php tests/llm-transaction-example.php
```

### llm-request.php

Inspects and replays the requests logged in `core_llm_request_log`.

```
php tests/llm-request.php list [--limit=20] [--purpose=dialogue] [--request-id=ID]
php tests/llm-request.php show <id> [--json]
php tests/llm-request.php replay <id> [--connector=N]
```

- `list`: one line per entry, newest first. `--limit` sets how many (default
  20), `--purpose` filters by purpose, `--request-id` by dialogue request id.
- `show <id>`: prints one entry with its messages. `--json` prints the request
  body, connector settings and provider details.
- `replay <id>`: sends the request again through the same connector, or the
  one given with `--connector`, prints the new reply and logs it as a new entry
  that points to the original.

### llm-response-explain.php

Asks a real LLM to explain why a logged request got the reply it got. Each
claim in the explanation points to the part of the prompt behind it (profile,
memories, fixed instructions), so a strange NPC line can be traced back. The
explanation is logged with the purpose `llm_response_explanation`.

```
php tests/llm-response-explain.php [<log id>|<request_id>] [--connector=N] [--question="Why is it so long?"]
```

- `<log id>` or `<request_id>`: the request to explain. Without it, the latest
  dialogue.
- `--connector`: connector for the explanation (default: the one that produced
  the reply).
- `--question`: a specific question to ask about the reply.

### llm-dialogue-queue-example.php

Produces one spoken NPC line end to end, the way a player request is handled:
queues the work, asks LLM connector #1, stores the reply, voices it with TTS
connector #4, stores the audio and notifies the DLL of each step. A connected
DLL gets a `message_available` notification for the text and then the audio.
Needs notify-server running.

```
php tests/llm-dialogue-queue-example.php --session-id=<uuid> [--internal-api=http://127.0.0.1:8102]
```

- `--session-id` (required): the UUID of the DLL's current load session. The
  DLL drops results from any other session.
- `--internal-api`: notify-server's internal address (default: from
  `config/config.inc.php`).

## Message queue

### message-queue-example.php

Walks one message through the whole queue, acting as the DLL: connects to the
WebSocket, enqueues a message, completes it, waits for the notification and
fetches it twice with `GET /api/v1/messages/{id}`. Needs notify-server and
Apache running.

```
php tests/message-queue-example.php [--ws=tcp://127.0.0.1:8101] [--internal-api=http://127.0.0.1:8102] [--api=http://localhost:8100/chim/api/v1]
```

- `--ws`: notify-server WebSocket address (default `tcp://127.0.0.1:8101`).
- `--internal-api`: notify-server internal address (default: from config).
- `--api`: base URL of the API (default `http://localhost:8100/chim/api/v1`).

## NPCs and memory

### npc-inventory-example.php

Prints an NPC's inventory as a table, read from the database or from the
running game.

```
php tests/npc-inventory-example.php <npc> [--source=db|game] [--timeout=3000] [--json]
```

- `<npc>`: the NPC (required).
- `--source=db` (default): the inventory stored in the database.
- `--source=game`: asks the game through notify-server's `/rpc`; notify-server
  and the game must be running with a save loaded.
- `--timeout`: milliseconds to wait for the game (default 3000).
- `--json`: prints the raw result instead of a table.

### npc-profile-generator-example.php

Writes an NPC's profile (personality, background, speech style with
catchphrases) with a real LLM, from a name and a short description, and stores
it. The speech style is built around a manner of speaking picked at random. An
NPC with the same name (ignoring case) is updated; otherwise a new NPC is
created, with no link to a game actor. Locked profiles are refused. Its
speech style and catchphrases follow a randomly selected manner of speaking
and a configurable general speech style. The generator also picks two filler
words at random, lists them explicitly in the prompt so the speech style uses
them, and asks for catchphrases covering different emotions or
situations, labelled by context.

```
php tests/npc-profile-generator-example.php "<name>" "<short description>" [--connector=1] [--character-id=N] [--speech-general-style=1|2|3] [--speech-terms="<terms>"] [--dry-run]
```

- `<name>`, `<short description>` (required).
- `--connector`: LLM connector id (default 1).
- `--character-id`: which NPC to update when several share the name.
- `--speech-general-style`: profanity level for the speech style and catchphrases: `1` clean, `2` adult but generally SFW (default), or `3` realistic PEGI-18 language within Skyrim lore.
- `--speech-terms`: optional user-provided vocabulary for level 3, incorporated where it fits naturally; no example terms are hardcoded.
- `--dry-run`: prints the profile without saving it.

### search-memory.php

Searches an NPC's long-term memories the way a dialogue line does and prints
every candidate with its scores, marking which reach the fixed threshold.
Useful to check what an NPC remembers: each candidate shows its relevance
score, every bonus and the resulting rank. The thresholds and weights are
fixed. `memory.recall.limit` still caps how many pass into a prompt. Read
only; at the end it prints how long each step took.

```
php tests/search-memory.php <npc> <term or terms...> [--after-reply] [--no-minime] [--at=<gamets>] [--playthrough=<id>] [--show=10]
    [--now=<gamets>] [--location=<location_id>] [--with=<character_id,...>] [--mood=<word>]
php tests/search-memory.php <npc> --list [--show=50]
```

- `<npc>`, `<terms>`: the NPC and the text to search for. Options may go anywhere.
- `--after-reply`: uses the fixed post-reply hybrid threshold, 0.65, as the
  search after the reply does.
- `--no-minime`: searches by full-text rank only, without MiniMe.
- `--at`: newest game time a memory may have (default: no limit).
- `--now`: game time of the line, for the recency bonus (default: the
  playthrough's newest event).
- `--location`, `--with`, `--mood`: the scene's location ID, the other NPCs'
  character IDs and the NPC's current mood, for the place, people and emotion
  bonuses.
- `--playthrough`: playthrough id (default: the active one).
- `--show`: how many rows to print (default 10, or 50 with `--list`).
- `--list`: prints the NPC's newest memories instead of searching.

## TTS

### tts-request-example.php

Produces one line of speech (`femalenord` voice) through TTS connector #4 and
prints the audio file path, size and duration. Shows the async
`open` / `process` / `close` lifecycle. No parameters.

```
php tests/tts-request-example.php
```

### tts-connector-update-example.php

Shows how to change a stored record: loads TTS connector #4, replaces its
metadata (toggling `extra_parameters_enabled`) and saves it. **It changes the
real database**. The original metadata is in
`core/dbmanager/schema/defaults.sql`. No parameters.

```
php tests/tts-connector-update-example.php
```
