# CHIM stock NPC biographies

The first release has 1,293 English profiles in `npc_biographies.json`.
Each key owns one biography. The reviewed map `npc_biography_identities.json`
identifies 921 placed actors for 898 profiles in Skyrim and its official DLC.
Of the remaining 395 profiles, 38 allow a guarded name and race match. The
other 357 remain available to browse and copy manually.

The source credits, original database provenance and MIT license are in
`npc_biographies.LICENSE.txt`. The English data includes CHIM corrections
to misplaced fields, race tags, encoding, goals and assumed player relationships.
The 1,158 original Spanish reference rows in `npc_biography_translations.json`
are preserved separately. They do not participate in matching or registration.

## Install and update

Run `php bin/npc-biographies.php verify` to check the release package offline.
Stop writers, back up the database and run `php bin/migrate.php` during setup
or upgrade. This reconciles the stock names, actor bindings and package state
in the migration transaction. Browsing reads these installed rows. Repeating
setup leaves existing NPCs, the import ledger and authored templates alone.
Use an empty database for the first release. Pre-release databases are unsupported.

For a content update, edit the UTF-8 JSON and review the bindings together.
Update `CATALOG_VERSION`, `CATALOG_ROWS` and `CATALOG_DIGEST` in
`NpcBiographyImport` and their counterparts in the map. Then refresh
`IDENTITY_DIGEST` from the finished map. Both SHA-256 values cover the whole
corresponding file with LF line endings, including the final newline. Run
verification and test a fresh install and a repeat update on a disposable copy.
The upgrade drops the old NPC skills column and removes imported Expertise
suffixes that match the NPC's recorded stock or template import. It preserves edited prose and game readings.

## Registration and editing

An enabled authored actor template takes precedence over a base template.
When neither applies, registration tries the exact placement and base first.
The original plugin and local FormID identify each record. Keep those IDs
through overrides. Check every placement against its base in the masters
identified in the map. Distinct quest variants may share one biography only
when every such entry is `exact_only`. Exclude decoys and ambiguous names.
A name-only import cannot reserve the biography against a later exact actor.

An actor receives a stock import once. Existing text, empty strings and locked
profiles are preserved. The ledger continues to protect later clears across
catalog revisions. The library shows one row per name. Reset NPC looks up
the registered actor and base, including a renamed NPC or a quest variant,
then offers text for review in the draft. Only Save writes that draft.

## Importing into registered NPCs

`bin/npc-biographies.php` copies biographies into NPCs that are already
registered. Back up the database first. Review the `--fill-null` dry run before
adding `--apply`. This uses the same field checks and ledger as registration.
Stock imports defer to explicit templates (`template_precedence`).

```
php bin/npc-biographies.php verify
php bin/npc-biographies.php import
php bin/npc-biographies.php import --fill-null
php bin/npc-biographies.php import --fill-null --apply [--only=hulda,lydia]
```

`verify` checks the stock data and identity map without a database. `import` is a dry run that
prints one JSON line per considered placement or unmatched key, and a summary. Only
`--fill-null --apply` writes, in one transaction. Rules
(`NpcBiographyImport`):

- **Exact matches** use the original plugin and local FormID for both
  placement and base. A later plugin can override either record without
  changing identity. A known placement with a missing or conflicting base
  stays blocked. A different reported race gives `imported_with_race_override`.
- **Name fallback** uses the registered canonical name only when no exact
  match wins. Lowercase letters, whitespace joined with underscores and
  straight apostrophes and hyphens match the default English catalog key.
  The verified catalog has one row per key. Translations are separate
  display text and never compete for a match. Multiple eligible actors
  for one name in a backfill give `ambiguous_name`.
- **Eligibility** excludes runtime references, missing bases, template
  actors, generic names, multiple named records and conflicting reviewed
  identities. A name needs a known race in the same family. Nord, Breton,
  Imperial, Redguard and Elder are human. High, Dark, Wood and Snow Elves
  share a family. Other races stay separate. Child and vampire variants
  follow their race. A family conflict gives `race_family_mismatch`.
- **Audit** records `imported_by_name` and any race difference in
  `core_npc_biography_import.match_report`. A name import never reserves
  the slot for a later exact actor. Registration logs skipped name matches.
  The dry run shows the proposed match and the command reports rejections.
- **Fields:** only NULL columns are filled, and each NPC is imported once
  (`core_npc_biography_import`), so a field cleared later, or rewound by a
  load, is never filled again. The columns are `core`, `npc_static_bio`, `personality`, `speechstyle`, `appearance`,
  `occupation`, `goals`, `sentiments`, `oghma_knowledge_tags` and `voiceid`. `voiceid` is NULL in every shipped row,
  so the current catalog assigns no voices. `sentiments` is a JSON text in the
  `chim-sentiment-seed-1` format (`NpcProfileValues::validateSentimentSeed()`):
  for each named NPC (kind `npc`; never a group, faction, place, god or unnamed
  role), a 17-feeling vector, Context or History evidence and the relation, note,
  best and worst text. It is stored in `core_npc.sentiments` and shown read only;
  when the NPC is registered it starts the NPC's NPC -> NPC sentiments in the
  active save (`SentimentSeeds`, see `managers/SentimentManager/README.md`). It was
  made by fixed rules from the stock biographies, with every feeling and evidence
  strength rounded to a multiple of 5. An NPC whose biography named no one gets an
  empty `targets` object. Names in the JSON cannot identify directed character pairs
  in a specific playthrough. An NPC's Custom text
  (`core_npc_custom`) is never read or written.

### Importing a CSV

`--csv=<file>` imports the rows of a CSV in the original CHIM `bio_templates`
format (the donor's `data/example_bios_format.csv` at the pinned commit) in
place of the catalog. Use the same dry run and opt-in flags. CSV imports require an exact
placement and base. They share the per-NPC ledger with stock imports.

```
php bin/npc-biographies.php import --csv=bios.csv
php bin/npc-biographies.php import --csv=bios.csv --fill-null
php bin/npc-biographies.php import --csv=bios.csv --fill-null --apply [--only=hulda]
```

A small `bios.csv`:

```
npc_name,core,npc_static_bio,personality,speechstyle,goals,voiceid
hulda,Owner of the Bannered Mare.,"Runs the inn in Whiterun.
Knows every regular by name.","Warm, shrewd.",Plain and friendly.,Keep the Bannered Mare full.,femalenord
lydia,Housecarl of Whiterun.,,"Loyal, dry.",Blunt.,"* Protect the Thane
* Carry the Thane's burdens",
```

- **Format:** UTF-8 with or without a byte order mark, comma separated,
  RFC 4180 quoting (`""` inside quotes, values may span lines), CRLF or LF.
  The header names the columns in any order: `npc_name` and any of the donor's
  other fifteen, each once. Every row needs exactly the header's fields. A
  file over 4 MiB, 2000 rows or 20000 characters in a value, an unknown or
  repeated column, a misplaced or open quote, a wrong field count, or an
  empty or repeated `npc_name` rejects the whole file before the database is
  opened; nothing is written.
- **Identity:** `npc_name` is looked up in the identity map, exactly as for
  the catalog; display names are never compared and the CSV's `refid`
  identifies nothing. Rows the map does not map, including its `unmatched`
  rows, are reported as `unmapped` and never written.
- **Fields:** the same columns as the catalog import, read the same way (empty
  is no value). Legacy `skills` columns are ignored. A one-line
  plain-text `goals` is one active goal; several goals must be `* text`
  bullets, and anything else is `unusual_catalog_value`. Goals are never
  marked complete. `oghma_knowledge_tags` fills only NULL values.
  `sentiments`, the donor's `relationships`, `gender`, `race`,
  `refid` and `tts_filter_preset` are accepted and ignored (listed in
  `csv_ignored_columns`): voice filters stay with the NPC editor.
- **Once:** an NPC already imported, from the catalog or a CSV, is
  `already_imported` and never changed. A CSV row that fills at least one
  field uses up that NPC's one import, even if its other fields are empty or
  kept; a row that fills nothing is `nothing_to_fill` and is not recorded.
  The ledger records the SHA-256 of the CSV file as it was read
  (`csv_digest` in the summary), not the catalog's.
- Not supported: voice filter input (`tts_filter_preset` is ignored),
  uploading from the UI or HTTP, updating stored values, and NPCs that are
  not registered.
