"""Build CHIM appearance bases using Skyrim's Traits-only inheritance and a vanilla item allowlist."""
import json
import struct
import sys
import zlib
from pathlib import Path

from build_companion_orders import LIGHT_ID_LIMIT, LIGHT_PLUGIN, field, fields, group, header_counts, parse, record, text
from build_interact_records import form
from build_speaker_records import NEXT_OBJECT_ID

# Published local IDs are stable. One block per appearance, with normal, protected and essential variants.
ITEMS = 0x8B4
FIRST = 0x900
DONOR_FIRST = 0xA00
DONOR_COUNT = 128
TRAITS = {b'PNAM', b'HCLF', b'FTST', b'NAM5', b'NAM6', b'NAM7', b'NAM8', b'QNAM', b'NAM9',
          b'NAMA', b'TINI', b'TINC', b'TINV', b'TIAS'}
CIVILIAN = 0x0B85AB  # WERJ03RedguardFemale has a neutral farmer class, no attached scripts and traits only.


def sources(master, wanted):
    # Read only the actors needed. Never duplicate a donor's scripts, packages or inventory.
    found = {}
    with master.open('rb') as stream:
        while header := stream.read(24):
            tag, size, flags, key = struct.unpack_from('<4sIII', header)
            if tag == b'GRUP':
                if header[8:12] != b'NPC_':
                    stream.seek(size - 24, 1)
                continue
            if tag != b'NPC_' or key not in wanted:
                stream.seek(size, 1)
                continue
            data = stream.read(size)
            found[key] = list(fields(zlib.decompress(data[4:]) if flags & 0x40000 else data))
    if set(found) != wanted:
        raise ValueError('Missing vanilla creator donors')
    return found


def actor(local, source, donor, stock, protection):
    # Follow the vanilla field order. ACBS actor flags and template flags are separate words.
    data = dict(donor)
    flags = struct.unpack_from('<I', data[b'ACBS'])[0]
    if b'TPLT' in data or b'PNAM' not in data or b'VTCK' not in data or b'VMAD' in data:
        raise ValueError(f'Invalid appearance donor {source:08X}')
    acbs = bytearray(stock[b'ACBS'])
    struct.pack_into('<I', acbs, 0, (flags & 1) | 16 | protection)
    struct.pack_into('<H', acbs, 18, 1)
    payload = (text(b'EDID', f'CHIM_Created_{local:03X}') + field(b'OBND', data[b'OBND'])
               + field(b'ACBS', acbs) + field(b'VTCK', data[b'VTCK']) + field(b'TPLT', struct.pack('<I', source))
               + field(b'RNAM', data[b'RNAM']) + field(b'AIDT', stock[b'AIDT']) + field(b'CNAM', stock[b'CNAM'])
               + text(b'FULL', 'Traveller') + field(b'DATA', b'') + field(b'DNAM', stock[b'DNAM']))
    for tag, value in donor:
        if tag in TRAITS:
            payload += field(tag, b'\xff\xff' if tag == b'TIAS' else value)
    return record(b'NPC_', form(local), payload)


def blank_actor(local, stock, protection):
    # No external masters or appearance data. Runtime supplies only Traits before placement.
    acbs = bytearray(stock[b'ACBS'])
    struct.pack_into('<I', acbs, 0, 16 | protection)
    struct.pack_into('<H', acbs, 18, 0)
    payload = (text(b'EDID', f'CHIM_Donor_{local:03X}') + field(b'OBND', stock[b'OBND'])
               + field(b'ACBS', acbs) + field(b'VTCK', stock[b'VTCK']) + field(b'RNAM', stock[b'RNAM'])
               + field(b'AIDT', stock[b'AIDT']) + field(b'CNAM', stock[b'CNAM'])
               + text(b'FULL', 'Traveller') + field(b'DATA', b'') + field(b'DNAM', stock[b'DNAM']))
    return record(b'NPC_', form(local), payload)


def build(master, base, catalog):
    # Only insert new groups after the speaker builder. Reject collisions and preserve all prior bytes.
    header, groups = parse(base)
    (_, count, next_id), offset = header_counts(header)
    ids = [key for _, _, entries in groups for _, key, _, _ in entries]
    donors = [int(key, 16) for key in catalog['faces']]
    end = DONOR_FIRST + 3 * DONOR_COUNT
    if FIRST + 3 * len(donors) > DONOR_FIRST:
        raise ValueError("Bundled faces overlap the donor pool")
    if (next_id != ITEMS or ITEMS != NEXT_OBJECT_ID or end > LIGHT_ID_LIMIT or not donors
            or not struct.unpack_from('<I', header[2], 8)[0] & LIGHT_PLUGIN
            or any(key >= form(ITEMS) for key in ids) or any(tag in (b'NPC_', b'FLST') for tag, _, _ in groups)):
        raise ValueError('Unexpected creator allocation in CHIM.esp')
    actors = sources(master, set(donors) | {CIVILIAN})
    stock = dict(actors[CIVILIAN])
    npcs = b''.join(actor(FIRST + index * 3 + variant, source, actors[source], stock, protection)
                    for index, source in enumerate(donors) for variant, protection in enumerate((0, 2048, 2)))
    npcs += b''.join(blank_actor(DONOR_FIRST + i, stock, (0, 2048, 2)[i % 3])
                     for i in range(3 * DONOR_COUNT))
    allowed = text(b'EDID', 'CHIM_CreatorItems') + b''.join(
        field(b'LNAM', struct.pack('<I', int(key, 16))) for key in catalog['items'])
    result = bytearray(header[2])
    struct.pack_into('<II', result, offset + 4, count + 3 + (len(donors) + DONOR_COUNT) * 3, end)
    for tag, prefix, entries in groups:
        if tag == b'QUST':
            result += group(b'NPC_', npcs)
        result += prefix + b''.join(raw for _, _, raw, _ in entries)
    result += group(b'FLST', record(b'FLST', form(ITEMS), allowed))
    check, generated = parse(result)
    records = {key: raw for _, _, entries in generated for _, key, raw, _ in entries}
    if (len(records) + len(generated) != header_counts(check)[0][1]
            or any(records[key] != raw for _, _, entries in groups for _, key, raw, _ in entries)):
        raise ValueError('Creator plugin failed record verification')
    return result


if __name__ == '__main__':
    esm, base_file, output = map(Path, sys.argv[1:])
    manifest = Path(__file__).resolve().parents[2] / 'server/resources/creator.json'
    output.write_bytes(build(esm, base_file.read_bytes(), json.loads(manifest.read_text(encoding='utf-8'))))
