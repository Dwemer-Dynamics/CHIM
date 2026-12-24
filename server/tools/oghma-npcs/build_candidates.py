"""Builds the NPC article candidate list from an xEdit NPC facts dump (dump_npc_facts.pas).

Usage: python -I build_candidates.py <npc_facts.jsonl> <catalog articles.json> <npc_biographies.json> <out_dir>

Groups NPC_ records by name, keeps named unique people (tiered), and writes:
  candidates.jsonl  one object per article: topic, name, tier, facts, stock bio hints, aliases, tags, subjects
  bind_only.jsonl   people the catalog already has an article for: only their base records are bound
  excluded.tsv      every dropped name with the reason
Reads only local files; calls no model.
"""
import collections
import json
import re
import sys

FACTS, CATALOG, BIOS, OUT = sys.argv[1:5]
# Optional: a "location name<TAB>hold name" file (chim's location catalog), so places outside towns get their hold.
LOCATION_HOLDS = sys.argv[5] if len(sys.argv) > 5 else None
HOLD_NAMES = {'whiterun': 'whiterun', 'the rift': 'rift', 'the reach': 'reach', 'eastmarch': 'eastmarch', 'haafingar': 'haafingar',
              'falkreath': 'falkreath', 'the pale': 'pale', 'winterhold': 'winterhold', 'hjaalmarch': 'hjaalmarch', 'solstheim': 'solstheim'}
location_hold = {}
if LOCATION_HOLDS:
    for line in open(LOCATION_HOLDS, encoding='utf-8'):
        location, _, hold = line.rstrip('\n').partition('\t')
        if hold.lower() in HOLD_NAMES:
            location_hold[location.strip().lower()] = HOLD_NAMES[hold.lower()]

HUMANOID = re.compile(
    r'^(Nord|Imperial|Breton|Redguard|HighElf|WoodElf|DarkElf|Orc|Khajiit|Argonian|Elder|SnowElf|Dremora|DA13Afflicted|'
    r'Dragon|Alduin|DLC1Nord|DLC1Dark|DLC1High|DLC1Wood|DLC1Orc|DLC1Redguard|DLC1Breton|DLC1Imperial|DLC1Khajiit|DLC1Argonian|'
    r'DLC1Elder|DLC1SnowElf|DLC1UndeadDragon|DLC1Vampire|DLC1Black|DLC2Miraak|DLC2DarkElf|DLC2Nord|DLC2Ash|DLC2Rieklings?|'
    r'Nord.*Vampire|.*RaceVampire|Manakin|Falmer)', re.I)
GENERIC_WORDS = re.compile(
    r'\b(guard|bandit|soldier|draugr|skeleton|vampire|necromancer|conjurer|cultist|citizen|prisoner|farmer|miner|courier|'
    r'dremora|falmer|giant|spriggan|wolf|bear|troll|chaurus|spider|skeever|priest|riekling|villager|beggar|hagraven|elemental|'
    r'atronach|initiate|adept|apprentice|novice|ghost|guardian|servant|thrall|fighter|scout|archer|warrior|marauder|outlaw|'
    r'highwayman|thug|brigand|patrol|sentry|traveller|traveler|pilgrim|refugee|worshipper|wanderer|assassin|mage|hunter|'
    r'woman|man|boy|girl|child|stormcloak|imperial|thalmor|forsworn|legionnaire|nobleman|noblewoman|barkeep|butcher|'
    r'merchant|headsman|torture victim|afflicted|captive|spirit|dragon priest|wizard|sorcerer|witch|warlock|corpse|shade)\b', re.I)
TIER3_WORDS = re.compile(r'^(assistant|researcher|enforcer|knight|shaman|gent|maiden|collector|master|captain|pirate|dawn|'
                         r'scholar|doubt|confidence|anger|sacrifice|buyer|dealer|bouncer|bodyguard|alchemist|bard|plaque|hatchery|'
                         r"fisherman|mythic|alik'r|ancient|blue|god|champion|temple|priestess|ritual|vigilant|sultry|self|sild)$")
JUNK_EDID = re.compile(r'(test|audio|dummy|template|placeholder|^aaa|_copy|copy\d|deleted)', re.I)

# Faction editor ID (prefix or exact) => knowledge tag of the existing catalog vocabulary.
FACTION_TAGS = [
    ('CompanionsFaction', 'companions'), ('CompanionsCircle', 'companions'),
    ('ThievesGuildFaction', 'thieves_guild'), ('DarkBrotherhoodFaction', 'dark_brotherhood'),
    ('CollegeofWinterholdFaction', 'college_of_winterhold'), ('BladesFaction', 'blades'),
    ('DLC1VampireFaction', 'volkihar'), ('DLC1DawnguardFaction', 'dawnguard'), ('DLC1HunterFaction', 'dawnguard'),
    ('CWImperialFaction', 'imperial_legion'), ('PenitusOculatusFaction', 'imperial_legion'), ('CWSonsFaction', 'stormcloaks'),
    ('ThalmorFaction', 'thalmor'), ('ForswornFaction', 'forsworn'), ('MS02ForswornFaction', 'forsworn'),
    ('DLC2SkaalVillageCitizenFaction', 'skaal'), ('EastEmpireFaction', 'east_empire_company'),
    ('DLC2RedoranFaction', 'house_redoran'), ('DLC2TelvanniFaction', 'house_telvanni'), ('DLC2HouseHlaaluFaction', 'house_hlaalu'),
    ('DLC2MoragTongFaction', 'morag_tong'),
]
# Faction tags (existing vocabulary) of small factions that share one hall: a member's article opens its advanced level
# to the whole faction, so fellow members are not listed by name.
HALL_FACTIONS = {'companions', 'thieves_guild', 'dark_brotherhood', 'college_of_winterhold', 'blades', 'skaal', 'volkihar',
                 'dawnguard', 'house_telvanni'}
# Big factions: members do not know each other, but they have heard of their leaders and officers (basic level).
BIG_FACTIONS = {'imperial_legion', 'stormcloaks', 'thalmor', 'forsworn', 'east_empire_company'}
OFFICER_NAMES = {'Ulfric Stormcloak', 'Galmar Stone-Fist', 'General Tullius', 'Legate Rikke', 'Elenwen', 'Ondolemar', 'Ancano',
                 'Madanach', 'Commander Maro', 'Orthus Endario', 'Captain Aldis', 'Hjornskar Head-Smasher'}
OFFICER_TITLE = re.compile(r'^(Legate|General|Captain|Commander|Praefect|First Emissary|Justiciar)\b')
HOLD_TAGS = [
    ('Whiterun', 'whiterun'), ('Riverwood', 'whiterun'), ('Rorikstead', 'whiterun'), ('Eastmarch', 'eastmarch'), ('Windhelm', 'eastmarch'),
    ('Kynesgrove', 'eastmarch'), ('Rift', 'rift'), ('Riften', 'rift'), ('Ivarstead', 'rift'), ('Shor', 'rift'),
    ('Haafingar', 'haafingar'), ('Solitude', 'haafingar'), ('Dragon Bridge', 'haafingar'), ('Reach', 'reach'), ('Markarth', 'reach'),
    ('Karthwasten', 'reach'), ('Pale', 'pale'), ('Dawnstar', 'pale'), ('Falkreath', 'falkreath'), ('Helgen', 'falkreath'),
    ('Hjaalmarch', 'hjaalmarch'), ('Morthal', 'hjaalmarch'), ('Winterhold', 'winterhold'), ('Solstheim', 'solstheim'),
    ('Raven Rock', 'solstheim'), ('Skaal', 'solstheim'), ('Tel Mithryn', 'solstheim'),
]
CRIME_HOLD = {
    'CrimeFactionWhiterun': 'whiterun', 'CrimeFactionEastmarch': 'eastmarch', 'CrimeFactionRift': 'rift',
    'CrimeFactionHaafingar': 'haafingar', 'CrimeFactionReach': 'reach', 'CrimeFactionPale': 'pale',
    'CrimeFactionFalkreath': 'falkreath', 'CrimeFactionHjaalmarch': 'hjaalmarch', 'CrimeFactionWinterhold': 'winterhold',
    'DLC2CrimeRavenRockFaction': 'solstheim', 'DLC2SkaalVillageCrimeFaction': 'solstheim',
}
EXTRA_GENERIC = {'wood', 'cutter', 'woodcutter', 'werebear', 'werewolf', 'bear', 'hound', 'old', 'man', 'lady', 'lord'}
# Reviewed by hand: titles that pass the name test but are not one person's name.
EXCLUDE_NAMES = {'Affable Gent', 'Champion of Boethiah', 'Knight of the Crypt', 'Synod Researcher', 'Blasphemous Priest',
                 'Desperate Gambler', 'Dishonored Skald', 'DomnaMagia', 'Griefstricken Chef', "Helgi's Ghost", 'Indolent Farmer',
                 'Itinerant Lumberjack', 'Torturer', 'Traveling Dignitary', 'Unemployed Laborer', 'Nord',
                 'Farmer', 'Madwoman', 'Arena Fan', 'Orc Adventurer', 'Prisoner', 'Nervous Patron', "Torturer's Assistant"}
# Small groups whose members live or work together, so they know each other directly. They are not tags: each
# member carries the names of the others.
GROUP_TAGS = [
    ('CompanionsFaction', 'companions'), ('ThievesGuildFaction', 'thieves_guild'), ('DarkBrotherhoodFaction', 'dark_brotherhood'),
    ('CollegeofWinterholdFaction', 'college_of_winterhold'), ('GreybeardFaction', 'greybeards'), ('BladesFaction', 'blades'),
    ('DLC2SkaalVillageCitizenFaction', 'skaal'), ('DLC1VampireFaction', 'volkihar'), ('DLC1DawnguardFaction', 'dawnguard'),
    ('DLC1HunterFaction', 'dawnguard'), ('BardsCollegeFaction', 'bards_college'), ('SolitudeBardsCollegeFaction', 'bards_college'),
    ('KhajiitCaravanFaction', 'khajiit_caravans'), ('VigilantOfStendarrFaction', 'vigilants_of_stendarr'),
    ('DLC2TelvanniFaction', 'house_telvanni'),
]
CARAVAN_HOLDS = ['eastmarch', 'haafingar', 'pale', 'reach', 'rift', 'whiterun']
ALL_HOLDS = ['eastmarch', 'falkreath', 'haafingar', 'hjaalmarch', 'pale', 'reach', 'rift', 'whiterun', 'winterhold']
# Wanderers placed nowhere useful, reviewed by hand: the holds they are met in.
WANDERERS = {"M'aiq the Liar": ALL_HOLDS}
TRAVELLER_FACTIONS = {'KhajiitCaravanFaction', 'CarriageSystemFaction', 'BYOHCarriageDriverFaction'}
HOME_SKIP = re.compile(r'(wilderness|holding cell|fog|test|persistall)', re.I)
MAX_HOME = 25

# Only rulers are known across Skyrim at the start; everyone else is known in their hold or faction.
FAMOUS_FACTIONS = re.compile(r'^JobJarlFaction$')


def flag(record, bit):
    return len(record['flags']) > bit and record['flags'][bit] == '1'


def canonical(name):
    topic = re.sub(r'\s+', '_', name.strip().lower().replace('’', "'"))
    return topic if re.match(r"^[a-z0-9À-ɏ][a-z0-9À-ɏ_'\-]*$", topic) else None


rows = [json.loads(line) for line in open(FACTS, encoding='cp1252')]
catalog = json.load(open(CATALOG, encoding='utf-8'))
catalog_topics = {a['topic']: a for a in catalog}
catalog_names = {}
for article in catalog:
    for name in [article['topic'].replace('_', ' ')] + [x.strip() for x in article['aliases'].split(',') if x.strip()]:
        catalog_names.setdefault(name.lower(), article['topic'])
# Lower-case words of the catalog's English text: a first name that is also an ordinary word is never an alias.
corpus_words = set()
for article in catalog:
    for field in ('topic_desc', 'topic_desc_basic'):
        corpus_words.update(re.findall(r"\b[a-z][a-z'\-]{2,}\b", article[field]))

with open(BIOS, encoding='utf-8') as stream:
    bios = {row['npc_name']: row for row in json.load(stream)}

by_name = collections.defaultdict(list)
for row in rows:
    by_name[row['name'].strip()].append(row)

candidates, bind_only, excluded = [], [], []
profiles = {}


def person_tag(topic):
    """The tag that stands for one person: their topic in tag form (kodlak_whitemane)."""
    return re.sub(r'[^a-z0-9]+', '_', topic.lower()).strip('_')


def profile(topic, records, rela):
    """Collects what decides who knows a person: holds, groups, homes, relationship ties and travel."""
    edids = {f['edid'] for r in records for f in r['factions']}
    crime_holds = {CRIME_HOLD[e] for e in edids if e in CRIME_HOLD}
    places = sorted({p for r in records for p in r['placed'] if p and 'Location for things' not in p})
    place_holds = set()
    for place in places + [o for r in records for o in r['owns']]:
        segments = [seg.strip().lower() for seg in place.split(' @ ')[1:]]
        found = {location_hold[seg] for seg in segments if seg in location_hold}
        if not found:
            found = {tag for word, tag in HOLD_TAGS if word.lower() in place.lower()}
        place_holds |= found
    # Factions named after a settlement (TownRiftenFaction, RiftenRaggedFlagonFaction) say where someone lives too.
    faction_holds = {tag for e in edids for word, tag in HOLD_TAGS if word.replace(' ', '').lower() in e.lower()}
    # The hold's own crime faction decides first, then settlement factions; placement only fills in for the rest.
    holds = crime_holds or faction_holds or place_holds
    groups = {tag for e in edids for prefix, tag in GROUP_TAGS if e == prefix}
    if 'GovRuling' in edids:
        groups |= {'court_' + h for h in holds}
    homes = set()
    for place in places:
        parts = place.split(' @ ')
        cell = ' @ '.join(parts[:2]).strip(' @')
        if parts[0].strip() and not HOME_SKIP.search(place):
            homes.add(cell)
    travel = set()
    if edids & TRAVELLER_FACTIONS:
        travel |= set(CARAVAN_HOLDS) if 'KhajiitCaravanFaction' in edids else holds
    if len(place_holds) >= 2 and not homes:
        travel |= place_holds  # placed in several holds with no home or workplace: a wanderer
    name = records[0]['name']
    if name in WANDERERS:
        travel |= set(WANDERERS[name])
    factions = {tag for e in edids for prefix, tag in FACTION_TAGS if e.startswith(prefix)}
    officer = name in OFFICER_NAMES or bool(OFFICER_TITLE.match(name)) or any(e.startswith('CWFieldCO') for e in edids)
    return {'topic': topic, 'holds': holds, 'groups': groups, 'homes': homes, 'travel': travel, 'factions': factions,
            'officer': officer, 'ruler': any(FAMOUS_FACTIONS.match(e) for e in edids), 'ties': {x['other'] for x in rela}}

first_names = collections.Counter(name.split()[0].lower() for name in by_name)
for name, records in sorted(by_name.items()):
    unique = any(flag(r, 5) for r in records)
    humanoid = any(HUMANOID.match(r['race']) for r in records)
    quests = sorted({q['name'] for r in records for q in r['quests']})
    rela = [x for r in records for x in r['relationships'] if x['other']]
    placed = any(r['placed'] for r in records)
    reason = None
    if name in EXCLUDE_NAMES:
        reason = 'reviewed_title'
    elif not name or any(JUNK_EDID.search(r['edid']) for r in records) and not quests:
        reason = 'test_or_template_record'
    # War-Bear is a surname, not a creature type.
    elif GENERIC_WORDS.search(name) and name != 'Ulfberth War-Bear' and not (unique and quests):
        reason = 'generic_name'
    elif unique and (humanoid or quests):
        reason = None
    elif not unique and humanoid and placed and len(records) <= 2 and len(name.split()) >= 1 and name[0].isupper():
        # tier 3: a placed one-off named person (a caravan trader, a bandit chief, a ship's captain). At least one word of
        # the name must not be an ordinary English word, so job titles and objects ("Bouncer", "Fish Plaque") stay out.
        tokens = [re.sub(r"'s$", '', t.lower()) for t in re.findall(r"[A-Za-z'\-]+", name)]
        reason = None if any(t not in corpus_words and not TIER3_WORDS.search(t) for t in tokens) else 'title_not_a_name'
    else:
        reason = 'not_unique_or_not_a_person'
    # Every tier: a name made only of ordinary words ("Wood Cutter", "Werebear") is a job or a creature, unless the
    # story names it often (two or more quests).
    if reason is None and len(quests) < 2:
        tokens = [re.sub(r"'s$", '', t.lower()) for t in re.findall(r"[A-Za-z'\-]+", name)]
        if all(t in corpus_words or TIER3_WORDS.search(t) or GENERIC_WORDS.search(t) or t in EXTRA_GENERIC for t in tokens):
            reason = 'title_not_a_name'
    if reason is None and canonical(name) is None:
        reason = 'name_cannot_be_a_topic'
    if reason:
        excluded.append((name, reason, records[0]['edid']))
        continue

    subjects = sorted({(r['plugin'].lower(), r['formid'].upper()) for r in records})
    existing = catalog_names.get(name.lower())
    if existing is None and len(name.split()) > 1 and first_names[name.split()[0].lower()] == 1:
        existing = catalog_names.get(name.split()[0].lower())
    if existing and catalog_topics[existing]['category'] == 'figures':
        bind_only.append({'topic': existing, 'name': name, 'subjects': [{'plugin': p, 'formid': f} for p, f in subjects]})
        profiles[name] = profile(existing, records, rela)
        continue
    topic = canonical(name)
    if topic in catalog_topics:
        topic = topic + '_npc'  # a person who shares a catalog topic's name (Rune, Umbra) gets their own topic
    profiles[name] = profile(topic, records, rela)

    factions = []
    tags = set()
    holds = set()
    famous = False
    for r in records:
        for faction in r['factions']:
            if faction['edid'] in CRIME_HOLD:
                holds.add(CRIME_HOLD[faction['edid']])
            for prefix, tag in FACTION_TAGS:
                if faction['edid'].startswith(prefix):
                    tags.add(tag)
            if FAMOUS_FACTIONS.match(faction['edid']):
                famous = True
            label = faction['name'] or ''
            if label and not label.lower().startswith(('override', 'special dialogue', 'favor')) and 'Faction' not in label:
                factions.append(label + (f" ({faction['title']})" if faction['title'] else ''))
    places = sorted({p for r in records for p in r['placed'] if p and 'Location for things' not in p})
    for place in places + [o for r in records for o in r['owns']]:
        for word, tag in HOLD_TAGS:
            if word.lower() in place.lower():
                holds.add(tag)
    essential = any(flag(r, 1) or flag(r, 11) for r in records)
    tier = 1 if (essential or len(quests) >= 2 or famous) else 2
    if not unique:
        tier = 3

    aliases = []
    parts = name.split()
    if len(parts) > 1:
        first = parts[0]
        if (first_names[first.lower()] == 1 and len(first) >= 3 and first.lower() not in corpus_words
                and first.lower() not in catalog_names and not GENERIC_WORDS.search(first)):
            aliases.append(first)
    short = next((r['short'] for r in records if r['short'] and r['short'] != name), '')
    if short and short not in aliases and len(short) >= 3 and short.lower() not in corpus_words and first_names[short.lower()] <= 1:
        aliases.append(short)

    bio_key = re.sub(r"\s+", '_', name.lower())
    bio = bios.get(bio_key) or bios.get(bio_key.replace("'", ''))
    candidates.append({
        'topic': topic,
        'name': name,
        'tier': tier,
        'aliases': aliases,
        'subjects': [{'plugin': p, 'formid': f} for p, f in subjects],
        'facts': {
            'race': records[0]['race_name'],
            'gender': 'female' if any(flag(r, 0) for r in records) else 'male',
            'class': records[0]['class'],
            'factions': sorted(set(factions)),
            'places': places[:4],
            'owns': sorted({o for r in records for o in r['owns']})[:3],
            'relationships': sorted({f"{x['other']} ({x['association'] or x['rank']})" for x in rela})[:8],
            'quests': quests[:10],
            'plugin': records[0]['plugin'],
        },
        'stock_bio': None if bio is None else {'core': bio['core'], 'occupation': bio['occupation'], 'sentiments': '; '.join(
            f"{name}: " + ', '.join(t[k] for k in ('relation', 'note') if t.get(k))
            for name, t in json.loads(bio['sentiments'])['targets'].items())[:600]},
    })

# Second pass: who knows whom needs everyone.
home_size = collections.Counter(h for pr in profiles.values() for h in pr['homes'])

# A home or workplace is shared when 2 to MAX_HOME people with articles are placed in it.
shared_places = {h for h, n in home_size.items() if 2 <= n <= MAX_HOME}
# Tags are holds ("common" for a Jarl), NPC names and existing faction tags. A reader carries its holds and factions
# (and its own name, from its binding, at retrieval); who knows a person is written on that person's article.
members = collections.defaultdict(set)
for name, pr in profiles.items():
    for key in pr['groups'] | {'place:' + h for h in pr['homes'] if h in shared_places}:
        members[key].add(name)
reader_tags = {}
for name, pr in profiles.items():
    reader_tags[pr['topic']] = sorted(set(reader_tags.get(pr['topic'], [])) | pr['holds'] | pr['factions'])
for c in candidates:
    pr = profiles[c['name']]
    own = person_tag(c['topic'])
    halls = pr['factions'] & HALL_FACTIONS
    # Candidate names, each with why: relationship records are kept as the game gives them; shared places and groups are
    # checked by the prune pass. Fellow members of a hall faction are covered by its tag and not listed.
    ties = {}
    for other in pr['ties']:
        if other in profiles and other != c['name']:
            ties[other] = 'relationship'
    for key in pr['groups'] | {'place:' + h for h in pr['homes'] if h in shared_places}:
        why = ('lives or works at ' + key[6:].split(' @ ')[0]) if key.startswith('place:') else ('member of ' + key.replace('_', ' '))
        for other in members[key]:
            if other == c['name'] or other in ties or profiles[other]['factions'] & halls:
                continue
            ties[other] = why
    c['tie_candidates'] = [{'tag': person_tag(profiles[o]['topic']), 'name': o, 'why': w} for o, w in sorted(ties.items())]
    basic = pr['holds'] | pr['travel'] | ({'common'} if pr['ruler'] else set())
    if pr['officer']:
        basic |= pr['factions'] & BIG_FACTIONS
    # Basic: their hold, a traveller's route, everywhere for a Jarl, and their big faction when they lead in it; their
    # own name opens it too. Advanced: their name and hall faction; the prune pass adds the names of who knows them.
    c['basic_tags'] = sorted(basic | {own})
    c['advanced_tags'] = sorted({own} | halls)
    c['traveller'] = bool(pr['travel'])
with open(f'{OUT}/reader_tags.json', 'w', encoding='utf-8') as out:
    json.dump(dict(sorted(reader_tags.items())), out, ensure_ascii=False, indent=0)

with open(f'{OUT}/candidates.jsonl', 'w', encoding='utf-8') as out:
    for c in candidates:
        out.write(json.dumps(c, ensure_ascii=False) + '\n')
with open(f'{OUT}/bind_only.jsonl', 'w', encoding='utf-8') as out:
    for b in bind_only:
        out.write(json.dumps(b, ensure_ascii=False) + '\n')
with open(f'{OUT}/excluded.tsv', 'w', encoding='utf-8') as out:
    for name, reason, edid in excluded:
        out.write(f'{name}\t{reason}\t{edid}\n')
tiers = collections.Counter(c['tier'] for c in candidates)
print(json.dumps({'names': len(by_name), 'candidates': len(candidates), 'tiers': tiers, 'bind_only': len(bind_only),
                  'excluded': collections.Counter(r for _, r, _ in excluded), 'with_stock_bio': sum(1 for c in candidates if c['stock_bio']),
                  'with_alias': sum(1 for c in candidates if c['aliases'])}, default=dict))
