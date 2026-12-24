<?php

/**
 * Lets a subsystem that writes its own entries (diaries, inner thoughts, letters) feed them into long-term memory.
 *
 * Each subsystem keeps its entries in its own table, with at least the
 * playthrough, the game time, the characters involved and the text, and
 * deletes the ones after T when a save at T is loaded. Its adapter lists the
 * entries that are not in core_memory yet; the memory-sources worker copies
 * them. Adding a source means writing one adapter and registering it in
 * MemorySourcesWorker::defaultSources().
 */
declare(strict_types=1);

namespace Chim\Workers\MemorySources;

interface MemorySourceInterface
{
    /**
     * Returns the source_type its memories get, such as "diary"; unique among sources.
     */
    public function sourceType(): string;

    /**
     * Counts the playthrough's entries not yet copied to core_memory.
     */
    public function countNew(string $playthroughId): int;

    /**
     * Returns up to $limit entries not yet copied to core_memory, oldest first, as memory rows.
     *
     * source_key must identify the entry for good, usually its row ID.
     * A private entry, such as a diary, sets owner_character_id to its
     * author; a shared one, such as a letter, leaves it null and lists every
     * character involved in character_ids.
     *
     * @return array<int, array{playthrough_id: string, gamets: int, gametm: int, source_type: string, source_key: string,
     *     source_id: int|null, owner_character_id: int|null, character_ids: array<int, int>, location_id: int|null,
     *     text: string, tags: string}>
     */
    public function newEntries(string $playthroughId, int $limit): array;
}
