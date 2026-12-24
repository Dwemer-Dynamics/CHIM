"""Developer-only refresh of the vanilla creator catalog from English Skyrim.esm using a record exporter."""
import argparse
import json
import re
import subprocess
import struct
from pathlib import Path

# Position determines the CHIM local ID. Only append new donors, never reorder existing entries.
DONORS = {
    'Nord': ('073FBE 1065EF', '0C083B 108431'),
    'Imperial': ('1065F0 10A1AB', '102D63 0AAFAC'),
    'Breton': ('0AF524 0661AD', '0D16DD 054882'),
    'Redguard': ('06762E 0368C8', '03A19A 01361F'),
    'Altmer': ('0728AD 0728AC', '01C19B 01A6B3'),
    'Bosmer': ('1065EE 0658D4', '069F38 02C926'),
    'Dunmer': ('06A11A 0BD759', '047CAD 0B9982'),
    'Orc': ('0C78CC 0C78BE', '0E316F 0C78E1'),
    'Argonian': ('0BBDA0 06CD5B', '013268'),
    'Khajiit': ('04D12B 01C195', '0353C7 01B1D3'),
}
# Keep the picker to everyday items and equipment. Quest-specific and technical records
# are excluded by default, even when they have a name and no attached script.
KINDS = {
    'ARMO': ('Apparel', r'Clothes|Armor|Jewelry|EnchArmor|EnchClothes|EnchRing|EnchNecklace'),
    'MISC': ('Goods', r'Gold001$|Ingot|Ore|Gem|Leather|Firewood|Lockpick|Torch|Pelt|Hide|Tusk|Clutter|Charcoal|Tool|'
                      r'(?:Quill01|Inkwell01|PaperRoll|Flute|Lute|Drum|BasicTankard01|WoodenLadle01|'
                      r'BlacksmithHammer01|BlacksmithTongs01|BlacksmithBellows01|Broom01|Basket01|'
                      r'WolfPelt|BearPelt|DeerPelt|FoxPelt|DwarvenCog|DwarvenGyro|DwarvenScrapLever|DwarvenScrapMetal|'
                      r'Shovel01|Saw01|Bucket01|Lantern01|RuinsLinenPile01|Kettle01|BasicWoodenBowl01|Flagon)$'),
    'ALCH': ('Food & potions', r'Food|Potion|Restore|Fortify|Resist|Ale$|Wine|Mead|BlackBriarMead|HonningbrewMead'),
    'INGR': ('Ingredients', r'.'),
    'SLGM': ('Soul gems', r'SoulGem'),
    'BOOK': ('Books', r'Book[0-9]|Skill[A-Z]|SpellTome'),
    'SCRL': ('Scrolls', r'Scroll'),
    'WEAP': ('Weapons', r'Iron|Steel|Elven|Glass|Dwarven|Orcish|Ebony|Daedric|Imperial|HuntingBow|LongBow|Ench(Iron|Steel|Elven|Glass|Dwarven|Orcish|Ebony|Daedric)'),
    'AMMO': ('Ammunition', r'(Iron|Steel|Elven|Glass|Dwarven|Orcish|Ebony|Daedric)Arrow$'),
}


def excluded_records(master):
    # The exported fields omit record-header flags. Skip deleted and non-playable equipment.
    groups = {kind.encode() for kind in KINDS}
    with open(master, 'rb') as stream:
        while header := stream.read(24):
            tag, size, flags, key = struct.unpack_from('<4sIII', header)
            if tag == b'GRUP':
                if header[8:12] not in groups:
                    stream.seek(size - 24, 1)
                continue
            if flags & 0x24:
                yield f'{key:06X}'
            stream.seek(size, 1)


def catalog(exporter, master):
    # Build a compact shared manifest. Only explicit, resolved pieces enter the inventory.
    rows = json.loads(subprocess.check_output([exporter, 'export', master, '--type', ','.join(KINDS) + ',OTFT',
        '--fields', 'EDID,FULL,VMAD,INAM,DATA,ENIT,BOD2.first_person_flags,BODT.first_person_flags']))
    excluded = set(excluded_records(master))
    items = {}
    outfits = {}
    for row in rows:
        f = row['fields']
        key = row['form'].split(':')[1]
        ed = f['EDID'] or ''
        if key in excluded or row.get('deleted') or f['VMAD'] or re.search('child|werewolf|greybeard|nocturnal|daedricartifact|ulfric|miraak|jarlvariant|test|dummy|unused|quest|unplayable|invisible|skin|naked|nonplayable|playeronly|draugr|dremora|debug', ed, re.I):
            continue
        if row['type'] == 'OTFT':
            if f['INAM'] and re.match('Farm|Fine|Merchant|Monk|Mage|Blacksmith|Barkeep|Miner|Chef|Armor|College|Hunter|Sailor|ThievesGuild|Forsworn|DBArmor|Redguard|Beggar|JarlClothes|DefaultSleep', ed):
                outfits[key] = (ed, f['INAM'] if isinstance(f['INAM'], list) else [f['INAM']])
            continue
        kind, pattern = KINDS[row['type']]
        if not f['FULL'] or not re.match(pattern, ed, re.I):
            continue
        data = f['DATA'] if isinstance(f['DATA'], dict) else {}
        mask = f['BOD2.first_person_flags'] or f['BODT.first_person_flags'] or 0
        if row['type'] == 'ARMO' and not mask:
            continue
        weight = f['DATA'] if isinstance(f['DATA'], (float, int)) else data.get('weight')
        items[key] = [f['FULL'], kind, mask, round(weight, 2) if weight is not None else None,
                      data.get('value', (f['ENIT'] or {}).get('value')), ed]
    fixed = {}
    for key, (ed, forms) in outfits.items():
        ids = [form.split(':')[1] for form in forms]
        used = 0
        for item in ids:
            if item not in items or not items[item][2] or items[item][2] & used:
                break
            used |= items[item][2]
        else:
            if used & 4:
                fixed[key] = [re.sub(r'(?<=[a-z])(?=[A-Z0-9])', ' ', ed.replace('Outfit', '')), ids]
    faces = {key: [race, sex, index] for race, groups in DONORS.items()
             for sex, group in zip(('Male', 'Female'), groups)
             for index, key in enumerate(group.split(), 1)}
    return dict(faces=faces, outfits=dict(sorted(fixed.items())), items=dict(sorted(items.items())))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('exporter')
    parser.add_argument('master')
    args = parser.parse_args()
    target = Path(__file__).resolve().parents[2] / 'server/resources/creator.json'
    target.write_text(json.dumps(catalog(args.exporter, args.master), separators=(',', ':')) + '\n', encoding='utf-8', newline='\n')
