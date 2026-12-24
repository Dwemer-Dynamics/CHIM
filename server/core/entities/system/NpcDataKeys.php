<?php

/**
 * Names the keys stored in the NPC's JSON columns, so every reader and writer uses the same ones.
 *
 * metadata holds what the server decides about the NPC: small, fixed keys
 * with plain values, read on every turn. extended_data holds what comes from
 * the game or is generated: one key per whole document, each replaced as a
 * whole and read only when needed. A save copies and a load restores only the
 * per-playthrough runtime: active, activation_reason, the generated documents
 * named below, plugins_data and the two game-time columns. metadata.settings,
 * voice_type_rid and the authored profile columns stay shared. Each key has one writer.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

final class NpcDataKeys
{
    // metadata: whether the NPC takes part in conversations, and why (written by NpcDAO::activate).
    public const METADATA_ACTIVE = 'active';
    public const METADATA_ACTIVATION_REASON = 'activation_reason';
    // metadata: FormID of the NPC's voice type, sent by the DLL with npc.add (written by NpcDAO::fillMissingVoice).
    public const METADATA_VOICE_TYPE_RID = 'voice_type_rid';

    // extended_data: 1 when this NPC's individual memory bank is on. Absent means off.
    // The standalone editor's typed field of the same name is the only writer.
    // It does not inherit a profile or global setting. The working-memory worker is separate and does not own this key.
    public const EXTENDED_INDIVIDUAL_MEMORY_ENABLED = 'individual_memory_enabled';
    // extended_data: middle-term summaries keyed by gamets (written by the middle-term memory worker).
    public const EXTENDED_MIDDLE_TERM_MEMORY = 'middle_term_memory';
    // extended_data: the "recent developments" text {text, memory_gamets, updated_gamets} (written by the dynamic-biography worker).
    public const EXTENDED_DYNAMIC_BIOGRAPHY = 'dynamic_biography';
    // extended_data: the NPC's last known state in the game: equipment, condition, level, skills and known spells
    // (written by NpcGameState from a direct player line), and activity and spells (no writer yet).
    public const EXTENDED_STATE = 'state';
    // extended_data: the NPC's last known inventory {actor, items, gold, truncated, gamets}, read by Npc::findInventory().
    // Written by NpcGameState from a direct player line; Npc::fetchInventoryFromGame() returns the game's answer without storing it.
    public const EXTENDED_INVENTORY = 'inventory';
    // extended_data: historical guild-name lists {"names": [...], "gamets": N}. Nothing reads or writes this key.
    // Older builds stored it for Oghma faction conditions. Leave any saved value in place.
    public const EXTENDED_FACTIONS = 'factions';

    /**
     * Holds constants only.
     */
    private function __construct()
    {
    }
}
