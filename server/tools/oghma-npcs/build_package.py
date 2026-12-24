"""Builds the bundled NPC article supplement package from the candidates and the generated texts, and checks them.

Usage: python -I build_package.py <candidates.jsonl> <bind_only.jsonl> <generated dir> <catalog articles.json>
                                  <npc_biographies.json> <package out dir> <review.md> <model>

Reads every generated articles-*.jsonl in <generated dir> (the last good line per topic wins). Writes articles.json,
subjects.json and manifest.json (format chim-oghma-catalog 1, catalog_version starting "npcs-") and a review file:
what is missing, what was flagged, and a sample. Text that repeats ten or more words in a row from the stock
biographies or the supplied catalog is refused, so no article copies existing text. Nothing is sent anywhere.
"""
import collections
import glob
import hashlib
import json
import os
import re
import sys

CANDIDATES, BIND_ONLY, GENERATED, CATALOG, BIOS, OUT, REVIEW, MODEL = sys.argv[1:9]
# The reader tags build_candidates.py wrote (topic => tags), beside the candidates.
READER_TAGS = os.path.join(os.path.dirname(os.path.abspath(CANDIDATES)), 'reader_tags.json')
# Who knows each person: the prune pass's kept names (ties/ties-*.jsonl) and the reviewed overrides, beside the candidates.
TIES_DIR = os.path.join(os.path.dirname(os.path.abspath(CANDIDATES)), 'ties')
OVERRIDES = os.path.join(os.path.dirname(os.path.abspath(CANDIDATES)), 'tie_overrides.json')
CATALOG_VERSION = 'npcs-skyrim-vanilla-20261215-v3'
ROW_FIELDS = ['topic', 'aliases', 'retrieval_phrases', 'topic_desc', 'knowledge_class', 'topic_desc_basic',
              'knowledge_class_basic', 'tags', 'category']
NGRAM = 12
# Basic text is what anyone in the hold knows at the start; these words usually mean a later event leaked in.
SPOILER = re.compile(r'\b(was killed|killed by|died|dies|death of|grieved|mourned|mourns|the late|betrayed|betrays|traitor|thane|dragonborn|dovahkiin|'
                     r'after the war|will later|eventually|turns out|revealed)\b', re.I)


def php_json(value):
    """Matches PHP json_encode(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) for the checksum."""
    return json.dumps(value, ensure_ascii=False, separators=(',', ':'))


def words(text):
    return re.findall(r"[a-z0-9']+", text.lower())


def ngrams(text):
    w = words(text)
    return {' '.join(w[i:i + NGRAM]) for i in range(len(w) - NGRAM + 1)}


def clean(text):
    return re.sub(r'\s+', ' ', text.replace(' ', ' ').replace(' ', ' ')).strip()


candidates = [json.loads(line) for line in open(CANDIDATES, encoding='utf-8')]
bind_only = [json.loads(line) for line in open(BIND_ONLY, encoding='utf-8')]
generated = {}
errors = {}
for path in sorted(glob.glob(os.path.join(GENERATED, 'articles-*.jsonl'))):
    for line in open(path, encoding='utf-8'):
        row = json.loads(line)
        if 'error' in row:
            errors[row['topic']] = row['error']
        else:
            generated[row['topic']] = row
            errors.pop(row['topic'], None)

catalog = json.load(open(CATALOG, encoding='utf-8'))
taken_names = {}
for article in catalog:
    for name in [article['topic'].replace('_', ' ')] + [a.strip() for a in article['aliases'].split(',') if a.strip()]:
        taken_names[name.lower()] = article['topic']
source_grams = set()
for article in catalog:
    source_grams |= ngrams(article['topic_desc'] + ' ' + article['topic_desc_basic'])
with open(BIOS, encoding='utf-8') as stream:
    for row in json.load(stream):
        for value in row.values():
            if value:
                source_grams |= ngrams(value)

name_owner = collections.Counter()
for c in candidates:
    name_owner[c['name'].lower()] += 1
    for alias in c['aliases']:
        name_owner[alias.lower()] += 1

kept = {}
for path in sorted(glob.glob(os.path.join(TIES_DIR, 'ties-*.jsonl'))):
    for line in open(path, encoding='utf-8'):
        row = json.loads(line)
        if 'error' not in row:
            kept[row['topic']] = row['keep']
overrides = {k: v for k, v in json.load(open(OVERRIDES, encoding='utf-8')).items() if not k.startswith('_')} if os.path.exists(OVERRIDES) else {}
unpruned = []

rows, subjects, flags, missing = [], [], collections.defaultdict(list), []
for c in candidates:
    text = generated.get(c['topic'])
    if text is None:
        missing.append((c['topic'], errors.get(c['topic'], 'not generated')))
        continue
    basic, advanced = clean(text['basic']), clean(text['advanced'])
    copied = (ngrams(basic) | ngrams(advanced)) & source_grams
    if copied:
        missing.append((c['topic'], 'repeats existing text: ' + sorted(copied)[0]))
        continue
    for level, text in (('basic', basic), ('advanced', advanced)):
        if SPOILER.search(text):
            flags[c['topic']].append(f'{level}: ' + SPOILER.search(text).group(0))
    # An alias is kept only when no other article, alias or candidate uses the same name.
    aliases = [a for a in c['aliases'] if a.lower() not in taken_names and name_owner[a.lower()] == 1]
    facts = c['facts']
    keywords = [facts['race'], facts['class']] + facts['factions'][:4] + [p.split(' @ ')[0] for p in facts['places'][:2]]
    # Advanced: their name and hall faction, the people tied to them by relationship records, the people the prune pass
    # kept from shared places and groups, then the reviewed overrides.
    ties = c.get('tie_candidates', [])
    names = {t['tag'] for t in ties if t['why'] == 'relationship'}
    if any(t['why'] != 'relationship' for t in ties):
        if c['topic'] in kept:
            names |= set(kept[c['topic']])
        else:
            unpruned.append(c['topic'])
    override = overrides.get(c['topic'], {})
    names = (names | set(override.get('add', []))) - set(override.get('remove', []))
    advanced_tags = sorted(set(c['advanced_tags']) | names)
    ordered = {
        'topic': c['topic'],
        'aliases': ', '.join(aliases),
        'retrieval_phrases': '',
        # Someone who knows them directly gets only the advanced level, so it always starts with the basic facts.
        'topic_desc': (basic + ' ' + advanced).strip(),
        'knowledge_class': ', '.join(advanced_tags),
        'topic_desc_basic': basic,
        'knowledge_class_basic': ', '.join(sorted(set(c['basic_tags']) - set(override.get('basic_remove', [])))),
        'tags': ', '.join(dict.fromkeys(k.strip() for k in keywords if k and k.strip())),
        'category': 'npcs',
    }
    row = dict(ordered)
    row['row_sha256'] = hashlib.sha256(php_json(ordered).encode('utf-8')).hexdigest()
    rows.append(row)
    subjects += [{'plugin': s['plugin'], 'formid': s['formid'], 'topic': c['topic']} for s in c['subjects']]
for b in bind_only:
    subjects += [{'plugin': s['plugin'], 'formid': s['formid'], 'topic': b['topic']} for s in b['subjects']]

rows.sort(key=lambda r: r['topic'])
subjects.sort(key=lambda s: (s['plugin'], s['formid']))
seen = set()
for s in subjects:
    key = (s['plugin'], s['formid'])
    if key in seen:
        raise SystemExit(f'base record bound twice: {key}')
    seen.add(key)

bound = {r['topic'] for r in rows} | {b['topic'] for b in bind_only}
reader_tags = {topic: tags for topic, tags in json.load(open(READER_TAGS, encoding='utf-8')).items() if topic in bound and tags}

os.makedirs(OUT, exist_ok=True)
articles_json = php_json(rows).encode('utf-8')
subjects_json = php_json(subjects).encode('utf-8')
open(os.path.join(OUT, 'articles.json'), 'wb').write(articles_json)
open(os.path.join(OUT, 'subjects.json'), 'wb').write(subjects_json)
reader_json = php_json(dict(sorted(reader_tags.items()))).encode('utf-8')
open(os.path.join(OUT, 'reader_tags.json'), 'wb').write(reader_json)
manifest = {
    'format': 'chim-oghma-catalog', 'format_version': 1, 'catalog_version': CATALOG_VERSION,
    'articles_file': 'articles.json', 'articles_sha256': hashlib.sha256(articles_json).hexdigest(),
    'articles_bytes': len(articles_json), 'row_count': len(rows), 'row_fields': ROW_FIELDS,
    'subjects_file': 'subjects.json', 'subjects_sha256': hashlib.sha256(subjects_json).hexdigest(),
    'subjects_bytes': len(subjects_json), 'subject_count': len(subjects),
    'reader_tags_file': 'reader_tags.json', 'reader_tags_sha256': hashlib.sha256(reader_json).hexdigest(),
    'reader_tags_bytes': len(reader_json), 'reader_topic_count': len(reader_tags),
    'generated_with': {
        'model': MODEL,
        'facts': 'read-only xEdit dump of Skyrim.esm, Update.esm, Dawnguard.esm, HearthFires.esm, Dragonborn.esm and the '
                 'installed Creation Club plugins; short hints from data/npc_biographies.json (MIT)',
        'tooling': 'tools/oghma-npcs',
    },
}
open(os.path.join(OUT, 'manifest.json'), 'w', encoding='utf-8', newline='\n').write(json.dumps(manifest, indent=2, ensure_ascii=False) + '\n')

tiers = collections.Counter(c['tier'] for c in candidates if c['topic'] in {r['topic'] for r in rows})
with open(REVIEW, 'w', encoding='utf-8') as out:
    out.write(f'# NPC article package review ({CATALOG_VERSION})\n\n')
    out.write(f'- Articles: {len(rows)} (tier 1: {tiers[1]}, tier 2: {tiers[2]}, tier 3: {tiers[3]})\n')
    out.write(f'- Subject bindings: {len(subjects)} ({len(bind_only)} people bound to existing catalog articles)\n')
    out.write(f'- With advanced text beyond the basic: {sum(1 for r in rows if r["topic_desc"] != r["topic_desc_basic"])}; with an alias: {sum(1 for r in rows if r["aliases"])}\n')
    out.write(f'- Reader tags for {len(reader_tags)} NPCs\n')
    sizes = sorted(len([t for t in r['knowledge_class'].split(', ') if t]) for r in rows)
    out.write(f'- Advanced tags per article: median {sizes[len(sizes) // 2]}, max {sizes[-1]}; '
              f'articles whose candidates were not pruned: {len(unpruned)}\n')
    out.write(f'- Left out: {len(missing)}; flagged for a spoiler word in basic text: {len(flags)}\n\n')
    out.write('## Left out\n\n' + ''.join(f'- `{t}`: {why}\n' for t, why in missing) + '\n')
    out.write('## Flagged\n\n' + ''.join(f'- `{t}`: {"; ".join(f)}\n' for t, f in sorted(flags.items())) + '\n')
print(json.dumps({'articles': len(rows), 'subjects': len(subjects), 'missing': len(missing), 'flagged': len(flags),
                  'articles_bytes': len(articles_json)}))
