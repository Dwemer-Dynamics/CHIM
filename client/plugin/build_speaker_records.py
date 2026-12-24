"""Adds the narration speaker to the CHIM.esp written by build_object_npc_records.py.

The input is that script's CHIM.esp (--base), header next object ID 0x8B3. Every one of its records is kept
byte for byte. One record is added, in a new TACT group placed after the SPEL group, as the game's group order
has it. It overrides no Skyrim.esm record and adds no script (VMAD):

  Local  Type  EditorID                Purpose
  0x8B3  TACT  CHIM_NarrationSpeaker   Talking activator "Narrator" on the invisible editor marker MarkerX.nif,
                                       without collision. chim.dll places one next to the player and shows the
                                       subtitles of narrator and assistant lines on it, named after whoever
                                       speaks, instead of on the player.

Its fields are those of Skyrim.esm's own invisible named voice, DA13PeryiteApparition (0x000A8065): the same
bounds, model, model data and Skyrim.esm voice type, with its own editor ID and name. The header's next object
ID becomes 0x8B4. Before the plugin is written it is parsed again and checked: every input record and group is
present byte for byte, the header differs only in its record count (+2: the group and the record) and next
object ID, and the speaker has the layout chim.dll expects. Run on a CHIM.esp that already holds the record
exactly as generated, the script changes nothing.

Usage: python build_speaker_records.py <output .esp> --base <CHIM.esp from build_object_npc_records.py>
"""

import argparse
import hashlib
from pathlib import Path
import struct
import sys

sys.dont_write_bytecode = True
# The earlier builders sit next to this script; their helpers are reused as they are.
sys.path.insert(0, str(Path(__file__).resolve().parent))
from build_companion_orders import LIGHT_ID_LIMIT, LIGHT_PLUGIN, field, group, header_counts, parse, record, text  # noqa: E402
import build_interact_records as interact  # noqa: E402
import build_object_npc_records as object_npc  # noqa: E402

BASE_NEXT_OBJECT_ID = object_npc.NEXT_OBJECT_ID
SPEAKER = interact.form(0x8B3)
NEXT_OBJECT_ID = 0x8B4
SPEAKER_NAME = "Narrator"
# DA13PeryiteApparition's bounds, model data and voice type (Skyrim.esm master index 00).
BOUNDS = bytes.fromhex("eeffecff0000120012001000")
MODEL = "MarkerX.nif"
MODEL_DATA = bytes.fromhex("020000000000000000000000")
VOICE_TYPE = 0x000A8064


def speaker_record():
    # The record as (type, record bytes).
    payload = (text(b"EDID", "CHIM_NarrationSpeaker") + field(b"OBND", BOUNDS) + text(b"FULL", SPEAKER_NAME)
               + text(b"MODL", MODEL) + field(b"MODT", MODEL_DATA) + field(b"PNAM", bytes(4)) + field(b"FNAM", bytes(2))
               + field(b"VNAM", struct.pack("<I", VOICE_TYPE)))
    return b"TACT", record(b"TACT", SPEAKER, payload)


def build(base):
    # The output plugin: the base with the TACT group inserted after SPEL, or the base itself when it already holds
    # the speaker exactly as generated.
    header, groups = parse(base)
    (_, count, next_id), hedr = header_counts(header)
    base_ids = {form_id for _, _, entries in groups for _, form_id, _, _ in entries}
    labels = [label for label, _, _ in groups]
    if not struct.unpack_from("<I", header[2], 8)[0] & LIGHT_PLUGIN:
        raise ValueError("The base CHIM.esp is no longer a light plugin")
    if count != len(groups) + len(base_ids):
        raise ValueError("The base CHIM.esp header count does not match its records")
    tag, raw = speaker_record()
    if SPEAKER in base_ids:
        records_now = {form_id: (entry_tag, entry_raw) for _, _, entries in groups for entry_tag, form_id, entry_raw, _ in entries}
        if records_now[SPEAKER] != (tag, raw) or labels.count(b"TACT") != 1:
            raise ValueError("The base CHIM.esp holds a different narration speaker")
        if next_id != NEXT_OBJECT_ID:
            raise ValueError("The base CHIM.esp holds the narration speaker but its next object ID is not 0x8B4")
        return base, True
    if next_id != BASE_NEXT_OBJECT_ID:
        raise ValueError("The base CHIM.esp next object ID is not 0x8B3, the end of build_object_npc_records.py")
    if any((form_id & 0xFFFFFF) >= BASE_NEXT_OBJECT_ID for form_id in base_ids) or NEXT_OBJECT_ID > LIGHT_ID_LIMIT:
        raise ValueError("The base CHIM.esp already uses an ID from 0x8B3 on")
    if b"TACT" in labels or b"SPEL" not in labels:
        raise ValueError("The base CHIM.esp already has a TACT group or has no SPEL group")
    body = b""
    for label, group_header, entries in groups:
        body += group_header + b"".join(entry_raw for _, _, entry_raw, _ in entries)
        if label == b"SPEL":
            body += group(b"TACT", raw)
    new_header = bytearray(header[2])
    struct.pack_into("<II", new_header, hedr + 4, count + 2, NEXT_OBJECT_ID)
    return bytes(new_header) + body, False


def verify(plugin, base):
    # The output keeps the base byte for byte apart from the new group and the header counts, and the speaker has the
    # layout chim.dll expects.
    header, groups = parse(plugin)
    base_header, base_groups = parse(base)
    labels = [label for label, _, _ in groups]
    base_labels = [label for label, _, _ in base_groups]
    if b"TACT" not in labels or labels.index(b"TACT") != labels.index(b"SPEL") + 1:
        raise ValueError("The TACT group is missing or not right after SPEL")
    if plugin != base:
        if [label for label in labels if label != b"TACT"] != base_labels:
            raise ValueError("The CHIM.esp groups differ from the base")
        others = [(label, entries) for label, _, entries in groups if label != b"TACT"]
        for (label, entries), (_, _, base_entries) in zip(others, base_groups):
            if [raw for _, _, raw, _ in entries] != [raw for _, _, raw, _ in base_entries]:
                raise ValueError(f"A base {label.decode()} record changed")
    speakers = [(tag, form_id, raw, values) for label, _, entries in groups if label == b"TACT" for tag, form_id, raw, values in entries]
    if [(tag, form_id, raw) for tag, form_id, raw, _ in speakers] != [(b"TACT", SPEAKER, speaker_record()[1])]:
        raise ValueError("The narration speaker differs from the one this script generates")
    (base_version, base_count, _), base_hedr = header_counts(base_header)
    (version, count, next_id), hedr = header_counts(header)
    added = 0 if plugin == base else 2
    if hedr != base_hedr or version != base_version or count != base_count + added or next_id != NEXT_OBJECT_ID:
        raise ValueError("The CHIM.esp header count or next object ID is wrong")
    values = dict(speakers[0][3])
    if values.get(b"MODL") != MODEL.encode("ascii") + b"\0" or values.get(b"FULL") != SPEAKER_NAME.encode("ascii") + b"\0":
        raise ValueError("The narration speaker has the wrong model or name")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description="Add the narration speaker to the CHIM.esp from build_object_npc_records.py.")
    parser.add_argument("output", type=Path)
    parser.add_argument("--base", type=Path, required=True, help="the CHIM.esp written by build_object_npc_records.py")
    args = parser.parse_args()
    base = args.base.read_bytes()
    plugin, unchanged = build(base)
    verify(plugin, base)
    if args.output.resolve() == args.base.resolve():
        if not unchanged:
            parser.error("the output must not be the base CHIM.esp")
        print(f"{args.output.name}: narration speaker already present; unchanged")
        raise SystemExit
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_bytes(plugin)
    state = "already present, copied unchanged" if unchanged else "added"
    print(f"{args.output.name}: narration speaker {state}; {len(plugin)} bytes SHA256 {hashlib.sha256(plugin).hexdigest()} verified")
