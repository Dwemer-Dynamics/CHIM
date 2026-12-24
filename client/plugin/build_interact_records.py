"""Adds the Interact power and the Interact timed-effect spells to the CHIM.esp written by build_companion_orders.py.

The input is the consolidated CHIM.esp (--base): the repository's CHIM.esp with the order, Background
Life and schedule records, header next object ID 0x87E. Every one of its records is kept byte for
byte; the quest alias flags (0x00040002 on the actor aliases) are never touched. The Interact records
are appended at the next free light-plugin IDs, in a new MGEF group and a new SPEL group placed before
the QUST group, as the game's group order has them. They override no Skyrim.esm record and add no
script (VMAD), quest, global or package:

  Local  Type  EditorID                       Purpose
  0x87E  SPEL  CHIM_InteractPower             Lesser power "Interact" (type 3), cost 0, fire-and-forget,
                                              self. chim.dll grants it and opens the Interact view when
                                              the player casts it.
  0x87F  MGEF  CHIM_InteractPowerEffect       Its only effect: script archetype, no script, no art,
                                              shader, sound, projectile or light, hidden in the UI.
  0x880 + 2i  MGEF  CHIM_Interact<Family>Effect  The effect of family i (below), copied from a stock effect.
  0x881 + 2i  SPEL  CHIM_Interact<Family>        Spell (type 0), fire-and-forget, target actor delivery,
                                                 one effect: magnitude 1, duration 30. chim.dll sets the
                                                 magnitude when it casts and the duration on the active effect.
  0x8B0  MGEF  CHIM_InteractFrostSlowEffect   The second effect of CHIM_InteractFrost (the frost slow).

The families, i = 0 to 23, in this order:

  i  Family          Stock source MGEF                     Archetype  Changes
  0  Poison          AlchDamageHealthDuration  (0010AA4A)   0 value    status copy
  1  Burning         FireDamageFFAimed         (00012F03)   0 value    status copy
  2  Paralysis       ParalysisFFAimed          (0001EA6E)  21          status copy
  3  Calm            InfluenceAggDownFFAimed   (0004DEE7)   6          status copy
  4  Fear            InfluenceConfDownFFAimed  (0001EA77)   7          status copy
  5  Frenzy          InfluenceAggUpFFAimed     (0004DEE6)   8          status copy
  6  Frost           FrostDamageFFAimed        (0001CEA2)   5 dual     detrimental; second effect FrostSlow
  7  Shock           ShockDamageFFAimed        (0001CEA8)   5 dual     detrimental
  8  DrainStamina    FireDamageFFAimed         (00012F03)   0 value    actor value 26 (Stamina), detrimental
  9  DrainMagicka    FireDamageFFAimed         (00012F03)   0 value    actor value 25 (Magicka), detrimental
  10 Slow            WispSpeedBuff             (000EFC62)   0 value    actor value 30 (SpeedMult), recover, detrimental
  11 Haste           WispSpeedBuff             (000EFC62)   0 value    actor value 30, recover
  12 WeakenArmor     WispSpeedBuff             (000EFC62)   0 value    actor value 39 (DamageResist), recover, detrimental
  13 FortifyArmor    WispSpeedBuff             (000EFC62)   0 value    actor value 39, recover
  14 WeakenWeapon    WispSpeedBuff             (000EFC62)   0 value    actor value 154 (AttackDamageMult), recover, detrimental
  15 FortifyWeapon   WispSpeedBuff             (000EFC62)   0 value    actor value 154, recover
  16 AbsorbHealth    EnchAbsorbHealthFFContact (000AA155)   4 absorb   actor value 24, detrimental
  17 AbsorbStamina   EnchAbsorbStaminaFFContact(000AA157)   4 absorb   actor value 26, detrimental
  18 AbsorbMagicka   EnchAbsorbMagickaFFContact(000AA156)   4 absorb   actor value 25, detrimental
  19 Ethereal        VoiceMakeEthereal         (00064D68)  41          no magnitude
  20 SoulTrap        EnchSoulTrapFFAimedArea   (000F5D24)  23          no magnitude, detrimental
  21 Reanimate       ReanimateFFTargetActor75  (00016C3D)  22
  22 TurnUndead      TurnUndeadFFAimed75       (0005DD5C)  24          detrimental
  23 Banish          BanishFFActor75           (0006F951)  42          detrimental; its spell effect has duration 0
  -  FrostSlow       WispSpeedBuff             (000EFC62)   0 value    actor value 30, recover, detrimental, resist 43 (frost)

So banish takes 0x8AE (MGEF) and 0x8AF (SPEL), FrostSlow 0x8B0, and the header's next object ID becomes
0x8B1. These are the sources, archetypes, actor values and flags of the earlier CHIM Interact effect
builders, with one spell per family in place of four fixed-duration variants.

A "status copy" (families 0 to 5) keeps the stock flags apart from No Duration, No Recast and the two
Power Affects flags, which are cleared, and No Area, which is set. It zeroes the casting light, taper,
skill level, spellmaking values, second actor value weight, projectile, explosion, casting art,
skill usage, dual casting, hit and enchant visuals, equip ability, image space and perk, and keeps the
hit and enchant shaders, hit art, impact data and enchant art. Families 6 to 23 and FrostSlow zero the
same fields except the taper weight and second actor value weight, also clear No Magnitude (set again
for Ethereal and SoulTrap) and No Death Dispel, set or clear Recover and Hostile + Detrimental as
listed, and have no magic skill. The dual value modifiers (Frost, Shock) weigh both actor values equally.
The value-modifier families with their own actor value lose every borrowed art, shader, keyword and
condition, resist with magic resistance (44) when detrimental and frost resistance (43) for FrostSlow,
and have no second actor value. Every copied effect is fire-and-forget with target actor
delivery, has no counter effects, and keeps only the stock keywords (KSIZ, KWDA) and target conditions
(CTDA, CIS1, CIS2), never the stock script, sounds, menu display object or description.

Each stock effect must have exactly the known payload apart from its script (SHA-256 below, without VMAD,
whose property order differs between releases and is never copied), so any other Skyrim.esm stops the
build, as it does for the order packages. Before the plugin is written it is parsed again and checked:
every input record and group is present byte for byte, the header differs only in its record count
(+53: 51 records and two groups) and next object ID, the new records are exactly the bytes this script
generates, the power and its effect have the layout chim.dll expects, every family spell names its own
effect (and frost also FrostSlow), no new effect has a script or a projectile, and every quest alias
keeps its flags. The same inputs always give the same bytes.

Run on a CHIM.esp that already holds every Interact record exactly as generated, the script changes
nothing: it writes the same bytes (or leaves the file alone when the output is the input). A base that
holds only some of these IDs, other records at them, or a next object ID other than 0x87E or 0x8B1 stops
the build.

Usage: python build_interact_records.py <Skyrim.esm> <output .esp> --base <CHIM.esp from build_companion_orders.py>
"""
import argparse
import hashlib
import mmap
from pathlib import Path
import struct
import sys
from typing import NamedTuple
import zlib

sys.dont_write_bytecode = True
# The orders builder sits next to this script; its record and group helpers are reused as they are.
sys.path.insert(0, str(Path(__file__).resolve().parent))
from build_companion_orders import (  # noqa: E402
    ACTOR_ALIAS_FLAGS, COMPRESSED, LIGHT_ID_LIMIT, LIGHT_PLUGIN, field, fields, group, header_counts, only, parse,
    record, text)


def form(local):
    # A CHIM.esp FormID: Skyrim.esm is master 00, so index 01 is CHIM.esp itself.
    return 0x01000000 | local


# The base must end where build_companion_orders.py ends: its next object ID.
BASE_NEXT_OBJECT_ID = 0x87E
POWER_SPELL = form(0x87E)
POWER_EFFECT = form(0x87F)
FAMILY_FIRST = 0x880
FROST_SLOW_EFFECT = form(0x8B0)
NEXT_OBJECT_ID = 0x8B1


class Family(NamedTuple):
    # One timed Interact effect family: its editor name, stock source, the source's archetype, the
    # actor value it changes (None keeps the stock one), Recover, Hostile + Detrimental, and whether it
    # is one of the six status copies.
    name: str
    title: str
    source: int
    archetype: int
    actor_value: int = None
    recover: bool = False
    detrimental: bool = False
    status: bool = False


POISON_SOURCE = 0x0010AA4A
FIRE_SOURCE = 0x00012F03
PARALYSIS_SOURCE = 0x0001EA6E
CALM_SOURCE = 0x0004DEE7
FEAR_SOURCE = 0x0001EA77
FRENZY_SOURCE = 0x0004DEE6
FROST_SOURCE = 0x0001CEA2
SHOCK_SOURCE = 0x0001CEA8
SPEED_SOURCE = 0x000EFC62
ABSORB_HEALTH_SOURCE = 0x000AA155
ABSORB_STAMINA_SOURCE = 0x000AA157
ABSORB_MAGICKA_SOURCE = 0x000AA156
ETHEREAL_SOURCE = 0x00064D68
SOUL_TRAP_SOURCE = 0x000F5D24
REANIMATE_SOURCE = 0x00016C3D
TURN_UNDEAD_SOURCE = 0x0005DD5C
BANISH_SOURCE = 0x0006F951
# Actor values: Health 24, Magicka 25, Stamina 26, SpeedMult 30, DamageResist 39, AttackDamageMult 154.
HEALTH, MAGICKA, STAMINA, SPEED_MULT, DAMAGE_RESIST, ATTACK_DAMAGE_MULT = 24, 25, 26, 30, 39, 154
# Resistances: frost 43, magic 44.
RESIST_FROST, RESIST_MAGIC = 43, 44

# The family order is the contract with chim.dll and the server: family i owns 0x880 + 2i and 0x881 + 2i.
FAMILIES = [
    Family("Poison", "Poison", POISON_SOURCE, 0, status=True),
    Family("Burning", "Burning", FIRE_SOURCE, 0, status=True),
    Family("Paralysis", "Paralysis", PARALYSIS_SOURCE, 21, status=True),
    Family("Calm", "Calm", CALM_SOURCE, 6, status=True),
    Family("Fear", "Fear", FEAR_SOURCE, 7, status=True),
    Family("Frenzy", "Frenzy", FRENZY_SOURCE, 8, status=True),
    Family("Frost", "Frost", FROST_SOURCE, 5, detrimental=True),
    Family("Shock", "Shock", SHOCK_SOURCE, 5, detrimental=True),
    Family("DrainStamina", "Drain Stamina", FIRE_SOURCE, 0, STAMINA, detrimental=True),
    Family("DrainMagicka", "Drain Magicka", FIRE_SOURCE, 0, MAGICKA, detrimental=True),
    Family("Slow", "Slow", SPEED_SOURCE, 0, SPEED_MULT, recover=True, detrimental=True),
    Family("Haste", "Haste", SPEED_SOURCE, 0, SPEED_MULT, recover=True),
    Family("WeakenArmor", "Weaken Armor", SPEED_SOURCE, 0, DAMAGE_RESIST, recover=True, detrimental=True),
    Family("FortifyArmor", "Fortify Armor", SPEED_SOURCE, 0, DAMAGE_RESIST, recover=True),
    Family("WeakenWeapon", "Weaken Weapon", SPEED_SOURCE, 0, ATTACK_DAMAGE_MULT, recover=True, detrimental=True),
    Family("FortifyWeapon", "Fortify Weapon", SPEED_SOURCE, 0, ATTACK_DAMAGE_MULT, recover=True),
    Family("AbsorbHealth", "Absorb Health", ABSORB_HEALTH_SOURCE, 4, HEALTH, detrimental=True),
    Family("AbsorbStamina", "Absorb Stamina", ABSORB_STAMINA_SOURCE, 4, STAMINA, detrimental=True),
    Family("AbsorbMagicka", "Absorb Magicka", ABSORB_MAGICKA_SOURCE, 4, MAGICKA, detrimental=True),
    Family("Ethereal", "Ethereal", ETHEREAL_SOURCE, 41),
    Family("SoulTrap", "Soul Trap", SOUL_TRAP_SOURCE, 23, detrimental=True),
    Family("Reanimate", "Reanimate", REANIMATE_SOURCE, 22),
    Family("TurnUndead", "Turn Undead", TURN_UNDEAD_SOURCE, 24, detrimental=True),
    Family("Banish", "Banish", BANISH_SOURCE, 42, detrimental=True),
]
FROST_SLOW = Family("FrostSlow", "Frost Slow", SPEED_SOURCE, 0, SPEED_MULT, recover=True, detrimental=True)


def family_effect(index):
    return form(FAMILY_FIRST + 2 * index)


def family_spell(index):
    return form(FAMILY_FIRST + 2 * index + 1)


# SHA-256 of each stock effect's uncompressed record data without its VMAD field, the same in the
# Skyrim.esm of Skyrim SE 1.6.1170 and Skyrim VR 1.4.15.
SOURCE_SHA256 = {
    POISON_SOURCE: "dd4e51166d3712e5d1b22194b9ec3da72feefcb3c3e11df36af4400481271fa4",
    FIRE_SOURCE: "0301e73b6e115fb4d448653f644560119441f82f746db116b9203875f998ba97",
    PARALYSIS_SOURCE: "c69e7f06b90c11cad49b78608af91bb271d4a23d17d677242f3a3b947fd9d02b",
    CALM_SOURCE: "524c5e0726f888e23b96f937f8a3c1bad1fba12c4e6358272581ce94fa248e59",
    FEAR_SOURCE: "ad03ce96f49e969541e8ffebeea686a3724ce3fe3300799575a638816570f3dc",
    FRENZY_SOURCE: "3bb571aee97e3c00ed04c36a394e0de60e3928604dcb892ac6efdf1cf94d16e4",
    FROST_SOURCE: "1acd1f989d49d73327b450564796e9df2f72a0c97493c2030d3b25cb9326efe2",
    SHOCK_SOURCE: "db16d79dce3f8d77ef659134c86321572706b05a6cd8afac9ca473a6e825d782",
    SPEED_SOURCE: "13e8b6a89648daf91730114e24e86283f4c56650f1d7c4d1777ac49f2a228354",
    ABSORB_HEALTH_SOURCE: "017e3456a91ab610f3da7cd6075e2cc47139543b79f7fc7baeacf101943b6c3f",
    ABSORB_STAMINA_SOURCE: "d15daeb7c2b3478e273567c30435941848fad9b091ad9344925b2c3269594133",
    ABSORB_MAGICKA_SOURCE: "0a05a1473f1ff82d596782aae87f7a47fc1cefdb5394408e4eb01ab194594d86",
    ETHEREAL_SOURCE: "7dce2fa1732d93ad15f7040ba5ada3f7bc395d69e1caebf1b693cdf0561b6554",
    SOUL_TRAP_SOURCE: "d5c905864553af86e4801faeae2c94a425c0dbd52b9cfd2adbef5b3c674fcb33",
    REANIMATE_SOURCE: "2843b9ebee3eb9bd54a46be19a1c7a881ab5e557ef62c669cba79c8bb666a435",
    TURN_UNDEAD_SOURCE: "2942168e7b6602a9073ff467777621a86a072cdd4e72d812eeb9bea034293820",
    BANISH_SOURCE: "798101ff9eef2f26a1ac28d669fca917c0b474a8c0e3d53a5c209dc348ef1389",
}
# Equip slots (EQUP) the spells name: the voice slot for the power, either hand for the family spells.
VOICE_SLOT = 0x00025BEE
EITHER_HAND_SLOT = 0x00013F44
EQUIP_SLOTS = {VOICE_SLOT: b"Voice\0", EITHER_HAND_SLOT: b"EitherHand\0"}

# MGEF DATA (152 bytes) offsets, as serialized: flags, magic skill, resist value, counter effect count,
# taper weight, archetype, actor value, projectile, explosion, casting type, delivery, second actor
# value, second actor value weight.
DATA_SIZE = 152
FLAGS, SKILL, RESIST, COUNTERS, TAPER_WEIGHT = 0, 12, 16, 20, 28
SECOND_WEIGHT, ARCHETYPE, ACTOR_VALUE, PROJECTILE, EXPLOSION = 60, 64, 68, 72, 76
CASTING_TYPE, DELIVERY, SECOND_ACTOR_VALUE = 80, 84, 88
# Form references and values a status copy zeroes, and those a family 6 to 23 copy zeroes.
STATUS_CLEARED = (24, 28, 40, 44, 48, 52, 56, 60, 72, 76, 92, 104, 108, 112, 120, 124, 128, 132, 136)
EXPANDED_CLEARED = (24, 40, 44, 48, 52, 56, 72, 76, 92, 104, 108, 112, 120, 124, 128, 132, 136)
# Borrowed elemental art a value-modifier copy with its own actor value also loses: taper weight, hit
# and enchant shaders, hit art and impact data.
VALUE_ART = (28, 32, 36, 96, 100)
# Form references the power effect must leave empty: associated item, light, shaders, projectile,
# explosion, casting, hit, dual-casting and enchant art, impact data, visuals, equip ability, image
# space and perk.
POWER_EMPTY = (8, 24, 32, 36, 72, 76, 92, 96, 100, 108, 116, 120, 124, 128, 132, 136)
# MGEF flags.
HOSTILE, RECOVER, DETRIMENTAL = 1 << 0, 1 << 1, 1 << 2
NO_DURATION, NO_MAGNITUDE, NO_AREA, HIDE_IN_UI = 1 << 9, 1 << 10, 1 << 11, 1 << 15
NO_RECAST, POWER_MAGNITUDE, POWER_DURATION = 1 << 17, 1 << 21, 1 << 22
NO_HIT_EFFECT, NO_DEATH_DISPEL = 1 << 27, 1 << 28
# Archetypes.
VALUE_MODIFIER, SCRIPT, ABSORB, DUAL_VALUE_MODIFIER, SOUL_TRAP, ETHEREALIZE, BANISH = 0, 1, 4, 5, 23, 41, 42
# Casting type and delivery.
FIRE_AND_FORGET, SELF, TARGET_ACTOR = 1, 0, 3
# Spell types: spell and lesser power. SPIT flag 1 is manual cost, so the cost stays 0.
SPELL_TYPE, LESSER_POWER = 0, 3
MANUAL_COST = 1
# The effect values each family spell carries; chim.dll sets the real ones when it casts.
FAMILY_MAGNITUDE, FAMILY_DURATION = 1.0, 30
POWER_DURATION_SECONDS = 1
NONE = 0xFFFFFFFF
# The fields a new effect may hold, and those a new spell may hold. Nothing else is written.
EFFECT_FIELDS = {b"EDID", b"FULL", b"DATA", b"DNAM", b"KSIZ", b"KWDA", b"CTDA", b"CIS1", b"CIS2"}
SPELL_FIELDS = {b"EDID", b"OBND", b"FULL", b"ETYP", b"DESC", b"SPIT", b"EFID", b"EFIT"}
KEPT_SOURCE_FIELDS = (b"KSIZ", b"KWDA", b"CTDA", b"CIS1", b"CIS2")
POWER_DESCRIPTION = "Act on what is in your crosshair, or on yourself: describe it, or pick an offer."


def stock_records(master):
    # Reads the stock effects (SOURCE_SHA256) from the MGEF group and the two equip slots from the EQUP
    # group of Skyrim.esm.
    effects, slots = {}, {}
    with master.open("rb") as file, mmap.mmap(file.fileno(), 0, access=mmap.ACCESS_READ) as data:
        offset = 0
        while offset < len(data):
            tag, size, label = struct.unpack_from("<4sI4s", data, offset)
            if tag != b"GRUP":
                offset += size + 24
                continue
            if label not in (b"MGEF", b"EQUP"):
                offset += size
                continue
            end = offset + size
            offset += 24
            while offset < end:
                tag, size, flags, form_id = struct.unpack_from("<4sIII", data, offset)
                if tag != label:
                    raise ValueError(f"Unexpected stock {label.decode()} group layout")
                wanted = SOURCE_SHA256 if label == b"MGEF" else EQUIP_SLOTS
                if form_id in wanted:
                    payload = data[offset + 24:offset + 24 + size]
                    if flags & COMPRESSED:
                        payload = zlib.decompress(payload[4:])
                    if label == b"MGEF":
                        if form_id in effects:
                            raise ValueError(f"Stock effect {form_id:08X} appears twice")
                        effect = list(fields(payload))
                        # The script (VMAD) is never copied and its property order differs between releases.
                        kept = b"".join(field(name, value) for name, value in effect if name != b"VMAD")
                        if hashlib.sha256(kept).hexdigest() != SOURCE_SHA256[form_id]:
                            raise ValueError(f"Stock effect {form_id:08X} differs from the known source")
                        effects[form_id] = effect
                    else:
                        slots[form_id] = only(list(fields(payload)), b"EDID")
                offset += 24 + size
    if set(effects) != set(SOURCE_SHA256):
        raise ValueError("A stock Interact source effect is missing from Skyrim.esm")
    if slots != EQUIP_SLOTS:
        raise ValueError("The stock Voice or EitherHand equip slot is missing from Skyrim.esm")
    return effects


def power_effect(edid="CHIM_InteractPowerEffect", name="Interact"):
    # The power's effect: a script-archetype effect with no script, built from zero. It has no art,
    # shader, light, sound, projectile or explosion, no magnitude or area, and is hidden in the UI.
    # build_object_npc_records.py builds the Make this an NPC power's effect the same way, with its own names.
    data = bytearray(DATA_SIZE)
    struct.pack_into("<I", data, FLAGS, NO_MAGNITUDE | NO_AREA | HIDE_IN_UI | NO_HIT_EFFECT)
    for offset in (SKILL, RESIST, ACTOR_VALUE, SECOND_ACTOR_VALUE):
        struct.pack_into("<I", data, offset, NONE)
    struct.pack_into("<I", data, ARCHETYPE, SCRIPT)
    struct.pack_into("<II", data, CASTING_TYPE, FIRE_AND_FORGET, SELF)
    return (text(b"EDID", edid) + text(b"FULL", name) + field(b"DATA", bytes(data))
            + text(b"DNAM", ""))


def copied_effect(stock, family):
    # A family effect copied from its stock source, following the old CHIM Interact effect rules.
    source = stock[family.source]
    data = bytearray(only(source, b"DATA"))
    if len(data) != DATA_SIZE or struct.unpack_from("<I", data, ARCHETYPE)[0] != family.archetype:
        raise ValueError(f"The stock source of {family.name} has an unexpected layout or archetype")
    flags = struct.unpack_from("<I", data, FLAGS)[0]
    value_copy = family.actor_value is not None and family.archetype == VALUE_MODIFIER
    if family.status:
        flags = (flags & ~(NO_DURATION | NO_RECAST | POWER_MAGNITUDE | POWER_DURATION)) | NO_AREA
        cleared = STATUS_CLEARED
    else:
        flags &= ~(NO_DURATION | NO_MAGNITUDE | NO_RECAST | POWER_MAGNITUDE | POWER_DURATION | NO_DEATH_DISPEL)
        flags |= NO_AREA
        if family.recover:
            flags |= RECOVER
        elif family.archetype in (VALUE_MODIFIER, ABSORB, DUAL_VALUE_MODIFIER):
            flags &= ~RECOVER
        if family.detrimental:
            flags |= HOSTILE | DETRIMENTAL
        else:
            flags &= ~(HOSTILE | DETRIMENTAL)
        if family.archetype in (ETHEREALIZE, SOUL_TRAP):
            flags |= NO_MAGNITUDE
        cleared = EXPANDED_CLEARED
    struct.pack_into("<I", data, FLAGS, flags)
    for offset in cleared:
        struct.pack_into("<I", data, offset, 0)
    # The stock counter effects (ESCE) are not copied, so none is counted.
    struct.pack_into("<H", data, COUNTERS, 0)
    if not family.status:
        struct.pack_into("<I", data, SKILL, NONE)
        if family.actor_value is not None:
            struct.pack_into("<I", data, ACTOR_VALUE, family.actor_value)
        if value_copy:
            struct.pack_into("<I", data, RESIST, RESIST_MAGIC if family.detrimental else NONE)
            for offset in VALUE_ART:
                struct.pack_into("<I", data, offset, 0)
        if family.archetype == DUAL_VALUE_MODIFIER:
            struct.pack_into("<f", data, SECOND_WEIGHT, 1.0)
        if family is FROST_SLOW:
            struct.pack_into("<I", data, RESIST, RESIST_FROST)
        if value_copy:
            struct.pack_into("<I", data, SECOND_ACTOR_VALUE, NONE)
            struct.pack_into("<f", data, SECOND_WEIGHT, 0.0)
    struct.pack_into("<II", data, CASTING_TYPE, FIRE_AND_FORGET, TARGET_ACTOR)
    # Skyrim's MGEF order: EDID, FULL, KSIZ, KWDA, DATA, DNAM, then the conditions (CTDA, CIS1, CIS2).
    kept = [] if value_copy else [(tag, value) for tag, value in source if tag in KEPT_SOURCE_FIELDS]
    keywords = b"".join(field(tag, value) for tag, value in kept if tag in (b"KSIZ", b"KWDA"))
    conditions = b"".join(field(tag, value) for tag, value in kept if tag not in (b"KSIZ", b"KWDA"))
    return (text(b"EDID", f"CHIM_Interact{family.name}Effect") + text(b"FULL", family.title) + keywords
            + field(b"DATA", bytes(data)) + text(b"DNAM", "") + conditions)


def spit(spell_type, delivery):
    # Cost 0 (manual), the spell type, no charge time, fire-and-forget, the delivery, no range or perk.
    return field(b"SPIT", struct.pack("<IIIfIIffI", 0, MANUAL_COST, spell_type, 0.0, FIRE_AND_FORGET, delivery, 0.0, 0.0, 0))


def effect_item(effect, magnitude, duration):
    # One spell effect: EFID, then EFIT magnitude, area 0, duration.
    return field(b"EFID", struct.pack("<I", effect)) + field(b"EFIT", struct.pack("<fII", magnitude, 0, duration))


def power_spell(edid="CHIM_InteractPower", name="Interact", description=POWER_DESCRIPTION, effect=POWER_EFFECT):
    # The Interact lesser power: cost 0, fire-and-forget, self, its one hidden script effect. The Make this an NPC
    # power is the same with its own names and effect (build_object_npc_records.py).
    return (text(b"EDID", edid) + field(b"OBND", bytes(12)) + text(b"FULL", name)
            + field(b"ETYP", struct.pack("<I", VOICE_SLOT)) + text(b"DESC", description)
            + spit(LESSER_POWER, SELF) + effect_item(effect, 0.0, POWER_DURATION_SECONDS))


def family_duration(family):
    # Banish has no lasting effect; every other family lasts as long as chim.dll sets.
    return 0 if family.archetype == BANISH else FAMILY_DURATION


def family_spell_body(index):
    # Family i's spell: fire-and-forget at the target actor, its effect (frost adds FrostSlow).
    family = FAMILIES[index]
    output = (text(b"EDID", f"CHIM_Interact{family.name}") + field(b"OBND", bytes(12)) + text(b"FULL", family.title)
              + field(b"ETYP", struct.pack("<I", EITHER_HAND_SLOT)) + text(b"DESC", "")
              + spit(SPELL_TYPE, TARGET_ACTOR)
              + effect_item(family_effect(index), FAMILY_MAGNITUDE, family_duration(family)))
    if family.name == "Frost":
        output += effect_item(FROST_SLOW_EFFECT, FAMILY_MAGNITUDE, family_duration(family))
    return output


def interact_records(stock):
    # Every Interact record as {FormID: (type, record bytes)}, and the two groups' contents in FormID order.
    found = {POWER_SPELL: (b"SPEL", record(b"SPEL", POWER_SPELL, power_spell())),
             POWER_EFFECT: (b"MGEF", record(b"MGEF", POWER_EFFECT, power_effect()))}
    for index, family in enumerate(FAMILIES):
        found[family_effect(index)] = (b"MGEF", record(b"MGEF", family_effect(index), copied_effect(stock, family)))
        found[family_spell(index)] = (b"SPEL", record(b"SPEL", family_spell(index), family_spell_body(index)))
    found[FROST_SLOW_EFFECT] = (b"MGEF", record(b"MGEF", FROST_SLOW_EFFECT, copied_effect(stock, FROST_SLOW)))
    locals_now = sorted(form_id & 0xFFFFFF for form_id in found)
    if locals_now != list(range(BASE_NEXT_OBJECT_ID, NEXT_OBJECT_ID)) or NEXT_OBJECT_ID > LIGHT_ID_LIMIT:
        raise ValueError("The Interact records must fill 0x87E to 0x8B0 exactly")
    groups = {label: b"".join(raw for form_id, (tag, raw) in sorted(found.items()) if tag == label)
              for label in (b"MGEF", b"SPEL")}
    return found, groups


def alias_flags(groups):
    # Every quest alias's FNAM, in record order, keyed by quest FormID.
    flags = {}
    for label, _, entries in groups:
        if label != b"QUST":
            continue
        for _, form_id, _, values in entries:
            in_alias = False
            for tag, value in values:
                if tag == b"ALST":
                    in_alias = True
                elif in_alias and tag == b"FNAM":
                    flags.setdefault(form_id, []).append(value)
                    in_alias = False
    return flags


def build(stock, base):
    # The output plugin: the base with the MGEF and SPEL groups inserted before QUST, or the base itself
    # when it already holds every Interact record exactly as generated.
    header, groups = parse(base)
    (_, count, next_id), hedr = header_counts(header)
    base_ids = {form_id for _, _, entries in groups for _, form_id, _, _ in entries}
    labels = [label for label, _, _ in groups]
    if not struct.unpack_from("<I", header[2], 8)[0] & LIGHT_PLUGIN:
        raise ValueError("The base CHIM.esp is no longer a light plugin")
    if count != len(groups) + len(base_ids):
        raise ValueError("The base CHIM.esp header count does not match its records")
    if not any(ACTOR_ALIAS_FLAGS.to_bytes(4, "little") in values for values in alias_flags(groups).values()):
        raise ValueError("The base CHIM.esp has no order quest alias: run build_companion_orders.py first")
    expected, added = interact_records(stock)
    present = base_ids & set(expected)
    if present:
        # Already built: every record must be there and identical, or the base is a partial or other install.
        records_now = {form_id: (tag, raw) for _, _, entries in groups for tag, form_id, raw, _ in entries}
        if present != set(expected) or any(records_now[form_id] != value for form_id, value in expected.items()):
            raise ValueError("The base CHIM.esp holds a partial or different set of Interact records")
        if next_id != NEXT_OBJECT_ID:
            raise ValueError("The base CHIM.esp holds the Interact records but its next object ID is not 0x8B1")
        return base, True
    if next_id != BASE_NEXT_OBJECT_ID:
        raise ValueError("The base CHIM.esp next object ID is not 0x87E, the end of build_companion_orders.py")
    if any((form_id & 0xFFFFFF) >= BASE_NEXT_OBJECT_ID for form_id in base_ids):
        raise ValueError("The base CHIM.esp already uses an ID from 0x87E on")
    if b"QUST" not in labels or b"MGEF" in labels or b"SPEL" in labels:
        raise ValueError("The base CHIM.esp groups differ from the ones this script can extend")
    body = b""
    for label, group_header, entries in groups:
        if label == b"QUST":
            body += group(b"MGEF", added[b"MGEF"]) + group(b"SPEL", added[b"SPEL"])
        body += group_header + b"".join(raw for _, _, raw, _ in entries)
    new_header = bytearray(header[2])
    struct.pack_into("<II", new_header, hedr + 4, count + len(expected) + 2, NEXT_OBJECT_ID)
    return bytes(new_header) + body, False


def verify_effect(values, edid, archetype, delivery):
    # The safety-bearing fields of one new effect.
    if not {tag for tag, _ in values} <= EFFECT_FIELDS or only(values, b"EDID") != edid.encode() + b"\0":
        raise ValueError(f"The {edid} effect holds an unexpected field or name")
    data = only(values, b"DATA")
    if len(data) != DATA_SIZE or struct.unpack_from("<I", data, ARCHETYPE)[0] != archetype:
        raise ValueError(f"The {edid} effect archetype differs")
    if struct.unpack_from("<II", data, CASTING_TYPE) != (FIRE_AND_FORGET, delivery):
        raise ValueError(f"The {edid} effect casting type or delivery differs")
    if struct.unpack_from("<II", data, PROJECTILE) != (0, 0) or struct.unpack_from("<H", data, COUNTERS)[0]:
        raise ValueError(f"The {edid} effect has a projectile, an explosion or counter effects")


def verify_spell(values, edid, spell_type, delivery, effects):
    # The safety-bearing fields of one new spell: its type, cost, delivery and exactly its effects.
    if not {tag for tag, _ in values} <= SPELL_FIELDS or only(values, b"EDID") != edid.encode() + b"\0":
        raise ValueError(f"The {edid} spell holds an unexpected field or name")
    cost, flags, kind, _, casting, target = struct.unpack_from("<IIIfII", only(values, b"SPIT"))
    if (cost, flags, kind, casting, target) != (0, MANUAL_COST, spell_type, FIRE_AND_FORGET, delivery):
        raise ValueError(f"The {edid} spell type, cost or delivery differs")
    items = [(tag, value) for tag, value in values if tag in (b"EFID", b"EFIT")]
    if items != [pair for effect, magnitude, duration in effects for pair in (
            (b"EFID", struct.pack("<I", effect)), (b"EFIT", struct.pack("<fII", magnitude, 0, duration)))]:
        raise ValueError(f"The {edid} spell effects differ")


def verify(plugin, base, stock):
    # Parses the finished plugin: the base kept byte for byte, only the header counts changed, and the
    # Interact records exactly as generated and laid out as chim.dll expects.
    base_header, base_groups = parse(base)
    header, groups = parse(plugin)
    base_records = {form_id: (tag, raw) for _, _, entries in base_groups for tag, form_id, raw, _ in entries}
    found = {}
    for _, _, entries in groups:
        for tag, form_id, raw, values in entries:
            if form_id in found:
                raise ValueError(f"FormID {form_id:08X} appears twice")
            found[form_id] = (tag, raw, values)
    expected, _ = interact_records(stock)
    interact_in_base = set(expected) <= set(base_records)
    new_ids = set(found) - set(base_records)
    if set(base_records) - set(found) or new_ids != (set() if interact_in_base else set(expected)):
        raise ValueError("CHIM.esp must hold the base records and exactly the Interact records")
    if any(found[form_id][:2] != value for form_id, value in base_records.items()):
        raise ValueError("A base CHIM.esp record changed")
    if any(found[form_id][:2] != value for form_id, value in expected.items()):
        raise ValueError("The Interact records differ from the generated bytes")
    if alias_flags(groups) != alias_flags(base_groups):
        raise ValueError("A quest alias's flags changed")
    # Groups: the base groups in their order with their headers and records, MGEF and SPEL before QUST.
    base_labels = [label for label, _, _ in base_groups]
    labels = [label for label, _, _ in groups]
    if interact_in_base:
        expected_labels = base_labels
    else:
        quest = base_labels.index(b"QUST")
        expected_labels = base_labels[:quest] + [b"MGEF", b"SPEL"] + base_labels[quest:]
    if labels != expected_labels:
        raise ValueError("The CHIM.esp groups differ from the expected order")
    kept = {label: (group_header, entries) for label, group_header, entries in groups}
    for label, base_group_header, base_entries in base_groups:
        group_header, entries = kept[label]
        if group_header != base_group_header or [raw for _, _, raw, _ in entries] != [raw for _, _, raw, _ in base_entries]:
            raise ValueError("A base CHIM.esp group changed")
    for label in (b"MGEF", b"SPEL"):
        ids = [form_id for _, form_id, _, _ in kept[label][1]]
        if ids != sorted(form_id for form_id, (tag, _) in expected.items() if tag == label):
            raise ValueError(f"The {label.decode()} group does not hold the Interact records in FormID order")
    (base_version, base_count, _), base_hedr = header_counts(base_header)
    (version, count, next_id), hedr = header_counts(header)
    changed = [index for index in range(len(header[2])) if header[2][index] != base_header[2][index]] \
        if len(header[2]) == len(base_header[2]) else [0]
    if hedr != base_hedr or version != base_version or any(index < hedr + 4 or index >= hedr + 12 for index in changed):
        raise ValueError("The CHIM.esp header differs from the base beyond its counts")
    added_count = 0 if interact_in_base else len(expected) + 2
    if count != len(groups) + len(found) or count != base_count + added_count or next_id != NEXT_OBJECT_ID:
        raise ValueError("The CHIM.esp header count or next object ID is wrong")
    # The layout chim.dll relies on.
    values = {form_id: entry[2] for form_id, entry in found.items()}
    verify_spell(values[POWER_SPELL], "CHIM_InteractPower", LESSER_POWER, SELF, [(POWER_EFFECT, 0.0, POWER_DURATION_SECONDS)])
    verify_effect(values[POWER_EFFECT], "CHIM_InteractPowerEffect", SCRIPT, SELF)
    power_data = only(values[POWER_EFFECT], b"DATA")
    if any(struct.unpack_from("<I", power_data, offset)[0] for offset in POWER_EMPTY) or struct.unpack_from("<I", power_data, FLAGS)[0] & HOSTILE:
        raise ValueError("The Interact power effect has art, visuals or a hostile flag")
    for index, family in enumerate(FAMILIES):
        verify_effect(values[family_effect(index)], f"CHIM_Interact{family.name}Effect", family.archetype, TARGET_ACTOR)
        effects = [(family_effect(index), FAMILY_MAGNITUDE, family_duration(family))]
        if family.name == "Frost":
            effects.append((FROST_SLOW_EFFECT, FAMILY_MAGNITUDE, family_duration(family)))
        verify_spell(values[family_spell(index)], f"CHIM_Interact{family.name}", SPELL_TYPE, TARGET_ACTOR, effects)
        detrimental = struct.unpack_from("<I", only(values[family_effect(index)], b"DATA"), FLAGS)[0] & DETRIMENTAL
        if not family.status and bool(detrimental) != family.detrimental:
            raise ValueError(f"The {family.name} effect's detrimental flag differs")
    verify_effect(values[FROST_SLOW_EFFECT], "CHIM_InteractFrostSlowEffect", VALUE_MODIFIER, TARGET_ACTOR)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description="Add the Interact power and timed-effect spells to the CHIM.esp from build_companion_orders.py.")
    parser.add_argument("skyrim_esm", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--base", type=Path, required=True, help="the CHIM.esp written by build_companion_orders.py")
    args = parser.parse_args()
    stock = stock_records(args.skyrim_esm)
    base = args.base.read_bytes()
    plugin, unchanged = build(stock, base)
    verify(plugin, base, stock)
    if args.output.resolve() == args.base.resolve():
        if not unchanged:
            # The base is only read; writing over it would lose the order plugin it was built from.
            parser.error("the output must not be the base CHIM.esp")
        print(f"{args.output.name}: Interact records already present; unchanged")
        raise SystemExit
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_bytes(plugin)
    state = "already present, copied unchanged" if unchanged else "added"
    print(f"{args.output.name}: Interact records {state}; {len(plugin)} bytes SHA256 {hashlib.sha256(plugin).hexdigest()} verified")
