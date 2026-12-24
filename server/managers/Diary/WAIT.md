# Automatic NPC diaries after waiting

A completed and uninterrupted wait can request a diary from each eligible party NPC. The game sends the wait to `POST /api/v1/context/event` as a `time.skip` with `cause: "wait"`, `interrupted: false`, the elapsed game `hours`, the party's runtime IDs, its own UUID for the wait (`request_id`) and the load's `session_id`.

## Ingress

`WaitIngress` handles a `time.skip` sleep or wait that carries `session_id`. The router keeps that body from every request filter, because it carries the load's session, and refuses a plugin's replacement body that is one. `context/event.php` checks it before the `game.event.received` filter, the same way it checks quest objectives (`QuestObjectiveIngress`). Any address can queue a diary job (`LocalAccess::allows()`); the session check below decides. The session ID identifies the active load. Inside one short transaction holding the active playthrough row:

- the session must be the current load (`409 stale_session` otherwise, nothing stored);
- a `request_id` already stored returns that event's receipt again when it is the same delivery, and is refused as `409 request_id_conflict` otherwise;
- the wait is stored as an ordinary event with `context_metadata.session_id`;
- only when `interrupted` is `false` and `hours` is positive, one row is queued in `core_wait_diary_job`.

A sleep queued by this path can write only the [Player diary](PLAYER.md). A skip without `session_id` from an older client takes the ordinary path and queues no job. Plugin filters cannot create a load-identified skip. The request never calls a provider.

## Writing

The `wait-diary` worker (`workers/WaitDiary`, run by the supervisor) takes open jobs of the active playthrough, oldest first. Each job is one unit locked with `WorkerUnit::tryLock()`. `WaitDiaries::runJob()` checks again that the wait is a finished, natively identified wait of the current load. The authors are the party members the game named by runtime ID and the server resolved to a `core_npc` row, at most four. An unresolved actor, a bystander, the player or the narrator never writes. Each author makes at most one call per wait and only while its Auto Diary settings allow it. A job is closed with each author's outcome and never with entry text. A run that throws leaves the job open, and it is retried after 1, 2, 4… minutes. No transaction or row lock is held during a provider call. The settings and the load are checked before the call, every 0.25 s during it and when it is published. Turning a setting Off or loading during the call cancels it and keeps nothing.

Settings (ConfigManager), as the old server's `DIARY_COOLDOWN` and `DIARY_PROMPT`:

- `diary.cooldown_seconds` (default 120, 10 to 1200): real seconds between two attempts of one author. The attempt starts the cooldown even when it fails.
- `diary.history_events` (default 30, 5 to 60): how many of the author's newest history events since its last diary page it reads.
- `diary.prompt` (global or profile): the system text, with `#HERIKA_NAME#` and `#PLAYER_NAME#` filled in; a blank one is the default. The default no longer asks for the date and time (the book adds them); a stored copy of the former default, which did, is read as the current one.

Each author reads its own dialogue history, as the dialogue prompt would show it at the end of the skip (`ContextManager::recentHistory()`, lasting events only, idle actions left out): its own lines, what the player and other NPCs said where it was speaker, listener or present, and what happened around it. Only events after the author's last written diary page (any kind: requested, after a wait or sleep, Background Life) count, at most `diary.history_events` of them (default 30, NPC, profile, NPC Defaults or Global), 8000 estimated tokens and 24000 characters. A history of only places and time skips writes nothing (`no_sources`). Each line carries its game time, and speech is written `Speaker (to Listener): text`. The provider gets the configured instruction as the system text, then the author's full current prompt profile (the requested diary's `profileContext()`: identity, factions and Recent developments included), then its previous page (at most 1500 characters) and its recollections since that page (`RequestedDiaries::storyContext()`, as in README.md), then the history, ending with the current game date and time, and last a user message saying the page is its own private diary, written in the first person to itself (`RequestedDiaries::PRIVATE_DIARY`), in at most 300 words, as plain text with no title, date, time or speaker label (`RequestedDiaries::NO_HEADING`): the diary book writes each page's date and time itself.

The requested (manual) diary keeps its fixed instructions and limits and its own per-request preview and consent.

## Auto Diary settings

Three ConfigManager booleans decide who writes. Each is a standing choice for every playthrough and resolves for the author as other scoped settings do: the NPC's own value, then its profile, then NPC Defaults, then Global.

| Key | Name | Default | Allows |
| --- | --- | --- | --- |
| `diary.auto.enabled` | Auto Diary | Off | Nothing on its own: the master switch the other two need. |
| `diary.auto.wait` | Auto Diary Wait | On | `party_wait`: a wait with the NPC in the party. |
| `diary.auto.nearby` | Nearby waits & sleeps | On | `nearby_wait` and `nearby_sleep`: a wait or sleep the NPC is near (named in `diary_nearby`) but not in the party. |

Turning Auto Diary On is the consent: the NPC's name and up to 30 of its lines to the player go to its profile's Diary Connector (or the global `diary.connector_id` when the profile has none). Since Auto Diary is Off by default, nothing is sent until someone turns it On; the two kinds default to On so that Auto Diary On alone means what it always did. Edit NPC → General → Auto diary, the profile editor (Settings → Profiles → Memory → NPC diaries) and Global Settings edit all three.

`WaitDiaries::settingConsent()` builds the consent of one author and scope from the author's current subject: its digest is the playthrough, author ID and name and the exact destination (connector, label, driver, URL, model, provider, API badge), and its `consent_id` is derived from that digest, so each stored entry says which destination allowed it. Nothing is stored for it. The writer rechecks both settings (fresh read) and the destination before the call, every 0.25 s during it and at publication, so turning either Off or changing the NPC's name, profile or Diary Connector stops a call in flight. The Diary Connector, cooldown, author limit and source rules are unchanged.

Loading a save from before a wait deletes the wait, its job and its entries, even when the source lines survive. Physical diaries, the Player diary and dialogue context projection have separate owners.

## Smart Wait

The CHIM chat's Smart Wait mode lets the player describe what happens while they wait; the game then opens its Wait menu, and afterwards the selected private narrator tells the player what happened. The player's description stays private, but the narrator's account is given to the people who were nearby.

When that wait finishes uninterrupted with an identity, the game adds a root `smart_wait` object `{"text"}` to the `time.skip`, but only for a server whose health reports `server.capabilities.smart_wait` as `true`. The text is one line of at most 500 bytes (`SmartWaitScene`). On a sleep, an interrupted or zero-length wait, or any other shape, `WaitIngress` drops the field and logs that it did, and records the skip itself as usual: refusing it would lose the skip and its `diary_nearby`. A kept text is part of the delivery digest (a keyed value, so a skip without it still hashes as before). Unlike `diary_nearby`, it is kept in `context_metadata.smart_wait_text` for every caller, never in the payload, so the skip's history line stays the plain time skip; the narrator request that tells of it has its own access rules.

Once the skip is recorded, the game sends `narrator/checkpoint` `generate` with `smart_wait` `{"request_id"}` (the skip's request ID) as its operation ID, for the selected ordinary narrator (`NarratorCheckpoints`). It carries nothing else. `SmartWaitScene::admit()` reads the stored skip of this playthrough. It must be a finished wait recorded in this exact load and must keep a description. The narrator gets the duration, the player's description and `people_nearby`, the wait's party and the NPCs resolved from `diary_nearby`, excluding the legacy narrator record.

When available, `wait.before_wait` gives up to eight visible history lines the player witnessed in the game hour before the estimated start (skip time minus reported hours). These are background for continuity. Private narrator dialogue, player background and knowledge articles are omitted. The editable `smart_wait` request works within a fixed third-person narration rule. The line enters that narrator's history. In the same publish, `SmartWaitScene::tell()` records it as one `editor.event` (`context_metadata.source: "smart_wait"`) at the skip's game time and location, addressed to the same people as `people_nearby`, party first, at most 12. Each of them then has the account in its own dialogue history, right after the time skip line, so companions know how the time was spent. Other NPCs see only the time skip. A load from before the wait discards it with the skip. The operation ID means one wait is told, and remembered, at most once.
