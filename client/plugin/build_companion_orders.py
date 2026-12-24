"""Builds the records behind the Follow, Wait and Sit companion orders, in one of two plugins.

Consolidated mode (--base) writes CHIM.esp: the repository's CHIM.esp, with every one of its own
records kept byte for byte, plus the order records of every order slot at free light-plugin IDs.
Legacy mode
(--legacy) writes CHIM_CompanionOrders.esp with the IDs earlier builds gave it, so saves made with
it keep their records. chim.dll uses the legacy set while CHIM_CompanionOrders.esp is loaded, and
the consolidated set otherwise.

The order records are new and owned by CHIM. They override no Skyrim.esm record, add no script,
faction, actor or dialogue, and change nothing until chim.dll fills the quest alias:

  Record            Type  Legacy  CHIM.esp
  CHIM_OrderMode    GLOB  0x800   0x802   0 = no order, 1 = follow, 2 = wait, 3 = sit. chim.dll sets it.
  CHIM_OrderFollow  PACK  0x801   0x803   Follow the player. Runs only while CHIM_OrderMode is 1.
  CHIM_OrderWait    PACK  0x802   0x804   Stay within 64 units of the Wait point. Runs only while CHIM_OrderMode is 2.
  CHIM_OrderQuest   QUST  0x803   0x805   Alias 0 "OrderedActor" (optional, actors only) carries the order packages.
                                          Alias 1 "WaitPoint" (optional) holds the Wait marker, the seat or the bed.
  CHIM_OrderSit     PACK  0x804   0x806   Sit on the furniture in alias 1. Runs only while CHIM_OrderMode is 3.
  CHIM_OrderFollowActor PACK 0x805  0x86B  Follow alias 1. Runs only while CHIM_OrderMode is 4.
                                  Slot n of CHIM.esp uses 0x86B + (n - 1), after the Background Life block,
                                  so none of the earlier FormIDs move. A plugin without this record still
                                  runs Follow, Wait, Sit and Release.
  CHIM_OrderSleep   PACK  (none)  0x870   Sleep in the bed referenced by alias 1. Runs only while the mode is 5.
                                  Slot n uses 0x870 + 2 * (n - 1), after every follow-actor package.
  CHIM_OrderSleepNear PACK (none) 0x871   Sleep in a bed the stock Sleep template finds within 2048 units of
                                  alias 1. Runs only while the mode is 6. Slot n uses the ID after its
                                  CHIM_OrderSleep. Legacy output has neither Sleep package.

The mode, Follow, Wait, quest and Sit records are one order slot: one NPC under one order. CHIM.esp holds SLOTS slots so that
several NPCs can hold orders at once (each sitting on its own seat, for example). Slot 1 is the table
above; slot n (2 to SLOTS) repeats it with its own quest, global and packages, named with the slot
number (CHIM_OrderMode2, CHIM_OrderFollow2, ...), at IDs 0x802 + 5 * (n - 1) onwards in the same
order (mode, follow, wait, quest, sit). Each slot's packages read only its own global and use only
its own quest's aliases, so the slots never affect each other. CHIM_CompanionOrders.esp keeps its
single slot and its earlier records; chim.dll then uses it as slot 1 and the extra slots of CHIM.esp
next to it. The two Sleep packages are appended only in CHIM.esp, after that slot's follow-actor
package, and are added to alias 0 beside the packages already there.

The Sit package was added after the other four records, so it takes the next free ID in each
plugin and none of the earlier IDs move. Earlier builds wrote the same four records without it;
chim.dll still runs Follow and Wait from such a plugin and only leaves Sit out.

CHIM_OrderQuest has priority 100 in both sets, above the follower quests, so a player teammate's
follower package is expected to yield to CHIM's while an order lasts. Plugins written before that
change, the original four-record plugin included, keep the quest at priority 10. chim.dll reads the
quest priority (never writes it) and still uses such a plugin for non-teammates, but offers and
keeps orders for a player teammate in another quest's alias only when the priority is at least 100.

Every package also requires that the actor is not in combat and not in a scene. Follow, Wait and
Sit are copied from three stock Skyrim.esm packages, and the nearby Sleep package from a fourth,
so the user's own Skyrim.esm is read at build time and the generated plugin is not kept in the
repository:

  HowlSummonedWolfFollowPlayer    (0010ACD1) for Follow, with follow distances 96 and 192 units.
  DefaultHoldPositionCurrentLoc64 (000A6854) for Wait, with its location changed to alias 1.
  CWFinaleEnemyLeaderSitThrone    (000659E6) for Sit (SitTarget template), with its target changed
                                             to alias 1.
  HroggarSleep0x7                 (000EAB3E) for CHIM_OrderSleepNear only. Its bed selector stays
                                  any bed (object type 1A) and its location becomes alias 1 within
                                  2048 units, the same selector and radius as CHIM_BglSleep.

CHIM_OrderSleep is not that Sleep template. The donor package AIAgentSleepPackage (AIAgent.esp
0x05027E38 at 3764eea9ecac6b3d98d0173fc80766e33f24608c) has no template form: Travel, then Sleep,
then Wait, and Travel and Sleep both take parameter 0x1B, the SingleRef named Bed. Its body
SHA-256 is 21338f6d3bd1a369758d4a952ab8754330a38f4006a19392ea4d64a17308361b. The generated
package keeps that procedure tree and the Bed parameter, drops the donor script and faction
condition, and points the Bed SingleRef at alias 1 instead of the donor's linked reference.
The any-bed selector is never written into this package. The pinned slices are checked while
building; that check does not show that an actor sleeps.

Each template must have exactly the known payload (SHA-256 below); any other Skyrim.esm stops the
build. The template's general and interrupt flags are cleared, its schedule becomes "any time",
its own owner quest and conditions are replaced, and the copied package is owned by
CHIM_OrderQuest. Before the plugin is written, it is parsed again and every record and every
safety-bearing field is checked; in consolidated mode every record of the base CHIM.esp must also
be present unchanged, and only the HEDR record count and next object ID of the header may differ.
Any difference stops the build. The same inputs always give the same bytes. The base file is only
read, never written.

Consolidated mode also writes BGL_SLOTS Background Life slots after the order slots (see
docs/design/bgl-drive.md). Each slot is one NPC driven by the server: a block of BGL_BLOCK light IDs,
of which six are written now and the rest stay free for later packages:

  +0 CHIM_BglMode{n}    GLOB  0 = off, 1 = travel, 2 = stay, 3 = sleep, 4 = eat. chim.dll sets it.
  +1 CHIM_BglQuest{n}   QUST  Alias 0 "BglActor" (optional, actors only) carries the four packages.
                              Alias 1 "BglTarget" (optional) holds the destination marker.
  +2 CHIM_BglTravel{n}  PACK  Travel to alias 1. Runs only while CHIM_BglMode{n} is 1.
  +3 CHIM_BglStay{n}    PACK  Sandbox within 512 units of alias 1. Runs only while the mode is 2.
  +4 CHIM_BglSleep{n}   PACK  Sleep in a bed within 2048 units of alias 1. Runs only while the mode is 3.
  +5 CHIM_BglEat{n}     PACK  Eat (at a chair when one is free) within 2048 units of alias 1. Mode 4.

Slot 1 starts at 0x81B, slot n at 0x81B + BGL_BLOCK * (n - 1). The quest has priority
BGL_QUEST_PRIORITY, below the order quest, so a companion order always wins. The four packages are
copied the same way from four more stock packages:

  DA05RunilStart  (00035EBB) for Travel (Travel template), with its location changed to alias 1.
  HildeLoiter8x12 (0008B828) for Stay (Sandbox template), with its location changed to alias 1, radius 512.
  HroggarSleep0x7 (000EAB3E) for Sleep (Sleep template), location alias 1, radius 2048. Its bed
                  selector (any bed furniture, object type 1A) is kept.
  EmbryEat7x1     (0008AFC5) for Eat (Eat template), location alias 1, radius 2048. Its food and chair
                  selectors (object types 0F and 1B) are kept.

Consolidated mode also writes one schedule quest after every record already allocated. The last of
those is an order Sleep package at local ID 0x879, so the schedule starts at 0x87A. No earlier
FormID moves, and legacy output does not contain the quest:

  0x87A CHIM_ScheduleMode1   GLOB  0 off, 1 travel, 2 stay. chim.dll sets it.
  0x87B CHIM_ScheduleQuest1  QUST  Priority 99, the same as Background Life and below the order
                                  quests. Alias 0 "ScheduleActor" carries Travel then Stay.
                                  Alias 1 "ScheduleTarget" holds the marker and has no package.
  0x87C CHIM_ScheduleTravel1 PACK  Travel to alias 1, radius 0, while the mode is 1.
  0x87D CHIM_ScheduleStay1   PACK  Sandbox within 512 units of alias 1 while the mode is 2.

The header's next object ID is 0x87E. Travel and Stay are the same stock copies as the Background
Life Travel and Stay packages, owned by this quest and gated on this global. Before the plugin is
written, the script checks that those two packages keep their template and input count (PKCU),
that the location input (PLDT) is alias 1 with radius 0 or 512, that neither package has a target
selector (PTDA), that each names this quest, and that alias 0 lists exactly these two packages
in this order.

Usage: python build_companion_orders.py <Skyrim.esm> <output .esp> (--base <CHIM.esp> | --legacy)
"""
import argparse
import hashlib
import mmap
from pathlib import Path
import struct
from typing import NamedTuple
import zlib


class RecordSet(NamedTuple):
    # The FormIDs of the five order records of one slot in one plugin (master index 01: Skyrim.esm
    # only), and the suffix of their editor IDs ("" for the first slot).
    plugin: str
    mode: int
    follow: int
    wait: int
    quest: int
    sit: int
    suffix: str = ""
    follow_actor: int = 0
    sleep: int = 0
    sleep_near: int = 0


LEGACY = RecordSet("CHIM_CompanionOrders.esp", 0x01000800, 0x01000801, 0x01000802, 0x01000803, 0x01000804, "", 0x01000805)
CONSOLIDATED = RecordSet("CHIM.esp", 0x01000802, 0x01000803, 0x01000804, 0x01000805, 0x01000806, "", 0x0100086B)
# The order slots of the first block, next to the base records. EXTRA_SLOTS more are added by
# append_order_slots() after the character presets, so no earlier FormID moves.
SLOTS = 5
EXTRA_SLOTS = 15
EXTRA_SLOT_FIRST = 0x01000B80
EXTRA_SLOT_BLOCK = 8


def slot(number):
    # The record set of CHIM.esp slot number (1 to SLOTS); slot 1 is CONSOLIDATED. The follow-actor
    # package stays at the first ID after the Background Life block. The two Sleep packages follow
    # the last follow-actor package, two IDs per slot, so every earlier FormID stays put.
    base = CONSOLIDATED.mode + 5 * (number - 1)
    sleep = CONSOLIDATED.follow_actor + SLOTS + 2 * (number - 1)
    return RecordSet("CHIM.esp", base, base + 1, base + 2, base + 3, base + 4, "" if number == 1 else str(number),
                     CONSOLIDATED.follow_actor + (number - 1), sleep, sleep + 1)


def extra_slot(number):
    # The record set of slot number (SLOTS + 1 to SLOTS + EXTRA_SLOTS): eight IDs in a row, in the
    # order mode, follow, wait, quest, sit, follow actor, sleep, nearby sleep.
    base = EXTRA_SLOT_FIRST + EXTRA_SLOT_BLOCK * (number - SLOTS - 1)
    return RecordSet("CHIM.esp", base, base + 1, base + 2, base + 3, base + 4, str(number), base + 5, base + 6, base + 7)


CONSOLIDATED_SLOTS = [slot(number) for number in range(1, SLOTS + 1)]
EXTRA_ORDER_SLOTS = [extra_slot(number) for number in range(SLOTS + 1, SLOTS + EXTRA_SLOTS + 1)]


class BglSet(NamedTuple):
    # The FormIDs of the six records of one Background Life slot in CHIM.esp, and its editor ID suffix.
    mode: int
    quest: int
    travel: int
    stay: int
    sleep: int
    eat: int
    suffix: str


# Background Life slots: how many NPCs the server may drive at once, and the IDs each slot reserves.
BGL_SLOTS = 10
BGL_BLOCK = 8
BGL_FIRST = 0x0100081B


def bgl_slot(number):
    # The record set of Background Life slot number (1 to BGL_SLOTS).
    base = BGL_FIRST + BGL_BLOCK * (number - 1)
    return BglSet(base, base + 1, base + 2, base + 3, base + 4, base + 5, str(number))


BGL_SET = [bgl_slot(number) for number in range(1, BGL_SLOTS + 1)]
# Follow-actor packages start at the first ID after the Background Life block (0x86B). Each order
# slot then takes two Sleep IDs, through local 0x879. The schedule quest is the next four IDs.
FOLLOW_ACTOR_FIRST = CONSOLIDATED.follow_actor
SLEEP_FIRST = FOLLOW_ACTOR_FIRST + SLOTS
# Pinned: the first free local ID after the records this script already writes.
SCHEDULE_FIRST = 0x87A


def schedule_form(local):
    # A CHIM.esp FormID. Skyrim.esm is master 00, so index 01 is CHIM.esp itself.
    # The high byte is that index and the low bytes are one light local ID.
    return 0x01000000 | local


class ScheduleSet(NamedTuple):
    # The four records of the one schedule quest in CHIM.esp.
    mode: int
    quest: int
    travel: int
    stay: int
    suffix: str


SCHEDULE = ScheduleSet(
    schedule_form(SCHEDULE_FIRST),
    schedule_form(SCHEDULE_FIRST + 1),
    schedule_form(SCHEDULE_FIRST + 2),
    schedule_form(SCHEDULE_FIRST + 3),
    "1",
)
CONSOLIDATED_NEXT_OBJECT_ID = SCHEDULE_FIRST + 4
# The schedule modes, and the Stay radius. Travel uses radius 0, the same location shape as
# Background Life Travel. Stay uses the same 512-unit sandbox.
SCHEDULE_TRAVEL_MODE, SCHEDULE_STAY_MODE = 1, 2
SCHEDULE_STAY_RADIUS = 512
# The Background Life modes each package runs in, and the Stay radius.
BGL_TRAVEL_MODE, BGL_STAY_MODE, BGL_SLEEP_MODE, BGL_EAT_MODE = 1, 2, 3, 4
BGL_STAY_RADIUS = 512
# Beds and tables are inside: the search reaches through a house or an inn around the target marker.
BGL_SLEEP_RADIUS = 2048
BGL_EAT_RADIUS = 2048
# Below the order quest (100): a companion order outranks Background Life.
BGL_QUEST_PRIORITY = 99
# PKCU of the two copies: input count, template, version.
TRAVEL_PKCU = struct.pack("<III", 3, 0x00016FAA, 3)
STAY_PKCU = struct.pack("<III", 12, 0x0001C254, 10)
SLEEP_PKCU = struct.pack("<III", 17, 0x00019717, 6)
EAT_PKCU = struct.pack("<III", 21, 0x00019714, 8)
# Target selectors (PTDA) Sleep and Eat keep: any reference of an object type (2), the bed (1A) for
# Sleep, the food (0F) and the chair (1B) for Eat. A specific reference is never allowed.
TARGET_OBJECT_TYPE = 2
SLEEP_TARGETS = [struct.pack("<III", TARGET_OBJECT_TYPE, 0x1A, 0)]
EAT_TARGETS = [struct.pack("<III", TARGET_OBJECT_TYPE, 0x0F, 0), struct.pack("<III", TARGET_OBJECT_TYPE, 0x1B, 0)]
LEGACY_NEXT_OBJECT_ID = 0x806
FOLLOW_TEMPLATE = 0x0010ACD1
WAIT_TEMPLATE = 0x000A6854
SIT_TEMPLATE = 0x000659E6
TRAVEL_TEMPLATE = 0x00035EBB
STAY_TEMPLATE = 0x0008B828
SLEEP_TEMPLATE = 0x000EAB3E
EAT_TEMPLATE = 0x0008AFC5
# SHA-256 of each template's uncompressed record data, as the Skyrim.esm of Skyrim SE 1.6 has it.
TEMPLATE_SHA256 = {
    FOLLOW_TEMPLATE: "783b5b4ee0cfdfa494aa77a106fce586ee4424157f8cae6d13336c3e8dcbcaf4",
    WAIT_TEMPLATE: "e3436a17452b56dc86ad47a9e1405b8cf55e3d74715903ea36c8420d86c2119c",
    SIT_TEMPLATE: "424018c9d742c8287ee58c15059cb2393ec3b5db72f96fe21003722d62e27cfd",
    TRAVEL_TEMPLATE: "12e6c918fa16961129a68e3f86e2835e2e5df94876bb02e9e5bc4e4cbe2915c9",
    STAY_TEMPLATE: "c6773fb649a615b4dc9e7493def2ae2b1c8ceec524e5969fbef5ecdcb96b601f",
    SLEEP_TEMPLATE: "7e7ba3f9418804d0920361454148b5da13f59aebce8a16284eaa61417a85bbc1",
    EAT_TEMPLATE: "674e3f6314671f203be367ff95f3e8ef61d287ff7815180cff2a5007c73b6f22",
}
# The package kinds the generator writes, and the order mode each one runs in.
# The two Sleep modes are new values of the same order global. They are not Background Life modes.
FOLLOW_KIND, WAIT_KIND, SIT_KIND, FOLLOW_ACTOR_KIND = 1, 2, 3, 4
SLEEP_KIND, SLEEP_NEAR_KIND = 5, 6
# Donor AIAgentSleepPackage inputs and procedure tree, taken from the pinned body above.
# The SingleRef is a linked reference (PTDA type 3). CHIM_OrderSleep rewrites that one field.
DONOR_SLEEP_LINKED_PTDA = struct.pack("<III", 3, 0, 0)
DONOR_SLEEP_LOCATION = bytes.fromhex("0300000000000000f4010000")
DONOR_SLEEP_INPUTS_SHA256 = "77f996cd2d45918807a9fad41b455d751cbffa9fabd8dd5d1ac88f2abe98ff79"
DONOR_SLEEP_TREE_SHA256 = "a1738e83ea37d4bc0f50923ad750cca58a766672419d74ae5bb0af8142ffce6f"
DONOR_SLEEP_INPUTS = bytes.fromhex(
    "414e414d09004c6f636174696f6e00"
    "504c44540c000300000000000000f4010000"
    "414e414d0500426f6f6c00434e414d010000"
    "414e414d0a0053696e676c6552656600"
    "505444410c00030000000000000000000000"
    "414e414d0500426f6f6c00434e414d010001"
    "414e414d0600466c6f617400434e414d040000001644"
    "554e414d010000554e414d01000b554e414d01001b554e414d01001d554e414d01001e"
    "584e414d01001f")
DONOR_SLEEP_TREE = bytes.fromhex(
    "414e414d090053657175656e636500434954430400000000005052434208000300000000000000"
    "414e414d0a0050726f6365647572650043495443040000000000504e414d070054726176656c00"
    "464e414d040000000000504b433201001b504b433201000b504b433201001d"
    "414e414d0a0050726f6365647572650043495443040000000000504e414d0600536c65657000"
    "464e414d040000000000504b433201001b"
    "414e414d0a0050726f6365647572650043495443040000000000504e414d05005761697400"
    "464e414d040001000000504b433201001e504b433201001d"
    "554e414d010000424e414d0f00536c656570204c6f636174696f6e00504e414d040001000000"
    "554e414d010001424e414d11005365617263682043726974657269613a00504e414d040001000000"
    "554e414d010002424e414d0a00466f756e642042656400504e414d040000000000"
    "554e414d010003424e414d0b00576169742054696d657200504e414d040000000000"
    "554e414d010004424e414d0e0053746f70204d6f76656d656e7400504e414d040000000000"
    "554e414d010006424e414d1c0057616e646572205072656665727265642050617468204f6e6c793f00"
    "504e414d040000000000"
    "554e414d010008424e414d060046616c736500504e414d040000000000"
    "554e414d010009424e414d07003c6e6f6e653e00504e414d040001000000"
    "554e414d01000a424e414d0c0044657374696e6174696f6e00504e414d040001000000"
    "554e414d01000b424e414d140052696465486f7273654966506f737369626c6500504e414d040001000000"
    "554e414d01000c424e414d09004c6f636174696f6e00504e414d040001000000"
    "554e414d01000d424e414d15005761726e204265666f7265204c6f636b696e673f00504e414d040001000000"
    "554e414d01000f424e414d0c004c6f636b20446f6f72733f00504e414d040001000000"
    "554e414d010010424e414d09004c6f636174696f6e00504e414d040001000000"
    "554e414d010011424e414d0c00416c6c6f77456174696e6700504e414d040001000000"
    "554e414d010012424e414d0e00416c6c6f77536c656570696e6700504e414d040001000000"
    "554e414d010013424e414d1200416c6c6f77436f6e766572736174696f6e00504e414d040001000000"
    "554e414d010014424e414d1100416c6c6f7749646c654d61726b65727300504e414d040001000000"
    "554e414d010015424e414d0d00416c6c6f7753697474696e6700504e414d040001000000"
    "554e414d010016424e414d0f00416c6c6f7757616e646572696e6700504e414d040001000000"
    "554e414d010018424e414d0700456e6572677900504e414d040001000000"
    "554e414d010019424e414d1600416c6c6f775370656369616c4675726e697475726500504e414d040001000000"
    "554e414d01001a424e414d12004d696e57616e64657244697374616e636500504e414d040001000000"
    "554e414d01001b424e414d040042656400504e414d040001000000"
    "554e414d01001d424e414d130050726566657250726566657265645061746800504e414d040001000000"
    "554e414d01001e424e414d0e0041637475616c5365636f6e647300504e414d040001000000"
    "504f42410000494e414d0400000000005044544f08000000000000000000"
    "504f45410000494e414d0400000000005044544f08000000000000000000"
    "504f43410000494e414d0400000000005044544f08000000000000000000")
# Package target types (PTDA): a specific reference, or a reference alias of the owning quest.
TARGET_REFERENCE = 0
TARGET_ALIAS = 4
# Alias packages of higher-priority quests are evaluated first. 100 puts CHIM's order packages above
# the vanilla follower quest (DialogueFollower) and the usual follower frameworks, so a follower obeys
# an order while it lasts; with the mode at 0 none of them runs and the follower package takes over.
QUEST_PRIORITY = 100
HOLD_RADIUS = 64
FOLLOW_DISTANCES = (96.0, 192.0)
# Condition functions: GetGlobalValue, IsInCombat and IsInScene.
GET_GLOBAL_VALUE = 74
IS_IN_COMBAT = 289
IS_IN_SCENE = 590
# Alias flags: optional (0x2) and matching actors only (0x40000).
ACTOR_ALIAS_FLAGS = 0x00040002
MARKER_ALIAS_FLAGS = 0x00000002
COMPRESSED = 0x00040000
# The header flag of a light plugin, whose own records must use local IDs 0x800 to 0xFFF.
LIGHT_PLUGIN = 0x00000200
LIGHT_ID_LIMIT = 0x1000
ANY_TIME = bytes.fromhex("ffff00ffff00000000000000")
# The fields a generated package may hold; anything else (scripts, idles, combat style) is refused.
PACKAGE_FIELDS = {b"EDID", b"PKDT", b"PSDT", b"CTDA", b"QNAM", b"PKCU", b"ANAM", b"PTDA", b"PLDT", b"CNAM",
                  b"UNAM", b"XNAM", b"POBA", b"POEA", b"POCA", b"INAM", b"PDTO"}
# Fields of the exact Sleep package. The stock packages are not allowed to carry a procedure tree.
SLEEP_EXACT_FIELDS = PACKAGE_FIELDS | {b"CITC", b"PRCB", b"PNAM", b"FNAM", b"PKC2", b"BNAM"}


def field(tag, value):
    # One subrecord: tag, 16-bit size, data.
    return struct.pack("<4sH", tag, len(value)) + value


def text(tag, value):
    # A zero-terminated ASCII string subrecord.
    return field(tag, value.encode("ascii") + b"\0")


def record(tag, form_id, payload):
    # One uncompressed record with form version 44, as Skyrim Special Edition writes them.
    return struct.pack("<4sIIIIHH", tag, len(payload), 0, form_id, 0, 44, 0) + payload


def group(tag, payload):
    # One top-level group of records of a single type.
    return struct.pack("<4sI4sIII", b"GRUP", 24 + len(payload), tag, 0, 0, 0) + payload


def fields(data):
    # Splits a record's data into its subrecords. Oversized fields are not expected here.
    offset = 0
    while offset < len(data):
        tag, size = struct.unpack_from("<4sH", data, offset)
        offset += 6
        if tag == b"XXXX" or offset + size > len(data):
            raise ValueError("Unexpected field encoding")
        yield tag, data[offset:offset + size]
        offset += size


def stock_packages(master):
    # Reads the template packages (TEMPLATE_SHA256) from the top-level PACK group of Skyrim.esm.
    wanted = set(TEMPLATE_SHA256)
    packages = {}
    with master.open("rb") as file, mmap.mmap(file.fileno(), 0, access=mmap.ACCESS_READ) as data:
        offset = 0
        while offset < len(data):
            tag, size, label = struct.unpack_from("<4sI4s", data, offset)
            if tag == b"GRUP" and label == b"PACK":
                end = offset + size
                offset += 24
                while offset < end:
                    tag, size, flags, form_id = struct.unpack_from("<4sIII", data, offset)
                    if tag != b"PACK":
                        raise ValueError("Unexpected stock package group layout")
                    if form_id in wanted:
                        if form_id in packages:
                            raise ValueError(f"Stock package {form_id:08X} appears twice")
                        payload = data[offset + 24:offset + 24 + size]
                        if flags & COMPRESSED:
                            payload = zlib.decompress(payload[4:])
                        if hashlib.sha256(payload).hexdigest() != TEMPLATE_SHA256[form_id]:
                            raise ValueError(f"Stock package {form_id:08X} differs from the known template")
                        packages[form_id] = list(fields(payload))
                    offset += 24 + size
                break
            offset += size if tag == b"GRUP" else size + 24
    if set(packages) != wanted:
        raise ValueError("A stock Follow, Hold, Sit, Travel, Sandbox, Sleep or Eat template package is missing from Skyrim.esm")
    return packages


def condition(function, param=0, comparison=0.0):
    # "function(param) == comparison", run on the package's actor.
    return field(b"CTDA", struct.pack("<If6I", 0, comparison, function, param, 0, 0, 0, 0xFFFFFFFF))


def gates(ids, mode):
    # The three conditions every generated package has, in this order.
    return [condition(GET_GLOBAL_VALUE, ids.mode, float(mode))[6:], condition(IS_IN_COMBAT)[6:], condition(IS_IN_SCENE)[6:]]


def package(stock, ids, name, kind):
    # A copy of a stock package owned by the order quest and gated on the order mode (its kind).
    output = text(b"EDID", name)
    follow_distance = iter(FOLLOW_DISTANCES)
    for tag, value in stock[1:]:
        if tag in (b"QNAM", b"CTDA"):
            # The template's own owner quest and conditions are replaced by CHIM's below.
            continue
        if tag == b"PKDT":
            neutral = bytearray(value)
            neutral[0:4] = bytes(4)
            neutral[8:10] = bytes(2)
            value = bytes(neutral)
        elif tag == b"PSDT":
            value = ANY_TIME
        elif tag == b"PLDT" and kind == WAIT_KIND:
            value = struct.pack("<III", 8, 1, HOLD_RADIUS)
        elif tag == b"CNAM" and kind in (FOLLOW_KIND, FOLLOW_ACTOR_KIND) and len(value) == 4:
            value = struct.pack("<f", next(follow_distance))
        elif tag == b"PTDA" and kind == SIT_KIND:
            value = struct.pack("<III", TARGET_ALIAS, 1, 0)
        elif tag == b"PTDA" and kind == FOLLOW_ACTOR_KIND:
            # The stock follow target is the player. This package follows alias 1 instead.
            value = struct.pack("<III", TARGET_ALIAS, 1, 0)
        output += field(tag, value)
        if tag == b"PSDT":
            output += b"".join(field(b"CTDA", gate) for gate in gates(ids, kind))
            output += field(b"QNAM", struct.pack("<I", ids.quest))
    return output


def sleep_exact_inputs():
    # The donor data inputs with the Bed SingleRef moved from the linked reference to alias 1.
    # Every other input byte, including the unused location, stays as it was in the pinned package.
    if hashlib.sha256(DONOR_SLEEP_INPUTS).hexdigest() != DONOR_SLEEP_INPUTS_SHA256:
        raise ValueError("The pinned Sleep inputs differ from the donor package")
    if DONOR_SLEEP_INPUTS.count(DONOR_SLEEP_LINKED_PTDA) != 1:
        raise ValueError("The donor Sleep package no longer has one linked bed")
    alias = struct.pack("<III", TARGET_ALIAS, 1, 0)
    inputs = DONOR_SLEEP_INPUTS.replace(DONOR_SLEEP_LINKED_PTDA, alias, 1)
    if DONOR_SLEEP_LINKED_PTDA in inputs or inputs.count(alias) != 1:
        raise ValueError("The exact Sleep bed input was not retargeted to alias 1")
    return inputs


def sleep_exact_package(ids, name):
    # A companion package with the donor Travel, Sleep, Wait tree. Both Travel and Sleep take the
    # Bed parameter, and that parameter is alias 1 of this slot's quest. The stock any-bed selector
    # is not a field of this package. The donor script, faction condition and interrupt flags are left out.
    if hashlib.sha256(DONOR_SLEEP_TREE).hexdigest() != DONOR_SLEEP_TREE_SHA256:
        raise ValueError("The pinned Sleep procedure tree differs from the donor package")
    neutral = bytearray(bytes.fromhex("040000001200024f00000000"))
    neutral[0:4] = bytes(4)
    neutral[8:10] = bytes(2)
    output = text(b"EDID", name)
    output += field(b"PKDT", bytes(neutral))
    output += field(b"PSDT", ANY_TIME)
    output += b"".join(field(b"CTDA", gate) for gate in gates(ids, SLEEP_KIND))
    output += field(b"QNAM", struct.pack("<I", ids.quest))
    output += field(b"PKCU", struct.pack("<III", 5, 0, 6))
    output += sleep_exact_inputs()
    output += DONOR_SLEEP_TREE
    return output


def bgl_package(stock, ids, name, mode, radius):
    # A copy of a stock Travel, Sandbox, Sleep or Eat package owned by a Background Life quest, gated on its mode,
    # with its location changed to alias 1 within radius.
    output = text(b"EDID", name)
    for tag, value in stock[1:]:
        if tag in (b"QNAM", b"CTDA"):
            continue
        if tag == b"PKDT":
            neutral = bytearray(value)
            neutral[0:4] = bytes(4)
            neutral[8:10] = bytes(2)
            value = bytes(neutral)
        elif tag == b"PSDT":
            value = ANY_TIME
        elif tag == b"PLDT":
            value = struct.pack("<III", 8, 1, radius)
        output += field(tag, value)
        if tag == b"PSDT":
            output += b"".join(field(b"CTDA", gate) for gate in gates(ids, mode))
            output += field(b"QNAM", struct.pack("<I", ids.quest))
    return output


def bgl_records(stock, ids):
    # The six records of one Background Life slot, as whole records keyed by group label.
    mode = text(b"EDID", "CHIM_BglMode" + ids.suffix) + field(b"FNAM", b"f") + field(b"FLTV", bytes(4))
    quest = (text(b"EDID", "CHIM_BglQuest" + ids.suffix)
             + field(b"DNAM", struct.pack("<HBBII", 8, BGL_QUEST_PRIORITY, 0, 0, 0))
             + field(b"NEXT", b"") + field(b"ANAM", struct.pack("<I", 2))
             + alias(0, "BglActor", ACTOR_ALIAS_FLAGS, ids.travel, ids.stay, ids.sleep, ids.eat)
             + alias(1, "BglTarget", MARKER_ALIAS_FLAGS))
    return {
        b"GLOB": record(b"GLOB", ids.mode, mode),
        b"PACK": (record(b"PACK", ids.travel, bgl_package(stock[TRAVEL_TEMPLATE], ids, "CHIM_BglTravel" + ids.suffix, BGL_TRAVEL_MODE, 0))
                  + record(b"PACK", ids.stay, bgl_package(stock[STAY_TEMPLATE], ids, "CHIM_BglStay" + ids.suffix, BGL_STAY_MODE, BGL_STAY_RADIUS))
                  + record(b"PACK", ids.sleep, bgl_package(stock[SLEEP_TEMPLATE], ids, "CHIM_BglSleep" + ids.suffix, BGL_SLEEP_MODE, BGL_SLEEP_RADIUS))
                  + record(b"PACK", ids.eat, bgl_package(stock[EAT_TEMPLATE], ids, "CHIM_BglEat" + ids.suffix, BGL_EAT_MODE, BGL_EAT_RADIUS))),
        b"QUST": record(b"QUST", ids.quest, quest),
    }


def bgl_ids():
    # Every written FormID of the Background Life slots, by record type.
    found = {}
    for ids in BGL_SET:
        found.update({ids.mode: b"GLOB", ids.quest: b"QUST", ids.travel: b"PACK", ids.stay: b"PACK", ids.sleep: b"PACK", ids.eat: b"PACK"})
    return found


def schedule_records(stock, ids=SCHEDULE):
    # The one schedule quest, appended after the order and Background Life records. Travel and Stay
    # are the stock copies, pointed at this quest's alias 1 and gated on this quest's own global.
    mode = text(b"EDID", "CHIM_ScheduleMode" + ids.suffix) + field(b"FNAM", b"f") + field(b"FLTV", bytes(4))
    quest = (text(b"EDID", "CHIM_ScheduleQuest" + ids.suffix)
             + field(b"DNAM", struct.pack("<HBBII", 8, BGL_QUEST_PRIORITY, 0, 0, 0))
             + field(b"NEXT", b"") + field(b"ANAM", struct.pack("<I", 2))
             + alias(0, "ScheduleActor", ACTOR_ALIAS_FLAGS, ids.travel, ids.stay)
             + alias(1, "ScheduleTarget", MARKER_ALIAS_FLAGS))
    return {
        b"GLOB": record(b"GLOB", ids.mode, mode),
        b"PACK": (record(b"PACK", ids.travel, bgl_package(stock[TRAVEL_TEMPLATE], ids, "CHIM_ScheduleTravel" + ids.suffix, SCHEDULE_TRAVEL_MODE, 0))
                  + record(b"PACK", ids.stay, bgl_package(stock[STAY_TEMPLATE], ids, "CHIM_ScheduleStay" + ids.suffix, SCHEDULE_STAY_MODE, SCHEDULE_STAY_RADIUS))),
        b"QUST": record(b"QUST", ids.quest, quest),
    }


def schedule_ids():
    # The four FormIDs of the schedule quest, by record type.
    ids = SCHEDULE
    return {ids.mode: b"GLOB", ids.quest: b"QUST", ids.travel: b"PACK", ids.stay: b"PACK"}


def assert_schedule_follows_current_records():
    # The schedule block stays at 0x87A only while every older record still ends at 0x879.
    prior = (SLEEP_FIRST + 2 * SLOTS) & 0xFFFFFF
    locals_now = [form_id & 0xFFFFFF for form_id in owned_ids(CONSOLIDATED_SLOTS)]
    locals_now.extend(form_id & 0xFFFFFF for form_id in bgl_ids())
    schedule_locals = [form_id & 0xFFFFFF for form_id in schedule_ids()]
    if (prior != SCHEDULE_FIRST or SCHEDULE_FIRST != 0x87A or CONSOLIDATED_NEXT_OBJECT_ID != 0x87E
            or max(locals_now) != SCHEDULE_FIRST - 1 or min(schedule_locals) != SCHEDULE_FIRST
            or set(locals_now) & set(schedule_locals) or schedule_locals != [0x87A, 0x87B, 0x87C, 0x87D]):
        raise ValueError("The schedule quest must occupy 0x87A to 0x87D and no earlier FormID")


def consolidated_records(stock):
    # Every record CHIM.esp adds to the base: order slots, Background Life slots, then the schedule quest.
    joined = slot_records(stock, CONSOLIDATED_SLOTS)
    for ids in BGL_SET:
        for label, raw in bgl_records(stock, ids).items():
            joined[label] = joined.get(label, b"") + raw
    for label, raw in schedule_records(stock).items():
        joined[label] = joined.get(label, b"") + raw
    return joined


def alias(number, name, flags, *packages):
    # One reference alias; the packages are the alias's own AI packages (ALPC).
    return (field(b"ALST", struct.pack("<I", number)) + text(b"ALID", name)
            + field(b"FNAM", struct.pack("<I", flags))
            + b"".join(field(b"ALPC", struct.pack("<I", value)) for value in packages)
            + field(b"VTCK", bytes(4)) + field(b"ALED", b""))


def order_actor_packages(ids):
    # Alias 0 carries Follow, Wait, Sit and Follow Actor. Consolidated slots also carry the two
    # Sleep packages; legacy has neither, so its alias list stays the earlier four.
    packages = [ids.follow, ids.wait, ids.sit, ids.follow_actor]
    if ids.sleep or ids.sleep_near:
        if not ids.sleep or not ids.sleep_near or ids.sleep == ids.sleep_near:
            raise ValueError("The Sleep packages need two distinct FormIDs")
        packages.extend((ids.sleep, ids.sleep_near))
    return packages


def order_records(stock, ids):
    # The order records with the FormIDs of ids, as whole records keyed by group label. The
    # packages keep the order Follow, Wait, Sit, Follow Actor, then the two Sleep packages when
    # this slot has them. Alias 0 lists that same order.
    name = lambda base: base + ids.suffix
    mode = text(b"EDID", name("CHIM_OrderMode")) + field(b"FNAM", b"f") + field(b"FLTV", bytes(4))
    quest = (text(b"EDID", name("CHIM_OrderQuest")) + field(b"DNAM", struct.pack("<HBBII", 8, QUEST_PRIORITY, 0, 0, 0))
             + field(b"NEXT", b"") + field(b"ANAM", struct.pack("<I", 2))
             + alias(0, "OrderedActor", ACTOR_ALIAS_FLAGS, *order_actor_packages(ids))
             + alias(1, "WaitPoint", MARKER_ALIAS_FLAGS))
    packages = (record(b"PACK", ids.follow, package(stock[FOLLOW_TEMPLATE], ids, name("CHIM_OrderFollow"), FOLLOW_KIND))
                + record(b"PACK", ids.wait, package(stock[WAIT_TEMPLATE], ids, name("CHIM_OrderWait"), WAIT_KIND))
                + record(b"PACK", ids.sit, package(stock[SIT_TEMPLATE], ids, name("CHIM_OrderSit"), SIT_KIND))
                + record(b"PACK", ids.follow_actor, package(stock[FOLLOW_TEMPLATE], ids, name("CHIM_OrderFollowActor"), FOLLOW_ACTOR_KIND)))
    if ids.sleep:
        # Nearby Sleep uses the stock selector around alias 1. Exact Sleep is the alias itself.
        packages += record(b"PACK", ids.sleep, sleep_exact_package(ids, name("CHIM_OrderSleep")))
        packages += record(b"PACK", ids.sleep_near, bgl_package(stock[SLEEP_TEMPLATE], ids, name("CHIM_OrderSleepNear"), SLEEP_NEAR_KIND, BGL_SLEEP_RADIUS))
    return {
        b"GLOB": record(b"GLOB", ids.mode, mode),
        b"PACK": packages,
        b"QUST": record(b"QUST", ids.quest, quest),
    }


def slot_records(stock, sets):
    # The order records of every slot in sets, by group label, slot after slot within each group.
    joined = {}
    for ids in sets:
        for label, raw in order_records(stock, ids).items():
            joined[label] = joined.get(label, b"") + raw
    return joined


def owned_ids(sets):
    # Every order FormID of the slots in sets. Sleep IDs are present only on consolidated slots.
    found = []
    for ids in sets:
        found.extend((ids.mode, ids.follow, ids.wait, ids.quest, ids.sit, ids.follow_actor))
        found.extend(order_actor_packages(ids)[4:])
    return found


def build_legacy(stock):
    # CHIM_CompanionOrders.esp with the earlier IDs and the Sit package; every value is fixed. The
    # header counts its five records and three groups.
    header = field(b"HEDR", struct.pack("<fII", 1.7, 6 + 3, LEGACY_NEXT_OBJECT_ID))
    header += text(b"CNAM", "Dwemer Dynamics")
    header += text(b"SNAM", "CHIM companion orders: owned Follow, Wait and Sit packages.")
    header += text(b"MAST", "Skyrim.esm") + field(b"DATA", bytes(8))
    owned = order_records(stock, LEGACY)
    return (record(b"TES4", 0, header) + group(b"GLOB", owned[b"GLOB"])
            + group(b"PACK", owned[b"PACK"]) + group(b"QUST", owned[b"QUST"]))


def parse(plugin):
    # Splits a plugin into its header record and its top-level groups. Each group is
    # (label, the raw 24-byte group header, [(type, FormID, raw record bytes, fields)]).
    def take(offset):
        tag, size, flags, form_id = struct.unpack_from("<4sIII", plugin, offset)
        end = offset + 24 + size
        if flags & COMPRESSED or end > len(plugin):
            raise ValueError("Unexpected compressed or truncated record")
        return (tag, form_id, plugin[offset:end], list(fields(plugin[offset + 24:end]))), end

    header, offset = take(0)
    if header[0] != b"TES4" or [value for name, value in header[3] if name == b"MAST"] != [b"Skyrim.esm\0"]:
        raise ValueError("The plugin header differs")
    groups = []
    while offset < len(plugin):
        kind, size, label, group_type = struct.unpack_from("<4sI4sI", plugin, offset)
        end = offset + size
        if kind != b"GRUP" or group_type != 0 or end > len(plugin) or label in [name for name, _, _ in groups]:
            raise ValueError("Unexpected top-level layout")
        entries, group_header, offset = [], plugin[offset:offset + 24], offset + 24
        while offset < end:
            entry, offset = take(offset)
            if entry[0] != label:
                raise ValueError("Unexpected record layout")
            entries.append(entry)
        if offset != end:
            raise ValueError("A group overruns its size")
        groups.append((label, group_header, entries))
    return header, groups


def records(plugin, sets, extra=None):
    # Parses the plugin into {FormID: (type, fields)}; it must hold exactly the five order records
    # of every slot in sets and the records of extra ({FormID: type}), each once.
    _, groups = parse(plugin)
    found = {}
    for _, _, entries in groups:
        for tag, form_id, _, values in entries:
            if form_id in found:
                raise ValueError(f"FormID {form_id:08X} appears twice")
            found[form_id] = (tag, values)
    expected = dict(extra or {})
    for ids in sets:
        expected.update({ids.mode: b"GLOB", ids.follow: b"PACK", ids.wait: b"PACK", ids.quest: b"QUST", ids.sit: b"PACK",
                         ids.follow_actor: b"PACK"})
        for form_id in order_actor_packages(ids)[4:]:
            expected[form_id] = b"PACK"
    if {form_id: tag for form_id, (tag, _) in found.items()} != expected:
        raise ValueError(f"{sets[0].plugin} must hold exactly the expected records")
    return found


def header_counts(header):
    # The HEDR values (version, number of records and groups, next object ID) and their offset.
    raw = header[2]
    offset = raw.index(b"HEDR\x0c\x00", 24)
    if [value for name, value in header[3] if name == b"HEDR"] != [raw[offset + 6:offset + 18]]:
        raise ValueError("The plugin header has no single HEDR")
    return struct.unpack_from("<fII", raw, offset + 6), offset + 6


def build_consolidated(stock, base):
    # CHIM.esp: the base plugin's records unchanged, the order records added to the matching
    # groups (GLOB first, PACK right after QUST, as the game's group order has them).
    header, groups = parse(base)
    (_, count, next_id), hedr = header_counts(header)
    base_ids = {form_id for _, _, entries in groups for _, form_id, _, _ in entries}
    labels = [label for label, _, _ in groups]
    if not struct.unpack_from("<I", header[2], 8)[0] & LIGHT_PLUGIN:
        raise ValueError("The base CHIM.esp is no longer a light plugin")
    if count != len(groups) + len(base_ids):
        raise ValueError("The base CHIM.esp header count does not match its records")
    assert_schedule_follows_current_records()
    owned = owned_ids(CONSOLIDATED_SLOTS) + list(bgl_ids()) + list(schedule_ids())
    local_ids = [form_id & 0xFFFFFF for form_id in owned]
    if (len(owned) != len(set(owned)) or any(local < 0x800 or local >= LIGHT_ID_LIMIT for local in local_ids)
            or base_ids & set(owned) or next_id > min(local_ids) or CONSOLIDATED_NEXT_OBJECT_ID > LIGHT_ID_LIMIT):
        raise ValueError("The order, Background Life and schedule FormIDs are not free light IDs in the base CHIM.esp")
    if b"QUST" not in labels or b"GLOB" in labels or b"PACK" in labels:
        raise ValueError("The base CHIM.esp groups differ from the ones this script can extend")
    added = consolidated_records(stock)
    body = group(b"GLOB", added[b"GLOB"])
    for label, group_header, entries in groups:
        payload = b"".join(raw for _, _, raw, _ in entries)
        if label == b"QUST":
            payload += added[b"QUST"]
        # The base group's header is kept; only its size follows the new contents.
        body += group_header[:4] + struct.pack("<I", 24 + len(payload)) + group_header[8:] + payload
        if label == b"QUST":
            body += group(b"PACK", added[b"PACK"])
    new_header = bytearray(header[2])
    struct.pack_into("<II", new_header, hedr + 4, count + len(owned) + 2, CONSOLIDATED_NEXT_OBJECT_ID)
    return bytes(new_header) + body


def verify_package(values, ids, kind):
    # Every safety-bearing field of one generated package, as chim.dll expects it. kind is also the
    # order mode the package runs in.
    if not {tag for tag, _ in values} <= PACKAGE_FIELDS:
        raise ValueError("A generated package holds an unexpected field")
    pkdt = only(values, b"PKDT")
    if len(pkdt) != 12 or struct.unpack_from("<I", pkdt)[0] != 0 or pkdt[4] != 0x12 or struct.unpack_from("<H", pkdt, 8)[0] != 0:
        raise ValueError("Package flags are not neutral")
    if only(values, b"PSDT") != ANY_TIME or only(values, b"QNAM") != struct.pack("<I", ids.quest):
        raise ValueError("Package schedule or owner differs")
    if [value for tag, value in values if tag == b"CTDA"] != gates(ids, kind):
        raise ValueError("Package conditions differ")
    if any(value != bytes(len(value)) for tag, value in values if tag in (b"INAM", b"PDTO")):
        raise ValueError("A package runs an idle or a topic")
    if kind == WAIT_KIND:
        if only(values, b"PKCU") != struct.pack("<III", 1, 0x000503D0, 5) or only(values, b"PLDT") != struct.pack("<III", 8, 1, HOLD_RADIUS):
            raise ValueError("The Wait template or location differs")
        if any(tag in (b"PTDA", b"CNAM") for tag, _ in values):
            raise ValueError("The Wait package has an unexpected input")
    elif kind == SIT_KIND:
        # SitTarget (000A9277): the seat is alias 1; its float and bool inputs keep the template's values.
        if only(values, b"PKCU") != struct.pack("<III", 3, 0x000A9277, 2) or only(values, b"PTDA") != struct.pack("<III", TARGET_ALIAS, 1, 0):
            raise ValueError("The Sit template or target differs")
        if b"PLDT" in {tag for tag, _ in values} or [value for tag, value in values if tag == b"CNAM"] != [bytes(4), bytes(1)]:
            raise ValueError("The Sit package has an unexpected input")
    elif kind == FOLLOW_ACTOR_KIND:
        # Same Follow template and distances, with alias 1 in place of the player reference.
        if only(values, b"PKCU") != struct.pack("<III", 6, 0x00019B2C, 4) or only(values, b"PTDA") != struct.pack("<III", TARGET_ALIAS, 1, 0):
            raise ValueError("The follow-actor template or target differs")
        distances = [struct.unpack("<f", value)[0] for tag, value in values if tag == b"CNAM" and len(value) == 4]
        if distances != list(FOLLOW_DISTANCES) or b"PLDT" in {tag for tag, _ in values}:
            raise ValueError("The follow-actor distances differ")
    else:
        if only(values, b"PKCU") != struct.pack("<III", 6, 0x00019B2C, 4) or only(values, b"PTDA") != struct.pack("<III", TARGET_REFERENCE, 0x14, 0):
            raise ValueError("The Follow template or target differs")
        distances = [struct.unpack("<f", value)[0] for tag, value in values if tag == b"CNAM" and len(value) == 4]
        if distances != list(FOLLOW_DISTANCES) or b"PLDT" in {tag for tag, _ in values}:
            raise ValueError("The Follow distances differ")


def only(values, tag):
    # The single value of tag; none or several stop the build.
    found = [value for name, value in values if name == tag]
    if len(found) != 1:
        raise ValueError(f"Expected exactly one {tag!r}, found {len(found)}")
    return found[0]


def verify(plugin, sets, extra=None):
    # Parses the finished plugin and checks the five order records of every slot before it is written.
    found = records(plugin, sets, extra)
    for ids in sets:
        verify_slot(found, ids)


def procedure_arguments(values):
    # Each procedure name and the parameter indexes that follow it, in record order.
    # Public-parameter flags are four-byte PNAM values, so only a letter name counts here.
    found = []
    for tag, value in values:
        name = value[:-1]
        if tag == b"PNAM" and value.endswith(b"\0") and name.isascii() and name.isalpha() and b"\0" not in name:
            found.append((name, []))
        elif tag == b"PKC2" and found:
            found[-1][1].append(value)
    return found


def verify_sleep_exact(values, ids):
    # The exact Sleep package: donor procedures, Bed bound to alias 1, and no any-bed selector.
    if not {tag for tag, _ in values} <= SLEEP_EXACT_FIELDS:
        raise ValueError("The exact Sleep package holds an unexpected field")
    pkdt = only(values, b"PKDT")
    neutral = bytearray(bytes.fromhex("040000001200024f00000000"))
    neutral[0:4] = bytes(4)
    neutral[8:10] = bytes(2)
    if pkdt != bytes(neutral) or only(values, b"PSDT") != ANY_TIME or only(values, b"QNAM") != struct.pack("<I", ids.quest):
        raise ValueError("The exact Sleep package flags, schedule or owner differs")
    if [value for tag, value in values if tag == b"CTDA"] != gates(ids, SLEEP_KIND):
        raise ValueError("The exact Sleep package conditions differ")
    if only(values, b"PKCU") != struct.pack("<III", 5, 0, 6):
        raise ValueError("The exact Sleep package uses a template")
    if [value for tag, value in values if tag == b"PTDA"] != [struct.pack("<III", TARGET_ALIAS, 1, 0)]:
        raise ValueError("The exact Sleep bed is not alias 1")
    if only(values, b"PLDT") != DONOR_SLEEP_LOCATION or SLEEP_TARGETS[0] in [value for tag, value in values if tag == b"PTDA"]:
        raise ValueError("The exact Sleep package reuses the stock bed selector")
    names = [value.split(b"\0", 1)[0] for tag, value in values if tag == b"ANAM"]
    if names[:5] != [b"Location", b"Bool", b"SingleRef", b"Bool", b"Float"]:
        raise ValueError("The exact Sleep inputs differ")
    bindings = [value for tag, value in values if tag == b"UNAM"]
    if bindings[:5] != [bytes([item]) for item in (0x00, 0x0B, 0x1B, 0x1D, 0x1E)]:
        raise ValueError("The exact Sleep bed parameter is not 0x1B")
    if procedure_arguments(values) != [(b"Travel", [b"\x1b", b"\x0b", b"\x1d"]), (b"Sleep", [b"\x1b"]), (b"Wait", [b"\x1e", b"\x1d"])]:
        raise ValueError("The exact Sleep procedures do not both take the bed")
    bed_names = [next_value for (tag, value), (next_tag, next_value) in zip(values, values[1:])
                 if tag == b"UNAM" and value == b"\x1b" and next_tag == b"BNAM"]
    if bed_names != [b"Bed\0"]:
        raise ValueError("The exact Sleep parameter table does not name the bed")
    if hashlib.sha256(DONOR_SLEEP_TREE).hexdigest() != DONOR_SLEEP_TREE_SHA256 or not b"".join(
            field(tag, value) for tag, value in values).endswith(DONOR_SLEEP_TREE):
        raise ValueError("The exact Sleep procedure tree differs")
    if any(value != bytes(len(value)) for tag, value in values if tag in (b"INAM", b"PDTO")):
        raise ValueError("The exact Sleep package runs an idle or a topic")


def verify_sleep_near(values, ids):
    # The fallback Sleep package: the stock template's bed selector, limited to alias 1.
    # It is the same check Background Life uses, under the companion mode and quest.
    if not {tag for tag, _ in values} <= PACKAGE_FIELDS:
        raise ValueError("The nearby Sleep package holds an unexpected field")
    if [value for tag, value in values if tag == b"PTDA"] != SLEEP_TARGETS:
        raise ValueError("The nearby Sleep selector differs")
    pkdt = only(values, b"PKDT")
    if len(pkdt) != 12 or struct.unpack_from("<I", pkdt)[0] != 0 or pkdt[4] != 0x12 or struct.unpack_from("<H", pkdt, 8)[0] != 0:
        raise ValueError("The nearby Sleep package flags are not neutral")
    if only(values, b"PSDT") != ANY_TIME or only(values, b"QNAM") != struct.pack("<I", ids.quest):
        raise ValueError("The nearby Sleep package schedule or owner differs")
    if [value for tag, value in values if tag == b"CTDA"] != gates(ids, SLEEP_NEAR_KIND):
        raise ValueError("The nearby Sleep package conditions differ")
    if any(value != bytes(len(value)) for tag, value in values if tag in (b"INAM", b"PDTO")):
        raise ValueError("The nearby Sleep package runs an idle or a topic")
    if only(values, b"PKCU") != SLEEP_PKCU or only(values, b"PLDT") != struct.pack("<III", 8, 1, BGL_SLEEP_RADIUS):
        raise ValueError("The nearby Sleep template or location differs")


def verify_slot(found, ids):
    # One order slot: its global, its packages and its quest. Legacy slots have no Sleep packages.
    mode = found[ids.mode][1]
    if only(mode, b"FNAM") != b"f" or only(mode, b"FLTV") != bytes(4):
        raise ValueError("The mode global differs")
    verify_package(found[ids.follow][1], ids, FOLLOW_KIND)
    verify_package(found[ids.wait][1], ids, WAIT_KIND)
    verify_package(found[ids.sit][1], ids, SIT_KIND)
    verify_package(found[ids.follow_actor][1], ids, FOLLOW_ACTOR_KIND)
    if ids.sleep:
        verify_sleep_exact(found[ids.sleep][1], ids)
        verify_sleep_near(found[ids.sleep_near][1], ids)
    quest = found[ids.quest][1]
    if only(quest, b"DNAM")[2] != QUEST_PRIORITY:
        raise ValueError("The quest priority differs")
    if b"VMAD" in {tag for tag, _ in quest} or only(quest, b"ANAM") != struct.pack("<I", 2):
        raise ValueError("The quest has a script or other aliases")
    aliases = []
    for tag, value in quest:
        if tag == b"ALST":
            aliases.append({"id": value, "ALPC": []})
        elif aliases and tag == b"FNAM":
            aliases[-1]["flags"] = value
        elif aliases and tag == b"ALPC":
            aliases[-1]["ALPC"].append(value)
    expected = [
        {"id": struct.pack("<I", 0), "ALPC": [struct.pack("<I", form_id) for form_id in order_actor_packages(ids)],
         "flags": struct.pack("<I", ACTOR_ALIAS_FLAGS)},
        {"id": struct.pack("<I", 1), "ALPC": [], "flags": struct.pack("<I", MARKER_ALIAS_FLAGS)},
    ]
    if aliases != expected:
        raise ValueError("The quest aliases differ")


def verify_bgl_slot(found, ids):
    # The six records of one Background Life slot: its global, its four packages and its quest.
    mode = found[ids.mode][1]
    if only(mode, b"FNAM") != b"f" or only(mode, b"FLTV") != bytes(4):
        raise ValueError("A Background Life mode global differs")
    for package_id, mode_value, pkcu, radius, targets in (
            (ids.travel, BGL_TRAVEL_MODE, TRAVEL_PKCU, 0, []), (ids.stay, BGL_STAY_MODE, STAY_PKCU, BGL_STAY_RADIUS, []),
            (ids.sleep, BGL_SLEEP_MODE, SLEEP_PKCU, BGL_SLEEP_RADIUS, SLEEP_TARGETS), (ids.eat, BGL_EAT_MODE, EAT_PKCU, BGL_EAT_RADIUS, EAT_TARGETS)):
        values = found[package_id][1]
        if not {tag for tag, _ in values} <= PACKAGE_FIELDS:
            raise ValueError("A Background Life package holds an unexpected field")
        if [value for tag, value in values if tag == b"PTDA"] != targets:
            raise ValueError("A Background Life package has an unexpected target")
        pkdt = only(values, b"PKDT")
        if len(pkdt) != 12 or struct.unpack_from("<I", pkdt)[0] != 0 or pkdt[4] != 0x12 or struct.unpack_from("<H", pkdt, 8)[0] != 0:
            raise ValueError("Background Life package flags are not neutral")
        if only(values, b"PSDT") != ANY_TIME or only(values, b"QNAM") != struct.pack("<I", ids.quest):
            raise ValueError("Background Life package schedule or owner differs")
        if [value for tag, value in values if tag == b"CTDA"] != gates(ids, mode_value):
            raise ValueError("Background Life package conditions differ")
        if any(value != bytes(len(value)) for tag, value in values if tag in (b"INAM", b"PDTO")):
            raise ValueError("A Background Life package runs an idle or a topic")
        if only(values, b"PKCU") != pkcu or only(values, b"PLDT") != struct.pack("<III", 8, 1, radius):
            raise ValueError("A Background Life package template or location differs")
    quest = found[ids.quest][1]
    if only(quest, b"DNAM")[2] != BGL_QUEST_PRIORITY:
        raise ValueError("A Background Life quest priority differs")
    if b"VMAD" in {tag for tag, _ in quest} or only(quest, b"ANAM") != struct.pack("<I", 2):
        raise ValueError("A Background Life quest has a script or other aliases")
    aliases = []
    for tag, value in quest:
        if tag == b"ALST":
            aliases.append({"id": value, "ALPC": []})
        elif aliases and tag == b"FNAM":
            aliases[-1]["flags"] = value
        elif aliases and tag == b"ALPC":
            aliases[-1]["ALPC"].append(value)
    expected = [
        {"id": struct.pack("<I", 0), "ALPC": [struct.pack("<I", value) for value in (ids.travel, ids.stay, ids.sleep, ids.eat)],
         "flags": struct.pack("<I", ACTOR_ALIAS_FLAGS)},
        {"id": struct.pack("<I", 1), "ALPC": [], "flags": struct.pack("<I", MARKER_ALIAS_FLAGS)},
    ]
    if aliases != expected:
        raise ValueError("The Background Life quest aliases differ")


def verify_schedule_slot(found, ids=SCHEDULE):
    # The four schedule records: names, package inputs, owner quest and alias package list.
    mode = found[ids.mode][1]
    if only(mode, b"EDID") != f"CHIM_ScheduleMode{ids.suffix}\0".encode() or only(mode, b"FNAM") != b"f" or only(mode, b"FLTV") != bytes(4):
        raise ValueError("The schedule mode global differs")
    expected_packages = (
        (ids.travel, SCHEDULE_TRAVEL_MODE, TRAVEL_PKCU, 0, f"CHIM_ScheduleTravel{ids.suffix}\0".encode()),
        (ids.stay, SCHEDULE_STAY_MODE, STAY_PKCU, SCHEDULE_STAY_RADIUS, f"CHIM_ScheduleStay{ids.suffix}\0".encode()),
    )
    for package_id, mode_value, pkcu, radius, editor_id in expected_packages:
        values = found[package_id][1]
        if not {tag for tag, _ in values} <= PACKAGE_FIELDS:
            raise ValueError("A schedule package holds an unexpected field")
        if only(values, b"EDID") != editor_id:
            raise ValueError("A schedule package name differs")
        if [value for tag, value in values if tag == b"PTDA"]:
            raise ValueError("A schedule package has a target selector")
        pkdt = only(values, b"PKDT")
        if len(pkdt) != 12 or struct.unpack_from("<I", pkdt)[0] != 0 or pkdt[4] != 0x12 or struct.unpack_from("<H", pkdt, 8)[0] != 0:
            raise ValueError("Schedule package flags are not neutral")
        if only(values, b"PSDT") != ANY_TIME or only(values, b"QNAM") != struct.pack("<I", ids.quest):
            raise ValueError("A schedule package schedule or owner differs")
        if [value for tag, value in values if tag == b"CTDA"] != gates(ids, mode_value):
            raise ValueError("Schedule package conditions differ")
        if any(value != bytes(len(value)) for tag, value in values if tag in (b"INAM", b"PDTO")):
            raise ValueError("A schedule package runs an idle or a topic")
        if only(values, b"PKCU") != pkcu or only(values, b"PLDT") != struct.pack("<III", 8, 1, radius):
            raise ValueError("A schedule package template, input count or location differs")
    quest = found[ids.quest][1]
    if only(quest, b"EDID") != f"CHIM_ScheduleQuest{ids.suffix}\0".encode() or only(quest, b"DNAM")[2] != BGL_QUEST_PRIORITY:
        raise ValueError("The schedule quest name or priority differs")
    if b"VMAD" in {tag for tag, _ in quest} or only(quest, b"ANAM") != struct.pack("<I", 2):
        raise ValueError("The schedule quest has a script or other aliases")
    if [value for tag, value in quest if tag == b"ALID"] != [b"ScheduleActor\0", b"ScheduleTarget\0"]:
        raise ValueError("The schedule alias names differ")
    aliases = []
    for tag, value in quest:
        if tag == b"ALST":
            aliases.append({"id": value, "ALPC": []})
        elif aliases and tag == b"FNAM":
            aliases[-1]["flags"] = value
        elif aliases and tag == b"ALPC":
            aliases[-1]["ALPC"].append(value)
    expected = [
        {"id": struct.pack("<I", 0), "ALPC": [struct.pack("<I", ids.travel), struct.pack("<I", ids.stay)],
         "flags": struct.pack("<I", ACTOR_ALIAS_FLAGS)},
        {"id": struct.pack("<I", 1), "ALPC": [], "flags": struct.pack("<I", MARKER_ALIAS_FLAGS)},
    ]
    if aliases != expected:
        raise ValueError("The schedule quest aliases differ")


def verify_legacy(plugin):
    # CHIM_CompanionOrders.esp must hold the five order records and count them and its groups.
    verify(plugin, [LEGACY])
    header, groups = parse(plugin)
    (_, count, next_id), _ = header_counts(header)
    if count != len(groups) + sum(len(entries) for _, _, entries in groups) or next_id != LEGACY_NEXT_OBJECT_ID:
        raise ValueError("The CHIM_CompanionOrders.esp header counts are wrong")


def verify_consolidated(plugin, base, stock):
    # CHIM.esp must keep the base header and every base record byte for byte, hold the order
    # records nowhere but in their own groups, and count its records and groups correctly.
    base_header, base_groups = parse(base)
    header, groups = parse(plugin)
    base_records = {form_id: (tag, raw) for _, _, entries in base_groups for tag, form_id, raw, _ in entries}
    extra = {**{form_id: tag for form_id, (tag, _) in base_records.items()}, **bgl_ids(), **schedule_ids()}
    assert_schedule_follows_current_records()
    verify(plugin, CONSOLIDATED_SLOTS, extra)
    found = records(plugin, CONSOLIDATED_SLOTS, extra)
    for ids in BGL_SET:
        verify_bgl_slot(found, ids)
    verify_schedule_slot(found)
    (base_version, base_count, _), base_hedr = header_counts(base_header)
    (version, count, next_id), hedr = header_counts(header)
    changed = [index for index in range(len(header[2])) if index >= len(base_header[2]) or header[2][index] != base_header[2][index]]
    if len(header[2]) != len(base_header[2]) or hedr != base_hedr or version != base_version or any(index < hedr + 4 or index >= hedr + 12 for index in changed):
        raise ValueError("The CHIM.esp header differs from the base beyond its counts")
    # Eight order records per order slot, six per Background Life slot, four schedule records
    # and the two new groups (GLOB and PACK).
    if count != len(groups) + sum(len(entries) for _, _, entries in groups) or count != base_count + 8 * SLOTS + 6 * BGL_SLOTS + 4 + 2:
        raise ValueError("The CHIM.esp header count is wrong")
    if next_id != CONSOLIDATED_NEXT_OBJECT_ID:
        raise ValueError("The CHIM.esp next object ID is wrong")
    kept = {form_id: (tag, raw) for _, _, entries in groups for tag, form_id, raw, _ in entries if form_id in base_records}
    if kept != base_records:
        raise ValueError("A base CHIM.esp record changed")
    # The base groups keep their order and their records' order; the order records follow them.
    order = [label for label, _, _ in groups]
    if [label for label, _, _ in base_groups] != [label for label in order if label not in (b"GLOB", b"PACK")]:
        raise ValueError("The base CHIM.esp groups changed order")
    for (label, group_header, entries), (_, base_group_header, base_entries) in zip(
            [entry for entry in groups if entry[0] not in (b"GLOB", b"PACK")], base_groups):
        if group_header[8:] != base_group_header[8:] or [raw for _, _, raw, _ in entries[:len(base_entries)]] != [raw for _, _, raw, _ in base_entries]:
            raise ValueError("A base CHIM.esp group changed")
    # The order and Background Life records are exactly the bytes this script generates for the CHIM.esp FormIDs.
    added = consolidated_records(stock)
    for label, _, entries in groups:
        new = b"".join(raw for _, form_id, raw, _ in entries if form_id not in base_records)
        if new != added.get(label, b""):
            raise ValueError(f"The {label.decode()} order records differ")


def append_order_slots(stock, base):
    # Order slots 6 to 20, in the first free IDs after the character presets. Every record of the
    # input is kept byte for byte; only the header counts and next object ID change.
    header, groups = parse(base)
    (_, count, next_id), hedr = header_counts(header)
    original = {form_id: raw for _, _, entries in groups for _, form_id, raw, _ in entries}
    added_ids = owned_ids(EXTRA_ORDER_SLOTS)
    end = (EXTRA_SLOT_FIRST & 0xFFFFFF) + EXTRA_SLOT_BLOCK * EXTRA_SLOTS
    if next_id != EXTRA_SLOT_FIRST & 0xFFFFFF or end > LIGHT_ID_LIMIT or len(set(added_ids)) != EXTRA_SLOT_BLOCK * EXTRA_SLOTS or set(added_ids) & set(original):
        raise ValueError("The extra order slots need the free IDs right after the character presets")
    extra = slot_records(stock, EXTRA_ORDER_SLOTS)
    result = bytearray(header[2])
    struct.pack_into("<II", result, hedr + 4, count + len(added_ids), end)
    for label, group_header, entries in groups:
        data = b"".join(raw for _, _, raw, _ in entries) + extra.pop(label, b"")
        result += group_header[:4] + struct.pack("<I", len(group_header) + len(data)) + group_header[8:] + data
    plugin = bytes(result)
    _, generated = parse(plugin)
    found = {form_id: (tag, values) for _, _, entries in generated for tag, form_id, _, values in entries}
    preserved = {form_id: raw for _, _, entries in generated for _, form_id, raw, _ in entries if form_id in original}
    if extra or preserved != original or set(found) != set(original) | set(added_ids):
        raise ValueError("The extra order slots changed existing records or are incomplete")
    for ids in EXTRA_ORDER_SLOTS:
        verify_slot(found, ids)
    return plugin


def append_diaries(base):
    # Each issued book has its own form, even when two authors have the same name.
    # Only the journal model, bounds, keyword and reading art come from Skyrim.esm 0010B2CD.
    header, groups = parse(base)
    (_, count, next_id), offset = header_counts(header)
    first, end = 0xC00, 0xD00
    if next_id > first or any(label == b'BOOK' or any(fid >= schedule_form(first) for _, fid, _, _ in entries)
                              for label, _, entries in groups):
        raise ValueError("Diary book IDs already in use")
    body = (field(b'OBND', struct.pack('<6h', -6, -9, 0, 6, 8, 1)) + text(b'FULL', 'Diary')
            + text(b'MODL', r'Clutter\Books\JournalLowPoly01.nif') + text(b'DESC', 'These pages are blank.')
            + field(b'KSIZ', struct.pack('<I', 1)) + field(b'KWDA', struct.pack('<I', 0x937A2))
            + field(b'DATA', struct.pack('<IiIf', 0, -1, 1, 0.5)) + field(b'INAM', struct.pack('<I', 0xB7E3D))
            + text(b'CNAM', ''))
    books = b''.join(record(b'BOOK', schedule_form(local), text(b'EDID', f'CHIM_Diary{local:03X}') + body)
                     for local in range(first, end))
    result = bytearray(base)
    struct.pack_into('<II', result, offset + 4, count + end - first + 1, end)
    result += group(b'BOOK', books)
    _, generated = parse(bytes(result))
    if [fid for _, fid, _, _ in generated[-1][2]] != [schedule_form(local) for local in range(first, end)]:
        raise ValueError("Incomplete diary book group")
    return bytes(result)


def append_schedule_slots(stock, base):
    # Keep the original slot and every later Interact, object and speaker ID stable.
    header, groups = parse(base)
    (_, count, next_id), hedr = header_counts(header)
    original = {fid: raw for _, _, entries in groups for _, fid, raw, _ in entries}
    # Use the gap between the creator item list and presets without advancing the header.
    first = 0x8C0
    if next_id < 0x900 or any(first <= (fid & 0xFFFFFF) < first + 36 for fid in original):
        raise ValueError("Expected free schedule IDs in the creator build")
    extra = {b"GLOB": b"", b"QUST": b"", b"PACK": b""}
    slots = []
    for index in range(9):
        ids = ScheduleSet(*(schedule_form(first + 4 * index + offset) for offset in range(4)), str(index + 2))
        slots.append(ids)
        for label, raw in schedule_records(stock, ids).items():
            extra[label] += raw
    result = bytearray(header[2])
    struct.pack_into("<II", result, hedr + 4, count + 36, next_id)
    for label, group_header, entries in groups:
        addition = extra.pop(label, b"")
        data = b"".join(raw for _, _, raw, _ in entries) + addition
        result += group_header[:4] + struct.pack("<I", len(group_header) + len(data)) + group_header[8:] + data
    _, generated = parse(bytes(result))
    found = {fid: (tag, values) for _, _, entries in generated for tag, fid, _, values in entries}
    preserved = {fid: raw for _, _, entries in generated for _, fid, raw, _ in entries if fid in original}
    if extra or preserved != original or len(found) != len(original) + 36:
        raise ValueError("Schedule slots changed existing records or are incomplete")
    for ids in [SCHEDULE, *slots]:
        verify_schedule_slot(found, ids)
    return bytes(result)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description="Build the companion order records from the stock Skyrim.esm templates.")
    parser.add_argument("skyrim_esm", type=Path)
    parser.add_argument("output", type=Path)
    target = parser.add_mutually_exclusive_group(required=True)
    target.add_argument("--base", type=Path, help="the repository's CHIM.esp; writes CHIM.esp with the order records added")
    target.add_argument("--schedule-slots", type=Path, help="append schedule slots 2 to 10 and order slots 6 to 20 after character creation")
    target.add_argument("--legacy", action="store_true", help="writes CHIM_CompanionOrders.esp with the earlier IDs")
    args = parser.parse_args()
    stock = stock_packages(args.skyrim_esm)
    if args.schedule_slots:
        if args.output.resolve() == args.schedule_slots.resolve():
            parser.error("the output must not be the base CHIM.esp")
        plugin = append_diaries(append_order_slots(stock, append_schedule_slots(stock, args.schedule_slots.read_bytes())))
    elif args.legacy:
        plugin = build_legacy(stock)
        verify_legacy(plugin)
    else:
        # The base is only read; writing over it would lose the repository's CHIM.esp.
        if args.output.resolve() == args.base.resolve():
            parser.error("the output must not be the base CHIM.esp")
        base = args.base.read_bytes()
        plugin = build_consolidated(stock, base)
        verify_consolidated(plugin, base, stock)
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_bytes(plugin)
    print(f"{args.output.name}: {len(plugin)} bytes SHA256 {hashlib.sha256(plugin).hexdigest()} verified")
