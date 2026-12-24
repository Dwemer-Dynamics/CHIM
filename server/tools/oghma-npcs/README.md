# Oghma NPC articles: build tooling

These scripts build the bundled `npcs` Oghma supplement
(`resources/oghma/npcs/skyrim-vanilla-v1/`), an article for every named NPC. They run offline on a developer
machine; the server never runs them. See "NPC articles" in `managers/OghmaManager/README.md` for what the package
holds and how chim imports it.

## Steps

1. **Dump the game facts** with the read-only xEdit script `dump_npc_facts.pas`. Load the base game, its DLCs and
   the Creation Club plugins, apply the script to any one file, and nothing is saved. For every master `NPC_` record
   with a name, it writes one JSON line to the path at the end of the script:
   - identity, flags, race, class and voice;
   - factions with rank titles;
   - placement cell and location, and owned cells;
   - relationship records;
   - the named quests that refer to the NPC.

2. **Choose who gets an article:**

   ```
   python -I build_candidates.py npc_facts.jsonl <catalog articles.json> data/npc_biographies.json <out dir>        location_holds.tsv
   ```

   Records are grouped by name, then sorted into three tiers:
   - **Tier 1:** essential, protected, rulers, or named by two or more quests.
   - **Tier 2:** other unique named humanoids and dragons.
   - **Tier 3:** placed one-off named people.

   Unnamed, template and generically named actors are left out. So are titles that are not one person's name; a short
   reviewed list covers those. People the primary catalog already has go to `bind_only.jsonl` and only get subject
   bindings. Tags and aliases follow the rules in the OghmaManager README.

   It also decides the knowledge tags (see "Who knows whom" in the OghmaManager README), using only holds, existing
   faction tags and NPC names:
   - each article's basic tags (hold, route, `common` for a Jarl, big faction for leaders and officers, own name);
   - its advanced tags (own name, hall faction);
   - its tie candidates (the people who may know it personally, each with why);
   - each NPC's reader tags (its holds and faction tags).

   `location_holds.tsv` maps a location name to its hold. It is read from chim's location catalog, so places
   outside towns (strongholds, mines, forts, Solstheim) get their hold.

   Output: `candidates.jsonl`, `bind_only.jsonl`, `reader_tags.json` and `excluded.tsv` (every dropped name, with
   the reason).

3. **Write the texts:**

   ```
   php generate.php --candidates=candidates.jsonl --out=articles-0.jsonl --connector=<id> [--shard=0/4]
   ```

   It runs in a chim installation and calls one saved LLM connector through `LLMWrapper`, so the key stays in chim.
   The model sees only the candidate's facts and the short stock-biography hints. Each reply must:
   - be `{"basic", "advanced"}`;
   - fit the length limits;
   - name the person;
   - use no out-of-world words.

   A reply that fails is retried once, then recorded with `error`. A run can be stopped and started again, and
   shards can run in parallel. Run failed topics again with `--only=<topics>` into another `articles-*.jsonl`.

   Options used for the bundled package:
   - `--model=z-ai/glm-5.3`, run through a connector that uses the shared OpenRouter key; the connector itself is not
     changed.
   - `--notes=review_notes.json` for the reviewed corrections. The seven housecarls serve no Thane yet, Roggvir still
     awaits execution, and one text is reworded so it doesn't repeat its stock biography.

   Reasoning is kept low and left out of the reply, so a reasoning model always has room for the JSON.

4. **Decide who knows each person personally:**

   ```
   php prune_ties.php --candidates=candidates.jsonl --out=ties/ties-0.jsonl --connector=<id> [--model=...] [--shard=0/4]
   ```

   For each article whose tie candidates include people who only share a place or a group with the NPC, the model
   keeps those who would know the NPC personally. People in the game's relationship records are always kept. The
   bundled result is `ties/ties-kept.jsonl`. `tie_overrides.json` then adds or removes names (and can take a tag off a
   basic level) where the game data is wrong.

5. **Build and check the package:**

   ```
   python -I build_package.py candidates.jsonl bind_only.jsonl <dir with articles-*.jsonl> <catalog articles.json> \
       data/npc_biographies.json resources/oghma/npcs/skyrim-vanilla-v1 review.md <model>
   ```

   It writes `articles.json`, `subjects.json` and `manifest.json` with checksums matching the chim importer. Text is
   refused if it repeats twelve or more words in a row from the stock biographies or the supplied catalog. Basic text
   that sounds like a later event ("was killed", "Thane") is flagged in `review.md` for a person to check.

6. Run `php bin/oghma-catalog.php verify`, then `import --bundled --dry-run`.

7. **Add the person facts to the dynamic rules:**

   ```
   python -I apply_person_appends.py person_appends.json resources/oghma/updates/skyrim-vanilla-v1        resources/oghma/npcs/skyrim-vanilla-v1/articles.json
   ```

   Each fact goes at the end of its rule, so no stored append changes its index, and the manifest is rewritten.
   Running it again adds nothing. Check the result with `php bin/oghma-catalog.php verify-updates`.

## Rules for the text

- Write it in the model's own words, from the facts. Never give the model wiki pages, guides or other outside text.
- Describe each person as at the start of the game. Later events come from Dynamic Oghma appends.
- Never name the player, quests, game mechanics, plugins or editor IDs.
