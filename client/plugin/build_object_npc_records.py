"""Adds the Make this an NPC power to the CHIM.esp written by build_interact_records.py.

The input is that script's CHIM.esp (--base), header next object ID 0x8B1. Every one of its records is kept
byte for byte. The two records are appended, in FormID order, to the MGEF and SPEL groups the Interact records
created. They override no Skyrim.esm record and add no script (VMAD), quest, global or package:

  Local  Type  EditorID                     Purpose
  0x8B1  SPEL  CHIM_ObjectNpcPower          Lesser power "Item NPC" (type 3), cost 0, fire-and-forget,
                                            self. chim.dll grants it and opens the CHIM menu on Make this an NPC
                                            when the player casts it.
  0x8B2  MGEF  CHIM_ObjectNpcPowerEffect    Its only effect: script archetype, no script, no art, shader,
                                            sound, projectile or light, hidden in the UI.

They are built exactly as the Interact power and its effect are (build_interact_records.py), with their own
names. The header's next object ID becomes 0x8B3. Before the plugin is written it is parsed again and checked:
every input record and group is present byte for byte, the header differs only in its record count (+2) and
next object ID, and the power and its effect have the layout chim.dll expects. Run on a CHIM.esp that already
holds both records exactly as generated, the script changes nothing.

Usage: python build_object_npc_records.py <output .esp> --base <CHIM.esp from build_interact_records.py>
"""

import argparse
import hashlib
from pathlib import Path
import struct
import sys

sys.dont_write_bytecode = True
# The order and Interact builders sit next to this script; their helpers are reused as they are.
sys.path.insert(0, str(Path(__file__).resolve().parent))
from build_companion_orders import LIGHT_ID_LIMIT, LIGHT_PLUGIN, group, header_counts, only, parse, record  # noqa: E402
import build_interact_records as interact  # noqa: E402

BASE_NEXT_OBJECT_ID = interact.NEXT_OBJECT_ID
POWER_SPELL = interact.form(0x8B1)
POWER_EFFECT = interact.form(0x8B2)
NEXT_OBJECT_ID = 0x8B3
POWER_NAME = "Item NPC"
POWER_DESCRIPTION = "Turn the item in your crosshair into an NPC you can talk to."


def object_npc_records():
    # The two records as {FormID: (type, record bytes)}.
    return {
        POWER_SPELL: (b"SPEL", record(b"SPEL", POWER_SPELL, interact.power_spell(
            "CHIM_ObjectNpcPower", POWER_NAME, POWER_DESCRIPTION, POWER_EFFECT))),
        POWER_EFFECT: (b"MGEF", record(b"MGEF", POWER_EFFECT, interact.power_effect("CHIM_ObjectNpcPowerEffect", POWER_NAME))),
    }


def build(base):
    # The output plugin: the base with the two records appended to its MGEF and SPEL groups, or the base itself
    # when it already holds both exactly as generated.
    header, groups = parse(base)
    (_, count, next_id), hedr = header_counts(header)
    base_ids = {form_id for _, _, entries in groups for _, form_id, _, _ in entries}
    labels = [label for label, _, _ in groups]
    if not struct.unpack_from("<I", header[2], 8)[0] & LIGHT_PLUGIN:
        raise ValueError("The base CHIM.esp is no longer a light plugin")
    if count != len(groups) + len(base_ids):
        raise ValueError("The base CHIM.esp header count does not match its records")
    expected = object_npc_records()
    present = base_ids & set(expected)
    if present:
        records_now = {form_id: (tag, raw) for _, _, entries in groups for tag, form_id, raw, _ in entries}
        if present != set(expected) or any(records_now[form_id] != value for form_id, value in expected.items()):
            raise ValueError("The base CHIM.esp holds a partial or different set of Make this an NPC records")
        if next_id != NEXT_OBJECT_ID:
            raise ValueError("The base CHIM.esp holds the Make this an NPC records but its next object ID is not 0x8B3")
        return base, True
    if next_id != BASE_NEXT_OBJECT_ID:
        raise ValueError("The base CHIM.esp next object ID is not 0x8B1, the end of build_interact_records.py")
    if any((form_id & 0xFFFFFF) >= BASE_NEXT_OBJECT_ID for form_id in base_ids) or NEXT_OBJECT_ID > LIGHT_ID_LIMIT:
        raise ValueError("The base CHIM.esp already uses an ID from 0x8B1 on")
    if b"MGEF" not in labels or b"SPEL" not in labels:
        raise ValueError("The base CHIM.esp has no Interact records: run build_interact_records.py first")
    body = b""
    for label, group_header, entries in groups:
        raws = b"".join(raw for _, _, raw, _ in entries)
        added = b"".join(raw for form_id, (tag, raw) in sorted(expected.items()) if tag == label)
        body += group(label, raws + added) if added else group_header + raws
    new_header = bytearray(header[2])
    struct.pack_into("<II", new_header, hedr + 4, count + len(expected), NEXT_OBJECT_ID)
    return bytes(new_header) + body, False


def verify(plugin, base):
    # The output keeps the base byte for byte apart from the two groups and the header counts, and the power has
    # the layout chim.dll expects.
    header, groups = parse(plugin)
    base_header, base_groups = parse(base)
    if [label for label, _, _ in groups] != [label for label, _, _ in base_groups]:
        raise ValueError("The CHIM.esp groups differ from the base")
    expected = object_npc_records()
    found = {}
    for (label, _, entries), (_, _, base_entries) in zip(groups, base_groups):
        raws = [raw for _, _, raw, _ in entries]
        base_raws = [raw for _, _, raw, _ in base_entries]
        if raws[:len(base_raws)] != base_raws:
            raise ValueError(f"A base {label.decode()} record changed")
        ids = [form_id for _, form_id, _, _ in entries]
        if label in (b"MGEF", b"SPEL") and ids != sorted(ids):
            raise ValueError(f"The {label.decode()} group is not in FormID order")
        for tag, form_id, raw, values in entries[len(base_entries):]:
            found[form_id] = (tag, raw, values)
    if base_groups and plugin == base:
        found = {form_id: (tag, raw, values) for _, _, entries in groups for tag, form_id, raw, values in entries
                 if form_id in expected}
    if {form_id: (tag, raw) for form_id, (tag, raw, _) in found.items()} != expected:
        raise ValueError("The Make this an NPC records differ from the ones this script generates")
    (base_version, base_count, _), base_hedr = header_counts(base_header)
    (version, count, next_id), hedr = header_counts(header)
    added = 0 if plugin == base else len(expected)
    if hedr != base_hedr or version != base_version or count != base_count + added or next_id != NEXT_OBJECT_ID:
        raise ValueError("The CHIM.esp header count or next object ID is wrong")
    values = {form_id: entry[2] for form_id, entry in found.items()}
    interact.verify_spell(values[POWER_SPELL], "CHIM_ObjectNpcPower", interact.LESSER_POWER, interact.SELF,
                          [(POWER_EFFECT, 0.0, interact.POWER_DURATION_SECONDS)])
    interact.verify_effect(values[POWER_EFFECT], "CHIM_ObjectNpcPowerEffect", interact.SCRIPT, interact.SELF)
    power_data = only(values[POWER_EFFECT], b"DATA")
    if any(struct.unpack_from("<I", power_data, offset)[0] for offset in interact.POWER_EMPTY) \
            or struct.unpack_from("<I", power_data, interact.FLAGS)[0] & interact.HOSTILE:
        raise ValueError("The Make this an NPC power effect has art, visuals or a hostile flag")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description="Add the Make this an NPC power to the CHIM.esp from build_interact_records.py.")
    parser.add_argument("output", type=Path)
    parser.add_argument("--base", type=Path, required=True, help="the CHIM.esp written by build_interact_records.py")
    args = parser.parse_args()
    base = args.base.read_bytes()
    plugin, unchanged = build(base)
    verify(plugin, base)
    if args.output.resolve() == args.base.resolve():
        if not unchanged:
            parser.error("the output must not be the base CHIM.esp")
        print(f"{args.output.name}: Make this an NPC records already present; unchanged")
        raise SystemExit
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_bytes(plugin)
    state = "already present, copied unchanged" if unchanged else "added"
    print(f"{args.output.name}: Make this an NPC records {state}; {len(plugin)} bytes SHA256 {hashlib.sha256(plugin).hexdigest()} verified")
