"""Adds the person facts of person_appends.json to the bundled dynamic Oghma rules, and rewrites the manifest.

Usage: python -I apply_person_appends.py <person_appends.json> <rules package dir> <npcs articles.json>

Each append goes at the end of its rule's appends list, so every earlier append keeps its index: a playthrough that
already holds an append is keyed by (milestone, rule ID, append index) and never sees a different append under the same
key. Running it again adds nothing (an append already present is skipped). Every topic must be an NPC article.
"""
import hashlib
import json
import sys

APPENDS, PACKAGE, NPC_ARTICLES = sys.argv[1:4]
MAX_APPENDS = 6

people = json.load(open(APPENDS, encoding='utf-8'))['appends']
topics = {row['topic'] for row in json.load(open(NPC_ARTICLES, encoding='utf-8'))}
rules_path = f'{PACKAGE}/rules.json'
document = json.load(open(rules_path, encoding='utf-8'))
by_id = {rule['id']: rule for rule in document['rules']}
added = 0
for rule_id, appends in people.items():
    rule = by_id.get(rule_id)
    if rule is None:
        raise SystemExit(f'no bundled rule {rule_id}')
    for append in appends:
        if append['topic'] not in topics:
            raise SystemExit(f'{rule_id}: {append["topic"]} is not an NPC article')
        if append in rule['appends']:
            continue
        rule['appends'].append(append)
        added += 1
    if len(rule['appends']) > MAX_APPENDS:
        raise SystemExit(f'{rule_id} would have {len(rule["appends"])} appends; the most is {MAX_APPENDS}')

raw = (json.dumps(document, ensure_ascii=False, indent=1) + '\n').encode('utf-8')
open(rules_path, 'wb').write(raw)
manifest_path = f'{PACKAGE}/manifest.json'
manifest = json.load(open(manifest_path, encoding='utf-8'))
manifest['rules_bytes'] = len(raw)
manifest['rules_sha256'] = hashlib.sha256(raw).hexdigest()
manifest['rule_count'] = len(document['rules'])
open(manifest_path, 'w', encoding='utf-8', newline='\n').write(json.dumps(manifest, ensure_ascii=False, indent=4) + '\n')
print(json.dumps({'added': added, 'rules': len(document['rules'])}))
