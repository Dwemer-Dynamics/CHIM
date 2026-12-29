# Edit API (`/api/v1/edit`)

One generic API to read and edit the server's data. It is meant for the
configuration UI and for an MCP server, so every entity describes itself:
a client first reads `GET /api/v1/edit`, then builds forms or tool calls from
the descriptions instead of hard-coding columns.

Records are JSON objects keyed by **database column name** (`canonical_name`,
`llm_primary_id`, ...). Dates are ISO 8601 text. There is no authentication,
like the rest of this local API.

### Connector configuration checks

- `GET /edit/{llm|tts|stt|itt}-connector/_setup` returns `badges`, containing
  existing shared key IDs, labels, `configured` presence flags and `source`
  (`local` or `global`) only. A linked badge is configured when its global key
  is listed as active; its retained local value never counts.
  It also returns `drivers`, the identifiers accepted by that connector's
  runtime wrapper. Listing these identifiers does not construct a driver or
  contact a provider. The readiness response includes the same choices.
- `GET /edit/{llm|tts|stt|itt}-connector/{id}/readiness` also returns `connector`:
  selected identity, model, badge identity/presence and a `readiness` object.
- Configuration listing and NPC/profile settings include effective `connectors`.
  Configuration listing also includes `choices` for the global STT and player
  TTS selectors. Individual configuration updates return the refreshed summary.

Readiness is `configured`, `incomplete` or `disabled`; `provider_tested` is always
false. The same runtime constructors validate supported drivers and options,
with a full HTTP(S) URL check before construction. Vision shares its existing
configuration validator. No request is opened and no audio/cache file or
configuration record is written. Configuration errors may use the existing
server logger; neither responses nor LLM key-resolution logs include key values
or fragments. These responses are `no-store` and do not prove provider access,
credits, model availability, voice validity or gameplay. An invalid selection is
reported, never silently replaced. Existing editing access and write rules apply.

The code lives in:

- `api/v1/editing/index.php`: routes and HTTP handling.
- `core/dbmanager/Editor/EntityCatalog.php`: which entities are exposed, under
  which names, whether they are writable, write-only and server-set columns,
  and references.
- `core/dbmanager/Editor/EntityEditor.php`: the generic editor, built on the
  Doctrine mapping, so new columns appear without code changes.
- `managers/ConfigManager/ConfigManager.php`: the `config` entity.

To expose a new entity, add one entry to `EntityCatalog::ENTITIES`.

## Routes

| Method | Path | Does |
| --- | --- | --- |
| GET | `/edit` | Describes every entity. |
| GET | `/edit/{entity}/_schema` | Describes one entity. |
| GET | `/edit/{entity}` | Lists records. |
| GET | `/edit/server/recorded-status` | Reads only this installation's saved release/check summary; does not run a status check. |
| POST | `/edit/{entity}` | Creates a record. Body: object of column => value. |
| GET | `/edit/{entity}/{key...}` | Reads one record. |
| PATCH | `/edit/{entity}/{key...}` | Changes the given columns. Body: object of column => value. |
| DELETE | `/edit/{entity}/{key...}` | Deletes the record. |
| DELETE | `/edit/npc-profile-rule/{id}/reviewed` | Deletes only the rule matching all ten reviewed fields in `expected`. |
| POST | `/edit/npc-profile-rule/preview` | Who a draft rule catches among the NPCs met, and what each enabled rule decides. Body `{}` or `{"draft": {...}}`. |
| GET | `/edit/npc-profile-rule/choices` | Races, classes, plugins and factions (with counts) for the rule pickers, and the Basic shortcut factions found. |
| POST | `/edit/npc-profile-rule/order` | Puts every rule in the given order, priorities 10 apart, in one transaction. Body `{"rules": [{"id", "priority"}]}`. |
| POST | `/edit/npc-profile-rule/apply-preview` | Lists exactly which NPCs met earlier the rules would change now. Body `{"include_assigned": bool}`. |
| POST | `/edit/npc-profile-rule/apply` | Changes those NPCs, or with `"undo": true` puts the old profiles back. Body `{"rows": [...]}`. |
| POST | `/edit/profile-starters/preview` | What Starter profiles would create, each rule's count among the NPCs met, the follower profile and the `revision`. Body `{}`. |
| POST | `/edit/profile-starters/create` | Creates the missing starters and rules and an empty follower profile at that revision. Body `{"expected_revision"}`. |
| POST | `/edit/profile-starters/remove` | Deletes the starter rules and the starter profiles nothing uses at that revision. Body `{"expected_revision"}`. |
| GET | `/edit/playthrough` | Lists playthroughs ("saves" in the UI). Each item adds `label` and `label_detail` from `SaveLabel`; `last_played_at` stays raw for the browser's relative time. |
| POST | `/edit/save-name` | Sets the player's name for a save. Body: `playthrough_id` and `save_name` (trimmed, at most 80 characters, no control characters; `""` clears it). Active and inactive saves; writes only `save_name`. Local, same-origin (`save-name`). |
| GET | `/edit/playthrough/{playthrough_id}/background` | Reads a playthrough's player background. |
| PUT | `/edit/playthrough/{playthrough_id}/background` | Replaces it. Body: `background` and `expected_revision`. |
| GET, POST, PUT | `/edit/npc-schedules/{playthrough_id}/{character_id}[/{schedule_id}\|/occurrences]` | NPC schedules, local and same-origin only; see `managers/ScheduleManager/README.md`. |
| GET | `/edit/npc/{character_id}/profile-revisions` | Lists retained previous NPC profile edits and the current revision witness. |
| POST | `/edit/npc/{character_id}/profile-revisions` | Restores one previous profile. Body: `revision_id`, `expected_revision` and `expected_profile_hash`. |
| POST | `/edit/npc/{character_id}/profile-revisions/evolution-report` | Plain-text biography and personality evolution report. Body `{}`. Local and same-origin. Nothing is stored. |
| GET, PUT, POST | `/edit/action-metadata[/{owner}/{action_id}[/reset]\|/batch]` | Sparse action metadata, local and same-origin only; see `managers/ActionsManager/README.md`. |
| POST | `/edit/npc-history/{playthrough_id}/{character_id}/events` | Adds a note for that NPC and up to 11 other NPCs, by character id. Body: `text` and `recipient_ids`. Local and same-origin (`npc-history-event`). |
| DELETE | `/edit/npc-history/{playthrough_id}/{character_id}/events/{event_id}` | Takes that NPC off an editor note, and deletes the note when they were the last person on it. Recorded game events stay. |
| POST | `/edit/event-edits/{playthrough_id}/preview` | What deleting `event_ids` (or the `latest` 5/10/20/50/100) would remove and what depends on it. Writes nothing. Local, same-origin (`event-edit`). |
| POST | `/edit/event-edits/{playthrough_id}/delete` | Deletes `event_ids` using the same rules as the Events page (`ContextEventRemoval`); `include_diaries` deletes the diary entries written from them too. Answers `deleted`, `kept` with reasons, `absent` and the undoable `branch`. |
| GET | `/edit/event-edits/{playthrough_id}/recent` | The playthrough's deletes from the web and the game, newest first, with whether each can still be undone. |
| POST | `/edit/event-edits/{playthrough_id}/undo/{branch_id}` | Puts a delete back (`{}`); 409 `restored`, `rewound` or `conflict`. |
| GET | `/edit/event-edits/{playthrough_id}/audit` | Pages `core_edit_audit` (`limit`, `offset`, `entity`). |
| GET | `/edit/save-delete` | The inactive saves, newest first, with their event, memory, diary and save point counts. Local and same-origin (`X-Chim-Request: save-delete`). |
| POST | `/edit/save-delete` | Deletes one inactive save: `{playthrough_id, confirm}`, where `confirm` is its label or short ID. Makes a verified manual backup first (Database Manager), then deletes every `playthrough_id` row and the `core_playthrough` row in one transaction (`PlaythroughDeleteDAO`), and files a `core_edit_audit` row (entity `save`) under the active save. 409 `active`, 422 `confirm_mismatch`, 503 `not_ready`. |
| PATCH | `/edit/memory-edits/{playthrough_id}/memories/{memory_id}` | Edits text, tags, emotion, importance or type at `expected_revision` (`MemoryEditor`); new text is embedded again. Local, same-origin (`memory-edit`). |
| POST | `/edit/memory-edits/{playthrough_id}/forget`, `/restore` | Forgets or restores `memory_ids`. A forgotten memory is never recalled but keeps its row so no worker writes it again. |
| POST | `/edit/memory-edits/{playthrough_id}/clear-npc[/preview]` | The NPC (`character_id`) forgets everything; the change needs `confirm_name`. |
| POST | `/edit/memory-edits/{playthrough_id}/forget-all[/preview]` | Forgets every remembered memory; needs `{"confirm": "forget all"}`. |
| POST | `/edit/memory-edits/{playthrough_id}/undo/{audit_id}` | Puts back one memory change (`{}`); 409 `conflict` or `undone`. |
| GET | `/edit/memory-edits/{playthrough_id}/history` | Pages the memory changes (`limit`, `offset`). |
| GET, POST | `/edit/memory-edits/{playthrough_id}/sync` | GET: each memory worker's pending count and the supervisor state. POST `{}`: wakes the memory workers now (`MemorySync`). Active playthrough only (409 `not_active`). |
| POST | `/edit/memory-edits/{playthrough_id}/digests/{character_id}/rebuild` | Removes every digest of that NPC at `expected_gamets` (the latest key) and wakes the Recollections (internally middle-term) worker. |
| GET, PUT, POST | `/edit/interact-compositions[/{composition_id}[/reset]\|/batch]` | Stock chim Interact recipes, local and same-origin only (`X-Chim-Request: interact-compositions`). `{composition_id}` is one segment, such as `chim:mend`. |

NPC history reads advertise `capabilities: {inject: true, remove: true}`.
The editor adds `recipient_count` only to notes created through the editor.
Deleting such a note removes it from the selected NPC's history. It remains
listed for other recipients and is deleted when none remain. Recorded game
events keep their existing read shape and cannot be removed through this route.

A composite key uses one path segment per key column, in the order of the
description's `key`, for example `/edit/npc-actor/000A2C94/skyrim.esm`.

`server/recorded-status` accepts GET only, no query options or additional path
segments, and returns no-store. Its scope is `installation_record`. An empty
table returns `available:false, server:null` without creating a row. Otherwise
it follows the native status writer's lowest-ID installation row and returns
only id, version, release_name, release_date, status and status_checked_at.
Status is `ok`, `pending` or null; recognized timezone-bearing check times are
fixed-microsecond UTC, otherwise null. Invalid/missing release dates are null.
The version/name fields retain their native 255-character bounds; unreadable
legacy values refuse the read. Diagnostic reports, schema-version details and
timezone-free client connection times are excluded. These are saved values,
not current liveness, installed-build or client/plugin-version verification.

The Assignment rules dialog uses the reviewed-delete route with an object
containing only `expected`: label, enabled, priority, profile_id, race, gender,
actor_class, plugin, local_formid and faction. All ten fields are required, with their
saved JSON types and nulls, and no normalization. One conditional SQL deletion
compares them with the ID. Success returns `{"deleted":true}`; a changed or
missing rule returns 409. Invalid fields/types/ID/path/query options return 400;
other methods return 405. Responses are not cached. This is a current-value
guard, not a revision history or guarded-save API. The generic delete route is
unchanged; recreation still receives a new ID.

### Assignment rule tools

The four POST routes need same-origin JSON with `X-Chim-Request:
npc-profile-rules` (otherwise 403 `invalid_origin`). None takes query options
(400); other methods answer 405. Answers are not cached. Body limits: 16 KiB
for preview and order, 1 KiB for apply-preview, 128 KiB for apply.

- `POST /edit/npc-profile-rule/preview` matches every NPC met with the
  conditions registration uses (`NpcProfileRuleDAO::matches()`), on the inputs
  registration would have used (see `managers/NpcRegistration/profile-rules.md`).
  It answers `known` (NPCs considered), `decides` (enabled rule ID: NPCs it
  would give a profile now) and, for a draft, `draft.matches`, `draft.decides`,
  up to eight `sample` names and `taken_by` (rules above that take some of them,
  with counts). A draft has the rule fields and an optional saved `id` it
  replaces. It is checked like a save, but label and profile may be blank.
  Read-only. Refused (409) above 50,000 NPCs.
- `GET /edit/npc-profile-rule/choices` lists at most 300 each of the races,
  classes and plugins of the NPCs met (`{value, count}`), the factions seen
  (`{key, name, members}`), and `shortcuts` (`followers`, `guards`,
  `shopkeepers`: a faction key, or null when this install has not seen it).
- `POST /edit/npc-profile-rule/order` takes `rules`: every rule, top first, each
  with the priority the client last saw. A rule added, removed or reprioritized
  since then refuses the whole reorder (409). Otherwise the priorities become
  `n*10` down to `10` in one transaction, under the lock rule creation takes.
- `POST /edit/npc-profile-rule/apply-preview` answers `items` (at most 500): the
  NPCs whose rule-chosen profile differs from their stored one, with
  `character_id`, `name`, `profile_id` (now), `new_profile_id`, `rule_id` and
  `rule_label`. Only NPCs without a profile unless `include_assigned`. `total`
  counts all of them, `assigned` those that have a profile, and
  `locked`/`locked_total` the locked ones, which are never changed.
- `POST /edit/npc-profile-rule/apply` takes `rows` (1 to 500) of `{character_id,
  expected_profile_id, profile_id}`. In one transaction each NPC is locked and
  changed through the NPC save path, or skipped with a reason: `missing`,
  `locked`, `changed` (its profile is not the expected one) or, without undo,
  `rules_changed` (the rules now choose another profile). With `"undo": true`
  the rows put old profiles back (null allowed) with the same guards except the
  rule check. It answers `changed` (with `old_profile_id`) and `skipped`. A lock
  wait or deadlock rolls back the batch (409). More than 500 rows: 400, nothing
  changed.

### Starter profiles

`ProfileStarters` (`core/dbmanager/Editor/ProfileStarters.php`) holds the shipped
starters as data. The three POST routes need same-origin JSON with
`X-Chim-Request: profile-starters` (otherwise 403 `invalid_origin`). Other
methods answer 405, another path or any query option 404. Bodies are at most
1 KiB, answers are not cached, and an unexpected failure answers 500 with a
generic message while the log gets only `profile_starters_failed` and the
exception class. Nothing calls a provider or the game.

- `POST /edit/profile-starters/preview` with `{}` answers `revision`,
  `profiles` (each `key`, shipped `name`, `id` or null, the `label` it has or
  will get, `version`, `stored_version`, `status`, `summary` and `changes` in
  plain words), `rules` (each `label`, `who`, `priority`, `faction`, `profile`
  key, `status` `missing` or `present` and `matches`: NPCs met the rule catches,
  from the Assignment rules preview), `known`, `counts_note` (set when the
  preview refuses to count above 50,000 NPCs) and `follower` (`starter`,
  `profile_id`, `label`, `status` `empty`, `starter` or `other`). Read-only.
- Profile status: `missing` (will be created), `ready` (stored settings equal
  the shipped ones), `update` (an older version whose settings equal what that
  version shipped: Create moves it to the current settings) or `edited` (never
  changed by Create).
- `POST /edit/profile-starters/create` with `{"expected_revision"}` takes the
  starter, rule and follower-setting locks, reads the state again and refuses
  with 409 when the revision differs (a starter, a rule, a colliding profile
  name or the stored follower profile changed). Otherwise, in one transaction,
  it creates each `missing` starter with `metadata.settings` (validated like a
  profile save) and `metadata.starter = {key, version}`, updates each `update`
  starter, adds each `missing` rule under the rule limit, and sets
  `profiles.follower_profile_id` to the Followers starter only when it is
  empty. It answers `created`, `updated`, `rules_created`,
  `follower_profile_id` (null when it was not set) and the new `preview`. A
  second run with nothing missing changes nothing.
- `POST /edit/profile-starters/remove` with `{"expected_revision"}` deletes the
  starter rules, then each starter profile that no NPC, other rule or narrator
  uses, and clears the follower
  profile when it pointed at a deleted starter. It answers `rules_removed`,
  `removed`, `kept` (with reason `npcs`, `rules` or `narrator` and the NPC count),
  `follower_cleared` and the new `preview`.

### Listing options

- `limit` (default 50, at most 500) and `offset`.
- `order=column` or `order=-column` for descending order. Default: the key.
- `q=text`: case-insensitive search in every text column.
- `filter[column]=value`: exact match; may be repeated for several columns.
- Context-event lists accept repeated `hide_type[]` names to exclude exact types
  before counting and paging. This also applies alongside an exact type filter.
- Context-event lists only: `event_order=log` sorts descending by `gamets`,
  `gametm`, `recorded_at`, then `id`. The Events page uses this to put newer
  native events first when their game timestamps match. It combines with
  search/exact filters before paging and cannot be combined with `order`.
  Other values or use on other entities are 400. Omitting it preserves the
  generic API's existing order; gameplay history selection is unchanged.
- NPC lists only: `letter=A` through `letter=Z` matches the first character of
  `canonical_name`, ignoring case. Omit it or use blank for All; other values
  and use on other entities are 400. It combines with search/exact filters before
  count and paging, without changing list order. All includes non-Latin names,
  digits, punctuation and leading whitespace; letters match at character one.
- NPC lists only: `search=name` limits `q` to `canonical_name` instead of every
  text column. Other values or use on other entities are 400.
- NPC lists only: `npc_own[]=middle_term` and `npc_own[]=auto_greeting` keep
  NPCs whose own `metadata.settings` turns `memory.middle_term.enabled` or
  `dialogue.auto_greeting.enabled` on, read as overrides are read (any spelling
  of the key, boolean words). Inherited values never count. Several values must
  all hold. Other values, a non-list or use on other entities are 400.
- NPC lists only: `npc_unbound=1` keeps NPCs with no `npc-actor` row: those
  created or imported in the editor rather than registered by the game. Other
  values or use on other entities are 400.
- NPC lists only: `npc_order=cards` uses the donor card priorities: exact literal
  name `The Narrator` first, favorite value descending, recorded profile-update
  game time descending (null as zero), lowercased name ascending, then stable
  character ID ascending. It cannot be combined with `order`; other mode values
  or use on other entities are 400. The default generic API order is unchanged
  when omitted. This is a display preference, not narrator identity/access, and
  sorting happens before paging without exposing internal rank fields.

Answer: `{"entity": "npc", "items": [...], "total": 120, "limit": 50, "offset": 0}`.

### Answers and errors

- Read, create (201) and update answer `{"item": {...}}` with the record as stored.
- Delete answers `{"deleted": true}`.
- Errors answer `{"error": "message"}` with `400` (bad value, unknown column,
  missing required column), `404` (unknown entity or record), `405`
  (read-only entity or wrong method) or `409` (duplicate key, missing
  referenced record).

## Entities

| Name | Writable | Key |
| --- | --- | --- |
| `npc` | yes | `character_id` |
| `memory` | yes | `id` |
| `book` | yes | `id` |
| `oghma-article` | no | `topic` |
| `oghma-custom` | yes, through its own rules | `topic` |
| `npc-actor` | yes | `refid`, `plugin` |
| `npc-history` | no | `character_id`, `saved_gamets` |
| `profile` | yes | `id` |
| `llm-connector` | yes | `id` |
| `tts-connector` | yes | `id` |
| `itt-connector` | yes | `id` |
| `stt-connector` | yes | `id` |
| `api-badge` | yes (`api_key` is never returned; global key links only through `/edit/api-keys`) | `id` |
| `game-file` | yes | `canonical_name` |
| `playthrough` | no; its player background has its own route | `playthrough_id` |
| `save-point` | no | `playthrough_id`, `gamets` |
| `context-event` | no | `id` |
| `location` | no; refreshed by the location export | `location_id` |
| `location-marker` | no | `id` |
| `worldspace` | no | `worldspace_id` |
| `location-state` | no | `playthrough_id`, `location_id` |
| `dialogue-request` | no | `id` |
| `message-queue` | no | `id` |
| `llm-request-log` | no | `id` |
| `reply-rating` | no | `log_id` |
| `server` | no | `id` |
| `config` | values only | `key` |

## Descriptions

Each entity description holds:

- `name`, `label`, `description`, `operations` (`list`, `read`, `create`, `update`, `delete`).
- `key`: the key columns.
- `fields`: one entry per column with `type` (`integer`, `number`, `decimal`,
  `boolean`, `string`, `uuid`, `date`, `date-time`, `json`), `nullable`,
  `required_on_create`, `writable_on_create`, `writable_on_update`,
  `generated` (set by the server),
  `write_only`, `default`, `max_length`, `enum` and `references` (the entity a
  column points at, such as `profile_id` → `profile`).
- `json_schema`: a JSON Schema (draft 2020-12) of a record, with `readOnly`,
  `writeOnly` and `x-references` annotations. Decimals are strings.
- `background`, only on `playthrough`: `{"path": "background", "max_length":
  10000, "speech_style_max_length": 1400, "audience_field": "bio_known_by_all",
  "columns": [...]}`, the sub-path of the player background, the longest
  length in characters (Unicode code points) of the background and of the
  player speech style, the name of the background's audience value, and the
  record columns that hold them. `operations` stays `list` and `read`.
- `sentiments`, only on `playthrough`: the sub-path (`sentiments`) and the
  read-only `player_sentiments`, `sentiments_report` and `sentiments_recalculation`
  routes of Sentiments (see "NPC sentiments toward the player" below).
- `voice_filter`, only on `npc`: `{"field": "voicefilter",
  "alias": "voice_filter_preset", "default": "none", "options": [...]}`,
  where each option is the `id`, `label` and `description` of a voice filter
  (never its ffmpeg filter graph). See "NPC voice filter" below.

The `config` description also holds `settings`: each key with its group,
type, default, scopes, description and the JSON Schema of the values it
accepts. Keys are dotted (`context.max_events`); the old UPPER_SNAKE names
still work in the URL. A `config` item is the global value; a setting whose
`scopes` include `profile` or `npc` can also be overridden in the
`settings` object of a profile's or an NPC's `metadata`, edited through those
entities.

## Recorded dialogue responses

`GET /edit/playthrough/{playthrough_id}/responses` lists recorded provider
attempts whose `correlation_id` matches a dialogue request with that exact
saved `request_payload.playthrough_id`. The UUID must be canonical lowercase.
Only `limit` (1–200, default 50) and nonnegative `offset` are accepted.
Rows are ordered by recorded UTC time descending, then numeric log ID descending.
The response has `playthrough_id`, `items`, `total`, `limit` and `offset`.
Items hold string `log_id`, UTC `created_at`, `generation_status`, `purpose`,
`model`, nullable `duration_ms`, `request_id`, `dialogue_status` and a response
preview of at most 400 characters. A parsed message is preferred when recorded;
otherwise the raw response is previewed. An attempt is not a spoken line.

`GET /edit/playthrough/{playthrough_id}/responses/{log_id}` checks that same
scope before reading the full log. It returns `playthrough_id`, the original
log as `item` (ID serialized as a string), and its list projection as `dialogue`.
Details accept no query options. Wrong-scope or missing logs/playthroughs are
404; invalid IDs/page options are 400; mutations are 405. Responses use no-store.

Uncorrelated calls and requests without a saved playthrough ID are excluded.
Several attempts/replays may belong to one request. Private calls that did not
record a log do not acquire one through this endpoint. Prompt/result access is
the existing local edit API boundary, with no new authentication or general
payload-redaction guarantee. No message is delivered, consumed or replayed.
Each list item also carries `connector_id`, `replay_of_id` (string, or null
for an original reply) and `rating` (1–5, or null when not rated). A replay's
`dialogue_status` is `not_sent`: it shares its original's dialogue request but
never reached the game.

Roleplay AI Responses also offers global request-log views, outside the selected
playthrough scope. `GET /edit/llm-request-log/roleplay/purposes` returns the
recorded purpose labels and whether unlabelled rows exist.
`GET /edit/llm-request-log/roleplay?limit&offset&purpose&unlabelled=1` returns
a bounded metadata-only page from the full request log. Omitting both filters
shows all request types; `purpose` is an exact label and `unlabelled=1` selects
null or blank purpose values. These global rows may belong to another
playthrough or background work. Their full payload is read on demand through
`GET /edit/llm-request-log/roleplay/{log_id}`; list pages never include prompts
or provider payloads. These endpoints use the existing local edit API access
boundary and do not infer a playthrough association.
`POST /edit/llm-request-log/roleplay/{log_id}/explanation` accepts the same
`{"connector_id": N, "question": "..."}` body as the reply explanation route
and uses its same-origin marker. It sends one provider request only after
explicit submission, and returns an explanation without a playthrough ID.

## Reply ratings and comparison

These routes live below `/edit/playthrough/{playthrough_id}/responses` and are
served by `reply-review.php` (see `managers/ReplyReview/README.md`). Each
checks, like the detail route, that the log row is a reply of that
playthrough: a row outside it is 404. Answers are never cached. `PUT`,
`DELETE` and `POST` must come from a page of this server (`SameOriginRequest`,
`X-Chim-Request: reply-review`), else 403 `{"error":"invalid_origin"}`.
Only `rating-summary` accepts a query option; others refuse any with 400.

| Route | Body | Answer |
| --- | --- | --- |
| `GET …/{log_id}/rating` | | `rating` (or null) and `rules` (score range, tags, text limits) |
| `PUT …/{log_id}/rating` | `rating` 1–5, optional `tags`, `note`, `expected_reply` | the saved rating |
| `DELETE …/{log_id}/rating` | | `rating: null`; also when there was none |
| `GET …/{log_id}/replays` | | `original` and its `replays`, oldest first, with reply text and rating; from a replay, its original |
| `POST …/{log_id}/replays` | exactly `{"connector_id": N}` | 201 with the new `replay`; one provider call |
| `POST …/{log_id}/explanation` | exactly `{"connector_id": N, "question": "..."}` (nonblank, at most 2000 characters) | the `explanation` for this exact log row; one provider call |
| `GET …/rating-summary?days=1\|7\|30\|90` | | `total`, `average` and `groups` per connector, model and purpose |
| `GET …/rating-insight` | | the latest stored summary text, or `insight: null` |
| `POST …/rating-insight` | `{}` | 201 with a newly written text; one provider call |

Tags are `in_character`, `out_of_character`, `wrong_facts`, `forgot_context`,
`too_long`, `too_short`, `repetitive`, `wrong_tone`, `bad_action`,
`great_line`. Unknown fields, wrong types and out-of-range values are 400.
409 answers a replay of a reply with no recorded prompt, the thirteenth replay
of one reply, a summary text with fewer than 5 ratings or no Characters &
World or default background connector, a failed summary call, and a replay
or summary while another one of the same playthrough is still running; explanations
also require a recorded prompt and response and share the same lock. A replay of
a replay or an unusable connector is 400. A provider failure during a replay
is stored and returned as a replay with status `failed`.

A replay is only a log row with `replay_of_id`: it is never queued for the
game, voiced, or written to events, memories or NPC state. Replays and the
summary and explanation calls keep their prompts and replies out of the file logs.
An explanation's question, recorded prompt and response are sent to the selected
connector and stored in the local LLM log. The summary text is
the reply of a log row with purpose `reply.rating.insight`; it is not added to
any prompt. Other failures are 500 and log only `reply_review_failed` with the
exception class, because notes are private text.

## Rules

- Columns left out of a create keep their default; columns that cannot be
  empty and have no default are required.
- `created_at` and `updated_at` are set by the server.
- Key columns and server-set columns can be sent back unchanged in a PATCH (so
  a client may send a whole record it has read) but cannot be changed.
- This is a data editor: it writes columns as given and does not run domain
  rules such as NPC history snapshots. Deleting an NPC or a plugin also
  deletes the rows that depend on it in the database.
- Retired columns are kept in the table only for old data and save history:
  they are not described and never returned, searched, filtered, ordered on
  or written (naming one is `400 Unknown column`). NPC skills come from game readings.
- `npc.goals` is a list of at most 20 `{"id", "text", "status"}` objects:
  `id` is unique, lower-case letters, digits, `_` or `-` (at most 64);
  `text` is not blank, at most 500 characters; `status` is `active`,
  `completed` or `abandoned`. `null` clears the goals. Free text stored before
  goals were structured reads back as a JSON string and can be sent back
  unchanged, but no other string is accepted (`400`). Its JSON Schema is in
  the description.
- `npc.custom` is the author's Custom text for one NPC, a virtual field stored
  in `core_npc_custom` by exact `character_id`, never in `core_npc`. So saves
  and loads never copy or rewind it, and the biography import never writes it.
  It is read with the record, and a create or change that names it writes it
  in the same transaction as the record, or nothing at all. Leaving it out
  keeps it, and `null` or blank text clears it. Otherwise it must be UTF-8
  text without NUL, at most 4000 characters (`400` otherwise). It cannot be
  searched, filtered or ordered on. There is no revision check: a request
  that names `custom` replaces it with that value, even one read earlier. The
  bundled UI leaves `custom` out of a change when the field was not edited,
  so an unchanged form keeps the stored text.
- An `npc-actor` create, change or delete takes the same per-actor lock as
  `npc.add`, in one transaction, and a new owner (`character_id`) must be an
  existing NPC (`409` otherwise, nothing written). There is no revision
  check on the link; the assignment revision of the retired guarded
  registration is gone (2026-11-06).
- Two people editing the same record at the same time can overwrite each
  other: there is no revision check. The player background is the
  exception (see below).


### In-game character creation

The CHIM master menu sends JSON to `POST /api/v1/edit/npc/creator` through
the native client. The service checks local access and the loaded session.
Generating, creating, saving and spawning require a one-use request confirmed
by the game. The generate operation returns a validated, unsaved draft.
Only the requested unlocked fields go into the text patch. The appearance and
inventory use the same validated recipe as manual creation. The game supplies
its [installed CSV packs](../../../../client/docs/character-assets/README.md)
for this request only. Vanilla item IDs keep their six hex digits. Custom
items use a lowercased plugin filename, a colon and six uppercase local hex
digits. Only the native game can authorize the actual records for placement.
Dedicated face packs use the same plugin-local notation for their normal actor base.
CSV appearance donors use `donor/plugin.esp:000ABC` as the stable recipe key.
Their three placement bases belong to CHIM.esp in aligned triples from 000A00
through 000B7F. The client checks the requested donor against the scanned slot
before placement. Registration checks the CHIM base even without the CSV.
The scan supplies the supported protection variants. Placement pins the
selected local ID and registration verifies the plugin against the saved face.
Vanilla faces retain their original numeric placement mapping.
The recipe stores the individual pieces, so it survives changes to outfit labels.
The creator stores one versioned starting
recipe per character in core_character_creation. After placement Skyrim
owns the actor's current inventory. A retry only attempts registration.

On refresh, the server joins supplied and custom Items records to the
active game files. It checks up to 8,192 mod keys, authored first, through
`character.items` in batches of 512. Outfit packs supply their own pieces. An Items entry needs no description.
The full catalog reports excess pack folders in `skippedPacks` and rejected
items in `itemSkips` (null or a count and up to 32 ID-to-reason examples).
Inactive authored plugins and invalid light IDs are reported before game lookup. The game
keeps the resolved FormIDs and checks eligibility again at placement.
The release schema includes a disposable, single-row PostgreSQL
cache for the resolved metadata, keyed by session and scan. Refresh after
changing Items, changing the load order or losing the cache.
Descriptions and character inventories remain in their existing stores.

Catalog pages and selected pieces include a descriptions map keyed by item
ID. Nonblank authored text overrides the supplied description. Picker searches match description phrases. Drafts use up to 24 prompt and occupation
keywords to rank eligible items by distinct matches in the first 2,048 characters.
Only shortlisted excerpts reach the model, up to 96 characters per item and 480 in total. Descriptions are never stored in the recipe. An unavailable piece
remains visible by ID until restored, replaced or removed. A draft with
unresolved items cannot be saved or placed.
A full draft uses a single model request. CHIM narrows the catalog locally
to at most six faces, eight outfits, eighteen carried item options and five
named locations plus the player. Trade, wealth and matching CSV tags guide
optional inventory. Blank full drafts get a suggested trade when occupation
is unlocked. The manual pickers retain the full catalog.

Before drafting, CHIM filters known gear exclusions, including lists such as
"no hat or armour" and "no helmet or shield". It prioritizes explicit item
names over tag matches. Unambiguous requested counts take priority over
optional model suggestions within the eight-item draft limit. Inventory locks
preserve the existing items. Manual editing retains its own quantity limits.
Magelight and PrismaUI compose complete vanilla outfit previews from local
PNG layers using the face preset and outfit ID. The face portrait stays
uncovered. Headgear can hide hair or the whole face in the outfit preview.
CSV outfits may include a fourth field with a local PNG name or a .layers
selector. The optional fifth field is a single-line visual description up to
240 UTF-8 bytes. Use an empty fourth field for a description without an image.
Vanilla outfits use the same fields, keyed by outfit ID in creator-outfits.json.
Draft selection uses eligible outfits' names, tags and descriptions. Images
stay on the client. Saved recipes retain the selected piece IDs.
Custom equipment combinations remain editable without a preview.

**Internal character drafts for quest authors**

Use the same catalog for drafting and validation. Only pass assets from the
native scan for the intended installation. Omit the argument to
`CharacterCatalog::load()` for vanilla content. The following example prepares an
unsaved courier with a required roll of paper.

```php
use Chim\Core\DbManager\Editor\NpcCatalogImport;
use Chim\Core\Entities\System\ItemDescription;
use Chim\Core\DbManager\Dao\ItemDescriptionDAO;
use Chim\Managers\CharacterManager\CharacterCatalog;
use Chim\Managers\CharacterManager\CharacterDraft;

$catalog = CharacterCatalog::forDraft($db, CharacterCatalog::load($resolvedAssets));
$generator = new CharacterDraft(
    descriptions: ItemDescription::forCreator(...),
    descriptionMatches: static fn (array $ids, array $terms): array => ItemDescriptionDAO::creatorMatches($db, $ids, $terms, true)
);
$body = $generator->forRole(
    prompt: 'A female Bosmer courier in brown leather with a russet shoulder mantle.',
    catalog: $catalog,
    place: 'Whiterun',
    ticket: $requestId,
    name: 'Sira',
    occupation: 'Courier',
    requiredItems: [['id' => '033761', 'count' => 1]]
);
$plan = NpcCatalogImport::plan($body, $catalog);
```

The caller authorizes the model request and runs it outside write transactions.
Supply only public character details. Fixed names and occupations cannot be
replaced by the model. Required items must be ordinary resolved catalog
records, not quest asset slugs. They occupy up to eight carried slots and
are withheld from the model's choices. The recipe has no placement target.

For a linked cast, draft one role at a time. Pass the other roles in
`cast` as a list of NPC documents. For example, after drafting Sira above,
a second call can include these named arguments in addition to its own
prompt, catalog, place, ticket, name and occupation.

```php
cast: [
    $body['document'],
    ['npc_name' => 'Dralvi Saren', 'occupation' => 'Jeweller'],
],
fixedProfile: [
    'npc_static_bio' => 'A retired guard who runs an inn in Riften.',
    'goal' => 'Help Sira trace the delivery without starting a rumour.',
]
```

Include only identities this role may know. Each other role supplies a
unique name and occupation. Only those two fields reach the model. Supply
the full draft document for assigned roles so the server can prefer the
least-used face of the same race and sex. Drafts share no global state.
Exclude the role being drafted or replaced from the list.

The roster can identify a goal target. It does not establish a relationship.
Generated biography, personality and speech style cannot introduce a cast
member by full or given name unless the prompt or fixed biography names
them. This check cannot infer every implied tie. Lock established history
in the biography.

Locked public text (`npc_static_bio`, `goal`, `personality`, `speechstyle`)
is supplied to the model as context. A reply that tries to set a locked
field is rejected. Unlocked prose can still invent details. Keep clues,
solutions and stage-dependent facts out of prompts and permanent profiles.
Give them to the quest system separately.

Drafting and import planning neither write a profile nor place an actor.
The quest caller must recheck the active playthrough and pinned quest
revision before persisting a result. Keep the accepted draft or character
ID against the quest role for retries. Quest-only knowledge, unique props,
activation, actor binding and cleanup remain the quest engine's responsibility.
No quest action or public route is added by this interface.

The narrator action `narrator_spawn_npc` is the one other caller. It drafts with `forRole()` from the
player's line, imports with the same `importCatalogNpc()` and places through the same `spawn()`. The
game accepts that `character.spawn` without the open menu only with the one-use ticket the player's
Allow of that narrator action granted. See the ActionsManager README, "Narrator actions".

The web editor cannot create characters through the NPC collection or the old
import and preview routes. Existing NPC edits are still available.

The import writes only portable authored fields plus Favorite and Lock This
NPC. Missing or null values keep the underlying record defaults. Legacy skills are ignored.
Structured goals get new IDs. Older goal text must
be a bullet list or a single line to convert. The imported NPC has no actor
link. Profile assignment, settings, dynamic biography, private text,
sentiments, metadata, memories and game state stay outside this operation.

### NPC bulk tools

`POST /api/v1/edit/npc/bulk/preview` and `POST /api/v1/edit/npc/bulk` are the
CHIM NPCs list's Bulk tools: the donor's Bulk switch profile, Bulk unlock and
Bulk delete unlocked. Both need same-origin JSON with `X-Chim-Request: npc-bulk`
(else `403 invalid_origin`) and take no query parameters. The body names one
`operation`:

- `switch_profile` with `from_profile_id`, `to_profile_id` (an ordinary profile
  ID, or null for no profile; they must differ) and `include_locked` (bool). NPCs
  on the source profile move to the target; locked ones only when
  `include_locked`. The NPC defaults profile or a missing target is a 400.
- `unlock`: every locked NPC.
- `delete_unlocked`: every unlocked NPC except the one named `The Narrator`.

Preview answers the operation, its options, `count`, `items` (`character_id`,
`canonical_name`, `profile_id`, `lock_profile`, by ID) and a `preview_digest`
of the operation, options and items, from a read-only snapshot. Apply takes the
same body plus that `preview_digest`. It locks `core_npc` for writes (waiting at
most 3 s), reads the set again and answers `{operation, ..., changed}` after
changing every listed NPC in one transaction through the ordinary record paths;
a different set or an empty one is a `409` and nothing changes. A lock wait or
deadlock rolls the whole batch back and is also a `409`. More than 2,000
NPCs is a 400 for both. Unknown properties are a 400.

### NPC profile versions

Ordinary NPC edits keep a bounded history of the previous biography, profile
text and structured goals. This is not `core_npc_history`. That table is the
copy taken for game saves and loads, it stays read-only in this API, and these
routes do not read or write it.

A version is stored only when an allowlisted field changes, inside the same
transaction as that edit. Sending the same values again, or changing only
other columns, stores nothing. Creating an NPC stores nothing. The fields are:

`prompt_head`, `core`, `base`, `npc_static_bio`, `personality`,
`occupation`, `appearance`, `speechstyle`, `oghma_knowledge_tags`,
`emote_moods`, `tags`, `public_summary`, `public_appearance`,
`background_life_goals` and `goals`.

The legacy `relationships` profile text is not one of those fields. A version
never stores it, never returns it and never writes it back. Name, favorite,
lock, voice, voice filter, profile assignment, dynamic profile, metadata and
settings, extended data, plugin data, custom text, actor
links and playthrough sentiments are not copied and are not restored.
Goals still go through `NpcProfileValues::validateGoals()`, so a legacy goals
string is not written over a structured list.

At most 30 previous versions are kept for each NPC. When a 31st is stored,
the smallest `revision_id` for that NPC is deleted. The current profile is
the NPC row. It is not a version in the list.

`GET /edit/npc/{character_id}/profile-revisions` takes no query parameters.
The answer is `no-store`:

```json
{
  "character_id": 12,
  "revision": 4,
  "profile_hash": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
  "current_profile": {"personality": "Wary"},
  "retention": 30,
  "count": 2,
  "versions": [
    {
      "revision_id": 4,
      "created_at": "2026-11-27T20:15:00.000000Z",
      "profile": {"prompt_head": null, "goals": []}
    }
  ]
}
```

`revision` is an integer witness of the profile as it is now: `0` when this
NPC has no stored version, otherwise the greatest `revision_id` stored for it.
`profile_hash` is 64 lowercase hex characters, the SHA-256 of the canonical
JSON of the current allowlisted values (object keys sorted, list order kept).
`current_profile` contains those same allowlisted values. Use this object
when showing what a restore will replace.
`versions` is newest first and lists only retained previous profiles, at most
30. `count` is the number of versions in that array. There is no page query
and no page header: the retention cap is the whole list. `profile` contains
every allowlisted field and does not contain `relationships`; the example
above is shortened.

`POST /edit/npc/{character_id}/profile-revisions` takes no query parameters.
The body is exactly:

```json
{"revision_id": 2, "expected_revision": 4, "expected_profile_hash": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"}
```

`revision_id` and `expected_revision` are JSON integers. `revision_id` chooses
the previous profile. `expected_revision` must be the `revision` from the list
(or from the last restore). `expected_profile_hash` must be that list's
`profile_hash`. The request must be JSON from a page of this server:
`Content-Type: application/json`, `X-Chim-Request: npc-profile-restore`,
and `Origin` or `Referer` matching this server. Otherwise the answer is
`403 {"error":"invalid_origin"}` and nothing is written.

The restore locks the NPC, refuses a locked profile (`409`,
`Cannot restore: NPC is locked`), and refuses a witness or profile hash that
is no longer current (`409`). The hash is compared under that write lock, so
a game load, a biography generation or any other update that changed an
allowlisted field without storing a version is stale even when `revision` did
not move. A `revision_id` that is not a previous version of this NPC is `404`.
On success the current allowlisted profile is stored as a new version, then
only those fields are replaced, using the same checks as an NPC edit. One
transaction does both; a refusal or a database error leaves the NPC and its
versions as they were. An unchanged profile stores no new version. The answer
is `{"changed": true, "revision": 5, "item": { ... }}` with the NPC record as
stored and the new witness. The new `profile_hash` is on the next list.

After an ambiguous restore that may still reach the server, ordinary NPC PATCH
can send the list's `expected_profile_hash`. A changed current profile makes
that Save fail with 409 before any fields are written. A successful guarded
Save returns the new `profile_hash` alongside `item`.

`POST /edit/npc/{character_id}/profile-revisions/evolution-report` asks the
Recollections connector for a plain-text report of how this NPC's saved
biography and personality changed. `{character_id}` is the same canonical NPC
ID as the list: digits, no sign and no leading zero, from 1 to 2147483647.
The body is exactly `{}`. There is no query string. The request must come
from a page of this server (any machine): `Content-Type:
application/json`, `X-Chim-Request: npc-profile-evolution`, and `Origin` or
`Referer` matching this server. Otherwise the answer is `403 {"error":"invalid_origin"}`. The answer is
`no-store`.

The read is the list above for that NPC only: at most 30 previous versions
plus the current profile. `core_npc_history` is not read. From each snapshot
only `npc_static_bio` and `personality` are kept, oldest previous version
first and the current profile last. Each field is trimmed and cut at 2000
characters. A pair with both fields empty is dropped. A later pair whose
biography and personality both match an earlier pair is dropped. The NPC's
name is used only in the last instruction, cut at 200 characters. No other
profile field, setting, private note, sentiment or history row is sent.

Fewer than two remaining pairs answers `409` with `reason`
`insufficient_versions` and does not call a provider. The report uses
`memory.middle_term.llm_connector_id`. An unset value inherits Large, like the
Recollections worker, then Standard in Single Model Mode. Zero, a missing
connector row, or a connector that cannot be built answers `409` with `reason`
`no_connector` and the message `The Recollections connector is off, or neither
it nor the large tasks model can be used.` Characters & World and the default
background model are not substitutes. A known NPC with fewer than two pairs is
`insufficient_versions` even when the connector is unset.

One non-streamed request is then sent, with `max_tokens` 4096, a 60 second
read limit, a 90 second total limit and a 65536 byte response limit. The
prompt is not written to the LLM request log. On OpenRouter,
`allow_fallbacks` is false. A provider failure, an empty reply, or a reply
that cannot be returned without its secret answers `502
{"error":"The evolution report could not be written. Nothing was stored."}`.
The log line is `npc_profile_evolution_failed` and the exception class. No
profile row, version, setting or request log is written.

A successful answer is exactly:

```json
{
  "character_id": 12,
  "report": "Lydia grows from a loyal housecarl into someone wary of the court.",
  "version_count": 2
}
```

`report` is the model's plain text, trimmed, without NUL bytes, at most
16384 characters. `version_count` is the number of biography and personality
pairs sent, after the empty and duplicate pairs were removed. It is not
`count` from the list, and it includes the current profile when that pair
was sent. An unknown NPC is the list's `404`. A non-empty body, a query
string, or an ID that is not canonical is `400`.

### NPC voice filter

The voice filter that NPC dialogue applies to an NPC's speech is the
`voicefilter` column of `npc`, the only place it is read from. It is written
like any column, on a create or a PATCH; a PATCH may also use the older name
`voice_filter_preset` (from the first voice filter API), which writes the same
column. `metadata.tts_filter_preset` is an inert legacy key: it is neither
read nor written for the filter, and metadata is written as given.

- The value must be exactly one of the `voice_filter.options` IDs of the
  `npc` description (lowercase, no spaces); anything else or a non-string
  is a `400` and nothing is written. The one
  exception is the raw value already stored: a `voicefilter` sent back
  unchanged (as a whole record read and returned) is accepted and kept as is,
  even when it is not a catalogue ID; dialogue still uses it as the
  normalized filter (unknown ones as `none`).
- `none` clears the filter and is stored as `none`. A `null` `voicefilter`
  (as a read of an NPC never set shows) is taken as `none`; a `null`
  `voice_filter_preset` is a `400`.
- Given together, `voicefilter` and `voice_filter_preset` must name the same
  filter, or the PATCH is a `400`; neither silently wins.
- `voice_filter_preset` is accepted only in a PATCH; a create refuses it.

### Player background

Each playthrough keeps one authored player background. It
is read and replaced only at `/edit/playthrough/{playthrough_id}/background`,
through `Playthrough::readBackground()`, `Playthrough::updateBackground()`,
`Playthrough::updateBackgroundAndSpeechStyle()` and
`Playthrough::updateBackgroundWith()`;
generic `POST`, `PATCH` and `DELETE` on `playthrough` still answer `405`.

- The ID must be the exact lowercase UUID; it is never trimmed or lowercased,
  and an unknown one answers `404`. It never falls back to the active
  playthrough, and nothing is created. Inactive playthroughs can be edited too.
- Each playthrough also keeps one authored player speech style (column
  `player_speech_style`, empty by default), kept with the background under the
  same revision. The entity description gives its limit as
  `background.speech_style_max_length` (1400) and lists its column in
  `background.columns`. Player respeech reads it together with the background
  through `Playthrough::readBackground($id, true)`. The style column is private
  to this route: generic list and read of `playthrough` never return, search,
  filter or order on it, and it is not among the described `fields`.
- Each playthrough also keeps the background's audience, `bio_known_by_all`
  (column `player_bio_known_by_all`, a `BOOLEAN NOT NULL`, `false` by
  default): `true` (Known by all) means eligible NPCs near the player may know
  the background, `false` keeps it private, so only a private narrator may use
  it. The player's own Player Respeech rewrite is not affected by it. It is
  kept with the background under the same revision and, like the style, is
  private to this route: generic list and read never return, search, filter or
  order on it, and it is not among the described `fields`. NPC dialogue reads
  the background only when it is `true`, for a fresh player turn whose
  resolved recipient NPC the game lists in `actors.present` and whose prompt
  keeps `nearby_actors` and `nearby_actors.basic_summary` (see
  `managers/ContextManager/README.md`); a Rechat follow-up never reads it. A
  named narrator still reads it whatever the value, unless its prompt
  selection leaves out either section.
- New playthroughs start private.
- Each playthrough keeps its physical description as `appearance` (column
  `player_appearance`). The same revision covers background, style, audience
  and appearance. The generic playthrough routes exclude the description.
  The Player background descriptor reports its limit as
  `background.appearance_max_length`.
- `GET` answers `{"item": {"playthrough_id", "background", "revision",
  "updated_at", "speech_style", "bio_known_by_all", "appearance"}}`. It
  reads all fields from the database in one query. The audience is a JSON
  boolean and the other authored fields are strings.
- `PUT` requires `background` and the integer `expected_revision`. It also
  accepts any of `speech_style`, `bio_known_by_all`, and `appearance`.
  The audience must be a boolean. Text must be valid UTF-8 with no NUL, up to
  10000 characters for the background and 1400 each for style and appearance.
  The save preserves whitespace and line breaks. Empty text clears its field.
- The reply includes each supplied optional field in `item`. An omitted
  field keeps its stored value and stays out of the reply. A changed field
  advances the shared revision and returns `"changed": true`. A save of
  identical values at the current revision returns `"changed": false`.
- Errors: `400` for a bad ID, body, extra key, text or revision (a float such
  as `3.0` is refused); `404` for an unknown playthrough; `405` for other
  methods; `409` whose message starts with `stale_revision` when the revision
  moved on (even if the text is the same) or `revision_exhausted`; `500` for a
  database failure, whose details are only logged. After a `409`, read the
  background again to see the current text and revision.
- A `PUT` whose answer was lost may or may not have been stored. Reading the
  background again shows what is saved now, not whether the original request
  completed or might still finish. The UI never retries automatically, even
  when the text matches. Loading the observed text or issuing a new
  revision-checked replacement requires an explicit confirmed choice.

### NPC sentiments toward the player

The feelings one NPC learned toward the player in one playthrough are read at
`/edit/playthrough/{playthrough_id}/sentiments/{source}/player`,
with a detailed report at `.../player-report` and a recalculation at
`.../player-recalculation`. The same answer's `toward_npcs` lists the NPC's feelings toward other NPCs, so far only
those started from its bio seed. See
[`managers/SentimentManager/README.md`](../../../managers/SentimentManager/README.md).
Any other path under `sentiments` is `404`.

### Oghma knowledge

`GET /oghma-library?q&category&source&order=asc|desc&limit&offset` is the Oghma Infinium list: every stock
(supplied) article and every authored entry, one row each, with `source` `stock`, `custom` (an entry stored from an
uploaded file: `oghma-custom` source `import`, or `legacy`) or `manual` (typed in the editor), and `kind` (`stock`,
`addition` to a stock article, or `custom_only`). `q` matches topic, aliases, keywords and tags; `category` is exact.
An import now stores every row with source `import`, whatever source the file names, and a row that differs only in
its source counts as unchanged.

`oghma-article` holds the supplied Skyrim knowledge articles. It is
read-only (writes answer `405`); refresh it with
`php bin/oghma-catalog.php import --bundled`, which never touches additions.

`oghma-custom` holds authored additions by `topic`. Its writes do not use the
generic column writes; they go through `OghmaCustom` (see
[`managers/OghmaManager`](../../../managers/OghmaManager/README.md)):

- `POST` takes `topic` and any of `basic_text`, `basic_tags`,
  `advanced_text` and `advanced_tags`. Access is those knowledge tags only.
  `known_by_races`, `known_by_factions`, `always_include`, `version_key` and
  `version_priority` are retired columns that no longer exist: a write that
  includes them ignores them. The topic is normalized once, here
  (trimmed, lower case, spaces to `_`). `kind` (`addition` when a supplied
  article has the topic, `custom_only` otherwise), `source` (`manual`),
  `provenance` and the times are set by the server and refused when given.
  Before the first catalog import a create answers `409`
  (`oghma_catalog_not_imported`).
- `PATCH /edit/oghma-custom/{topic}` addresses the stored topic exactly and
  changes only the columns given; `null` or blank clears one of your fields
  without touching the supplied article. `topic`, `kind`, `source` and
  `provenance` may be sent back unchanged; the times are ignored. A
  `custom_only` topic must keep `basic_text` or `advanced_text`.
- `DELETE` removes all additions of the topic; for a `custom_only` topic it
  removes the whole topic.
- Invalid topics, tags or text answer `400`, a missing topic `404`, and a
  topic that already has additions or a full table (5000 rows) `409`.

### Offline narrators (`/api/v1/edit/narrators`)

The Settings > Narrators page's own leaf (`api/v1/editing/narrators.php`,
`NarratorAuthoring`), routed ahead of the generic edit route. It is not an
entity of the catalog. Any browser may use it; a POST needs
`X-Chim-Request: narrators` from the page's own origin.

- `GET` without a query lists playthroughs and a read-only
  `default_narrator` preview. `GET ?playthrough_id=<uuid>` adds `items`: each
  authored narrator `{id, revision, settings, origin, observed_revision,
  branch_synced, retired, built_in, draft_status?}`, plus `observed`, `target_id` (opaque; the last
  checkpoint Skyrim reported), `selected_id` (the narrator that checkpoint had
  selected). `draft_status` is `untargeted`,
  `next_load`, `pending`, `awaiting_ack`, `applied` or `other_branch`.
- `settings` holds `name`, `personality`, `background`, `style`, `voice`,
  `profile_id` and `read_all_history`, plus any of the optional welcome,
  random, bored, quest, book and books-only settings and the seven prompt
  texts, with the limits of a checkpoint edit. An optional key left out stays
  as the branch has it.
- `POST {playthrough_id, narrator_id: null, expected_revision: null,
  settings, request_id?}` creates; `POST {playthrough_id, narrator_id,
  expected_revision, settings, target_id?, reapply?}` edits. With `target_id`
  the change applies when Skyrim resumes from that checkpoint; without it, it
  is a draft, except that while no checkpoint has been reported it is a
  `next_load` draft the next witnessed sync applies. `409` codes:
  `stale_revision`, `stale_target`, `different_target`, `awaiting_ack`,
  `no_draft`, `narrator_limit`, `request_conflict`, `retired`.
- `POST {playthrough_id, narrator_id, expected_revision, action: "retire"}`
  retires a narrator: the row is kept with `retired: true`, no longer counts
  towards the 32-narrator cap (a playthrough stores at most 128 rows, retired
  ones included), refuses edits, and the next witnessed sync
  leaves the narrator out of that branch (older saves keep it). The built-in
  narrator answers `409 built_in`. A narrator retired in the game is marked
  retired here too, and one the reported checkpoint still holds (an older save
  was loaded) is shown again.
- Deleting a profile that a non-retired narrator here uses is refused (`409`).

## Examples

```sh
curl http://localhost:8100/chim/api/v1/edit
curl 'http://localhost:8100/chim/api/v1/edit/npc?q=lydia&limit=10'
curl -X PATCH http://localhost:8100/chim/api/v1/edit/npc/12 \
     -H 'Content-Type: application/json' -d '{"occupation": "Housecarl"}'
curl -X POST http://localhost:8100/chim/api/v1/edit/api-badge \
     -H 'Content-Type: application/json' -d '{"label": "openrouter", "api_key": "sk-..."}'
curl -X PATCH http://localhost:8100/chim/api/v1/edit/config/context.max_events \
     -H 'Content-Type: application/json' -d '{"value": 50}'
curl -X PUT http://localhost:8100/chim/api/v1/edit/playthrough/0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b/background \
     -H 'Content-Type: application/json' -d '{"background": "A Nord raised in Riverwood.", "expected_revision": 0}'
```

## API keys: local values and DwemerDistro global keys

An API badge (`core_api_badge`) is what connectors point at with
`api_badge_id`. A badge is **local** (it sends its own saved value) or
**linked** to a DwemerDistro global key (`shared_key_id`). Linking and
unlinking keep the badge ID, so every connector, profile and global
selection that uses the badge is unchanged. A linked badge keeps its local
value, but never uses it: a linked key that cannot be used refuses the call.
There is no automatic linking, rebinding, fallback or resolution under
another provider. Code: `ApiKeyAdmin`, `ApiKeyPolicy`, `ApiBadge` in
`core/entities/system`, `Chim\Lib\CoreSharedKeyStore` (Core's
`/usr/local/lib/dwemerdistro/shared_keys.php`, loaded only when root-owned,
not writable by others and advertising `chim_badge_binding`).

### Routes

All routes answer `Cache-Control: no-store`, take no query options (400) and
answer any client that reaches the server. Every `POST`/`PATCH` must also carry
`X-Chim-Request: api-keys`, `Content-Type: application/json` and this
server's Origin/Referer (`SameOriginRequest`; otherwise 403
`{"error":"invalid_origin"}`). Bodies are JSON objects of at most 16 KiB;
unknown or missing keys are 400. No answer ever holds a saved secret or
masked secret characters; badges report only `local_configured`.

| Method | Path | Body | Answer |
| --- | --- | --- | --- |
| GET | `/edit/api-keys` | | 200 overview |
| POST | `/edit/api-keys/badges` | `{"label", "secret"?}` | 201 `{"badge"}` |
| GET | `/edit/api-keys/badges/{id}` | | 200 `{"badge"}` |
| PATCH | `/edit/api-keys/badges/{id}` | `{"expected_revision", "label"?, "secret"?}` (one or both) | 200 `{"badge", "changed": true}` |
| POST | `/edit/api-keys/badges/{id}/source/preview` | `{"source": "global", "key_id", "use"?}` or `{"source": "local"}` | 200 preview; writes nothing |
| POST | `/edit/api-keys/badges/{id}/source` | preview body + `"expected_revision"`; local may add `"secret"` | 200 `{"badge", "changed"}` |

Overview: `{"badges": [badge...], "global": {"state", "keys": [{"key_id",
"provider", "label", "origin", "badges": [ids]}]}, "policy": {kind: {driver:
[providers]}}, "manager": null, "limits": {"label_max": 128, "secret_max":
4096, "body_max": 16384}}`. `global.state` is `available`, `absent` (Core
not installed), `unsupported` (untrusted bridge or no `chim_badge_binding`)
or `unavailable` (the catalog could not be read); `keys` lists only active
global keys and is empty unless `available`. `manager` is always null: the API
does not report a route to DwemerDistro's key manager. The Keys page instead
carries a fixed link to the Dashboard's API Keys section
(`/Dwemer-Dashboard/#home-api-keys-title`) and also points to the
DwemerDistro launcher's **API Keys**; that link is static markup, not derived
from this field.

Badge: `{"id", "label", "revision", "source": "local"|"global",
"local_configured", "global": null | {"key_id", "provider", "status":
"active"|"not_listed"|"unavailable", "store", "label", "origin"},
"connectors": [{"type", "id", "label", "driver", "origin", "providers",
"references"}]}`. `not_listed` means the key is missing, disabled or
revoked; `unavailable` that the store could not be read. `references` are
the profiles and global settings that select the connector.

- **Create** makes a local badge. `label`: 1 to 128 characters, not blank, no
  control characters, unique (409 `label_taken`). `secret`: 1 to 4096
  printable ASCII characters without spaces, or null/omitted for a badge that
  will be linked. A new badge is never linked automatically.
- **Change** renames and/or replaces the local value at `expected_revision`.
  A linked badge may get a new local value; it stays unused until a switch to
  local. 409 `stale_revision`, `label_taken`, `revision_exhausted`.
- **Preview** answers `{"badge_id", "revision", "from": {"source", "key_id"},
  "to", "changed", "connectors": [{"type", "id", "label", "driver", "origin",
  "providers", "compatible", "reason"}], "bind": {"kind", "driver",
  "provider", "origin"} | null, "ready", "blocked": [codes]}`. `to` is
  `{"source": "global", "key_id", "provider", "label", "origin"}` or
  `{"source": "local", "local_configured"}`. Reasons: `driver_unsupported`,
  `provider_not_allowed`, `origin_mismatch`, `endpoint_invalid`,
  `key_not_listed`, plus `kinds_conflict` (one key cannot serve both LLM and
  TTS connectors) and `local_value_missing`. Unknown `key_id`: 404
  `key_not_listed`; store unusable: 503 `global_unavailable`.
- **Switch to global** requires every connector using the badge to allow the
  key: the connector driver's provider family (`policy`) must contain the
  key's provider and the key's origin must equal the origin of the URL the
  driver calls (TTS drivers' default URL when none is saved; Deepgram's fixed
  endpoint). A badge no connector uses needs `"use": {"kind", "driver"}`
  naming the connector kind and driver it is for; it is then bound at the
  key's own origin, and every later connector assignment is checked. The
  reference is written only by Core's `bindChimBadge` on CHIM's own
  connection, for the provider from that policy, the kind and the exact
  endpoint of the chosen connector (an LLM or TTS one when present), in one
  statement that also checks `expected_revision`. Answers: 200 `changed:
  true`, or `changed: false` when already linked to that key; 409
  `stale_revision`, `revision_exhausted`, `linked_key_incompatible: <codes or
  Core outcome>`, `key_unavailable: the global key is missing|revoked`; 503
  `global_not_prepared` (database not enrolled with `prepare-chim`) or
  `global_unavailable`; 500 `unknown_outcome: ...` when Core may have written
  the link: reload, never retry blindly.
- **Switch to local** clears the link in one revision-checked statement and
  uses the retained local value, or `secret` when given (replacing it). 409
  `local_value_missing` when neither exists; `changed: false` when already
  local (a secret then is 400: use PATCH).

Other failures are 500 `The API key change could not be completed...`; only
the exception class is logged.

### Generic editor and connectors

- `api-badge` never describes, returns, searches, filters, orders on or writes
  `shared_key_id` or `shared_provider` (400 `Unknown column`). `revision` is
  returned and server-set: every generic PATCH locks the row and raises it, and
  a PATCH sending back a different `revision` is 409 `stale_revision`.
- A badge used by any connector cannot be deleted: 409 `in_use: ...`. The
  connector foreign keys are `ON DELETE RESTRICT`, so a delete racing a connector assignment is a
  clean 409, never a silently emptied `api_badge_id`.
- Keep `chim_key_references` intact. Without it, the DwemerDistro Core reference guard fails closed.
- Creating a connector, or changing its `api_badge_id`, `driver`, `url` or
  (LLM) `model`, locks the old and new badges, raises their revisions and, when
  the new badge is linked, checks the same policy and origin rule (409
  `linked_key_incompatible: <code>`; 503 `global_unavailable` when the global
  key metadata cannot be read). Moving off a linked badge to a local one or to
  none needs no metadata. A switch previewed before such a change fails
  with `stale_revision`.
- The MCP adapter exposes none of these entities or routes.

### Dispatch

LLM, TTS (dialogue, narrator, voice preview, TTS Studio), STT (OpenAI,
Inworld, Deepgram), ITT (key-press and background vision) and the existing
health and replay paths resolve a linked badge with Core's `resolveChim` for
the provider the badge was bound for, the connector kind and the URL the driver
calls, right before the call. Any refusal (Core absent, key missing, disabled,
revoked, provider or origin mismatch, a driver outside the policy) refuses
the connector with a fixed message; local badges are unchanged, except that a
local badge whose key is empty, like the OpenRouter badge a new install seeds,
uses the one matching global key a connector with no badge would use, and
Connector setup reports its badge source as `global_default`. Cartesia TTS takes
a global `cartesia` key under the same exact-origin rule. A decision connector takes
an `openrouter` key only when the URL its driver posts to (a legacy OpenRouter
chat URL maps to `https://openrouter.ai/api/alpha/decisions`) is on
`https://openrouter.ai`, and the key is bound and resolved for that URL; its
policy driver is `decision_openrouter`, which `policy` does not list. A decision
connector whose decisions URL is on `https://api.nano-gpt.com` (Quickstart
uses `https://api.nano-gpt.com/api/v1/decisions`) takes the `openai` or
`custom_openai` key a NanoGPT chat connector takes there, never a `ploofy` or
`openrouter` key, under the same exact-origin rule; its policy driver is
`decision_nanogpt`, which `policy` does not list either. Both are rows of
`ApiKeyPolicy::DECISION_ORIGINS` (exact HTTPS origin => policy driver and
providers), so a future known decisions host is one row. When Quickstart sets
up Ploofy, a local model or one custom model and the user chooses "Use
OpenRouter", it fills the decisions, vision and reply backup slots with
OpenRouter connectors (`openrouterjson` and the `openrouter` vision driver) on
the OpenRouter key alone, so the chosen provider's key never reaches OpenRouter
and the OpenRouter key never reaches another host. Otherwise Small handles decisions
and the other slots stay off. Other decision
connectors (any other host, port or scheme, local) use only the key on their
own API badge, never a global or another host's key; local
TTS services and local Whisper have no provider family: they refuse linked
badges and keep working with local ones. A global Ploofy key (`ploofy`)
may serve only an LLM connector whose driver is `openaijson`, and only when
the origin of the URL it calls is exactly the key's saved origin; the path
is not checked. With Core's default Ploofy origin `https://ploofy.ai:443`,
that is `https://ploofy.ai`, as in `https://ploofy.ai/llm/v1/chat/completions`.
A different provider or
host is refused, with no fallback to the badge's local value. Speech, vision
and the other drivers refuse `ploofy`. Readiness, `_setup` and profile slot checks
never resolve a linked secret: they check the global key metadata only.
Provider transports never follow redirects and verify TLS, and drivers
redact the key from their diagnostics.


## Behavior settings and connector selection

The global settings list reports each setting's effective value and source.
To edit a saved profile or NPC, read `/{entity}/{id}/settings`. It returns
registry definitions, stored override status, and the value used by the
runtime. NPC responses also include the selected connector IDs, labels,
models where applicable, and selection sources. These responses use
stored configuration and never contact providers or read API badge keys.

Patch `/{entity}/{id}/settings/{key}` to change one override. Supply
`present: true` with the new `value`, or `present: false` to inherit.
Include `expected` with the override's last read `revision`. HTTP 409 means
the old value no longer matches. Separate keys can be edited independently.
The global `/config/{key}` route accepts the same `present` and `value`
fields, with `expected` holding the previous `present` and `value`.
It also accepts a plain `value` patch from existing clients.

A generic NPC or profile PATCH that changes metadata needs the last read `metadata_revision` as `expected_metadata`.
This prevents a stale form from discarding a newer settings edit.
New values follow the registry's allowed scopes and types. An unchanged
legacy value can survive other edits. Invalid overrides are skipped when
determining the effective value.

The three active profile connector fields remain ordinary profile columns.
An NPC without a profile inherits its connectors from Global.
Connector deletion returns HTTP 409 with the references that prevent it.
This includes profile fields, global connector settings, a book reading
that has no pinned model (connector 1), and pending book speech. It applies to edits made through
the application.

### NPC defaults profile prompt

The NPC defaults profile, the hidden Global profile (ID 1; its ID is
`npc_defaults_profile_id` in the config collection and in
`/profile/{id}/settings`), is protected: a generic
`PATCH /profile/{id}` returns 409. Its one exception is its prompt column,
which stays stored and is not read into dialogue prompts. Group guidance in
those prompts comes from an assigned named profile's own prompt.
`GET /profile/{id}` returns the stored column as `prompt`. On a fresh install it is null.

Change it with `PATCH /profile/{id}` and a body of exactly
`{"prompt": <text or null>, "expected_prompt": <text or null>}`, where
`expected_prompt` is the prompt as last read. Any other key, even beside
these two (label, metadata, connector slots, settings_role and so on),
returns 409 and changes nothing. A prompt or expected_prompt that is not
text or null, text with a NUL character, or a prompt longer than 4000
characters returns 400. The check and the write run under the profile row
lock; when the stored prompt is no longer `expected_prompt`, the answer is
409 and nothing changes. The answer is `{"item": ...}`, the profile as
stored. The text is stored exactly as sent: null and blank text both stay as sent,
and blank is kept as blank. Named profiles keep their own `prompt` column
unchanged by this route. A named profile's prompt is the only profile text
written into an NPC's dialogue group guidance; a null or blank named prompt
writes none, including when this protected row still holds text.

### LLM routing

The config collection returns separate conversation and background previews
under llm_routing. The llm.conversation_mode setting accepts standard, fast,
powerful and experimental. The conversation and background setting PATCHes
require the previous presence and value in expected. Clear a background
override by setting present to false.

An assigned profile can override the Global conversation connectors. Use
JSON null to clear a slot or represent its previous unset value. A stale value
returns 409. Settings and readiness make no provider requests.

A profile's llm_fallback_id is its dialogue backup, used only while its
metadata sets LLM_FALLBACK_ENABLED to a true value (true, 1, "1", "true", "on"
or "yes"). A PATCH that changes llm_fallback_id on any profile must send the
previous value, JSON null included, as expected_llm_fallback_id. A stale or
omitted value returns 409, and an expected value that is not an integer or null
returns 400. expected_llm_fallback_id may also be sent alone, or with a metadata
change, to compare the stored backup under the same row lock. This
previous-value check applies only to PATCH. A new non-null backup, whether set
by PATCH or supplied at profile creation, must be a configured dialogue
connector, and a missing, unconfigured or decision-only connector returns 400.
Clearing the backup, or keeping a stored one, is not checked again.

The config collection returns `null` for `player_provider_settings`. Supported speech providers use connector settings.

### Quickstart

`POST /api/v1/edit/quickstart` (`quickstart.php`, marker `X-Chim-Request: quickstart`) backs Home's
first-run setup. It can run again from Home's Quickstart button. Actions:

- `status`, `speech`, `models`, `test`, `apply`, `skip` as before. Only `models` and `test` contact a
  service, at a fixed address the browser cannot change.
- `plan` (`provider`, `size`) reads, writes nothing. It returns the active prompt size (`current`:
  `recommended`, `reduced`, `simple` or `custom`), `conflicts` (setting groups holding a Global value
  the user set: not the default and not a value any preset writes), `pins` (kept NPC exceptions on
  the hidden Global profile for a preset key, with their `revision`, so the page can offer Use Global
  through `PATCH /edit/profile/{id}/settings/{key}`), `overrides` (how many named profiles and NPCs
  override a preset key; Quickstart never changes them) and a `revision` of the managed Global rows.
- `apply` also takes `size`, `revision`, `keep` (conflict groups to keep), `turbo`, and for the local
  provider `context` (`under8k`, `8k`, `16k`, `32k`, `64k`) and `strict_json`. A changed `revision`
  returns 409 before any write. Every Global write names the value it replaces, so a concurrent edit
  is refused too.

Prompt size presets are Global values. A value equal to the code default removes the Global row,
so Recommended removes every preset row. Measured on a realistic scene: Recommended about 4,930
tokens, Reduced about 3,200 (65%), Simple about 1,715 (35%).

| Setting | Recommended | Reduced | Simple |
| --- | --- | --- | --- |
| `oghma.enabled` | true | true | false |
| `oghma.max_articles` | 3 | 1 | not changed |
| `context.max_events` | 80 | 50 | 25 |
| `context.detail_events.*` (18 switches) | all on | all on except `consume_item`, `harvest`, `skill_increase`, `press_button`, `disease_contracted`, `furniture` | only `rotate_pillar`, `pray_shrine`, `standing_stone`, `location_discovered`, `spell_learned`, `speech` |
| `context.max_tokens` | 10000 | 5000 | 2500 |
| `memory.compact_scene_history` | true | true | false |
| `memory.compact_scene_history.limit` | 10 | 4 | not changed |
| `memory.gap_memories.limit` | 2 | 2 | 0 |
| `memory.recall.limit` | 3 | 2 | 1 |
| `context.prompt_excluded_sections` | the 3 defaults | the 3 defaults | the 3 defaults plus `character.appearance`, `character.observed_appearance`, `character.in_sight`, `points_of_interest`, `nearby_creatures`, `ground_items`, `nearby_items.item_descriptions`, `nearby_actors.equipment`, `nearby_actors.basic_summary`, `nearby_actors.appearance`, `quest_journal` |
| New Standard and Powerful connectors' `max_tokens` | 500 | 400 | 300 |

`context.history_mode` and `memory.middle_term.enabled` are never changed. The applied size is
recorded in `quickstart.prompt_size`, or `custom` when the user kept a value of their own.

The local provider (LM Studio) needs a context window of at least 8K: 8K allows Simple only, 16K
Simple or Reduced, 32K and more any size. `models` also reads LM Studio's `/api/v1/models` (then
`/api/v0/models`) and returns each loaded model's context length and whether it reasons. `test`
also sends the dialogue's `json_schema` response format and reports `strict_json`; a new local
connector gets `json_schema` 1 only when that probe passed. Saving with the local provider also
writes: `conversations.generations` 1, `bgl.llm_enabled` false, `bgl.auto_enroll.enabled` false,
`sentiments.enabled` false, `oghma.gameplay.rumors.scanner.enabled` false,
`memory.middle_term.min_memories` 20, `dialogue.event_comments.chance` 25,
`dialogue.unprompted.max_per_10_minutes` 2, `dialogue.interjections.chance` 5 and
`llm.dialogue_first_text_seconds` 45, under the same Keep rule. Choosing another provider later
does not undo them.

The Single Model Mode checkbox defaults on for local and custom models and off for provider presets.
The optional boolean `single_model` goes to both the plan and apply actions. Applying it sets
`llm.single_model_mode` globally. If omitted, the saved switch stays unchanged. In this mode the
local preset keeps existing choices for Background Life generation, automatic enrolment,
Sentiments and rumor scanning, including an explicit Off. Quickstart disables
Turbo races while the switch is on.

Turbo (OpenRouter and NanoGPT only) sets `turbo` on the Standard and Powerful connectors. Small and
Large background, decision and vision connectors always get `turbo` 0. A connector is reused only
when its URL, driver, model, API key and `turbo` all match; otherwise a new one is added, so
toggling Turbo back and forth reuses the earlier rows instead of adding more. Existing connectors
are never edited.

Ploofy, the local provider and "Use one custom model" have no dedicated decisions endpoint, vision or reply backup of
their own. `status` also returns `router`, the OpenRouter key those slots would use (`distro`,
`saved`, `missing`, or null for OpenRouter itself). `apply` fills the empty slots with OpenRouter's
decision model, vision model and small background model only when `routerUse` is true; the page
ticks it by default when an OpenRouter key is found, except for the local provider, where the user
must tick it. With no key found, `routerSecret` saves one on its own `Quickstart openrouter` badge;
`routerSource` must match `router`, like `source`. These rows get `turbo` 0 and only the OpenRouter
key. All presets enable Decisions. Without a dedicated connector, Small background
handles choices. `apply` returns `decisions`, `dedicated_decisions`, the filled slots
in `openrouter` and the unavailable vision or reply backup slots in `off`.

### Event presentation

Context-event reads include a generated, read-only `_display` object with
`clock` (the WorldManager date/time/period), `people` (stored participants plus
current canonical names) and `location` (current catalog name or null). These
labels are not historical snapshots. The projection does not change stored
records and cannot be written, filtered or ordered on. Existing raw IDs and
game/server timestamps remain unchanged.

## Authored NPC biography templates

`/biography-template` is a separate bounded, revision-checked store for reusable
biographies. DELETE is recoverable and restore keeps the same ID. Create-only
batch imports require a normalized preview digest and are atomic. Templates
use explicit actor/base identities; labels never identify NPCs. Registration
application now runs only inside new-NPC creation. The dedicated browser editor
supports authoring and recovery. `GET /npc/{id}/biography-application` returns its durable
application report or null when no authored template matched; it never reapplies.

`POST /npc/{id}/biography/generate` with body `{}` writes the NPC's biography
(core, background, personality, occupation, speech style) and returns it as
`item`. It replaces any existing biography: the same write saves the previous
profile in Profile versions (`/npc/{id}/profile-revisions`), and it is refused
as `changed_meanwhile` when the profile changed while the model answered.
Objects keep filling only their missing fields. The prompt holds the NPC's game
data, its current character sheet, its latest middle-term memory and recent
events it was present for in the active playthrough. Optional body keys:

- `instructions`: the author's custom instructions, at most 1000 characters
  after trimming (blank means none), added under "Additional instructions from
  the user". They steer the content only and are not stored.
- `connector_id`: one of the LLM connectors the GET below lists, or null;
  without it the default connector answers (`biography.generation.connector_id`,
  else the large background model, else Characters & World).
- `event_limit`: how many recent events to read, 10 to 200 (default 100).
- `fields`: the columns to rewrite, one or more of `core`, `npc_static_bio`,
  `personality`, `occupation` and `speechstyle` (default all). The others stay
  as they are. Objects ignore it and fill only their missing fields.

Any other key, type or connector is `400`. Manual NPC edits leave the biography
lock as set unless they explicitly change `lock_profile`. Refusals are `409
{error, reason}` with reason `no_connector`, `profile_locked`, `no_actor`,
`has_biography` (objects only), `in_progress` (another request is writing it)
or `changed_meanwhile`; an unknown NPC is 404 and a failed model call 502, with
nothing stored. The request must come from a page of this server
(`SameOriginRequest` with `X-Chim-Request: biography-generate`); otherwise it is
`403 invalid_origin` before any check or model call. See
`managers/CharacterManager/README.md`.

`GET /npc/{id}/biography/generate` feeds the editor's Generate Biography
dialog and makes no model call: `item` holds `default_connector_id` (null when
none is set), `connectors` (every LLM connector except decision-only models,
`{id, label, model}`), `refusal` (`{reason, error}` as the POST would refuse
now, or null) and `fields` (the columns the POST may rewrite; empty for an
object).

### Dynamic profile

The dynamic profile (`workers/README.md`, `dynamic-biography`) has three
routes, all `no-store`, with a canonical NPC ID and no query parameters:

- `GET /npc/{id}/biography/dynamic` returns `item` with `can_refresh`,
  `reason` and `message` (why "Update profile now" does not apply),
  `queued_at` (when a request was queued in the active playthrough, or null),
  `updated_gamets` and `updated_game_time` (the last update, game time),
  `profile` (the evolved values), `text` (recent developments), `revision`,
  `can_revert`, `copies` and `prompt_calls` (the calls of the last update whose
  prompt can be read).
- `GET /npc/{id}/biography/dynamic/prompts` returns `item`, one entry per call of
  the last update: `call`, `log_id`, `available`, `private`, and when available
  `created_at`, `status`, `model`, `messages` (role and content, as sent) and
  `response`. Only the log rows the stored document names are read, and only
  while their purpose is `worker.dynamic-biography` and their correlation is
  `npc:<id>:<call>`; a row deleted from the log reads as unavailable, and an
  old row stored without its text, as private NPC context, only says so. Like the
  API keys, it answers any client that reaches the server.
- `POST /npc/{id}/biography/dynamic/refresh` with body `{}` queues an update
  (`core_npc_biography_request`), clears the NPC's retry delay and wakes the
  worker; it answers `202` with the new status. It respects the global switch,
  and is refused with `too_few_events` while fewer than
  `biography.dynamic.min_update_events` new events came since the last update.
  `{"force": true}` ("Force update") queues it anyway, marked forced. The
  status also returns `can_force`, `pending_events` (counted up to the
  threshold), `min_update_events` and `queued_forced`.
- `POST /npc/{id}/biography/dynamic/revert` with
  `{"expected_revision": "<revision from GET>"}` puts back the text and evolved
  fields of the newest copy in `core_npc_dynamic_profile_history`, keeping the
  cursor, and deletes that copy. Authored columns are never written.

Both POST routes need `X-Chim-Request: biography-refresh` from a page of this
server, else `403 invalid_origin`. Refusals are `409 {error, reason}` with
reason `disabled`, `not_dynamic`, `profile_locked`, `no_playthrough`,
`inactive`, `no_actor`, `no_connector`, `no_fields`, `too_few_events` (refresh), or
`nothing_to_revert` and `stale_revision` (revert); an unknown NPC is 404.

`GET /biography-library?limit=50&offset=0&q=text&prefix=A&order=asc&source=` is the NPC Biographies list: the
stock (bundled) catalog and the saved, undeleted templates together, by name. Each item has `source`: `stock` (a
catalog row, with the catalog list columns and its reviewed binding), `custom` (a template stored from an upload) or
`manual` (a template typed or copied in the editor; both carry their saved document). `source=stock|custom|manual`
keeps one; empty lists all. Templates record their origin in `core_npc_biography_template.origin` (`manual` or
`import`), and each `/biography-template` item now also has `source`.
`GET /biography-catalog?limit=50&offset=0&q=text&prefix=A` browses the immutable
bundled catalog. Each list item includes its Oghma tags and the number of
nonblank extended profile fields (out of eight).
`GET /biography-catalog?name=lydia` reads the exact bundled row
and its reviewed actor/base binding, or an explicit unmatched status. All writes
are refused. `prefix` is an optional single ASCII letter and also filters
`/biography-template` lists on the server. Wildcards in `q` are literal text.
`GET /biography-catalog?character_id=42` returns the stock row for that NPC's
registered placement and base, including its actual variant binding. This
option is exclusive. Missing or ambiguous matches return 404. Catalog reads
use the installed stock tables and never import or update live NPCs.

`GET /biography-template/export` returns the complete saved, undeleted authored
set as `{format:"chim-npc-biography-templates-1",items:[document,...]}`. It uses
one read snapshot and refuses filters or a partial export. Local record IDs and
revisions are not portability fields; text, null/empty values, stable target
bindings, enabled state and structured goals remain in each document.

Biography writes/imports now accept at most 4 MiB and 2,000 import rows, matching
the existing biography transfer bounds. Other edit routes retain 1 MiB. Import
still previews normalized documents and creates them atomically from that same
content digest; duplicate names or enabled targets refuse the whole batch.
Complete export refuses sets over 2,000 live templates or the bounded native
file budget before fetching the full documents. Deleted records stay in the
recovery store and are excluded from this live-template transfer.

`POST /biography-template/bulk/preview` with `{operation:"delete"}` or
`{operation:"restore"}` reviews the complete undeleted or deleted authored set,
independent of list filters. It returns bounded metadata (`id`, `name`, `revision`,
saved `enabled`) and a `preview_digest`, without loading biography text.
`POST /biography-template/bulk` with the same operation and digest changes that
entire set atomically. Any change to the reviewed set returns 409; an empty set,
enabled-target recovery conflict or exhausted revision cannot partially apply.
The cap is 2,000 templates; larger sets are refused without a partial result.
Deletion remains recoverable; restore retains IDs, text and saved enabled states,
including older deleted records. These routes are POST-only, reject filters and
unknown properties, answer `no-store`, and retain the ordinary 1 MiB body cap.

## Oghma access preview

`POST /oghma-access-preview` is a read-only administrative preview for supplied
or draft knowledge tags. Optional JSON properties: `knowledge_tags` (null or
UTF-8 text up to 20,000 characters), `q` (literal search), `category` (exact;
filters up to 128 characters), `limit` (integer 1–50, default 25), and `offset`
(integer 0–1,000,000). No path/query parameters or other methods are accepted.

The response has `mode:tag_access_preview`, `retrieval_applied:false`, normalized
`effective_tags`, `items`, exact `total`, `limit`, and `offset`. Each item includes
`topic`, `access` (basic/advanced), full selected `content`, `source`, `category`
and `catalog_version` (null for custom-only topics). Existing runtime rules
choose access and compose authored text. Names never add tags. Search examines
selected accessible text and topic, not hidden-level text. Results are paged
after access/filtering, from one database snapshot using bounded read chunks.
This scans the stored catalog for exact totals on an explicit admin request;
it applies no retrieval settings, ranking, prompt limits or gameplay side effect.
Responses are `no-store`; the ordinary 1 MiB body cap remains in effect.

`categories` contains the distinct nonblank supplied categories from the same
read snapshot, independent of search/access/category filters, for the preview's
category selector. Custom-only topics have no supplied category.

### Copy one saved override to all profiles

POST `/profile/{id}/settings/{key}/copy/preview` with `{}` reviews one saved,
profile-scoped setting and the complete destination set. It returns `setting`,
`source`, proposed `copy:{present,value}`, destination `items` (IDs, labels,
override status and metadata revisions) and `preview_digest`. POST `/copy` with
that digest applies atomically; stale metadata/labels/profile membership or a
later write failure changes nothing. Source absence removes the destination
override rather than copying an inherited effective value. Explicit false,
zero and blank are retained; normalized legacy source values are previewed.

The action preserves unrelated metadata and core fields, and refuses invalid
source values or malformed containers. It includes at most 2,000 profiles and
4 MiB of combined metadata/labels, checked before fetching, with no partial
batch. No destinations returns 409. Only POST, exact paths/body properties and
no query filters are accepted; responses are `no-store`. This is not a connector
copy, whole-profile clone, preset application or default-profile switch.

### Named profile settings presets

`/profile-settings-preset` stores named snapshots of native profile settings,
apart from profiles and their transfer files. A snapshot lists every
profile-scoped ConfigManager key at capture time, either in `settings` (explicit
values, false, zero and blank included) or in `inherit`. Names are trimmed, at
most 60 characters, and unique without regard to case; at most 500 are stored.

- GET `/profile-settings-preset` lists `items` of `{id, name, description, built_in:false, revision, updated_at}`
  and their count as `total`.
- POST `/profile-settings-preset` with `{name, profile_id, expected}` saves the saved settings of one
  profile as a new preset (201). `expected` maps every profile-scoped key to the
  override `revision` the editor read from `/profile/{id}/settings`.
- PUT `/profile-settings-preset/{id}` with `{profile_id, expected, expected_revision}` overwrites the
  snapshot and increments `revision`.
- POST `/profile-settings-preset/{id}/apply` with the same body applies the snapshot to the profile in
  one transaction: listed keys and their legacy spellings are replaced or
  removed; other settings, unknown keys, other metadata, label, prompt, slot and
  connectors are kept. The answer reports `changed`, `settings_updated` and the
  `kept` profile keys that are newer than the preset.
- GET `/profile-settings-preset/{id}/export` returns `{filename, document}` in format
  `chim-profile-settings-preset` version 1.
- POST `/profile-settings-preset/import` with `{document}` (file under 256 KB; request body at most 257 KiB) stores it as "Name (Imported)",
  "(Imported 2)" … and applies nothing.

A stale profile revision, stale preset revision, invalid saved override or
malformed metadata returns 409 and changes nothing. A key that is not a native
profile setting is refused by name, never dropped. Original CHIM files
(`chim-profile-settings-preset`) are refused with the names of their settings,
which have no exact native equivalent. Answers are `no-store`; writes accept no
query parameters. There is no delete operation, as in the original page.

## Scoped memory records

GET `/playthrough/{uuid}/memories` provides bounded administrative list previews
from `core_memory`. It accepts `limit` (1–200), `offset` (0–1,000,000), `owner`
(`all`, `public`, or a positive character ID), `character` (participant ID),
`known_by` (positive character ID), literal text/tag `q` and exact `source`.
Filters are applied in SQL and combine with AND. `known_by` keeps a private
memory when that character owns it, or a shared memory (`owner_character_id`
is null) when `character_ids` lists that character. Another NPC's private row
is excluded even if the character is listed on it. Private rows are included
by `all` under existing local admin access; this does not grant an NPC
retrieval access. Labels are current, not historical snapshots.

GET `/playthrough/{uuid}/memories/{memory_id}` returns full literal text/tags,
source provenance and `character_ids_json` as stored JSON text. It preserves the
same ownership/search filters and refuses paging options. Detail is capped at
1 MiB of stored text/source/participant bytes, before fetching full fields.
Unknown timeline/row or an excluded detail returns 404; oversized detail returns
400 without a partial payload. All bigint IDs/clocks/provenance are strings.

Both paths are GET-only, `no-store`, snapshot reads. No memory worker, retrieval,
embedding, source or save/load behavior is invoked or changed. Generic memory
CRUD is separate and is not this port's reconciliation/recovery contract.

GET `/playthrough/{uuid}/memory-characters` accepts only `q` (literal
case-insensitive name search, at most 128 characters; empty lists the first
names). It returns `{playthrough_id, characters:[{id, name}]}` with at most 50
rows from `core_npc`, ordered by name then id. Duplicate names stay separate
rows; `id` is the stable character id as a string. An unknown playthrough is
404. The list is the catalog used by the picker, not a claim that each
character already has a memory in the timeline.

GET `/playthrough/{uuid}/memory-digests/{character_id}` takes no query options.
It returns `{playthrough_id, character_id, digests:[{gamets, text}]}` from
`core_npc.extended_data.middle_term_memory`, oldest coverage end first.
`gamets` is the stored key as a string. Non-numeric keys and non-text values
are left out. The read is refused with 404 unless that playthrough exists and
is the active one, because these summaries live on the current NPC row and are
not a snapshot of an older timeline. An unknown character on the active
playthrough is also 404. More than 100 versions, or more than 1 MiB of digest
text, is 400 and returns nothing. Existence of a digest is not a claim that a
prompt included it.

PATCH the same path replaces the text of that latest stored summary and answers
the same object. It takes no query options. The body is exactly
`{expected_gamets, expected_text, text}`, all strings. `expected_gamets` must
be the latest numeric text key, and `expected_text` must equal that summary,
character for character. `text` replaces it and must be UTF-8 without NUL.
The full JSON request body and the combined stored digest text each have a
1 MiB cap. Same-origin JSON
and `X-Chim-Request: npc-middle-term-edit` are required; anything else is
403 `invalid_origin` and the body is not read. The write holds the timeline
control row shared, then the active playthrough row shared, then the NPC row:
the order a save, load or switch already uses before it changes NPC rows.
Under that lock a different latest key or text is 409 and writes nothing.
No playthrough, an inactive one, an unknown character, or no text summary is
404. PATCH does not create a summary, add a key, or delete the latest key,
so an older summary is not brought back as the latest. Other summaries,
non-text entries and every other `extended_data` field are kept. Sending the
current text again changes nothing, and does not rewrite a legacy array.
This remains the in-place edit older clients already send.

POST the same path is the donor initial summary. It uses the same marker,
locks, active playthrough and 1 MiB cap, and the marker is checked before the
body is read. The body is exactly `{text}`. The text is stored at key `0`
only when the locked value has no numeric text summary. An empty JSON array
is accepted and replaced by that one-key object, because it has no entries
to keep. Any other array, a numeric text key, any value already at key `0`,
a non-object `extended_data`, a non-object `middle_term_memory`, or unreadable
extended data is 409 and writes nothing. Other keys in an object, and the rest
of `extended_data`, stay. No playthrough, an inactive one, or an unknown
character is 404. `text` must also fit in a later clear body. That witness is
the compact JSON `{"expected_gamets":"0","expected_text":...}`, with the
escapes JSON requires, and it is measured against the same 1 MiB cap. A
larger summary is 400 and writes nothing.

DELETE the same path removes only the latest numeric text key. The body is
exactly `{expected_gamets, expected_text}` and must match that latest key and
text character for character. The same marker is required before the body is
read. The answer is the same digest object without that version, so an older
numeric text key becomes the latest. Repeating that witness does not match
the newly exposed key and writes nothing: 409 while a text summary remains,
404 when none does. Older numeric text keys, non-text keys and every other
`extended_data` field stay.

A legacy JSON array is listed by GET with each index as `gamets`. PATCH and
DELETE accept that latest index. An accepted text change or clear rewrites
the array as an object and keeps every other index as the same key, including
non-text values, so later indexes are not shifted and unmodified entries stay.
A stale or missing witness does not rewrite the array. The active playthrough,
scope and lock order are unchanged. The worker's cursor still reads object
keys only, so an array left as stored is not coverage for that cursor.

Key `0` is a normal numeric summary key. The Recollections worker's cursor is
the maximum numeric key in the object, including `0` and including a non-text
value at that key. A stored `0` is coverage through game time 0, so the next
summary waits for the usual new-memory count and reads memories after 0. These
routes do not run the worker. A non-text value already at `0` is left stored.

The ordinary NPC editor accepts changes to other `extended_data` keys while
keeping the stored `middle_term_memory` value under the same NPC row lock.
Saving full or stale extended data through that editor cannot restore or
clear old digests.

GET `/playthrough/{uuid}/memory-evidence/{memory_id}` accepts only `known_by`,
using the same owner-or-shared-member predicate as the memory list. It returns
`{playthrough_id, memory_id, origin, recalls}`. `origin` is `{kind, label}` and,
when a same-scope target still exists, `url` and sometimes `events`.

- A `context` memory uses the recorded `source_id_from`/`source_id_to` pair
  (and the `first-last` source key when that is what was stored). Both
  endpoints must still be events in this playthrough. `events` is
  `{id, gamets}` for stored events whose ids fall inside that pair, at most
  50, ordered by id. Event types the context worker never summarizes and
  unspoken dialogue are omitted. A larger stored span omits `events` and says the window
  exceeds the bounded read. Missing or inconsistent endpoints omit `url` and
  `events`. The ids bound the stored source window; they do not prove that
  every retained line was supplied to the summary worker.
- The `url` for a resolvable window is the Events route:
  `{prefix}/ui/?section=roleplay&tab=events&playthrough={uuid}&record={source_id_to}`.
  `prefix` is taken from the `/api/v1` path of this request, or empty when that
  path is not available. `record` is the deep link the Events page already opens.
- `npc_diary` (`core_npc_diary`) and `bgl_letter` resolve `source_key` to that source row in the
  same playthrough. A row stored on another playthrough is not an origin.
  `url` is added only while this playthrough is active, because Background
  Life history reads the active playthrough:
  `tab=backgroundlife&bgl_tab=history&kind=diary|letter` plus `character` when
  the source names one. A missing row keeps the kind and says the origin is
  not stored.
- Any other source type returns `kind` as that safe type token, or `unknown`,
  with label `Unknown source` and no url.

`recalls` is at most 50 `{id, gamets, score}` rows. A row is included only when
it is a `memory.recall` event in this playthrough whose payload `memory_id` is
exactly this memory and whose `score` is a number. `known_by` also requires
that character as `characters_present[].character_id`. The same text, a nearby
clock, or a score alone never matches. This list is retained post-reply recall
events only. It does not say the memory was included in a prompt, and it does
not reconstruct ranking or carry a captured prompt. Memory and evidence reads
are GET-only. Digest reads and the summary create, replace and clear are
`no-store`. None of these routes call workers, embeddings, providers, or the
dialogue path.

## Items

The dashboard keeps the existing `/item-descriptions` routes and JSON format.
Custom rows have optional single-line tags (120 UTF-8 bytes). The uploader also accepts CSVs with either `baseid` or
`form_id`. Local IDs of 1–6 hex digits are padded to eight digits. Eight-digit
IDs must start with `00`. Import previews
merge omitted name, description and tags fields with the saved values.


`GET /item-descriptions` also takes `source` (empty, `stock` for keys without an override, `custom` for overrides
stored from an upload, `manual` for overrides typed in the editor), and each item has `source` and `replaces_stock`.
Each item also has `supplied_origin`: `picture` or `game_text` when the supplied text was written by CHIM itself
(VisionManager README, "Item descriptions"), else null. That text is stored in `core_item_description_custom` with
`origin` `picture` or `game`, but is listed and read as the supplied layer, never as an override: `source` stays
`stock`, `custom` is null and `revision` null. Saving such an item replaces CHIM's row with a `manual` one. Rows with
no text (a picture that gave none) are never listed or read.
Overrides record their origin in `core_item_description_custom.origin` (`manual` or `import`). Exports, imports,
the import review digest and Reset cover only these authored rows.
`GET /item-descriptions` pages combined supplied/authored keys. Options: `q`
(literal case-insensitive plugin/baseid/display-name/description/tag search, up to 128 characters),
`letter` (empty or A–Z), `scope` (`all` or `custom`), `limit` (1–200, default 50),
and `offset` (0–1,000,000). The displayed name is the authored name whenever an
authored row exists, including null/blank; otherwise it is the supplied name.
Ordering is name, plugin, baseid. List descriptions are separate 200-character
supplied/custom previews. The list also reports the prompt-selected layer in
`effective_source` (`custom`, `supplied`, or null) and its first 200 characters
in `effective_preview` after removing leading whitespace. Source selection
uses the complete stored text. Only the bounded previews are returned.

`GET /item-descriptions/entry?plugin=Skyrim.esm&baseid=00012EB7` returns both raw
layers and an authored `revision` (null if absent). Unknown keys return empty
layers, permitting new authoring. Detail refuses more than 262,144 combined
characters before fetching text; it returns no partial content. `PUT /entry`
accepts `{plugin,baseid,name,description,expected_revision}` with optional `tags`. Name and description
must be present and may be null. Names are limited to 255 characters and
descriptions to 4,000. Text, nulls, blank and whitespace are preserved. `DELETE
/entry` accepts `{plugin,baseid,expected_revision}` and removes only the custom
row. Revision mismatch is 409; deleting an absent override is 404.

Identity uses existing `ItemDescription::canonicalKey`: lowercase trimmed plugin
and eight-digit uppercase local base FormID, with the existing ESL range check.
Names, wildcard keys and placed runtime references are never identities.
Existing prompt fallback remains unchanged: nonblank custom description wins;
blank/null/missing custom description falls back to supplied text.

`GET /item-descriptions/export` exports the complete authored set as
`{format:"chim-item-descriptions-1",rows:[{plugin,baseid,name,description,tags}]}`.
`POST /import/preview` below `/item-descriptions` accepts that format and 1–10,000
rows; duplicate canonical keys, unknown fields and unsupported text are refused.
The review returns normalized rows, inserted/updated/unchanged/kept counts, a
complete portable `backup`, and `preview_digest`. `POST /import` with the same
format/rows plus that digest atomically upserts reviewed rows, preserving every
unmentioned key. No-op rows retain their timestamps. The digest covers the
complete saved authored state and normalized incoming rows, so a stale review
or altered input returns 409 without writing.

`POST /reset/preview` with `{}` returns the complete backup and removal count.
`POST /reset` with `{preview_digest}` removes exactly that reviewed complete
authored set, atomically. It never deletes supplied catalog data. A changed set
returns 409. Reset is permanent; a downloaded portable backup can be reviewed
and imported again, restoring authored fields but creating new timestamps.

Complete transfers/reset reviews refuse more than 10,000 saved rows or 4 MiB of
stored/encoded snapshot data, with SQL size checks before full reads. Imports
also refuse merged sets above the complete transfer limit. Larger existing
stores remain pageable; they do not receive a partial export/reset. Transfer
requests use a 4 MiB body cap; ordinary single writes retain 1 MiB. Preview/apply
responses include input plus backup and can be larger than one transfer file.
All routes answer `no-store`, reject unrelated query/body fields and enforce
their listed methods. PostgreSQL custom table locks exclude existing custom
writers across review checks and writes; failures roll back the whole operation.
There are no schema, runtime lookup, catalog import, worker or provider changes.
The Descriptions web screen adapts the donor's four-column UTF-8 CSV to this
native contract; JSON is used for null-preserving backups.

## Animation packs and switches

`POST /gesture-variants/packs` uses the same access and header checks as the switches.
Send `{action,value}`. Use `preview` with a CSV string to review changes
(`rows`, plus `removed`: the clips of that mod an import would delete),
`preset` with a shipped filename for its CSV, `import` with one CSV string
(it replaces that mod's clips), `export` or `remove` with a mod name, or `patch` with an empty string for the
combined base64 ZIP. Custom switches use `custom:<id>`.

`PATCH /gesture-variants/enabled` accepts `{key,enabled}` with a boolean
`enabled` and returns the stored pair. The endpoint requires local admin access,
same-origin JSON and `X-Chim-Request: gesture-variants`. A shipped variant needs
a valid idle mapping and cannot be enabled after rejection.

## Bundled Oghma catalog administration

GET `/oghma-catalog/status` reads the existing import marker and supplied/custom
row counts together under the native Oghma lock. `imported_at` includes full
microsecond precision. Status does not open package files or import anything.

POST `/oghma-catalog/bundled/preview` with `{}` validates the installed bundled
package using the existing native validator: manifest, sizes, file/row checksums,
row count and every article. It returns package version/checksums/count, existing
`status`, the native `plan` (inserted/updated/unchanged/kept-absent counts and the
complete custom-only collision list), `in_sync`, and `preview_digest`. It returns
no article text or server filesystem paths. Validation reads the fixed installed
bundle only; no caller-selected path, upload, catalog version or restore-hidden
flag is accepted.

POST `/oghma-catalog/bundled` with `{preview_digest}` reloads and validates that
same bundle, then checks the reviewed package metadata, precise import marker,
stored row checksums, counts and collision plan while holding the native Oghma
lock. Changed reviews or custom-only collisions return 409 and write nothing.
The existing `OghmaCatalogState::importCatalog` performs the atomic import under
that lock, preserving all authored additions and older supplied topics missing
from the bundle. A later write failure rolls back articles and import marker.
When marker and stored checksums already match, apply is a true no-op, including
the marker timestamp. Successful apply returns `applied:true`, the reviewed
digest, `result` counts, updated `status`, `was_in_sync` and `in_sync:true`.

The bundled supplement packages (today `npcs`, the NPC articles; see the
OghmaManager README) are reviewed and applied with the primary package in the
same call and under the same lock and digest. Preview adds `supplement_plans`
(the native plan of each, by name, including `owned_elsewhere` and
`subject_unknown_topics`), and apply adds `supplement_results`. A supplement
with custom-only collisions, topics of another package or unknown subject
topics refuses the whole apply with 409. An unchanged supplement is left
alone, so its marker keeps its time. `status.supplements` lists the imported
supplements, and `in_sync` covers them too.

`in_sync` checks the package marker and stored row checksums; it is not an
independent recomputation/audit of every stored text field. This preserves the
native import contract. The package is fully validated on every explicit review
and apply; nothing imports on a page load, status read or gameplay request.
Routes enforce the listed methods, reject all query parameters/unknown fields,
retain the ordinary request-body limit and answer `no-store`. Missing/malformed
bundle errors do not expose paths or raw filesystem warnings.

CHIM's additive authored model remains intact. Donor replacement, factory
hiding/restoration, authored aliases/categories and dynamic quest entries are
explicit incompatible actions, as approved for this port; they are not silently
translated into additions. The native transfer contract follows below.

## Native authored Oghma transfer and recovery

GET `/oghma-custom-transfer/export` returns `{document,rows}`. `document` is a
complete `chim-oghma-custom` version 1 JSON string. Download it as text; do not
parse and reserialize it in browser code, which could round 64-bit provenance
numbers. Export includes native kinds, sources, provenance, text/tags, timestamp
instants with microseconds and current factory checksums. It never includes
supplied article text or the retired retrieval columns (`known_by_races`,
`known_by_factions`, `always_include`, `version_key`, `version_priority`).
Complete transfers refuse more than 5,000 saved rows or
16 MiB of stored/encoded data before returning any partial result.

POST `/oghma-custom-transfer/import/preview` accepts `{document}` with the raw
native file text. Native dry-run validation enforces existing kind, source,
text/tag, catalog and conflict rules without writing. Differing existing rows
refuse the whole import; compatible existing rows stay unchanged, including
their saved timestamps. No replacement, reclassification or source conversion is
introduced. The response returns normalized `document`, `preview_digest`,
inserted/unchanged counts, complete backup text, and review `items`. Missing row
timestamps are frozen into the reviewed document. Items expose `provenance_json`
as text and current timestamps for unchanged rows, avoiding precision loss and
making the native timestamp rule visible. Text trimming and tag canonicalization
are native behavior and are shown before apply.

POST `/oghma-custom-transfer/import` accepts that exact normalized `document`
and `preview_digest`. Under the native Oghma lock it rechecks the complete saved
authored state, precise catalog marker and reviewed input before invoking the
existing atomic importer. Changes return 409; later failures roll back all
inserts. The resulting complete set must remain exportable within transfer
limits. Unknown fields, NUL characters and integers outside native 64-bit
precision are refused instead of being silently discarded or rounded. The five
retired retrieval fields above are the exception: an older valid export that
still contains them imports its basic authored data, and the reviewed document
omits those fields.

POST `/oghma-custom-transfer/remove/preview` accepts `{operation:"one",topic}`
or `{operation:"all"}`. It returns the complete selected topics, count, native
backup text, a snapshot digest and full review `items` with `provenance_json`
strings. POST `/remove` with the same selection plus
`preview_digest` removes exactly that reviewed set atomically. An absent single
topic is 404; an empty all-selection is 409. Removal is refused unless the exact
backup currently passes native recovery validation. Download it before removing:
there is no server tombstone. Recovery uses the same reviewed native import,
retaining topic identity, kind, source, provenance and timestamp instants, while
refusing newer conflicting rows or incompatible catalog kinds. Supplied articles
and unrelated authored rows are preserved.

Routes enforce their listed methods, reject query parameters and answer
`no-store`. Native documents are capped at 16 MiB; the outer JSON request permits
33 MiB to carry escaped document text. File paths and arbitrary server files are
never accepted. Unsupported saved provenance refuses transfer/removal without
conversion. These endpoints preserve CHIM's additive model; donor whole-article
CSV replacement and other incompatible actions remain blocked. The authored
management page adapts these operations without reserializing document numbers.

### Dynamic Oghma appends and quest milestones

Control Panel → Dynamic Oghma reads the active playthrough's dynamic Oghma
appends and the quest milestones that caused them
([Dynamic Oghma](../../../managers/OghmaManager/README.md#dynamic-oghma)).
Reads are local or web-server authenticated.

| Route | Answer |
|---|---|
| `GET /api/v1/edit/oghma-updates?limit=1..100&offset&filter[status]=active\|suppressed\|pending&filter[topic]` | `{playthrough_id, items, has_more}`; each item: `update_id`, `topic`, the four text and tag values, `source`, `rule_id`, `status`, `gamets` and its `milestone` (`kind`, `plugin`, `form_id`, `editor_id`, `stage`, `log_entry`, `detected_by`) or null for a manual append. |
| `GET /api/v1/edit/oghma-updates/rumors?limit=1..100&offset&q&filter[status]=live,pending,suppressed,expired,lore&filter[source]&filter[severity]&filter[hold]` | `{playthrough_id, now_gamets, items, total, has_more, summary}`: rumors, one per happening, newest first. `filter[status]` is a comma list (none: every state); `source` a trigger (`death`, `crime`, `group_deaths`, `daily_scan`, `manual_rumor`, ...); `hold` a hold tag. Each item: `happening`, `update_ids`, `articles` (`update_id`, `topic`, `status`), `text`, `source`, `by_hand`, `state`, `gamets`, `expires_gamets`, `witnesses`, `reason`, `judge`, `reach` (`step`, `tags`, `gamets` when reached or `due_gamets`, null until the verdict), `next` and `renewals`. `summary`: `states` (counts), `today` (counts by source) and `sources`. |
| `GET /api/v1/edit/oghma-updates/milestones?limit&offset` | `{playthrough_id, items, has_more}`; each item: `milestone_id`, `kind`, form, `editor_id`, `stage`, `log_entry`, `gamets`, `detected_by` and `appends` (how many it caused). |
| `POST /api/v1/edit/oghma-updates/<id>/suppress` and `/restore` | `{update_id, status}`; needs `X-Chim-Request: oghma-updates`, a same-origin JSON body (`{}`), and an append of the active playthrough (404 otherwise). |

| `POST /api/v1/edit/oghma-updates/manual` `{topic, basic_text?, basic_tags?, advanced_text?, advanced_tags?}` | 201 `{update_id}`: one fact appended by hand for the active playthrough; 404 with no active playthrough. |
| `POST /api/v1/edit/oghma-updates/rumor` `{where, type?, text, lifetime_days?}` | 201 `{update_id}`: a rumor by hand, heard at once in one hold (`where`: a hold tag) or `everywhere`, for 1 to 365 game days (default 7); `type` is one short word (default `general`). 409 while Dynamic Oghma is off or in shadow mode; 404 with no active playthrough. |
| `POST /api/v1/edit/oghma-updates/<id>/extend` `{days}` | `{update_id, extended}`: a live rumor is told 1 to 365 more game days from now (a renewal; one per rumor and game day, an author's or a repeat's); `extended` is false when it already lives longer, has no lifetime or was renewed that day. 404 for an expired rumor; 409 while Dynamic Oghma is off or in shadow mode. |
| `GET /api/v1/edit/oghma-updates/rules?q&filter[source]=bundled\|override\|authored&filter[state]=applies\|off\|reached\|waiting&limit&offset` | `{items, total, has_more, version}`; each item: `id`, `source`, `status` (`active`, `disabled`, `invalid`, `conflict`), `reached`, `appended`, `rule`. |
| `POST /api/v1/edit/oghma-updates/rules` `{rule}` | `{rule, source, reapplied}`; 400 with the reason for a malformed rule, an unknown topic or a repeated trigger. |
| `POST /api/v1/edit/oghma-updates/rules/<rule id>/disable` and `/enable` | `{id, status, reapplied}`. |
| `DELETE /api/v1/edit/oghma-updates/rules/<rule id>` | `{id, reverted_to, reapplied}`: deletes an authored rule or override. |
| `GET /api/v1/edit/oghma-updates/rules/choices` | What the rule form offers to pick from: `{topics: [string], quests: [{plugin, form_id, editor_id, stages}], actors: [{plugin, form_id, editor_id}], holds: [{plugin, form_id, editor_id, initial}]}`. Read only, no options. |
| `GET /api/v1/edit/oghma-updates/rules/export` | `{format: "chim-oghma-update-rules", format_version, package, rules: [{rule, status}]}`. |
| `POST /api/v1/edit/oghma-updates/rules/import` `{document, preview}` | Checks an exported file, a `rules.json` or a list of rules; `preview: true` only reports `{added, replaced, overrides, disabled}`, otherwise stores all or none and adds `reapplied`. |

Writes need `X-Chim-Request: oghma-updates` and a same-origin JSON body
(`{}` for `DELETE`). No route edits an append's text or tags, and none
deletes one; loading an earlier save removes later game-made appends and keeps facts added by hand. The bundled rule
package is never changed by these routes. With no active playthrough the lists are
empty and `playthrough_id` is null.

### Read-only legacy Oghma conversion

POST `/edit/oghma-legacy-review` accepts only `{format:"json"|"csv",document:string}`.
The complete UTF-8 file is limited to 64 MiB and 20,000 rows, matching the native
legacy sorter. JSON is a row list or an object with a `rows` list. CSV requires
unique named columns `topic`, `topic_desc`, `knowledge_class`, `topic_desc_basic`
and `knowledge_class_basic`; optional columns are `aliases`, `tags`, `category`
and `retrieval_phrases`. Quoted multiline fields and UTF-8 BOM are supported.
Unknown/positional columns, malformed quoting, ragged rows, NUL and numeric
integers outside PHP's 64-bit range are refused instead of guessed or rounded.

The response has `converted:true`, native `summary`, `catalog_version`, and two
opaque JSON strings: `document` (compatible native additions) and
`review_document` (complete unsupported/ambiguous rows with reasons). Metadata
changes are explicitly sent to review, including when text was also appended.
Identical supplied metadata is accepted; no alias/category/keyword override is
created. Native duplicate-topic, rewrite and removed-tag review rules remain.

`native_import_within_limits` reports whether the complete additions document
fits the existing 5,000-row/16-MiB import limits. An oversized conversion is
returned intact, never silently split or truncated. Conversion does not check
current database conflicts and never imports anything. A later apply must use
the existing `/oghma-custom-transfer/import/preview` and reviewed import contract.
The endpoint accepts POST only, rejects query/path arguments and sends no-store.
The authored management page provides explicit conversion/download and subsequent
native-import review controls. Browser acceptance remains pending.

### Recorded detected plugins

GET `/edit/load-order/status` returns `scope:"server_latest_manifest"`,
`total` (rows with nonempty recorded FormID prefixes) and `retained` (stored rows
without an active prefix). It accepts no query arguments. This is server-wide
latest recorded state, not a playthrough filter or proof of a running game.

GET `/edit/load-order?limit=50&offset=0` adds the bounded page, `limit` and
`offset`. Limits are 1–200 and offsets 0–1000000; other query options are refused.
Rows expose canonical/reported names, light flag, compile/light indices and
recorded prefix. Ordering follows the donor: full before light, then compile
index, small-file index and canonical name. Retained rows never enter the list.

Counts and page use one read-only repeatable PostgreSQL snapshot; SQLite is
also supported. Each page is a new snapshot, not an immutable export across
requests. All operations require GET and no-store; no manifest synchronization,
plugin write, activation, deletion or provider call is exposed. Existing plugin
identity/writer behavior and the generic entity editor are unchanged.

### Recorded location catalog

GET `/edit/location-catalog/status` returns `scope:"shared"`,
`playthrough_id:null` and the exact shared location count. Shared rows are game
or curated locations with no playthrough owner. Adding `?playthrough={uuid}`
includes that existing playthrough's player-created locations and returns
`scope:"playthrough_visible"` with its canonical UUID. Unknown UUIDs return 404;
empty/malformed scopes are refused rather than falling back to shared reads.

GET `/edit/location-catalog?playthrough={uuid}&limit=50&offset=0` adds one page.
The playthrough is optional for shared-only reads. Limits are 1–200, offsets
0–1000000; status accepts only playthrough and pages accept no other options.
Ownership predicates apply in SQL before counts and rows. Game/curated rows with
an owner and player rows without one are excluded. Each count/page uses a
read-only PostgreSQL snapshot or SQLite transaction, not an immutable export.

Rows have string `location_id`, name, kind, plugin/local `baseid` and ownership.
They sort by name and stable ID; names do not identify or deduplicate locations.
Game rows use stable plugin/local FormIDs; other rows use catalog IDs. Runtime
trace IDs, coordinates, marker resolution and cleared state are not projected.
GET/no-store only: no export, recomputation, authoring, travel or game RPC runs.

### Event type reference

GET `/edit/event-types/registry` returns `{items, total}`: every event type the
server accepts, core types in their fixed order then the enabled plugins'
types by name, each with `name`, `description`, `source`, `plugin_id`,
`recorded_by`, `stored`, `fields` (name, type, required, description, options),
`roles`, `visible_to`, `include_switch`, `included` and `lifetime_hours`. It is
read-only, takes no query options and is the same for every playthrough.

Context event lists also carry `_display.status`: `{state, reason}` with
`state` `stored`, `filtered` or `expired`, worked out from the global settings.

### Recorded event-type breakdown

GET `/edit/event-types?playthrough={uuid}&limit=50&offset=0` groups all recorded
`core_context_event` rows for one existing playthrough. A canonical lowercase
UUID is required; missing or malformed scope is 400, unknown scope is 404.
No active-playthrough or shared fallback is used. Limits are 1–200, offsets
0–1000000; all other query options and child paths are refused.

The response contains `scope:"playthrough"`, `playthrough_id`, `total_events`
(all events), `total` (distinct type groups), `limit`, `offset`, and `items`
with exact recorded `event_type` and integer `event_count`. Groups sort by count
descending, then type ascending. Counts and page share one read-only repeatable
PostgreSQL snapshot, or a SQLite transaction. Later pages are fresh snapshots.
Empty timelines return zero totals and an empty page. Payloads are never read.

This is GET/no-store only and does not change event recording, taxonomy, schema,
or workers. It does not equate event types with diary entries, summaries,
distinct books, successful requests or confirmed spoken lines. Home opens the
bounded group reader only when the user chooses Event Types.

### Recorded LLM request outcomes

GET `/edit/request-outcomes` accepts no query options or child paths. It returns
`scope:"server_recorded_requests"`, a precise UTC creation-time cutoff `as_of`,
and four `periods`: `24h`, `72h`, `1w`, `lifetime`. Each has an inclusive `from`
(null for lifetime), `total`, `completed`, `failed`, `cancelled`, `running`,
and `unknown`. All statuses enter the total; unrecognized statuses are collapsed
into the bounded unknown bucket without exposing their stored strings.

All periods share one read-only repeatable PostgreSQL snapshot or SQLite
transaction and one UTC anchor. Only requests created at or before the cutoff
are included, with inclusive lower boundaries. The request creation-time index
is available for recent periods; lifetime requires counting all recorded rows.
The adapter reads only creation time and status, never prompts, response bodies,
cost, usage or connector configuration. GET/no-store only; no runtime writes.

The log has no playthrough identity. Counts are server-wide recorded outcomes,
not a selected-playthrough success rate. Completed means the recorder observed
a completed stream without its recorded error; it does not prove gameplay
success. Running records may be stale, and unrecorded requests cannot be counted.
Home cycles the four cached periods with an explicit fresh-count action and no
polling. Empty periods have no success percentage.

### Recorded LLM costs

GET `/edit/cost-breakdown?period=day&date=2026-11-27` reads one server-wide
UTC day or Monday-to-Sunday week by request creation time. The default is
`day` and today's UTC date. A weekly date can be any day in that week.
The response includes `period`, `start`, `end_exclusive`, `timezone`,
`request_count`, `missing_cost_count`, `zero_cost_count`, `currency` set to
`USD`, `total_amount` as a decimal string or null, and `totals`. Each group
has `purpose` (null for unspecified), `amount` as a decimal string, and
`request_count` for the requests with recorded costs in that group.

The report treats all finite recorded amounts as USD. If there are no recorded
costs, `total_amount` is null. A recorded zero is included in the total and
counted separately from missing costs. The route requires local or web-server
authenticated access and sends `Cache-Control: no-store`.

### Recorded dialogue word frequencies

GET `/edit/dialogue-words?playthrough={uuid}` requires one existing canonical
lowercase playthrough UUID. All other query options, child paths and writes are
refused. Missing/malformed scope is 400; unknown scope is 404 without fallback.

The complete newest 10000 `dialogue`, `ambient_dialogue` and `menu_dialogue`
records are selected by recorded UTC descending, ID ascending for ties, before
reading their structured `payload.text`. All delivery states are included;
recorded dialogue is not a claim of confirmed speech. Counts and sample share
one read-only repeatable PostgreSQL snapshot or SQLite transaction. Speakers,
other payload fields, foreign timelines and other event types are excluded.

The donor's English stop words, ASCII lowercase/punctuation/apostrophe rules,
parenthetical removal and greater-than-two-byte token rule are preserved. Native
speakers are separate fields, so a legacy colon-prefix removal is not applied
to dialogue text. Non-English analysis is not implied by these donor rules.
Words sort by count descending, then exact text ascending for deterministic ties.

The response has `scope:"playthrough_recorded_dialogue"`, `playthrough_id`,
`sample_limit:10000`, `sampled_lines`, `sample_bytes`, `counted_words`,
`distinct_words` and at most 100 `items` with string `text` and integer `count`.
Raw dialogue never enters the response. An empty sample returns explicit zeros
and an empty word list. No client-selected sample size, offset or silent cap on
the number of sampled lines is supported.

The reader preflights the full sample before transferring text. Missing/non-text
lines or more than 8 MiB of sample text return 409. Tokens longer than 256 bytes
or more than 100000 distinct eligible words also return 409 without partial
counts. These bounds refuse the whole aggregate, never silently shrink it.
No schema, dialogue recorder, worker, provider or embedding changes. Home renders
the frequencies locally as an SVG cloud with a complete count table; resize
does not fetch or process dialogue again.

### Guarded NPC favorite choice

PATCH `/edit/npc/{character_id}/favorite` takes exactly
`{"favorite":true,"expected":false}` with strict booleans and a canonical
positive character ID through 2147483647. No query options or child paths are
accepted; all other methods are 405. Responses are no-store.

A single conditional UPDATE compares the current 0/1 flag and changes only
`npc_favorite`. Success returns `{"item":{"character_id":1,"npc_favorite":1},
"changed":true}`. A matching unchanged choice returns changed:false without
rewriting the row. Missing NPCs are 404; a stale/nonbinary stored flag is 409
with instructions to refresh. No NPC is created, and lock/profile/bio/history
fields are not submitted or changed. Locked NPCs may be favorited, matching the
donor. The route preserves the existing editing API access boundary.

The server also favorites an NPC once, the first time a game event lists it in
the party (see `managers/ContextManager/README.md`). `core_npc.party_favorited`
records that and is not shown or written through the editor, so an un-star here
is kept.

This guards the current flag value, not a full NPC revision or every intervening
change. Generic NPC writes remain available under their existing contract.
Unexpected failures use a fixed logging marker and a generic error. Do not
automatically retry an unknown write outcome. The DAO refuses an enclosing
caller transaction rather than report an uncommitted card write as complete.
The card control sends only explicit typed intent/expectation, verifies the
reply, and blocks stale/unknown outcomes until a full reload. It updates the
confirmed flag in place; Reload NPCs refreshes ordering and filters.

### Pronunciation catalog and draft text preview

`GET /edit/pronunciations` returns the native `defaults` list (source, spoken,
enabled) and `limits` (rules, source_characters, spoken_characters, text_bytes).
These are the dictionary's fixed built-ins and constants, not saved settings.

`POST /edit/pronunciations/preview` accepts exactly:

```json
{"rules":[{"source":"Jarl","spoken":"Chief","enabled":true}],"defaults":true,"text":"Jarl"}
```

It returns `{"text":"Chief","changed":true}` using the existing native matcher.
Rules use the same normalizer as persistent settings; omitted per-rule enabled
means true. Unknown keys, scoped donor access fields, duplicate normalized terms,
invalid types/UTF-8, excess rules/length and input over 65536 bytes are refused
with 400. Empty text is allowed. Neither route accepts query options; unknown
paths return 404 and unsupported methods return 405. Responses use no-store.

Preview reads no stored rules and writes no configuration. It makes no voice,
provider, audio-cache or sample call. Save remains the existing guarded one-key
config PATCH; audition of saved global rules remains in TTS Studio. Draft audio
and scoped pronunciation are not supplied by these routes.

Native output-overflow fallback is preserved: when replacements would exceed
65536 bytes, the original text is returned with changed:false. That value means
no output change, not proof that no rule matched. Unexpected failures log only
a fixed pronunciation marker and exception class.

## Event-calendar month counts

GET `/edit/event-calendar?playthrough={uuid}&clock=utc&month=2026-11`, or use
`clock=game&day=0`, reads one month of happened observations without payloads.
Supply an exact existing lowercase playthrough UUID. UTC months support years
0001–9998; game day is a canonical nonnegative integer bounded before timestamp
overflow. No active/default fallback. Unknown scope is 404; invalid keys/windows
are 400; only GET is supported and responses are no-store.

The response contains every day (at most 31), counts and explicit time bounds.
Pre-epoch game dates are unavailable/null, not empty observed history. Pending/
cancelled dialogue, memory recalls and unknown types are excluded. This is a
read prerequisite, not Adventure's narrated day view, export or Diaries.

Days with events: GET /api/v1/edit/event-calendar/days?playthrough={uuid}&clock=game|utc lists the most recent days that have happened observations, newest first, for the Adventure journal. Optional `limit` (1–100, default 60) and `before` (a game day, or a UTC date YYYY-MM-DD) page back; `after` (same forms, not with `before`) instead lists the next days after it, oldest first, so the journal can step to the following day. Each day has `game_day` and its Tamrielic `label` (game clock) or `date` (UTC), plus `events` and `quests` (quest objectives shown) counts; `more` says whether earlier days exist. The selection matches month counts. It is one grouped read in a read-only snapshot; unknown scope is 404 and invalid arguments are 400.

Calendar day records: GET /api/v1/edit/event-calendar/day requires explicit playthrough plus clock=utc and date=YYYY-MM-DD, or clock=game and day=0. Optional limit (1–100, default 50) and offset (0–1000000, default 0) bound the page. Selection matches month counts. IDs/game times are strings. Stored narrative previews are capped at 4000 Unicode characters with text_length/text_truncated; no other payload is exposed.

Day records also return `label_source=current_catalog`, `location_id` (string or null),
`location_name` (string or null), and `location_name_truncated`. A location name is
available only for shared locations or locations belonging to the selected playthrough.
`people_available` distinguishes a recorded JSON list from an unavailable/malformed list.
`people_count`, `people_truncated` and `people` describe the first 12 entries, preserving
order and unresolved entries. Each preview includes `character_id` (exact string or null),
`player`, `role`, `role_truncated`, `name` and `name_truncated`. Names are current catalog
labels, not historical snapshots. Name previews stop at 255 Unicode characters, roles at
64. Runtime reference IDs and arbitrary participant metadata are not projected.

Day records also include `game_clock` (the existing native clock's date, time,
period; null for negative legacy game ticks) and `recorded_at_utc` (UTC ISO time
with six fractional digits, or null when the stored timestamp is unreadable).
Original `gamets`, `gametm` and `recorded_at` remain unchanged. The Adventure page
shows the readable labels and keeps raw values in a details control. CSV uses
the same projection and still refuses a complete file with unreadable audit time.

### Adventure CSV exports

`GET /api/v1/edit/event-calendar/export?playthrough=<uuid>&clock=utc&range=day&date=2026-11-01`
exports that exact UTC day. Use `clock=game&range=day&day=0` for native game day
zero. `range=all` exports every eligible record in the explicit timeline and
accepts only `playthrough`, `clock` and `range`; clock controls stable ordering.
There is no active/latest-date fallback and no paging/search options. Day
validation and happened-event selection are shared with the calendar readers.

The UTF-8 BOM CSV uses CRLF records and full stored narrative, all participant
identities/roles, current catalog names, location identity/permitted name,
microsecond UTC time and the existing native game clock. The `people` cell is
JSON; unavailable lists and unresolved references remain explicit. Other payload
or participant metadata is excluded. Unlike display previews, export fields are
not shortened. Negative raw game times, if present in an all-range legacy row,
are retained with blank derived game date/time. Unreadable stored timestamps or
invalid UTF-8 refuse the whole file.

Each data row carries timeline, clock, range/value, selection and label provenance.
IDs and game times are exact strings in the CSV; import numeric identifiers as
text in spreadsheets. Formula-like cells (including leading whitespace before
`=`, `+`, `-`, `@`), leading tabs/newlines and existing leading apostrophes receive
one extra apostrophe. Plain numbers (`-?digits[.digits]`), such as negative game times,
are written unchanged. Remove exactly one leading apostrophe to recover the
original cell. JSON participant values are preserved inside their JSON cell.

One own read-only snapshot supplies scope, count, complete rows and labels. It
closes before file transfer. Limits are 5000 events, 10000 participant entries,
8 MiB combined stored source/current-label bytes, and 16 MiB serialized CSV.
Label bytes count unique resolved names; repeated names still count each time
in the serialized-file limit. PostgreSQL source bytes use its JSON text
representation; SQLite uses stored JSON bytes. Oversized requests return 409
with no attachment; no partial file is labeled complete. All-range size refusals
can often be narrowed to one day. No background job or persistent asset is made.

The complete file is validated in a private temporary stream before attachment
headers, with at most 1 MiB in that stream's memory buffer. Successful responses
include `Content-Length`, `X-CHIM-Export-Events`, `X-CHIM-Export-Types`, no-store
and nosniff. Empty selections produce a header-only CSV. Validation, path,
method, missing-scope and budget failures retain 400/404/405/409; unexpected
generation failures use fixed 500 JSON with no attachment. A failed transfer
after headers logs a fixed marker and never appends JSON to the CSV.

Roleplay offers Current Day and Entire Adventure Log links to these native
downloads. Browser transfer/keyboard/layout acceptance is separate from API and
simulated DOM checks.

## AI Quest Manager

The local, current-playthrough authoring API uses `/edit/quest-authoring`. GET
returns the current playthrough ID, registered NPC choices, saved latest
revisions and generation availability. A playthrough must be active before
writing. All POST operations require JSON and the same-origin
`X-Chim-Request: quest-authoring` marker.

- `/generate` takes `playthrough_id`, `prompt` and `character_ids`. It runs
  one request on the dedicated Quest Creation connector and returns a
  validated definition for review. Generation saves nothing.
- `/draft` takes `playthrough_id` and `definition`. For a new draft,
  send a UUID `request_id` and use the same ID to retry that request. To
  edit a draft, send its `quest_id` and current `revision`. Each changed save
  creates a revision, and saving has no gameplay effect.
- `/activate` takes `playthrough_id`, `quest_id` and the latest saved
  `revision`. Activation records that revision for use by the quest engine.
  Repeating an activation of the same revision returns the active revision.
  An active revision stays immutable. Activation persists across reloads of
  the same playthrough. In-game progression is a separate operation.

Stopping is game-facing, not part of this browser route: the game sends
`POST /api/v1/quests/ai-stop` with
`{"type": "ai_quest.stop", "playthrough_id", "session_id", "scope"}`, where
`scope` is `"stop"` (plus `quest_id`, one quest) or `"clear"` (every activated
quest of the playthrough). It is accepted only for the active playthrough's
current load session (`409 inactive_playthrough` / `inactive_session`) and
answers `200 {"playthrough_id", "scope", "stopped_count", "stopped": [{"quest_id",
"revision"}]}`; stopping nothing answers an empty list. Only activations are
removed: drafts and revisions stay here and can be edited and activated
again. Like activation, a stop is not rewound by loading an earlier save.

Vanilla quest decisions are game-facing as well: after an NPC's reply to the
player has played, the game sends `POST /api/v1/quests/vanilla-decide` with
`{"type": "vanilla_quest.decide", "version": 1, "playthrough_id",
"session_id", "message_id", "speaker", "options"}`, the quest lines its own
dialogue menu would offer that NPC (the contract is documented in
`managers/QuestEngine/VanillaQuestDecisionRequest.php`). The server reads the
exchange from its own records, asks the Quest Engine's decision connector once and
stores one decision per played reply in `core_vanilla_quest_decision`. The
switches are the global settings `quest.vanilla.enabled` (on by default) and
`quest.vanilla.shadow` (on by default: decisions are only logged); the block
and allow rules are rows of `core_vanilla_quest_rule`, edited in the table. Once the
game has dispatched a live run, it sends `POST /api/v1/quests/vanilla-ran` with
`{"type": "vanilla_quest.ran", "version": 1, "playthrough_id", "session_id",
"message_id", "action_id"}`; the decision's `ran_at` is set, and only such runs count
against `quest.vanilla.max_runs_per_hour`. A cancelled, refused or replaced run
is never reported and does not count.

A version 1 definition includes `version: 1`, `title`, `briefing` and one to
eight ordered `steps`. Each step has a unique slug `id`, `objective`, and a
`trigger` object with `type: "dialogue_intent"`, the integer `character_id`
of a registered NPC and `intent` text. Only these fields are accepted, plus
an optional `cast`: a list of at most eight distinct `character_id`s of
registered NPCs that the author gives the quest's Current Quest section. Only
`/draft` accepts it. The server stores the list sorted and drops an empty one,
so a definition without a cast is stored, replayed and returned exactly as
before. `/generate` refuses an answer that contains a cast
(`422 invalid_generated_definition`). The NPCs chosen for generation and the
NPC of a step are never cast automatically. Save and activation require every
cast NPC to be registered (`400 unknown_character`). The cast is kept out of
the revision's `character_ids`, so quest progression and its reads are
unchanged.

While a revision is active and the game reports it as not complete, each cast
NPC gets one `current_quest` section with the quest's title and briefing. The
NPC gets it only when answering the player's ordinary typed or spoken line
addressed directly to it. An active quest
cannot gain a cast, because its revision is locked; stop it from the game
first (below), then edit and activate the new revision.

A definition may also carry optional `topics`, on the same terms as `cast`
(only `/draft` accepts them, `/generate` refuses them). This is
HerikaServer's quest topics, each with one giver and its info: a list of at
most eight `{name, character_id, info}` objects in the author's order. `name`
is one line of at most 80 characters; names may repeat, as the donor told
topics apart by ref and the same named topic may go to different NPCs.
`character_id` must be in the definition's own `cast`, so topics need an
explicit cast, and the editor leaves a new topic's giver unchosen even when
the cast has one NPC. `info` is nonblank text of at most 500 characters. An empty
list is dropped, so a definition without topics keeps its earlier shape. The
whole definition must still fit in 32 KiB. The editor refuses to remove a
cast NPC while a topic names them as giver and says which topics to change.
While the revision is active and not complete, only the giver gets those
topics, in one `quest_topics` section on the same direct turns as
`current_quest`. Topics never reach the briefing, other cast NPCs, the
narrator, objective hints or draft generation.

A step may carry optional `assets`: at most three things the game places or
gives when that step becomes current, at most eight per quest, each with a
slug `id` unique in the quest. `{"id","kind":"npc","template","name"}` places a
named NPC near the player; `{"id","kind":"item","item","count","delivery"}`,
with an optional `name`, gives (`"give"`) or drops nearby (`"place"`) an item;
`{"id","kind":"letter","title","text","delivery"}` gives or places a letter the
player can read (title one line of at most 80 characters, text at most 1500).
`template` and `item` are keys of `managers/QuestAuthoring/QuestAssetCatalog.php`,
never FormIDs; a placed or named item has a count of 1, gold at most 1000,
other items at most 20. Unlike `cast` and `topics`, `/generate` may return
assets, and the generation prompt lists the catalog. The editor shows a step's
assets and can remove them, but does not edit them. An empty list is dropped.
The `quest-assets` worker (`managers/QuestEngine/QuestAssetSync.php`) sends each
activated quest's assets to the game once per load session
(`ai_quest.assets.sync`) together with the list of activated quests
(`ai_quest.assets.retain`); activation and a game stop wake it. The game places
the current step's assets, places the next step's when a step advances, and
deletes a quest's world objects when it completes or is stopped. Given items
and letters stay with the player.
Authoring leaves Skyrim's quest journal and private objective observations
alone. In Global Connectors, Quest Creation is on by default and uses the
large tasks model unless it has its own. Manual drafting, saving and activation
remain available.
A playthrough can hold up to 64 quests and 32 active revisions, with up to
50 revisions saved per quest.

### Server diagnostics

`GET /api/v1/edit/server-logs?discover=1` lists the fixed views. The journal is
written once at `/var/log/chim-diagnostics/events.jsonl`. Each event belongs to
one named view. Startup, notifier and workers appear in `service.log`. Delivery
and recorded game receipts appear in `output_to_plugin.log`. Model, speech
recognition and vision events appear in `output_from_llm.log`, `stt.log`, and
`vision.log`. The remaining core events appear in `chim.log`. `server` lists every
journal event. The service-owned PHP and Apache views can be missing independently.
They show each entry's message text after `LogRedactor` removes credentials
(key/value and JSON pairs with credential-like names, Authorization and Bearer
values, URL user info, secret query values, provider key shapes and JWTs).
PHP stack-trace lines are attached to their entry as `detail`. Redaction runs
before filtering, so a search cannot probe for a secret.

`?sources=a,b,...` (up to 8 distinct sources) reads several in one answer,
`{"sources": {id: page | {"error": reason}}}`, with the same filters for each.
`c_<source>=<cursor>` or `t_<source>=<tail>` continues one source; when any is
given, only those sources are read. The page's All logs view uses it.

A read returns at most `limit` rows (1-500, default 200) from at most 512 KiB.
`severity` takes one level or a comma list. `q` (up to 80 characters) matches the
event, reason, message, detail, component and IDs. `since=<Y-m-d\TH:i:sZ>` ends
the read at older entries. Each first page carries a `tail` token. Then
`?source=<view>&after=<tail>` returns only the entries appended to the current
file since that read (same bounds, `gap: true` when some were skipped, 409 after a
rotation), which the page uses for live mode.

LLM, TTS, STT and vision failures carry `connector_id` when known. Suppression and
recovery are kept per connector: one connector's outage neither hides nor closes
another's, and a recovery that names no connector closes the failure for all of them.
TTS failures are journaled from `open()`/`process()`, so NPC dialogue speech is covered.
Other journal events: `llm.failover` (warn, the backup connector was tried),
`notify.stopped` and `notify.rpc_timeout` (closed by `notify.recovered`), `worker.failed`
for workers run outside the supervisor (cron), and `db.unavailable` when an API request
dies on a lost database connection. The `notify-server` and `worker-supervisor` runtime
views read `notify-server.out` and `worker-supervisor.out`. The runtime views read the
folder of PHP's `error_log` when it is an absolute `php-errors.log` path, else
`/opt/chim-runtime/log`, or the installation's `log/` folder when that folder is absent, as on a
DwemerDistro install (`RuntimeLogRecord::directory()`), so a second runtime on one
machine reads its own logs. The plugin Logs view reads the same folder.

Use `?source=server&id=<id>` to trace an entire correlation ID in one journal
scan. Existing severity, component, search and Older cursor behavior applies.
`GET /api/v1/edit/server-logs/assist` answers `{"available", "connector"}`.
`POST` with JSON `{"question", "history"?, "pinned"?, "source"?}` runs the Diagnose
assistant (`Chim\Lib\ServerLogAssistant`). The question is up to 2,000 characters,
with up to 8 earlier turns of 3,000 and up to 8 pinned lines of 1,500. The body is
at most 64 KiB, and the request must be `application/json` (otherwise 415).
It uses the large background model, else the default background model
(Settings > Models); the browser never chooses a connector or sends a key.
Each round the model asks for one read-only `ServerLogTools` tool (`overview`,
`read_log`, `trace_id`, `recent_llm_requests`, `llm_request`) or answers, with at
most six tool calls. Tool output, pinned lines and the answer are redacted, and
log text is marked as untrusted data in the prompt. One question runs at a time
(409 `busy`). 409 `no_connector` means no usable model is set; 502
`assistant_unavailable` means the model failed. Each round is an ordinary LLM
request with purpose `server_logs.assist`, so it appears in Request Logs.

Use `?export=1` or `php bin/chim-diagnostics.php export` to generate the same
bounded JSON snapshot. Optional `id` or `--id=<id>` limits it to matching journal
entries. Runtime views stay summary-only in the export: their message text is
not included. The manifest reports schema version, server build, range in UTC,
per-file counts, unavailable sources and whether older entries were left out.
File values are newline-delimited JSON strings. No web server or database is
needed for the CLI. Run it under the configured log-reading runtime account.
Use Request Logs for model request or response content.
The DwemerDistro integrations use the default www-data runtime account.
Sites with a different runtime user can run the offline exporter directly
under that user.
