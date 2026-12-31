# DecisionManager

`DecisionManager` makes small, fast decisions with a cheap model. Today it holds
one service, `TypedChoice`: pick one of a closed list of options, give every
option a probability, and always answer in time.

Decisions are enabled by default. A dedicated model is optional. Select a chat
model for **Small background** to run choices without a decisions endpoint.
Turning off **Enable decisions** disables both routes and keeps saved assignments.

## Classes

| Class | Holds |
| --- | --- |
| `ChoiceQuestion` | The typed question: purpose, instruction, context, options, allow-none flag, fallback, optional limits, cancel check and log labels. |
| `ChoiceResult` | Every option with its probability (most likely first), the chosen ID, `source`, `reason` and the duration in ms. |
| `TypedChoice` | `choose(ChoiceQuestion): ChoiceResult`. `forConnector()` builds it from the stored settings; the constructor takes the LLM call as a closure, which tests replace. |
| `SceneClassifier` | The scene tone cue of NPC dialogue: which lane may run, the bounded dialogue it reads and the fixed cue an answer becomes. See [Scene classification](#scene-classification). |
| `SpeechTarget` | The push-to-talk listener choice. See [Push-to-talk listener selection](#push-to-talk-listener-selection). |

The reply format is defined by `drivers/llm/Response/TypedChoiceParser.php`.

## Asking a question

```php
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\TypedChoice;

$result = TypedChoice::forConnector($fastConnectorId, $recorder)->choose(new ChoiceQuestion(
    purpose: 'speaker',
    instruction: 'Decide which NPC answers the player.',
    context: ['player_line' => 'Who has seen my horse?', 'present' => ['Lydia', 'Faendal']],
    options: [
        ['id' => 'lydia', 'description' => 'Lydia answers.'],
        ['id' => 'faendal', 'description' => 'Faendal answers.'],
    ],
    fallback: 'lydia',
    meta: ['request_id' => $requestId],
));

if ($result->chosen === 'faendal') { /* ... */ }
```

## Rules for callers

1. **Always name a fallback.** It must be one of the option IDs, or
   `ChoiceQuestion::NONE` when `allowNone` is set. Choose the option the game
   is happiest with when no model is available: the service uses it whenever
   the model gives no usable answer.
2. **Give 1 to 12 options**, each with a unique `id` and a one-line
   `description` (at most 300 characters). The ID `none` is reserved, and an
   ID may hold no line break or other control character. A caller that
   needs more opts in for its own question with `maxOptions` (up to
   `ChoiceQuestion::EXTENDED_MAX_OPTIONS`, 32); no other question changes.
3. **Keep the instruction short** (at most 2,000 characters) and put the data
   in `context`. The context is sent as JSON and the model is told to treat
   it as untrusted game text. It is encoded when the question is created
   (`contextJson`); invalid UTF-8 is replaced, but `NAN`, `INF` or nesting
   deeper than 512 levels cannot be sent and throws.
4. **Use a lowercase dotted `purpose`**, such as `speaker` or `memory.pick`.
   The request is logged as `decision.<purpose>`.
5. **Pass the request ID** in `meta` (`request_id`), so the choice can be
   found next to the line it belongs to in `core_llm_request_log`.
6. **Read `source` before trusting the probabilities.** See
   [The fallback is not a hidden failure](#the-fallback-is-not-a-hidden-failure).
7. **A wrong question throws.** No options, more than 12 (or its own
   `maxOptions`), a duplicate ID, an
   unknown fallback, a bad option ID, a context that cannot be sent as JSON
   or a limit out of range is a mistake in the calling code:
   `ChoiceQuestion` throws `InvalidArgumentException` before any model call.
   A model failure never throws.
8. **Say what "none" means.** With `allowNone`, pass `noneDescription`: one
   line (at most 300 characters) naming when nothing should happen, such as
   "No listed action should happen now: the player only talked about it,
   asked a question or spoke hypothetically, or the NPC refused, delayed or
   joked." Without it the model reads a generic "none of the other options"
   and treats "none" as a vague leftover, which costs real requests. In a
   benchmark of 569 labelled decisions this text gave 3 to 9 points on every
   decision model tested.

A question may set its own `timeoutMs` (200 to 10000), `confidenceFloor`
(0 to 1), `cancelWhen` check and `noneDescription`; otherwise the settings
and generic texts below apply.

## Model selection

A feature override takes priority over the global `llm.decisions_connector_id`.
An explicit Off stays off. Without a usable dedicated connector, single choices
and batches use `llm.background.small_connector_id` through the chat API.
No dialogue, Large or other background connector is selected implicitly.
An explicit Actions backup still takes priority over Small for ordinary NPC
actions, group orders, book controls, song requests and narrator actions.

A failed, timed out or malformed dedicated call can try Small once within
the original deadline. When both calls fit, the dedicated model gets up to
70% of the budget. Short requests leave an extra 50 ms for switching models. A valid abstention, tie, low confidence or cancellation
never triggers another call. If neither model answers, the caller's original
fallback applies. The same rules cover combat, Director orders and scenes,
voice targeting, Rechat, lore, quests, background schedules, rumors,
biography filtering, narrator selection, NPC scripts and plugin choices.

Single chat choices use the flat JSON weights below. `DecisionBatch` asks
all related questions together, validates their keys and integer scores,
and normalizes each answer separately before the caller checks confidence.

## The decision lane

`TypedChoice::forDecisionConnector(int $connectorId, bool $honorDecisionsSwitch = true, ?Closure $afterSend = null)`
asks the same `ChoiceQuestion` through the configured decision connector
(`DecisionModelDriver`) instead of chat JSON. The caller names a decision connector.
The default still reads `decisions.enabled`. A caller that has already decided
the choice runs passes `false`, so that switch cannot turn the call into the
fallback. The time limit and the confidence floor still apply either way.

- The connector must pass `LLMWrapper::isDecisionOnly()` and have an API badge.
  A connector is a decision connector when its model is in
  `DecisionModelCatalog` or is the legacy alias `DecisionModelDriver::ROUTER_MODEL`,
  or when its URL is HTTPS with a path ending in `/decisions` (any host), or
  is OpenRouter's legacy decisions URL. A plain HTTP URL never makes a chat
  connector a decision connector, and a decision connector is never asked
  for dialogue. A configured URL ending in `/decisions` is used as supplied.
  OpenRouter's HTTPS chat URL maps to `https://openrouter.ai/api/alpha/decisions`.
  HTTP is accepted only on loopback for local fixtures.
- Quickstart points OpenRouter setups at OpenRouter's decisions endpoint and
  NanoGPT setups at `https://api.nano-gpt.com/api/v1/decisions`
  (`DecisionModelDriver::NANOGPT_ENDPOINT`), with the chat connectors' key, and
  turns `decisions.enabled` on, with the default model. "Use one custom model",
  Ploofy and local have no decisions endpoint of their own: when the user
  chooses "Use OpenRouter", Quickstart gives them OpenRouter's decision
  connector (`openrouterjson`, the default model) on an OpenRouter key alone
  (the single DwemerDistro OpenRouter key, a saved CHIM OpenRouter key, or one
  entered in Quickstart), and uses Small background otherwise. NanoGPT documents the same request and
  reply shape, and its reply passes the checks below.
- One POST with provider fallback disabled. `model` is the connector's model
  (`DecisionModelDriver::requestModel()`): a connector that stores no model or
  the legacy alias `DecisionModelDriver::ROUTER_MODEL` sends `DecisionModelDriver::MODEL`,
  byte for byte the request it sent before models were open; a catalogue
  model is sent in its catalogue spelling; any other model ID (no spaces, up
  to 200 bytes) is sent as typed. `state` is the question's `contextJson`, and
  `questions` holds one question `q1` of type `choice` whose `criteria` use
  the same short keys (`o1`, `o2`, ..., `none`). The body is at most the
  model's cap (`DecisionModelCatalog::maxRequestBytes()`: 16384 bytes, 4096
  for the small-context models), the reply at most 4096; the time limit and
  the cancel check are the question's. A body over the cap is never trimmed:
  it fails before sending with a message starting `state_too_large`, and the
  caller takes its usual fallback (`call_failed`). The connector is loaded
  before the HTTP deadline starts.
- The reply must answer exactly `q1` with `type` `choice`, a `choice` that is
  one of the most likely keys, and a probability from 0 to 1 for every key and
  no other, summing to 1 (within 0.01). A duplicate key anywhere, a field the decision model
  does not document, a `model` that is not a model ID string or an invalid
  `confidence` is `invalid_answer`. The echoed `model` need not equal the one
  sent: services resolve aliases (a `latest` name to a version, a dated
  suffix), and the answers, not the name, decide whether a reply is usable.
- The probabilities are kept as sent, not rounded. The floor, the tie rule and
  `none` work as above, on the top probability; the decision model's own `confidence` is
  checked but not used.
- Dedicated requests use the caller's recording policy. Automatic Small calls
  use a null recorder and omit debug payloads.

## Decision models and services

`DecisionModelCatalog` lists the decision models CHIM knows: their ID, a short
label, the request cap and whether the context is small. It feeds the model
suggestions in the LLM connector editor and the driver's size cap. A model
that is not listed may be typed in and gets the default 16384-byte cap.

| Model | Context | Request cap |
| --- | --- | --- |
| `DecisionModelDriver::MODEL` (default), the `latest` and `1.14` versions | — | 16384 |
| `liquid/d1` | 64K tokens | 16384 |
| `perplexity/pplx-decider-v1.2` | 262K | 16384 |
| `cloudflare/clef`, `cloudflare/clef-flash` | about 1,800 tokens | 4096 (small context) |
| `inception/mercury-decide` | 65K | 16384 |
| `baselabs/bison-1` | 32K | 16384 |
| `baselabs/groundhog-1` | 16K | 16384 |

Caps come from the documented context at about 3 bytes per token, never above
16384. Small-context models refuse most game states (scene, who answers,
willingness batches); those calls then use their usual fallback. Choose them
only for short questions.

### Using another decisions service

Any service that hosts decision models in this request and reply format works.
In the LLM connector editor, choose **Decision connector: Other service** and
check:

1. **URL**: HTTPS, with a path ending in `/decisions` (for example a service's
   `https://…/v1/decisions`). No password in the URL and no `#` part.
2. **Model**: the service's model ID, picked from the list or typed in.
3. **API key**: an API badge holding that service's own key. A decision
   connector on any host other than OpenRouter's and NanoGPT's decisions
   origins never receives a DwemerDistro global key or another service's key.
4. **Reply**: a JSON object with only `model`, `answers`, `usage`, `id`,
   `provider` or `annotations`; `answers.q1` with `type` `choice`, a `choice`
   among the most likely keys, and `probabilities` for exactly the requested
   keys, each 0 to 1 and summing to 1. Any other shape uses the fallback.

Then use **Run test** on the connector's Test tab: it sends one fixed
two-option question through the driver, only when chosen. The request also
carries `"provider":{"allow_fallbacks":false}`; a service that refuses that
field fails the test.

TypeSafe's own `/v1/systemone` endpoint uses a different format and is not
supported.

## Rechat next speaker

Decision speaker selection uses `conversations.connector_id` or inherits
the global route. With no usable answer, Rechat uses its usual speaker
and waits. Older finished-playback exchanges keep their original order.

## Scene classification

`SceneClassifier` gives NPC dialogue a short scene tone cue, ported from
HerikaServer's scene classifier (`processor/postrequest.php` at `47eaae9`).
It defaults on. It runs only when both `decisions.enabled` and
`scene.classifier.enabled` are on. The connector is
`scene.classifier.connector_id` when that row names a decision connector,
otherwise the global decision model or Small background. A saved chat ID is
not that override, is not rewritten, and is not asked. With either gate off,
or with neither model available, nothing is asked. Older
`scene.classifier.legacy_enabled` and `scene.classifier.legacy_connector_id`
values are not read. Push-to-talk listener selection and two-step action
resolution are unchanged.

**What is classified.** Only an ordinary typed or spoken player line, or a
Rechat follow-up, of a conversation (`conversation_id`) to the admitted,
resolved NPC. Soulgaze and other observations, book readings and summaries,
action readings, companion comments and unresolved listeners get no cue, and
side-by-side replays (`ReplyReview`) never run it. The model reads:

- the player's current line (none for a Rechat follow-up);
- the newest 10 delivered lines of the history the prompt already loaded,
  from any conversation (`SceneClassifier::toneLines()`), so a tavern or a
  campfire where the player just turned to another NPC still has context:
  spoken `dialogue` events, not companion comments,
  not the current request, with a known speaker, and only those the NPC's
  history shows, so `context.history_excluded_event_types` and the presence
  rules apply. Pending lines, observations, books and other events are never
  read, and no extra query is made.

Each line is cut to 300 characters and everything, the player's line
included, to 4 KB (the oldest lines give way). Direct action resolution keeps
reading only the same conversation (`SceneClassifier::dialogueLines()`, also up
to 10 lines). With nothing to read, nothing
is asked.

**The choice.** One `ChoiceQuestion` with purpose `scene.classifier`: the
genres `horror`, `action`, `thriller`, `mystery`, `romance`, `comedy`,
`chill`, `drama` and `nsfw`, plus `none` (the donor's neutral "default"), with
fallback `none`. `chill` is CHIM's own addition to the donor's list: relaxed
downtime such as tavern talk or a rest by the campfire, which gets an
unhurried, easygoing cue, while `none` stays for talk with no clear tone. The time limit is 1000 ms, shorter than the built-in choice
limit, and the floor and tie rule apply. Only a model answer that names a listed
genre gives a cue; every fallback reason gives none.

Ordinary dialogue uses a cue only if it is ready when the prompt is ready.
The server closes an unfinished request and sends the prompt without it.
Multichat turns that need a timing decision still wait within the limit.

**The cue.** Each genre maps to one fixed sentence written by the server,
never provider text. It goes into the NPC's dialogue prompt as one user
message before the answer format, after every plugin hook:

```text
Scene tone for this reply, a hint and not story data: The mood is urgent and physical: keep the reply brief, alert and decisive.
```

The user's own instructions for the genre, `scene.mood.instructions.<genre>`
(Settings → Conversations → Scene mood), follow the sentence on a new line
as `Instructions for this scene: …`. Blank adds nothing. `chill` ships with one:
NPCs tend to pick up and enjoy the food and drink around them.

**When it runs.** An ordinary reply never waits for it. Once the NPC's lines and
action are with the game, `SceneClassifier::genreAfterReply()` reads the
player's line, the delivered lines and the reply just given. The genre, or
`none` when no genre is sure, is kept as `scene_genre` in the
`context_metadata` of the reply's first event. The mood belongs to the place, not to
the conversation: the next reply, to any NPC, takes its cue from the newest
genre of the playthrough (`ContextEvent::latestSceneGenre()`, one indexed
query) while the player is at the same `location_id` as that reply and for
`scene.mood.expiry_minutes` game minutes after it (`storedCue()`). Another
place, an expired mood or a mood from a later game time (an older save) gives
no cue, and so does the first reply of a playthrough. A failed or cancelled call stores nothing and the earlier genre
stays in use. A Multichat follow-up is the exception: it still asks before the
reply, because the same decision says whether the NPC cuts in or overlaps.

**Freshness.** No lock is held across the call. After a reply, the playthrough
and its load must still be active and no newer line may have superseded the
turn. Before a Multichat follow-up, the dialogue line must still be pending, the playthrough still the active one with the same load
(`session_id`), and a Rechat follow-up's exchange still open, both before the
call and when the answer comes back; a newer line that supersedes this one
abandons the call. A stale turn, a failure or a late answer only leaves the
cue out: the reply is never refused for it.

**Logging.** Nothing of the classifier request or reply is written to
`core_llm_request_log` or the driver's debug log (`omit_payload_logs`); the
decision lane logs nothing of it either. Only the usual INFO line
`decision.scene.classifier chose "<genre>" ...` is written. Only the
genre is stored, on the reply's event; there is no schema, wire field or
worker for it.

## Push-to-talk listener selection

Voice targeting inherits `llm.decisions_connector_id` by default. Set
`speech.target_connector_id` to a separate decision connector or zero for local targeting.
`llm.decisions_connector_id` continues to select the action-resolution model.
`speech.target_enabled` is not a setting. A stored row of that exact key is
ignored, and a fresh preset write that names it is refused.

The server checks for an exact opening address first. If none matches,
it checks a single spoken name after a greeting or before punctuation or
the end of the line, as in "Hey Lidia, wait!" for Lydia. This fallback compares 5–32
letter Latin names (ASCII only) with the same initial, matching pronunciation
key and close spelling. A pause can also delimit a split name, including a
repeated sound at the join. A final “gs” can match “z” with the same
consonants and pronunciation key and at most one vowel change.
A similar rival or duplicate exact name stops selection without a model call.
The optional model can also flag competing matches. In either case the server
returns {"type":"speech.ambiguous","id":null}. Updated clients ask the player
to look at the intended listener and repeat. Older clients keep local fallback.
The transcript and typed dialogue stay unchanged.

Only unresolved lines use the decision model. The global Decisions switch gates the call.
A tie or a result below the confidence floor asks the player to clarify when nobody is aimed
at (unless the model leans toward undirected speech). When the client sends an optional
`aimed_id` for a crosshair or VR focus target, a spoken name still overrides it, an aimed
candidate breaks a tie among competing names, and a low-confidence or undirected answer
falls back to that aimed target instead of the nearest NPC. A confident choice of nobody,
a timeout or a failed call returns no ID and leaves local routing available. Without a
connector there is no provider call. Aimed or held object NPCs keep their local path.

The game sends a short transcript, two to eight nearby candidate names, distances and
runtime IDs, and an optional `aimed_id` to `POST /api/v1/speech/target`. The active server
load must match. The provider receives numbered options and no runtime IDs.
The response is `{"type":"speech.target","id":null}` on abstention or failure,
or contains one offered ID. The game rechecks it before submitting dialogue.
The provider deadline is capped at 1.5 seconds. Plugins can deny access
through the existing request hook but receive neither the body nor query.

On an ordinary voice turn the dialogue model and action resolver use the
original transcript and the existing scene context. They ask for clarification
or choose no action when the meaning is uncertain. Voice skips MiniMe's
action filter and embedding request. The dialogue model sees the actions
allowed by the game and server, even during small talk. Existing confirmation
and outcome checks still apply. Memory recall uses text search for voice.
Typed turns keep the configured MiniMe behavior.

## The answer format

The model gets two messages and no history: a system message with the
instruction, the rules and the option list, then a user message with the
context as JSON. Options are listed under short keys, so the model never has
to copy an ID:

```text
- o1: Lydia answers.
- o2: Faendal answers.
- none: none of the options above is right.     (only when allowNone is set)
```

With `noneDescription` set, that text replaces the generic `none` line here and
the `none` criterion of the decision lane.

It replies with one flat JSON object: one whole number from 0 to 100 per key.

```json
{"o1": 20, "o2": 70, "none": 10}
```

The service maps the keys back to option IDs and divides each weight by the
total, so the probabilities sum to 1 (here 0.2, 0.7 and 0.1). The answer is
invalid when a key is missing or unknown, a weight is not a whole number from
0 to 100, or every weight is 0.

The request is non-streamed, in JSON mode with the strict schema, capped at
4096 response bytes; the read and total time limits are the choice's time
limit. The same provider is never retried.

The weights are the model's own estimate, not measured token probabilities.
They are good enough to rank options and to compare against a floor that is
tuned from the request log, and no more than that.

## The result

| Field | Meaning |
| --- | --- |
| `options` | Every option (and `none` when allowed) as `{id, probability}`, the most likely first; ties keep the caller's order. |
| `chosen` | The chosen option ID, or `none`. |
| `source` | `model` or `fallback`. |
| `reason` | Why the fallback was used; `null` for a model choice. |
| `durationMs` | How long the choice took. |

`isFromModel()` and `probabilityOf($id)` are shortcuts.

| `reason` | When |
| --- | --- |
| `single_option` | One option and `none` not allowed: answered at once, without a model call. |
| `disabled` | `decisions.enabled` is off. |
| `no_connector` | Neither a dedicated model nor Small is available. |
| `timeout` | The call passed the time limit. |
| `cancelled` | The question's `cancelWhen` check abandoned the call; when it is already true before the call, no connection is opened. |
| `call_failed` | Any other failure of the call: connector, network or provider. |
| `invalid_answer` | The reply was not a usable set of weights. |
| `low_confidence` | The most likely option was below the confidence floor, or another option had exactly the same probability. A unique top option exactly at the floor is accepted. |

### The fallback is not a hidden failure

A fallback result looks like any other result on purpose, so the game keeps
moving with no Decisions model, on a slow provider or with the feature off.
It is still told apart everywhere:

- `source` is `fallback` and `reason` says why, in the result and in the log
  line.
- With `low_confidence` the probabilities are the model's, and `chosen` is the
  fallback, which may not be the most likely option.
- With every other reason the model gave no usable answer. Nothing is known
  about the options then, so each has the same probability; the fallback is
  chosen because the caller named it, not because it is likely.
- A failed call is still stored as failed in `core_llm_request_log`.

A caller that must not act on a guess checks `isFromModel()`.

## Settings

All global; see [`ConfigManager`](../ConfigManager/README.md#typed-choices).

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `decisions.enabled` | boolean | `true` | Off means every choice is the caller's fallback, including voice targeting. |
| `decisions.confidence_floor` | number 0 to 1 | `0.5` | Top probability below this uses the fallback. |

The default whole-call limit is 1500 ms. A caller can supply the question's
limit, including the time remaining in a larger operation. Cancellation still
abandons the call. `decisions.timeout_ms` is retired. Tune the confidence floor
from the request log.

Scene classification has two more global settings. The switch defaults on and
the connector is unset by default; see [Scene classification](#scene-classification)
and [`ConfigManager`](../ConfigManager/README.md#scene-classification).

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `scene.classifier.enabled` | boolean | `true` | With Decisions on, lets the scene connector give a cue. |
| `scene.classifier.connector_id` | LLM connector ID | unset | Decision override while both gates are on. Empty uses the Decisions connector. |

## Logging

Each choice writes one INFO line:

```text
decision.speaker chose "faendal" (probability 0.70), source model, reason none, 412 ms
```

Dedicated calls may be recorded in `core_llm_request_log` unless the caller
requests privacy. Automatic Small calls omit request and response payloads
and use a null request recorder.

## Cost and limits

Each choice can use up to 12 options, or 32 when the caller opts in.
A failed dedicated call may cost one additional Small request. The original
timeout and cancellation checks still apply.

Turning off `decisions.enabled` stops decision calls for dialogue actions,
voice targeting, scene classification, lore and quests. Each feature keeps
its own settings. Turning Decisions on does not activate disabled quests.

## Tests

`tests/DecisionManager/` (suite `decisions`): `vendor/bin/phpunit --testsuite decisions`.
`SceneClassifierTest` covers the scene gates, a decision override, inheritance of
the Decisions connector, a saved chat ID left unused, the bounded dialogue and
the cue.
