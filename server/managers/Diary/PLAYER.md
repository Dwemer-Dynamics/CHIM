# Player diary

`PlayerDiaries` writes private, first-person diary entries for the player's
character: by hand from the page (manual), or after the game reports a
completed sleep or wait (automatic). It follows the HerikaServer player diary
(`lib/dynamic_update_util.php`, `processor/comm.php` waitstart, goodnight and
manual_player) with stricter consent, and is separate from the requested NPC
diary in [`README.md`](./README.md). Settings and manual entries are available
from the Player page. Automatic entries depend on the shared completed
time-skip worker receiving an event with a verified game load session.

## Switches

One row per playthrough in `core_player_diary_setting`. A playthrough
without a row, including every new one, has every switch off and no consent.

| Field | Donor | Meaning |
|---|---|---|
| `enabled` | master switch | The Player diary as a whole. Manual entries need it, and so do automatic ones. |
| `after_sleep` | automatic | Enables automatic entries after sleeping and permits the wait switch below. |
| `after_wait` | wait | Also writes after a completed wait when automatic entries are enabled. |
| `standing_consent` | (none) | The fingerprint the player allowed for automatic entries, or null. |
| `revision` | (none) | Moves on with every change; a save names the revision it read. |

Automatic entries need `enabled`, `after_sleep` and current standing consent.
A wait also needs `after_wait`. The grant must already be in place when the completed skip is recorded. As in the donor, an automatic entry is skipped for 120
seconds after the last automatic entry of the playthrough was stored. A
failed call does not start that wait. Manual entries do not wait.

Settings belong to the playthrough, like the player background, not to a
save. Loading or saving never changes them, and switching to another
playthrough and back keeps each one's own. They are read and saved only
while the page's playthrough is the loaded one, and a playthrough's row
goes when the playthrough is deleted. Existing Player settings (`player.*` in
ConfigManager, the player background and speech style) are read only, never
written.

## Who writes and with which connector

The author is always the player's character, named by `PlayerName` (the
`player_name` setting, or "Player"). The player uses the global diary model
(`diary.connector_id`), then the large background model. Without either, a request gets
`no_diary_connector`. No NPC profile or dialogue connector is used. A connector `LLMWrapper::forDialogue()` would refuse gets
`connector_unusable` before any call.

## Which sources are sent

Source policy `player-diary.policy.v1`. The settings read shows it word for
word (`PlayerDiaries::SOURCE_CATEGORIES` and `NOT_SENT`):

- **Player name.** From the server configuration.
- **Player background and speech style.** As the player wrote them for this
  playthrough, cut to 2000 and 500 characters.
- **Player dialogue.** `core_context_event` rows of the active playthrough
  that are `event_type = 'dialogue'`, `dialogue_status = 'spoken'` and
  `speech_confirmation = 'confirmed'`, and are one of the following:
  - The player's own line (`reason = 'player_input'`, `input_mode` standard
    or voice) to exactly one NPC.
  - One NPC's played reply (`reason = 'played'`, positive `message_id`) to
    the player.

  These are the checks of `PrismaHistoryReadDAO::publicItem()`. Only known
  keys are allowed, `visibility` must be absent or `public`, and `source`
  must be absent or `companion_comment`. The NPC must still exist and is
  named by its `canonical_name`. A reply may carry its kept translation, but
  only the original text is sent.

  The 200 newest candidate rows are checked and the 30 newest that qualify
  are kept, each cut to 600 characters and at most 9000 in all. They are
  sent oldest first. An automatic entry only reads lines at or before the
  time skip's game time.
- **Time skip.** Automatic entries only. The cause (sleep or wait) and the
  rounded hours.

Nothing else is read or sent. That excludes:

- Lines between NPCs and lines only an NPC heard.
- Private, interrupted, assumed or Rechat-prefetched lines.
- Menu and ambient dialogue.
- Other event types. Player-visible events beyond the player's own
  conversations have no strict visibility proof yet, so they are left out
  (fail closed).
- Memories, NPC diaries, Background Life output, plugin output and other
  playthroughs.

## Consent

- **Manual.** `player-diary/preview` returns every source and the destination
  (connector label and host only, never path, query or credentials). It
  also returns `source_fingerprint`: a SHA-256 of the source digest, the
  optional profile ID, the connector's full stored destination (ID, label,
  driver, URL, model, provider preference, API badge ID) and the settings
  revision.

  `player-diary/request` needs `consent: true` and that fingerprint. It reads
  everything again and refuses with `stale_source` when anything changed:
  a new line, a background edit, another connector or a settings change. The
  provider is built from the very connector object that was compared.
- **Standing (automatic).** The settings read returns `consent_fingerprint`.
  This is a SHA-256 of the source policy version, its categories, its
  "not sent" list, its limits, the playthrough ID, the optional profile ID
  and the full stored destination. To grant it, the page saves
  `standing_consent: true` with that fingerprint. A fingerprint that no
  longer matches gets `stale_consent`. Saving `standing_consent: false`
  revokes it, and `"keep"` leaves it exactly as stored while the switches
  change.

  When the destination or the policy changes later, the stored consent
  stops matching. Automatic entries are then skipped (`consent_stale`)
  until the player grants it again, and the read shows
  `standing_consent.current: false`.

## Revocation of calls that are out

Every claim records the settings revision it was allowed under.

- A settings save that changes anything moves the playthrough's revision
  on. In the same transaction it deletes every running claim of that
  playthrough and marks its receipt `revoked`.
- The call checks its claim at most once a second while it reads the
  provider's answer (`LLMRequest::cancelWhen`), and stops when the claim
  is gone.
- The store re-reads the settings (`FOR SHARE`) and the destination, and
  only updates a running row with that revision. So a late reply is never
  kept after the consent, a switch or the connector changed.

A settings save and a store take the settings row before the diary rows, so
they cannot deadlock.

## One call per trigger: entries and receipts

- `core_player_diary` holds entries, keyed by playthrough and `scope_key`:
  - `manual:<source digest>`: the same sources never cost a second call.
  - `time.skip:<event ID>`: one entry per completed sleep or wait.
- `core_player_diary_receipt` records how each trigger ended, keyed by
  playthrough and its own `scope_key`:
  - `operation:<operation_id>` for a page request.
  - `time.skip:<event ID>` for an automatic trigger, with its `request_id`.

  Outcomes are `running`, `written`, `existing`, `skipped` (with a fixed
  reason), `failed` or `revoked`.

A trigger with a receipt is never handled again: the dispatcher's replay of
the same event answers `duplicate`, and a page's repeated `operation_id`
returns its entry or `operation_reused`. A failed or revoked automatic
trigger is not retried. A manual one may be asked for again with a new
operation ID.

One request per playthrough runs at a time, under a non-blocking file lock
`cache/player-diary-<playthrough>.lock`; another gets `busy`. A running claim
found while holding the lock belongs to a request that died. It is removed,
and its receipt becomes `failed`/`abandoned`.

## Saves and loads

Sources, connector, settings and the existing entry are read inside
`Playthrough::captureWorkerControl()`. The claim and the text are stored
inside `Playthrough::withCurrentWorkerCapture()`. No transaction is open
during the provider call. A save, load or switch in between drops the work
(`stale_load`). The same sources give the same fingerprint after a save, so a
preview stays valid across a save. A load changes the load session, so the
page previews again.

Loading an earlier save deletes the events after the save point
(`PlaythroughDAO::discardEventsAfter()`). Entries go with them through their
foreign keys (`ON DELETE CASCADE`), so SaveState is not changed:

- `last_event_id` is the newest source by game time. For an automatic entry
  this is the time skip itself.
- `trigger_event_id` is the time skip.
- A receipt goes with its time skip and with its entry.

## Privacy of the call

Like every LLM request, the call is recorded in `core_llm_request_log`, prompt
and reply included. The request carries `omit_payload_logs: true`, so neither
reaches the driver's file log. Failures are logged by
exception class or fixed code only. Entries are stored only in
`core_player_diary`: never in `core_memory`, an NPC, an NPC diary or a
prompt.

A reply is refused (`provider_failed`, nothing stored) when it:

- is empty or not UTF-8;
- is longer than 4000 characters;
- was cut off at the token limit (700 tokens);
- holds control characters other than newline and tab.

## Browser routes

Handled by `api/v1/diary/player.php`. `api/index.php` answers these routes
before the plugin host is built. Every route is `POST` with a JSON object
of at most 512 bytes. It answers any browser that reaches the server and needs `SameOriginRequest` with
`X-Chim-Request: player-diary`. Refusals answer `{"error", "code"}` with
fixed text.

| Route | Body | Answer |
|---|---|---|
| `player-diary/preview` | `playthrough_id`, `session_id` | `sources`, `background`, `speech_style`, `player_name`, `connector_id`, `connector_label`, `connector_host`, `profile_id`, `source_fingerprint`, existing `entry` or null, `categories`, `limits`. No call. |
| `player-diary/request` | the same, with `source_fingerprint`, `operation_id` (a new UUID) and `consent: true` | `{"created": true\|false, "entry": {...}}` |
| `player-diary/entries` | `playthrough_id`, `session_id`, optional `limit` (1–20, default 10) | written entries of the loaded game, newest first |
| `player-diary/settings` | `playthrough_id`, `session_id` | switches, `revision`, `standing_consent` (`granted`, `current`, `granted_at`), `consent_fingerprint`, `connector`, `source_policy`, `automatic_cooldown_seconds` |
| `player-diary/settings/save` | `playthrough_id`, `session_id`, `revision`, `enabled`, `after_sleep`, `after_wait`, `standing_consent` (`true`, `false` or `"keep"`), and `consent_fingerprint` when granting | the settings, with `changed` |

Codes:

- **400:** `invalid_input`, `consent_required`.
- **403:** `forbidden`, `invalid_origin`.
- **404:** `unknown_route`.
- **405:** `method_not_allowed`.
- **409:** `disabled`, `no_loaded_game`, `no_diary_connector`,
  `connector_unusable`, `no_sources`, `stale_source`, `stale_consent`,
  `stale_revision`, `busy`, `operation_reused`, `revoked`, `stale_load`.
- **411, 413:** `length_required`, `too_large`.
- **502:** `provider_failed`.
- **503:** `unavailable`.

## Automatic trigger: the one entry point

The shared server code that admits a game's `time.skip` event calls, once,
after the event is stored and outside any transaction:

```php
(new \Chim\Managers\Diary\PlayerDiaries())->afterTimeSkip(
    int $contextEventId,   // the stored core_context_event ID of the time.skip
    string $playthroughId, // the playthrough the event was checked against
    string $sessionId,     // the validated load session of that playthrough
    string $requestId,     // the request UUID the game sent with the event
): array{outcome: string, reason: ?string, entry_id: ?int}
```

It runs every gate and makes at most one bounded provider call. Allow up to
2 minutes. Its only exception is `InvalidArgumentException` for a malformed
argument, apart from database failures. Run it from the shared completed
time-skip worker. If the writer reports `skipped/busy`, the worker can
retry that same job because the writer has made no provider call or receipt.

**Refused** (`refused`, no receipt) when the trigger cannot be trusted:

- `no_loaded_game`: not the active playthrough, or not its current load.
- `unknown_trigger`: one of the following:
  - the event is missing or in another playthrough;
  - it is not `time.skip`;
  - its stored request UUID or load session differs from the admitted identity;
  - its payload holds keys other than `cause`, `hours`, `interrupted` and
    `text`, or a cause other than sleep or wait, or hours out of range.
- `interrupted`.

**Skipped** (`skipped`, receipt kept):

- `disabled`, `no_diary_connector`, `no_consent`, `consent_stale`,
  `cooldown`.
- `busy`, without a receipt.

**Other outcomes:**

- `duplicate`: the event already has a receipt. `reason` is its earlier
  outcome.
- `written`, with `entry_id`.
- `failed`: `provider_failed`, `connector_unusable` or `unavailable`.
- `revoked`: `revoked` or `stale_load`. Nothing is stored either way.

## Tables

The release schema includes these tables. They are written only
by `PlayerDiaryDAO`'s SQL. Their Doctrine mappings are read-only:

- `core_player_diary_setting` (`AbstractPlayerDiarySetting`)
- `core_player_diary` (`AbstractPlayerDiary`)
- `core_player_diary_receipt` (`AbstractPlayerDiaryReceipt`)
