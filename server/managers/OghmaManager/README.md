# OghmaManager

Gives an NPC's dialogue prompt the Skyrim knowledge (Oghma articles) that
fits the current place and the player's line, at the level the NPC may know.
Articles come from a pinned catalog package; authors add their own text and
tags beside them without ever changing the supplied text.

Explicit web catalog administration uses the same validator and import contract
as the command line. `/api/v1/edit/oghma-catalog/status` reads status, and the
`bundled/preview` and `bundled` POST routes review and sync only the installed
bundle with a fresh digest. Custom-only collisions refuse the whole sync;
authored additions are preserved. See the [edit API contract](../../api/v1/editing/README.md#bundled-oghma-catalog-administration).

## Files

| File | Role |
|---|---|
| `OghmaManager.php` | `knowledgeFor()`: picks topics, applies access, bounds the result and records correlated dialogue decisions. |
| `OghmaManagerInterface.php` | `knowledgeFor(int $characterId, ?string $knowledgeTags, ?string $locationName, ?string $playerText = null, bool $routeEligible = false, ?string $holdName = null, ?string $requestId = null, ?int $gamets = null)`, returning `{topic, source, access, content}` items. |
| `OghmaNarratorKnowledge.php` | `knowledgeFor(?string $knowledgeTags, ?int $profileId, ?string $locationName, ?string $playerText = null)`: the same lookup for a named private narrator, which has no NPC; see [Named narrators](#named-narrators). Called by `NarratorCheckpoints` for an ordinary narrator's own turns. |
| `OghmaTopicRouter.php` | One optional provider call for an eligible unmatched explicit lore question; see [Lore question routing](#lore-question-routing). |
| `OghmaRules.php` | Pure retrieval rules: access, merging, topic order, bounds. |
| `NpcOghmaMap.php` | The NPC editor's Oghma map: every article one NPC can read, grouped by what opened it; see [NPC Oghma map](#npc-oghma-map). |
| `OghmaImporter.php` | Reads and checks the catalog package, additions exports and legacy files, then calls the entities. |
| `OghmaUpdateRules.php` | Reads the pinned dynamic Oghma rule package: the watch set and the appends each quest milestone makes; see [Dynamic Oghma](#dynamic-oghma). |
| `OghmaGameplayRules.php`, `OghmaGameplaySettings.php` | Gameplay Dynamic Oghma: hold tags and neighbours, fact templates, rumor steps, name matching and the `oghma.gameplay.*` settings; see [Gameplay Dynamic Oghma](#gameplay-dynamic-oghma). |
| `RumorSeverity.php`, `DynamicOghmaRumorAdmin.php` | The rumor severity table and score points, and the hand-written rumor and Extend tools (the `rumor-judge` and `rumor-scanner` workers live in `workers/`); see [Rumors: severity and the rumor judge](#rumors-severity-and-the-rumor-judge). |
| `bin/oghma-catalog.php` | Command line: status, verify, import, export and import of additions, legacy review, verify-updates. |
| `resources/oghma/skyrim-official-20260814-v2.0/` | The pinned package: `articles.json`, the chim `manifest.json`, and the donor's own `donor-manifest.json`. |
| `resources/oghma/npcs/skyrim-vanilla-v1/` | The bundled `npcs` supplement: an article for every named NPC, with `subjects.json`; see [NPC articles](#npc-articles). |
| `tools/oghma-npcs/` | Offline tooling that builds the `npcs` supplement from a game data dump; never run by the server. |
| `resources/oghma/updates/skyrim-vanilla-v1/` | The pinned dynamic Oghma rules: `rules.json` and its `manifest.json`. |

Storage follows the two-layer entity design:
`OghmaArticle`, `OghmaCustom`, `OghmaCatalogState` and `OghmaSubject` in
`core/entities/system`, their mapped bases in `core/entities/base`, and DAOs in
`core/dbmanager/dao`.
`OghmaValues` in `core/entities/system` is the one pure place that normalizes
and validates topics, tags and texts; `OghmaCustom`, the importer and
`OghmaRules` all use it.

## Tables

- `core_oghma_article`: one supplied article per canonical topic, with
  `basic_text`/`basic_tags`, `advanced_text`/`advanced_tags`, `aliases`,
  `retrieval_phrases`, `keywords`, `category` and the package `row_sha256`.
  Only the catalog import writes it.
- `core_oghma_custom`: authored additions by topic, with the same four text
  and tag columns (each may be empty), plus `kind`, `source`, `provenance` and timestamps that only the server sets.
  A legacy transfer ignores obsolete retrieval keys. `kind` is `addition` when a
  supplied article has the topic and `custom_only` when it does not; it is
  decided at creation under the Oghma lock and never changes. `source` is
  `manual` for authors and `legacy` for reviewed rows from an older
  installation. Gameplay never writes here: quest-driven changes are
  playthrough appends in `core_oghma_update` ([Dynamic Oghma](#dynamic-oghma)). There is no
  foreign key to the articles, so no import can delete an addition.
- `core_oghma_catalog_state`: one row, empty until the first import, then
  the imported catalog version, article and manifest checksums, row count and
  time. It is written in the same transaction as the articles. Its
  `supplements` records each imported
  supplement package the same way, by name.
- `core_oghma_subject`: which topic is the article *about* an NPC, keyed by
  the NPC's base record (`plugin` in lower case, `formid` local to the plugin,
  eight upper-case hex digits, as `core_npc_actor.base_plugin` /
  `base_formid` store them). One base record has at most one topic; a topic
  may have several base records (an NPC the game defines more than once).
  Only a catalog import writes it (`origin = 'package'`, with the package's
  `catalog_version`). There is no foreign key to the articles.

What an NPC may know comes from the knowledge tags the server stores for it
(`core_npc.oghma_knowledge_tags`, given to `knowledgeFor()` by its caller).
The character ID resolves settings and, when `oghma.force_race` is on, the
race stored for the NPC's actor. A subject binding never grants or denies
access; it only marks the article about an NPC, so that NPC is not given its
own article ([Retrieval](#retrieval)). The NPC's profile and dynamic biography
are what it knows about itself; its article is what others know about it.

## Retrieval settings

Set Oghma behavior globally, on a profile, or on an NPC in the settings editor.
NPC overrides take precedence over the assigned profile, then NPC defaults, Global and the built-in default.

- **Oghma knowledge** (`oghma.enabled`) is on by default. Turning it off skips
  catalog retrieval. While it is on, the current location is always a
  candidate. That is not a separate switch.
- **Maximum Oghma articles** (`oghma.max_articles`) defaults to 3 and accepts
  1 through 5. Every topic the player's line names is considered. Only
  distinct, accessible results count toward this limit, and the 5000-character
  total (see Retrieval) can stop it sooner. Visibility (the prompt's knowledge
  section) and these caps still apply to the location
  and to every named topic.
- **Topic routing connector** (`oghma.routing_connector_id`, global only,
  empty by default) is the only optional provider. Built-in matching runs
  first. A usable decision connector is asked only for an eligible line that names
  no topic and is an explicit lore question, and only among a shortlist of
  topics that share a content word with the line. Zero, or a saved chat ID,
  means built-in matching only. The choice is fixed at 2500 ms. See
  [Lore question routing](#lore-question-routing).
  After upgrading, an existing assignment can route eligible questions even
  if Lore matching was previously set to Built-in. Clear the assignment to
  use built-in matching alone. An older file can set an assignment when you
  map its connector during import.
- **Prioritize location and hold** (`oghma.force_location`) and **Prioritize the NPC’s race**
  (`oghma.force_race`) are off by default and may be set globally, on a
  profile or on an NPC. See [Forced admissions](#forced-admissions).

`oghma.implicit_location`, `oghma.topic_count`, `oghma.multilingual_routing`,
`oghma.extractor_fallback` and `oghma.extractor_timeout_ms` are not settings.
Exact rows already stored under those names, and unchanged copies in profile
or NPC metadata, stay where they are and are not read. A new write of one is
refused as an unknown key. Retrieval no longer consults them. While Oghma is
on, the current location is always considered, every named topic is kept
under the article and character caps, and a provider is used only for an
eligible unmatched explicit lore question on the assigned connector, for
2500 ms, then native matching. A line that is not an explicit lore question
is never sent, and an unassigned connector never calls a provider.

## Access

Each level is decided on its own, advanced first:

1. A `!tag` in the level's tags that the NPC has denies the level, even to a `knowall` NPC.
2. A level with no positive tag is open to everyone.
3. `common` opens the basic level to everyone. On standalone entries it also
   opens the advanced level when it is the only positive tag.
4. A positive tag the NPC has opens the level.
5. `knowall` opens the advanced level only.

The advanced text is given when allowed and not empty; otherwise the basic
level is tried. An NPC with no tags (null or blank) has an empty tag set: it
gets basic `common` articles and articles with no positive tag, never
`knowall`. `common`, `esoteric` and `!tag` are never taken from an NPC's
tags. The NPC's own name is not used to exclude anything.

Authored text of a level is appended to the supplied text of the same level
after a blank line; authored tags join the supplied tags of the same level,
so they grant the whole combined text at that level. Basic additions never
grant the advanced level. An addition whose fields are all empty gives
exactly the supplied article. Blank tags on standalone text save as `common`.
Provenance and keywords never reach a prompt or
an access decision. In the pinned catalog no level is unrestricted: every
article has positive tags at both levels, and 1476 of 1562 are `common` at
the basic level.

## Retrieval

The place and the line only choose which topics are looked at; they never
grant access. Names (topic with spaces for underscores, aliases, retrieval
phrases; at least 3 characters) are matched as whole words, ignoring case and
punctuation. Topics named in the line come first (longer names first, then
earliest in the line; every one of them), then the
[forced](#forced-admissions) topics when switched on, then a topic whose
name equals the current location; ties go by topic,
so the same request always gives the same result. Each topic appears once, at
its first place. There is no embedding or scan of article text, and no model
call unless [lore question routing](#lore-question-routing) applies.

A topic bound in `core_oghma_subject` to one of the speaking NPC's own base
records (`core_npc_actor.base_plugin` / `base_formid`) is then left out for
that NPC, wherever it came from (named, routed, forced or location); another
NPC still gets it. The read is one indexed join per lookup that has
candidates. The audit records the topic as `own_subject`. Named narrators have
no character, so nothing is left out for them.

Limits (`OghmaRules`): first 4000 characters of the line and location, 200
candidate topics, up to 5 articles (3 by default, see Retrieval settings), 2000
characters per article and 5000 in total, cut at a word with `…`; another article
is not started with less than 200 characters of room left. Repeated topics and
identical texts appear once. The index read per request holds only topic names
(1562 rows); ranking and selection over the real catalog measured about 5 ms per
request with a 4000-character line in an off-repo probe.

`source` in each item is `factory`, `factory+custom` or `custom`;
`access` is `basic` or `advanced`.

## Lore question routing

Built-in matching runs first and is the normal path. Native retrieval matches
English names only. An eligible line that names no topic as a whole word, and
that asks for lore in the wording `OghmaRules::asksForLore()` recognizes
(“Tell me about”, “What do you know about”, and the other phrases there), may
get one more topic from a model (`OghmaTopicRouter`). A line that is not an
explicit lore question is never sent, including a line in another language
that names no English topic. The routed topic takes the place a named topic
  would have (before the location). Tags and every limit above still decide
  what the NPC gets. Any failure
keeps the topics built-in matching already chose.

- **Connector.** An unset `oghma.routing_connector_id` inherits the global
  Decisions connector. A dedicated decision assignment overrides it. Zero, a chat
  ID, an unavailable connector or disabling Decisions keeps built-in matching.
  During a pending lore request the dialogue context reads memories once.
  If no request starts, it reads them locally as usual.
- **Eligible lines.** Only the dialogue route marks a line eligible
  (`DialogueContextRequest::$knowledgeRouting`), after every private reading
  of the turn is known: an ordinary `standard` or `voice` line the player
  spoke to the admitted, resolved NPC of the current accepted request. It
  fails closed: a turn with a private reading or capability (spells, effects,
  bounty, skills, journal, factions, nearby items, descriptions-only
  inventory), offered companion orders, a confirmed
  sale or two-step actions, a book, Soulgaze or action observation, Rechat
  (root or follow-up), a line an NPC speaks and an unresolved listener all keep
  native retrieval. Current Quest briefings and Quest Topics are added after
  routing, so the same player line remains eligible with either included or
  excluded.
  The NPC's reply language and speech hints are never read.
- **What is sent.** Built-in matching still runs first. When the line names
  no topic, `OghmaRules::decisionShortlist()` offers at most 12 topics that
  share a content word with the line. The model then answers one
  `ChoiceQuestion` with purpose `oghma.topic`. The context is only
  `{"line": ...}`. An empty shortlist is not asked. A line that names a
  topic, is not an explicit lore question, has no letter or digit, is not
  UTF-8 or is longer than 1024 bytes is never sent. The chosen ID is kept
  only when it was on that shortlist and `OghmaTopicRouter::resolve()`
  accepts it.
- **Time and failures.** The choice is fixed at 2500 ms (a direct caller can
  set 250–3000 ms). None, a failure, an ID outside the shortlist or an empty
  shortlist gives exactly the native topics, and the dialogue goes on. One
  eligible unmatched lore question can wait up to 2500 ms for the assigned
  connector before the dialogue request goes on, once per such line.
- **Conservative exclusions.** The capability list above is deliberately
  broad. A turn that offers any of those readings keeps native retrieval even
  when the line itself would have been safe to route, so many ordinary turns
  are never routed.
- **Cost when unused.** A line that is not eligible, that names a topic, or
  that is not an explicit lore question reads no connector setting. An
  eligible unmatched lore question reads the connector setting, and reads the
  connector row only when it sends.
- **Logging.** The request is not recorded in `core_llm_request_log` and its
  payload is not logged; failures are logged in fixed words, never with the
  line or anything the provider returned. `LLMWrapper` still logs its own fixed
  connector-configuration messages.

Differences from the donor, on purpose: the donor can route other lines and
can send the player's language and, for a follow-up, the previous exchange,
keeping the answer as a tag suggestion. Here only the current explicit lore
question is sent, only when no built-in topic matched and a connector is
assigned, and only an exact catalog topic is kept.

## Forced admissions

The donor's `LOCATION_OGHMA` and `RACIAL_OGHMA` add the articles of the
current location, its hold and races after the conversation's topics. Here
`oghma.force_location` and `oghma.force_race` do so from facts the server
already trusts, each by an exact catalog name: the topic's canonical ID, or
the one topic whose topic, alias or retrieval phrase is exactly that name
(`OghmaTopicRouter::resolve()`); a name several topics share admits none.

- **Location** (`oghma.force_location`). The current location name the
  dialogue request carries, then the hold the world section already has for
  it (the game's `location.hold`, else the location catalog's hold of
  `location_id`), tried as written and then without a final word "Hold"
  ("Whiterun Hold", then "Whiterun"). The Pale, The Reach and The Rift also
  allow the catalog spelling without “The”. One topic each. No hold is guessed from
  the place name, and the donor's generic-suffix stripping ("Riverwood
  Trader" to "Riverwood") and region rows are not ported. The current location
  is always a candidate. With prioritization on, it takes the forced place.
- **Race** (`oghma.force_race`). The NPC's own race as stored at registration
  (`core_npc_actor.race`), only when it
  is one of the vanilla race editor IDs the donor supports (`NordRace`,
  `ImperialRace`, `BretonRace`, `RedguardRace`, `HighElfRace`, `WoodElfRace`,
  `DarkElfRace`, `OrcRace`, `KhajiitRace`, `ArgonianRace`, `SnowElfRace`,
  `FalmerRace`, `DremoraRace`), matched as the donor's names ("high elf",
  then "altmer"). One topic. Vampire and modded races, and NPCs with no
  stored race, admit nothing. The donor also adds the races of nearby actors
  (up to four); that is not ported, because the scene's actors are not
  resolved to stored races here.
- **Order and bounds.** Forced topics come after the line's topics (and the
  routed one) and before the location, in the order location, hold, race.
  Tags, duplicate removal and every limit
  under [Retrieval](#retrieval) still decide; a forced article the NPC may not
  know is left out, and a full article limit can still drop one. Nothing about
  access changes.
- **Absent facts.** No hold is used when the game sends none and the location
  catalog has none for the place; a place or hold with no single exact topic
  admits nothing; nothing is matched in part. Against the pinned catalog
  (measured 2026-11-23): "Whiterun Hold" admits `whiterun`, "Falkreath Hold"
  `falkreath_hold`, "Haafingar", "The Pale", "Hjaalmarch", "Eastmarch" and
  "Winterhold" their own topics, "The Rift" `rift` and "The Reach" `reach`.
  Every supported race admits its article
  except `ImperialRace`: the catalog has no topic named "imperial".

Retrieval for an NPC or narrator uses basic and advanced knowledge tags only.
Older additions files may include race, faction or version fields. Imports ignore those fields.

Listener faction readings still reach the answering NPC's prompt when the
setting, client capability and captured timeline allow it. They are not stored
on the NPC for a later knowledge check.

The tag access preview uses the same tag rules and has no separate race or
faction check.

## Named narrators

A named private narrator has no character ID or stored tags, so
`OghmaNarratorKnowledge::knowledgeFor()` takes the narrator's tags and profile from its
caller. It uses the same index, topic order, access rules and bounds as an
NPC, with these differences:

- **No positive tag, knows all.** Null, blank, or only `common`, `esoteric` or `!tag`
  gives every level of each candidate topic and every append, gameplay facts included,
  whatever their tags. Positive tags narrow it to exactly what an NPC with those tags knows.
- **No model, nothing forced.** No lore-question routing is read or called,
  and `oghma.force_location` and `oghma.force_race` do not apply. The current
  location is still a candidate while Oghma is on, and every topic the line
  names is kept, under the same article and character caps.
- **Settings.** The narrator's `profile_id`, else the settings fallback profile, as the
  narrator's dialogue model resolves it; then the NPC defaults profile and Global.

It writes nothing. `NarratorCheckpoints` calls it only for an ordinary narrator's
reply to the player or requested scene commentary, never for an automation cue
(welcome, random, bored or quest comment), with the definition's
`oghma_knowledge_tags` and `profile_id`, the scene's `name` as the place, and
on a reply the player's latest private line. A book reading
and a book summary never read it. It is skipped when the profile's
`context.prompt_excluded_sections` leaves out `knowledge`, and any failure,
a catalog never imported included, only leaves the articles out of the reply.
`NarratorReply` adds the articles as `knowledge` ({topic, content}).

## Retrieval audit

Control Panel → Oghma Audit shows recent NPC dialogue lookups correlated by
the server's request ID. Each row records the lookup result, routing outcome
and topics considered after the candidate cap. Topic decisions explain
access, missing articles, duplicate text, the article or character limits, and
`own_subject` for the speaking NPC's own article.
The audit captures retrieval before prompt rendering and plugin hooks.

The audit keeps up to 1,000 records. It stores canonical topic identifiers
and omits player lines, article text, knowledge tags and provider data.
The best-effort write is skipped inside an existing transaction. Narrator
retrieval and calls without a dialogue request ID create no records.

The local or web-server-authenticated GET `/api/v1/edit/oghma-audit` returns
`items` and `has_more`, newest first. It accepts `limit` (1–50), `offset`
(0–1,000), and optional exact `filter[outcome]` and `filter[request_id]`.

## NPC Oghma map

The NPC editor's **Oghma map** tab draws every article one NPC can read in the
active playthrough as a spider web: the NPC in the middle, the groups of what
opened each article on the first ring, and each group's most telling articles
fanned on the outer ring. Opening a group widens its strand into category arcs,
"+N more" pages through the rest, and the list beside the web holds every
article of the open strand. It reads
like a prompt does (`OghmaManager::readerOf()` for the tags, the authored
additions and active appends, `OghmaRules::selectArticle()` for the level),
but over the whole catalog, so it runs only when the tab is opened. The NPC's
own article is left out, as in prompts.

Groups, in order: **Learned in play** (a level only a gameplay knows edge
opened, or an article read only through a gameplay fact), **Knows personally**
(the NPC's own name tag), a hold, a faction, another stored tag, **Knows all**
and **Common knowledge**, which is counted but listed only on request.
Whatever the NPC gained from play (`OghmaGameplayDAO::gainsFor()`: a knows
edge naming it, or a live fact whose audience reaches it) is marked, and
brighter when it is at most `NpcOghmaMap::RECENT_DAYS` (7) game days old. A
gain is never hidden among common knowledge.

The local or web-server-authenticated GET
`/api/v1/edit/npc/{character_id}/oghma-map` returns the groups and the
articles outside common knowledge; `?common=1` lists common knowledge too, and
`?topic=` returns one article as the NPC reads it, worded as in a prompt.

## Setup and commands

`php bin/migrate.php` synchronizes the bundled catalog. To inspect it or run a separate import, use these commands.

```
php bin/oghma-catalog.php verify                 # check the package, no database
php bin/oghma-catalog.php import --bundled --dry-run
php bin/oghma-catalog.php import --bundled
php bin/oghma-catalog.php status
```

With Oghma enabled and no imported catalog, `knowledgeFor()` throws a `RuntimeException`
whose message starts with `oghma_catalog_not_imported`, so a missing import
surfaces through the normal dialogue error handling instead of passing as
"knows nothing". Nothing imports automatically on a request or page load.

The import checks the whole package first: manifest format, file size and
SHA-256, row count, every row checksum, unique canonical topics and readable
tags. It then writes, in one transaction holding the Oghma lock, new and
changed articles and the import record. An unchanged import changes nothing.
Topics missing from a newer package are kept. If a package topic is already
an authored `custom_only` topic, the whole import is refused with
`oghma_custom_only_collision` and the topics named; resolve them by export,
review and explicit import, never by silent conversion.

A package may also carry `subjects.json`: a list of `{"plugin", "formid",
"topic"}` objects (exactly those keys), described in `manifest.json` by
`subjects_file` (`"subjects.json"`), `subjects_sha256`, `subjects_bytes` and
`subject_count`. A manifest without `subjects_file` has no subjects, as the
bundled package does today. Plugins are stored in lower case and FormIDs in
upper case; a base record listed twice refuses the package. Each topic must be
an article of the same package or a topic the database already has (a
supplied article or a custom-only topic); otherwise the whole import is
refused with `oghma_subject_unknown_topic`, and the dry run lists them under
`subject_unknown_topics`. Bindings are written with the articles: new ones
inserted, ones that name another topic moved, and ones the package does not
list kept. `status` reports `subject_bindings`.

Authored additions:

```
php bin/oghma-catalog.php export-custom additions.json
php bin/oghma-catalog.php import-custom additions.json
```

The export holds the imported catalog version and every row with topic,
kind, source, the four text and tag values, provenance, timestamps and
`factory_row_sha256`: the checksum the supplied article of that topic has at
export time, or null when the catalog has no such article. It is read under
the Oghma lock, so it never mixes rows from before and after an import or
edit. It does not record which article an addition was first written against;
for legacy rows that is in `provenance.factory_row_sha256`. Importing stores
the rows exactly, all or none; a row equal to the stored one is skipped, and a
topic stored with other values, or whose kind no longer matches the catalog,
refuses the whole import with `oghma_custom_conflict`.

Creating an addition and importing additions are both refused with
`oghma_catalog_not_imported` until a catalog is imported, because before that
`kind` cannot be decided: a topic created first would otherwise become
`custom_only` and then block the catalog import.

Edits from an older installation:

```
php bin/oghma-catalog.php review-legacy legacy.json additions.json review.json
```

`legacy.json` is a list of old rows with `topic` and any of `topic_desc`,
`topic_desc_basic`, `knowledge_class` and `knowledge_class_basic`. Text
appended to a supplied article and tags added to it become `legacy`
additions in `additions.json`, with the other old fields kept as provenance.
Rewritten text, removed tags, topics the catalog lacks and unreadable rows go
to `review.json` with the full old row and reasons. A topic the file holds
more than once sends every one of its rows to review as `duplicate_topic`, and
the summary counts such topics. Nothing is guessed, and the command reads no
database. Both output files are checked before either is written, and they are
never overwritten.

## NPC articles

The bundled `npcs` supplement gives every named NPC of Skyrim, its DLCs and the
installed Creation Club files an article (category `npcs`): about 1,150 people,
in three tiers. Tier 1 is people with a role in the story, or who are
essential, protected or rulers. Tier 2 is every other unique named NPC. Tier 3
is placed one-off named people such as caravan traders and bandit chiefs.
Unnamed, leveled and generically named actors ("Whiterun Guard") get none. The
dozen people the primary catalog already has (Ulfric, Balgruuf, Elisif and the
other jarls, Tullius and others) keep their article and only gain subject
bindings, as do the dragon priests and Daedric princes who are NPCs.

Each article has the same shape as a supplied one:

- **Basic:** what people of their hold have heard of them.
- **Advanced:** what the people who know them directly know: family, friends,
  rivals, housemates and coworkers. It starts with the basic text, because a
  reader allowed the advanced level gets only that text. It leaves out secrets
  kept from some of those people.
- **As at the start of the game:** later events reach an article only through
  [Dynamic Oghma](#dynamic-oghma) appends.

**Who knows whom.** Each NPC article lists who knows the person, using only
three kinds of tag that already exist:
- regions (hold tags, and `common` for a Jarl);
- existing faction tags (`companions`, `stormcloaks` and so on);
- NPC names (a person's topic in tag form, such as `kodlak_whitemane`).

| Level | The article lists |
|---|---|
| Basic | Their home hold(s); every hold on a traveller's route; `common` for a Jarl; their big faction (`imperial_legion`, `stormcloaks`, `thalmor`, `forsworn`, `east_empire_company`) when they are a leader or officer; their own name |
| Advanced | Their own name; their hall faction (`companions`, `thieves_guild`, `dark_brotherhood`, `college_of_winterhold`, `blades`, `skaal`, `volkihar`, `dawnguard`, `house_telvanni`); the names of the people who know them personally |

- **Who knows them personally.** Three sources:
  - the game's relationship records (family, friends, rivals), kept as given;
  - people who share their home or workplace (2 to 25 people with articles in one cell) or a small group without a faction tag (a hold's court, the Greybeards, the Bards College, the Khajiit caravans, the Vigilants). These are checked by a prune pass that asks a model which of them would know the person personally; customers, guests, prisoners and quest visitors are dropped;
  - a reviewed overrides file (`tools/oghma-npcs/tie_overrides.json`), for ties the game data misses, such as Serana and her parents.

  Fellow members of a hall faction are covered by its tag and are not listed by name.
- **Leaders and officers** of a big faction are a curated list (Galmar, Legate Rikke, Elenwen, Ondolemar and others), plus names that start with a rank (Legate, General, Captain, Commander) and the game's field commanders.
- **Readers.** An NPC with an article reads with its own name tag (from its subject binding, `OghmaSubject::about()`), so it gets every article that names it, and with its reader tags (its holds and faction tags). These join the knowledge tags stored on the NPC and are never written into its profile.
  - The reader tags ship in the package's `reader_tags.json` and are stored in `core_oghma_reader_tags`.
  - An NPC without a subject binding (from a mod, or generic) reads with its stored tags alone.
- **Remote acquaintances.** A person's own name opens their basic level too, so someone who knows them but lives in another hold has the basic facts.
- **Home hold.** Decided by the hold's crime faction, then a faction named after a settlement (`TownRiftenFaction`), then where the NPC is placed (via chim's location catalog).
- **Travellers.** The Khajiit caravans, carriage drivers, people placed in several holds who have no home, and a short hand list such as M'aiq. They are known in every hold on their route.
- **Hidden figures.** Someone with no hold (a Volkihar vampire, a ghost) is known only to the people who know them. The overrides can also take a hold off a basic level (Serana, sealed in Dimhollow).
- **Editing.** Authored additions can append names or factions to either level to widen who knows someone, and dynamic appends can do the same as the story goes on.
- **Aliases.** A first name or short name, only when no other article, alias
  or NPC uses it and it is not an ordinary English word.

The texts were written once, offline, from a read-only dump of the game data:

- **Input:** race, class, factions and rank titles, where the NPC is placed,
  relationships and the quests that name them, plus the short hints of
  `data/npc_biographies.json`. The hints sometimes describe later events,
  which the model is told to leave out.
- **Model:** a saved chim connector; the manifest names it.
- **Checks:** shape checks, then a check that refuses any text repeating twelve
  words in a row from the stock biographies or the supplied catalog.

No outside text was given to the model. `tools/oghma-npcs/README.md` explains
how to rebuild the package.

### Supplement packages

A supplement is a catalog package in the same format, listed in
`OghmaImporter::BUNDLED_SUPPLEMENTS` by name:

- **Version and ownership.** Its `catalog_version` must start with
  `<name>-`; that is how its stored articles are told apart (by their
  `catalog_version`).
- **Recording and order.** It is imported after the primary catalog, which
  it requires, and is recorded under its name in
  `core_oghma_catalog_state.supplements`.
- **No cross-writes.** Neither the primary catalog nor a supplement may write
  a topic the other owns: such an import is refused whole with
  `oghma_package_topic_owned`, and the dry run lists the topics under
  `owned_elsewhere`.
- **Checked before import.** `verify` checks every bundled package and that
  no two share a topic or a subject's base record.
- **How it is imported.** `import --bundled` imports the primary package,
  then each supplement, each in its own transaction. The Oghma page's bundled
  sync does both in one reviewed call.
- **Same rules otherwise.** Authored additions, custom-only collisions and
  dynamic appends follow the same rules as for supplied articles.

## Writing additions

`OghmaCustom::create()`, `update()` and `remove()` are the operations that
keep the rules: server-set `kind` and `source`, unchangeable provenance,
validated and bounded values (topic up to 128 characters; text up to 20000;
up to 64 tags of up to 64 characters; at most 5000 rows), and a
custom-only topic always keeps some text. `update()` changes only the
columns given; null or blank clears one. `remove()` deletes all additions of
a topic, and for a custom-only topic the topic itself. They throw
`InvalidArgumentException` for invalid input, `DomainException` (message
starting `oghma_custom_conflict`) for clashes with stored rows and
`OutOfBoundsException` for a missing topic. The generic edit API calls these
operations for `oghma-custom` (see `api/v1/editing/README.md`) and maps them
to `400`, `409` and `404`; writing the mapped entity directly would skip them.

Changes apply to prompts built afterwards. Prompts already sent, and what an
NPC already said, stay in history and memories. Two people editing the same
topic at the same time in the generic editor can overwrite each other: there
is no revision check.

## Dynamic Oghma

A playthrough's world changes as quests end: Alduin falls, a city changes
hands, the College gets a new Arch-Mage. Dynamic Oghma appends those changes
to the existing articles of that playthrough only. The layers merge in a
fixed order: supplied article, then authored additions, then dynamic
appends, oldest first.

**Append only.** A dynamic append adds text to an article's basic and/or
advanced level and tags to that level's class. Nothing replaces or removes
supplied or authored text or tags, no append may add a `!` denial, and an
advanced append may not add `common`, the same rule authored additions
follow. Appends only target articles that exist. Every named NPC has one
([NPC articles](#npc-articles)), so news about a person is written into their
own article as well as into the faction, home or place it concerns.

**What is watched.** The bundled rule package
(`resources/oghma/updates/skyrim-vanilla-v1`, checked by
`php bin/oghma-catalog.php verify-updates`) names quest stages, optionally
one journal entry of a stage (a branch such as Waking Nightmare's three
endings) and up to four other stages that must also be reached, and what each
appends. `requires` settles outcomes that one quest's stage cannot: the civil
war ends at `CWObj` stage 255 for either side, so the Imperial and Stormcloak
victory rules each require that side's `CW02A` / `CW02B` stage 200. They fire
in whichever order the stages arrive, and an append whose required stage is
later removed or cut by a load goes with it. The watch set the game reads is
built from those rules alone (required stages included).

Version 1 covers every quest with journal text in Skyrim, Update, Dawnguard,
Hearthfire, Dragonborn and the installed Creation Club files: 145 rules, 215
appends to 121 articles, watching 142 stages of 133 quests. `COVERAGE.md` in
the package lists all 384 journaled quests with their rule count or the reason
they have none (radiant or repeatable jobs, personal progression, system
quests, minor errands, Creation Club items). Repeatable civil-war missions and
sieges (`CWSiegeObj`, `CWFortSiege*`, `CWMission*`) reuse their stages for
every battle, so they are never watched: a load snapshot would see their
stages as not done again. Background, radiant and system quests are never
watched, so the game never sends them. Rules naming a journal entry fire only
when the game reports it, which the plugin does only once its quest-log read
is switched on.

**People.** Before every NPC had an article, news about a person went only to
the nearest article (Paarthurnax's fate to `greybeards` and `blades`, Mercer
Frey's to `thieves_guild`).

- **Their own articles.** 40 rules now also append to the articles of the 21
  people they concern, so the faction, home and place facts are kept and the
  person's article gains the same news: 51 appends in all, written for chim
  (`tools/oghma-npcs/person_appends.json`).
- **Never reordered.** They are added at the end of their rule. An append is
  stored under its rule ID and position, so a playthrough that already holds
  a rule's earlier appends never sees another append under the same key.
- **No access leaks.** Amaund Motierre gets none: his article's insider level
  is open to all of Whiterun, and his contract is a Brotherhood secret.
- **Who can read them.** A few add tags to the person's article so the people
  who would hear the news can read it. For example, Serana's return adds
  `volkihar`, and Lord Harkon's destruction adds `dawnguard`.

**Deaths.** While Gameplay Dynamic Oghma is on, the game watches the death of
every NPC with an article (its subject bindings,
`OghmaUpdateRules::withSubjectDeaths()`) and the death is stored as a
milestone. The death fact itself belongs to [Gameplay Dynamic
Oghma](#gameplay-dynamic-oghma): the gameplay worker writes it from the
game's `killed` / `died` event, or "<name> has died." from the milestone when
there is no event. The quest rules no longer append anything for it; the rule
ID `subject-death` stays reserved, as appends written under it before the
move remain (the worker does not write a second plain line beside one). The
name is read from the topic ("batum_gra-bar" is "Batum gra-Bar").

- **Which plugins.** Only bindings of plugins in the game's load order
  (`core_game_files`) are watched, with the plugin as the game spells it.
- **Version.** The bindings are part of the watch version, so the game reads
  the watch again when they change.
- **Older plugins.** A plugin refuses a watch with more than 512 actors, so
  only a game that sends `actor_limit` large enough gets them. Without it the
  watch lists the rules' own actors alone, under the same version.
- **Switches.** The watch is served while either system is on. With
  `oghma.updates.enabled` off and `oghma.gameplay.enabled` on it lists only
  these deaths (`OghmaUpdateRules::onlySubjectDeaths()`) and no rule matches.
- **Overlap with rules.** A person whose death a rule already records (Kodlak,
  Mercer) gets both facts.

Civil War hold captures use a third trigger kind, `hold_owner`. The game keeps
each hold's owner as `CWOwner` keyword data on its hold location (1 Imperials,
2 Stormcloaks), not in a quest stage, so a rule names the hold location, the
side that now holds it and the side that held it when the war began. The
package's 18 hold rules cover both sides of all nine holds. A milestone is
stored with the side's number as its stage and is never removed. Each change
of hands is its own milestone (keyed by hold, side and game time), stored only
when the side differs from the hold's newest recorded owner, so a hold can
change hands back and forth any number of times (sieges, the finale, and the
Season Unending treaty, which hands holds over), and each change appends again.
The watch lists each hold once, with its newest owner, and the game reports a
side only when it differs. The starting side is stored only after the other
side held the hold (a recapture), so the starting map records nothing.
`rules.json` also lists `hold_probes`: quests whose stages make the game check
the holds again, keyed by game time.

**How it is tracked** (`QuestProgress`, `QuestMilestoneDAO`):

- `GET /api/v1/quests/watch?playthrough_id&gamets[&actor_limit]` returns the
  watched quests and stages, the watched actors, and the milestones the server
  already holds for that playthrough at or before `gamets`, with an ETag (304
  when unchanged). The game reads it at a compatible handshake and after each
  load. `actor_limit` (1 to 65535) is the most actors the game accepts; the
  death watch of NPCs with an article is listed only when it fits (see
  Deaths above).
- `POST /api/v1/quests/progress` takes `live` reports (1–16 milestones) and a
  `snapshot` after a load that adds what the server lacks and removes what the
  loaded save has not reached. Items that are not watched are dropped and
  counted. The active playthrough and its load session are required (409
  `inactive_playthrough` / `inactive_session`), and a changed rule package
  answers 409 `watch_stale` so the game reads the watch again.
- `core_game_milestone` stores each milestone once per playthrough
  (`ON CONFLICT DO NOTHING`). Only a milestone stored for the first time is
  matched against the rules, so a repeat never appends twice. One
  database-only transaction stores milestones and appends.
- After a load's snapshot, every milestone the playthrough holds is matched
  once more (`QuestMilestoneDAO::reapply()`). This adds only the appends it
  lacks, so a newer rule package or a new article reaches stages and deaths a
  save already holds. A live report never does this.
- `core_oghma_update` holds the appends. A rule append belongs to its
  milestone and goes with it (foreign key cascade). Loading or saving at an
  earlier game time deletes later milestones and game-made appends
  (`PlaythroughDAO::discardEventsAfter()`), so a reload never keeps knowledge
  from a future that did not happen. A fact added by hand (`source =
  'manual'`) is the player's own decision and stays through a rollback.

**In prompts.** `OghmaArticle::combinedFor($topics, true)` adds the active
playthrough's active appends; `OghmaRules::selectArticle()` merges them after
authored text and joins their tags to the level. An advanced reader knows what
a basic reader knows, so at the advanced level each append gives its basic text
and then its advanced text, and an article with no advanced text of its own
starts there from its basic text. The dynamic text of a level keeps a tail of at most 800 characters, newest first, each fact led by how long ago in game time it happened ("About 3 days ago: "), and earlier text is
shortened to leave room for it inside the 2000-character article cut. `source`
gets `+dynamic` (for example `factory+dynamic`) in results and the audit. NPC
and named-narrator retrieval both merge it. Appends never create a topic and
never change which topics are looked at.

**Settings.** `oghma.updates.enabled` (global, default on) and
`oghma.updates.shadow` (global, default off: on records but keeps appends out
of prompts).

**Authoring.** Oghma Infinium → Dynamic Oghma rules
(`configuration?tab=oghma&view=dynamic`, `DynamicOghmaAdmin`) browses every
rule with its source (bundled, overridden, authored), whether it applies and
whether this playthrough has reached it. An author can write a rule as JSON
(same shape as `rules.json`): a bundled rule's ID overrides it, any other ID
adds one. Rules can be turned off and on, an override reverted, and authored
rules exported or uploaded (checked first, stored all or none). Authored rows
live in `core_oghma_update_rule`; the
bundled package is never changed, so a newer package keeps them.
`OghmaUpdateRules::effective()` lays them over the package, and the watch
version names both, so the game re-reads its watch after a change. Every rule
must target existing supplied or custom articles and pass the bundled checks. It
may not repeat an applying rule's trigger. A save, enable or upload is matched
at once against the milestones the active playthrough already holds
(`QuestMilestoneDAO::reapply()`); existing appends are never changed. The same
page adds one fact by hand to an existing article for the active playthrough
(`source = 'manual'`, at its current game time); loading an earlier save keeps it.

**Admin.** Control Panel → Dynamic Oghma lists the active playthrough's
appends (with the milestone that caused each) and its quest milestones. An
author can suppress an append or restore it; text and tags are never edited.
The routes are `GET /api/v1/edit/oghma-updates`,
`GET /api/v1/edit/oghma-updates/milestones` and
`POST /api/v1/edit/oghma-updates/<id>/suppress|restore` (local or
authenticated, writes with `X-Chim-Request: oghma-updates`).

Dynamic appends are playthrough runtime: they are not part of additions
exports, profile exports or catalog imports, and a catalog import never
touches them.

## Gameplay Dynamic Oghma

Dynamic Oghma has two producers on one storage layer. Quest Dynamic Oghma
(above) writes reviewed facts when watched quest stages are reached. Gameplay
Dynamic Oghma writes what play itself teaches NPCs: who knows whom, what
witnesses saw, and news spreading through the holds. Its rows live in
`core_oghma_update` with `source = 'gameplay'` and a `gameplay_kind` field.

| Kind | What it holds | How it reaches prompts |
|---|---|---|
| `knows` | One NPC name tag on the basic or advanced level of another NPC's article; stored once per article, level and tag | Joins the level's tags like any dynamic tag, so "Saadia knows Hulda" opens Hulda's article to Saadia |
| `fact` | One short fixed sentence on the basic level, with `audience_tags`: who may read it | Merged only for a reader whose tags meet the audience (or when it names `common`); it adds no tags and never opens the rest of the article. An NPC that may read no level gets the fact alone |
| `spread` | More audience tags for one fact (`parent_update_id`), from a later game time | Folded into the fact's audience; never returned on its own |
| `renew` | A repeat of a live rumor (`parent_update_id`): a later expiry (`expires_gamets`) and any new witnesses; one per fact and game day | Keeps the fact told until its expiry, and its witnesses join the audience |

**What it learns from** (`workers/GameplayOghma`, `OghmaGameplayRules`):

- **Talk.** A spoken line from one NPC to another (`dialogue`,
  `menu_dialogue`) or a Background Life conversation gives each the other's
  name on the basic level; talking on `talk_days` different game days makes it
  advanced. Each pair, kind and game day is one row of
  `core_oghma_gameplay_contact`.
- **Party.** Two NPCs in your party on `party_days` game days know each other
  well (advanced).
- **Deaths.** `killed` / `died` of an NPC with an article writes "<victim> was
  killed by <killer> at <place>." on the victim's article, "<killer> killed
  <victim> at <place>." on the killer's and a place line on the place's
  article, or its hold's. The first audience is the killer, the NPCs there and
  the party. A generic killer reads "a bandit", the player `{{player}}`. A
  death only reported as a milestone writes "<name> has died." for the
  victim's holds; a later full fact suppresses it. A death without an article
  writes nothing.
- **Crimes.** `player.action` with `action: crime` (`kind` murder, assault,
  theft or pickpocket; victim role `target`, witnesses role `witness`; sent by
  CHIM) writes a fact on the victim's article for the witnesses. A murder is
  the death fact with the player as the killer; when the death is already
  recorded the witnesses are added to it.
- **Rumors.** Each death, crime, fight and party change carries its spread
  plan: the hold where it happened and the person's holds after `hold_days`,
  their factions after `faction_days`, the neighbouring holds after
  `neighbour_days` and `common` after `common_days`. How far it goes is set by
  its severity; see [Rumors: severity and the rumor judge](#rumors-severity-and-the-rumor-judge).
  A step is written once the playthrough's game time passes it.
- **Lore heard.** A line that names a place or lore article (its name or a
  unique alias of five letters or more) gives the listener and the NPCs nearby
  its basic level when they cannot read it yet, at most `lore.per_line`.
- **Books.** Followers in your party when you read a book (`book.read`) learn
  the basic level of up to `books.topics_per_book` places, people and lore it
  names, its title first, when they cannot read them yet.
- **Followers.** An NPC with an article joining or leaving your party (the
  `party` of the events the game sends) gets "<name> travels with {{player}}."
  or "<name> no longer travels with {{player}}.", known to the party, then the
  hold. The last party seen is kept with the cursors (`last_party`).
- **Places found** (off by default). Your first visit in this playthrough to a
  place with an article of its own writes "{{player}} found <place>." for your
  party, then the hold. Places you clear are not covered: the game does not
  report a clear yet.
- **Background Life.** A finished fight (`core_bgl_encounter`) or a delivered
  letter (`core_bgl_letter`) between NPCs with an article counts as meeting
  (basic level both ways). A fight writes "<A> beat <B> in a fight." (or a draw,
  or broken up), with who was badly hurt or killed, on each fighter's article,
  heard in the hold after a day; one that killed someone spreads like any death.
  A letter writes "<A> wrote to <B>." for the two of them only. A fight or letter
  still in progress holds its cursor for two game days, then is passed over.

Only NPCs with an article take part, never the player, and private thoughts
(`bgl.thought`) are never read. Only holds, existing faction tags and NPC name
tags are written; never `!` or `common` on a level. Caps: `max_names_per_level`
gameplay names per article level (past it only basic-to-advanced moves),
`max_per_article_day` facts per article per game day, and up to 512 knows rows
and 20 text appends read per article.

**How it runs.** The `gameplay-oghma` worker (supervisor-run, no model or
network) reads the context events, death milestones, Background
Life fights and letters after the playthrough's cursors (`core_oghma_gameplay_state`) in batches of
`worker.batch`, inside one database-only transaction that holds the active
playthrough. A line still pending holds the cursor for ten minutes. A row
points at the event that caused it (`source_event_id`, cascade) or its
milestone, and carries its game time, so a load's rewind removes it with
everything after; the contact days go with their events. Event IDs only grow,
so the cursor stays valid after a rewind. While Gameplay Dynamic Oghma is off,
each run only moves the cursors and the remembered party past new play, so
nothing from that time is learned once it is back on.

**Rumors in prompts.** `RumorManager::rumorsFor()` fills the prompt's
`rumors` section with up to `rumors.in_prompt` of the newest live, active
facts (one per happening) that have reached the NPC, leaving out facts on,
about or done by the NPC itself. A fact with an expiry is told until it or its
latest renewal expires; one without (written before rumors had severities) for
`rumors.max_age_days`.

### Rumors: severity and the rumor judge

A death (event or off-screen milestone), a witnessed crime, a Background Life
fight, a follower joining or leaving, and the happenings below are rumors.
Each trigger scores its happening (`RumorSeverity`): the trigger's base, a
famous person (a Jarl or a great faction's officer), a follower, more deaths,
witnesses (one, then three or more), a city or town
(`Location::TOWN_KEYWORDS` through the parent chain) and a crime's bounty.
The score gives the rule severity, which sets reach and lifetime. Every number
is a global setting (`oghma.gameplay.rumors.*`, read once per worker run by
`RumorSeverity::load()`); the defaults are:

| Severity | Reach (`reach.<severity>`) | Lifetime (`lifetime.<severity>`, game days, 1–365) | Lowest score (`threshold.<severity>`) |
|---|---|---|---|
| minor | `witnesses`: the witnesses | 2 | below notable |
| notable | `hold`: + the hold and the person's factions | 7 | 3 |
| major | `neighbours`: + the neighbouring holds | 30 | 6 |
| legendary | `skyrim`: + all of Skyrim (never while `rumors.common_days` is 0) | 90, then lore for good | 9 |

Any severity may take any reach. The lowest scores (1–50) must rise from
notable to legendary; Settings refuses a value that breaks the order.

The lifetime is how long a rumor is told as news (the prompt's rumors section).
With `rumors.legendary_lore` (on), a legendary rumor then stays in its
articles' text for good, like a World Oghma append; off, it ends like any
other. Every other gameplay rumor (not one written by hand, not a fact without
a lifetime) is deleted with its spread and renew steps by the gameplay worker
`rumors.retire_after_days` (90, 0–365; 0 never deletes) game days after it
stops being told, so old rumors never pile up.

Score points (Settings → Context → Dynamic Oghma: Advanced Rumor Scores,
0–20 each): `points.death` 2, `points.murder` 3 (instead of death),
`points.crime` 1 (theft, pickpocketing), `points.assault` 2, `points.fight` 1,
`points.follower` 1, `points.famous` 7, `points.settlement` 1,
`points.witnessed` 1, `points.crowd` 1 for `crowd_size` (3) or more witnesses,
`points.bounty` 1 for a bounty of `bounty` (40) gold or more and
`points.big_bounty` 2 for `big_bounty` (1000) or more; `bounty` must stay
below `big_bounty`. The happenings below have their own base points:
`points.extra_death` 1 (each death of a group past the first),
`points.dragon_kill` 6, `points.stronger_kill` 3, `points.dragon_soul` 5,
`points.shout` 2, `points.transform` 4, `points.reanimate` 2,
`points.jarl_change` 7 and `points.hold_side` 9.

Witnesses never wait: a rumor is written active for them at once, with its
rule severity's expiry and `provenance.severity`, `score`, `trigger` and, for a
happening that can repeat, `renew_key`. It does not spread until it has a
verdict (`provenance.judge`).

**The judge** (`workers/RumorJudge`, the `rumor-judge` worker) reads the
undecided rumors (pending, or active with a severity and no verdict;
`core_oghma_update_unjudged_idx`), groups their rows by happening (event key),
and asks the decision model or Small background through
`DecisionBatch::chooseMany` two closed questions per
happening, six happenings per call (well under the 16 KB body): would people
spread it (`spread` | `none`), and how big is it (`minor` … `legendary`). An
answer below the 0.5 confidence floor keeps the rule severity. It captures the
rows with the timeline control values, calls with no transaction open, and
writes the verdicts only while no save or load happened meanwhile
(`OghmaGameplayDAO::judgeHappening()`, one guarded `UPDATE` of status, expiry
and provenance per happening; the only edit of a rumor besides a
suppression):

- `spread`: the judged severity sets reach and lifetime (from the fact's game time);
- `none`: an active rumor stays with its witnesses (minor), a pending one is suppressed;
- judge (`oghma.gameplay.rumors.judge`), Decisions or `rumors.enabled` off,
  or no usable connector: every rumor is published at once by its rule
  severity (`judge.source` `score`, reason `off`), without a warning;
- a renewal a repeat wrote before the verdict is cut to the judged lifetime;
- a failed call leaves the rumors undecided for the next run; one still
  undecided ten real minutes after it was written is published by score
  (reason `retry_window`).

**Repeats.** A repeat of a live (active or pending, unexpired) rumor with the
same renew key (`crime:<kind>:<victim>`, `fight:<pair>:<outcome>`,
`follower:<topic>:<joined|left>`) writes a `renew` row on each of its rows
instead of a new fact: it lives the rumor's own (judged) severity's lifetime
from the repeat, and the repeat's witnesses hear it. One renewal per fact and
game day. Renewals never count toward `max_per_article_day`; only active
facts do.

**Hand-written rumors** (the original CHIM's Add Rumor). Control Panel →
Dynamic Oghma → Add Rumor, or `POST /api/v1/edit/oghma-updates/rumor`
`{where, type?, text, lifetime_days?}`: a fact with `source = 'manual'` on the
hold's article (or Skyrim's for `everywhere`), heard at once by that hold (or
everyone) for 1 to 365 game days (default 7), dated like a manual append. It is
never judged and never spreads. A load keeps it; after loading an earlier save
it is told again once the game reaches the time it was added. Extend
(`POST …/<id>/extend {days}`) writes a renewal for any live rumor (one renewal
per fact and game day, whether an author's or a repeat's). Both need Dynamic
Oghma on and out of shadow mode.

**Happenings** (`GameplayOghmaBatch`, on the place's article, or its hold's
when the place has none; the game already reports each of them):

| Trigger | Template | Who hears it first |
|---|---|---|
| `rumors.group.min_deaths` (3, 2–50) or more deaths (`killed`/`died`, any killer, generic victims too) at one place within `rumors.group.window_hours` (24, 1–168) game hours | "{{player}} killed N people at <place>." or "N people were killed at <place>." | The latest death's witnesses; with none it is pending. Later deaths renew it; it bypasses the daily cap |
| `killed` with `foe: dragon` or `foe: stronger` | "<killer> slew a dragon at <place>." / "<killer> killed <victim>, a far stronger foe, at <place>." | Witnesses |
| `player.action` `dragon_soul` | "{{player}} absorbed a dragon's soul at <place>." | Witnesses |
| `shout` by the player in a city or town | "{{player}} used the Thu'um (<shout>) in <place>." | Witnesses |
| `transform` into a werewolf, werebear or vampire lord (the way back is not news) | "<actor> turned into a werewolf at <place>." | Witnesses |
| `reanimate` | "<caster> raised <target> from the dead at <place>." | Witnesses |
| `hold_jarl` milestone, reported live, differing from the hold's previous record | "<Jarl> is now the Jarl of <hold>." or "<hold> has no Jarl now." | The hold |
| `hold_owner` milestone, reported live, differing from the previous record (or the hold's starting side) | "<hold> now belongs to the Stormcloaks / the Empire." | The hold |

A witnessed happening without witnesses, an NPC actor others may not learn
about (`npc.tracked` off; such a victim or raised one is "someone"), a
milestone a load snapshot found (detected_by `snapshot`), a hold's first Jarl
record (the game reports every hold once when it starts watching) and a Jarl
the package does not list write nothing. Jarl and side changes are read with
the death milestones, on the same cursor. A group rumor the judge or an author
suppressed is not written again by later deaths in its window; a later death
renewing a pending group rumor tells its witnesses only once the judge keeps it.

**Daily scanner** (`workers/RumorScanner`, the `rumor-scanner` worker;
`rumors.scanner.enabled`, on, switches it alone). Once
the playthrough's newest event falls on a new game day (also after a sleep or
wait past midnight), the newest finished day that had events is read as a
compact Markdown log (the player's and NPCs' lines, notable actions,
Background Life fights, and the live rumors of that day and the week before; at most
`rumors.scanner.max_log_chars` (6,000, 1,000–20,000) characters,
the most important kept) and the background model
(`llm.background.large_connector_id`) is asked once, with the Markdown prompt
`templates/scan.md`, for up to `rumors.scanner.max_per_day` (3, 1–10) rumors as a JSON object: text, place,
people, severity, or `same_as` one of those live rumors. Each proposal is a pending
rumor on the place's article (else its hold's, else Skyrim's) for the judge;
a `same_as` renews that rumor. A quiet day (no line by the player, no notable
action, no fight) is marked without a call; without a background model
nothing is scanned. After a sleep of several days only the newest day is
scanned. `core_oghma_rumor_scan` keeps one marker per playthrough and day,
pointing at the day's last event; proposals are dated at that event and point
at it, so a load before it removes them with the marker and the day is
scanned again. A failed call leaves the day for the next run.

**Rewind.** Rumors, renewals and spread steps carry their game time and
source event, so loading an earlier save removes them; verdicts on rumors
before the save point stay. A death already recorded, in any status, is never
written again.

**Settings** (`oghma.gameplay.*`, global unless noted): `enabled` (on; the
worker, the death watch and gameplay rows in prompts), `shadow` (off; records
but keeps everything out of prompts), `knows.enabled`, `knows.talk_days` (3),
`knows.party_days` (3), `knows.bgl_counts`,
`knows.max_names_per_level`
(64), `facts.deaths`, `facts.crime_murder`, `facts.crime_assault`,
`facts.crime_theft`, `facts.crime_pickpocket`, `facts.place_articles`,
`facts.max_per_article_day` (3), `rumors.enabled`, `rumors.hold_days` (1),
`rumors.faction_days` (2), `rumors.neighbour_days` (3), `rumors.common_days`
(5; 0 never), `rumors.in_prompt` (3, every scope), `rumors.max_age_days` (10,
every scope), `rumors.judge` (on), the rumor severity table above
(`rumors.lifetime.*`, `rumors.reach.*`, `rumors.legendary_lore`,
`rumors.retire_after_days`, `rumors.threshold.*`, `rumors.points.*`,
`rumors.crowd_size`, `rumors.bounty`, `rumors.big_bounty`), the happening
and scanner numbers (`rumors.group.window_hours`, `rumors.group.min_deaths`,
`rumors.scanner.enabled`, `rumors.scanner.max_log_chars`,
`rumors.scanner.max_per_day`), `npc.learns` and `npc.tracked` (on, every
scope: whether an NPC
learns from play, and whether others learn about it), `worker.batch` (500),
`bgl.enabled`, `bgl.facts`, `bgl.letters`, `lore.enabled`, `lore.per_line` (2),
`places.discovered` (off), `books.enabled`, `books.topics_per_book` (3) and
`followers.enabled`.

**Admin.** Control Panel → Dynamic Oghma lists gameplay rows beside the quest
appends, filtered by system (`filter[source]=quest|gameplay`) and kind
(`filter[kind]`), with each row's reason (rule, days, step), audience, a
rumor's severity, the judge's verdict (or "Waiting") and when it stops being
told. Any row can be suppressed or restored, a pending one too (the judge then
skips it); a suppressed knows edge is not written again. A live rumor can be
extended by 7 game days, and Add Rumor writes one by hand.

**Rumors list.** Dynamic Oghma → Rumors (`list=rumors`, read from
`GET /api/v1/edit/oghma-updates/rumors`) shows one line per rumor: per
happening (the rows sharing an event key, such as a death's victim, killer
and place articles), and each hand-written rumor on its own. Each line has
its text, source (the trigger, the daily scanner or the author), severity
and score, verdict, state (live, pending, suppressed, expired or lore), how
far it has travelled with the game day of each step and the next one due,
who knows it, its articles and when it stops being told. Filters: state
(default live and pending), source, severity, hold and search. Suppress,
Restore and Extend apply to every article of the happening through the
per-row routes, with their rules. A summary counts rumors by state and
today's by source.

## Not done here

The catalog package source is `Dwemer-Dynamics/HerikaServer`
`5fe38b770ac5f0c989d24ae2e2e24ac758e35351`, copied byte for byte; it is
repository-reviewed data, not a claim of independent lore accuracy. The
donor's ontology is not included because its manifest checksum does not
match the donor file.

DAO registration in `Database::DAOS`, the edit API entries and editor seam,
the UI, and passing the player's line from `ContextManager` live in the
shared files, not in this component's files. Gameplay Dynamic Oghma does not
know about places you clear (the game does not report it) and writes no
memories. Dynamic Oghma rules for Creation Club and mod
quests, actor-death rules, and model-written appends are not in the bundled
package yet; the format and the endpoints already carry them.
