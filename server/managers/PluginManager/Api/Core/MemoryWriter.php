<?php

/**
 * core()->memories(): adds long-term memories for an NPC, stored like the memories core copies from its own sources,
 * lists the memories an NPC can recall, removes a memory the plugin added, and edits, forgets or restores any memory.
 *
 * edit(), forget() and restore() go through the Memories page's editor: each change is in the edit audit with the
 * channel "plugin" and can be undone there. A forgotten memory is kept but no longer recalled. These changes stay when
 * the plugin is uninstalled.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Memory;
use Chim\Core\Entities\System\Npc;
use Chim\Core\DbManager\Dao\EditArchiveDAO;
use Chim\Lib\Logger;
use Chim\Managers\MemoryManager\MemoryEditor;
use LogicException;
use InvalidArgumentException;

final class MemoryWriter
{
    // core_memory.source_type of memories a plugin added; source_key starts with the plugin id.
    public const SOURCE_TYPE = 'plugin';
    private const MAX_TEXT_LENGTH = 2000;
    // The options list() takes, and the largest page it reads.
    private const LIST_OPTIONS = ['limit', 'offset', 'fromGamets', 'toGamets', 'onlyMine', 'withEmbedding'];
    private const MAX_LIST = 200;

    /**
     * Keeps the core service for the active playthrough and the plugin the writes are made for.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly CoreService $core, private readonly string $pluginId)
    {
    }

    /**
     * Adds one memory the NPC can recall in later dialogue, and tells whether it was stored.
     *
     * $gamets is the game time the memory is about; null uses the playthrough's newest game time. It is not stored
     * when no playthrough is active or no NPC has this id. Memory embedding and recall then work as for core's own,
     * except that the memory is only recalled while this plugin is enabled. Disabling or removing it
     * keeps the memory, and enabling it again brings it back.
     *
     * @throws InvalidArgumentException When the text is empty or longer than 2000 characters, or $gamets is negative.
     */
    public function add(int $characterId, string $text, ?int $gamets = null): bool
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::MAX_TEXT_LENGTH) {
            throw new InvalidArgumentException('A memory is 1 to ' . self::MAX_TEXT_LENGTH . ' characters.');
        }
        if ($gamets !== null && $gamets < 0) {
            throw new InvalidArgumentException('A memory\'s game time cannot be negative.');
        }
        $playthrough = $this->core->playthrough();
        Database::boot();
        if ($playthrough === null || $characterId < 1 || Npc::findByCharacterId($characterId) === null) {
            return false;
        }

        return Memory::recordCopies([[
            'playthrough_id' => $playthrough['id'],
            'gamets' => $gamets ?? $playthrough['gamets'],
            'gametm' => $gamets === null ? $playthrough['gametm'] : 0,
            'source_type' => self::SOURCE_TYPE,
            'source_key' => $this->pluginId . ':' . bin2hex(random_bytes(8)),
            'source_id' => null,
            'owner_character_id' => $characterId,
            'character_ids' => [$characterId],
            'location_id' => null,
            'text' => $text,
            'tags' => '',
            'plugin_id' => $this->pluginId,
        ]]) === 1;
    }

    /**
     * Removes one memory this plugin added with add(), and tells whether it was removed.
     *
     * $memoryId is the "id" list() reports. A memory core wrote, one another plugin added, or an unknown id is left
     * alone and the answer is false. The stored row is deleted, so NPCs no longer recall it.
     */
    public function remove(int $memoryId): bool
    {
        if ($memoryId < 1) {
            return false;
        }
        Database::boot();

        return Memory::removePluginMemory($memoryId, self::SOURCE_TYPE, $this->pluginId);
    }

    /**
     * Lists the memories the NPC can recall now in the active playthrough, newest first.
     *
     * These are the memories dialogue recall chooses from: core's own, and those a plugin added while that
     * plugin is enabled. Nothing after the playthrough's newest game time is listed. $options:
     * - limit (1 to 200, default 50) and offset (0 or more, default 0) page through them;
     * - fromGamets and toGamets keep the memories whose game time lies between them, both included;
     * - onlyMine (default false) keeps the memories this plugin added;
     * - withEmbedding (default false) adds "embedding": the stored 384-number vector, or null before it is embedded.
     *
     * Each memory is {id, text, gamets, gametm, sourceType, ownerCharacterId, characterIds, locationId, tags, emotion,
     * importance, memoryType, pluginId}. The list is empty when no playthrough is active or no NPC has this id.
     *
     * @param array<string, mixed> $options
     * @return list<array<string, mixed>>
     * @throws InvalidArgumentException When an option is unknown or out of range.
     */
    public function list(int $characterId, array $options = []): array
    {
        $unknown = array_diff(array_keys($options), self::LIST_OPTIONS);
        if ($unknown !== []) {
            throw new InvalidArgumentException('list() takes only the options ' . implode(', ', self::LIST_OPTIONS) . '.');
        }
        $limit = $options['limit'] ?? 50;
        $offset = $options['offset'] ?? 0;
        $from = $options['fromGamets'] ?? null;
        $to = $options['toGamets'] ?? null;
        $onlyMine = $options['onlyMine'] ?? false;
        $withEmbedding = $options['withEmbedding'] ?? false;
        if (!is_int($limit) || $limit < 1 || $limit > self::MAX_LIST || !is_int($offset) || $offset < 0) {
            throw new InvalidArgumentException('list() reads 1 to ' . self::MAX_LIST . ' memories from an offset of 0 or more.');
        }
        if (($from !== null && (!is_int($from) || $from < 0)) || ($to !== null && (!is_int($to) || $to < 0))) {
            throw new InvalidArgumentException('fromGamets and toGamets are game times of 0 or more.');
        }
        if (!is_bool($onlyMine) || !is_bool($withEmbedding)) {
            throw new InvalidArgumentException('onlyMine and withEmbedding are true or false.');
        }
        $playthrough = $this->core->playthrough();
        if ($playthrough === null || $characterId < 1) {
            return [];
        }

        $rows = Memory::listRecalled(
            $playthrough['id'], $characterId, $playthrough['gamets'], $from, $to,
            $onlyMine ? $this->pluginId : null, $withEmbedding, $limit, $offset
        );

        return array_map(static function (array $row): array {
            $memory = [
                'id' => $row['id'],
                'text' => $row['text'],
                'gamets' => $row['gamets'],
                'gametm' => $row['gametm'],
                'sourceType' => $row['source_type'],
                'ownerCharacterId' => $row['owner_character_id'],
                'characterIds' => array_values($row['character_ids']),
                'locationId' => $row['location_id'],
                'tags' => $row['tags'],
                'emotion' => $row['emotion'],
                'importance' => $row['importance'],
                'memoryType' => $row['memory_type'],
                'pluginId' => $row['plugin_id'],
            ];
            if (array_key_exists('embedding', $row)) {
                $memory['embedding'] = $row['embedding'];
            }

            return $memory;
        }, $rows);
    }

    /**
     * Changes fields of any memory of the active playthrough and returns the editor's answer.
     *
     * $changes may hold text (at most 8,000 characters), tags, emotion, importance and memory_type. A changed text or
     * tags make the memory's embedding be computed again. outcome is "edited", or a refusal such as "not_found".
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     * @throws LogicException When no playthrough is active.
     */
    public function edit(int $memoryId, array $changes): array
    {
        $playthroughId = $this->core->requirePlaythrough()['id'];
        // The editor refuses a stale revision; a plugin call applies to the memory as it is now.
        $revision = Database::getEntityManager()->getConnection()->fetchOne(
            'SELECT revision FROM core_memory WHERE id = ? AND playthrough_id = ?', [$memoryId, $playthroughId]);
        if ($revision === false) {
            return ['outcome' => 'not_found'];
        }

        return $this->logged("Memory {$memoryId} edited", MemoryEditor::edit($playthroughId, $memoryId, (int) $revision, $changes, EditArchiveDAO::CHANNEL_PLUGIN, null));
    }

    /**
     * Forgets up to 200 memories of the active playthrough: they are kept but no longer recalled.
     *
     * @param list<int> $memoryIds
     * @return array<string, mixed>
     * @throws LogicException When no playthrough is active.
     */
    public function forget(array $memoryIds): array
    {
        return $this->logged('Memories ' . implode(', ', $memoryIds) . ' forgotten',
            MemoryEditor::forget($this->core->requirePlaythrough()['id'], $memoryIds, EditArchiveDAO::CHANNEL_PLUGIN, null));
    }

    /**
     * Brings back up to 200 forgotten memories of the active playthrough.
     *
     * @param list<int> $memoryIds
     * @return array<string, mixed>
     * @throws LogicException When no playthrough is active.
     */
    public function restore(array $memoryIds): array
    {
        return $this->logged('Memories ' . implode(', ', $memoryIds) . ' restored',
            MemoryEditor::restore($this->core->requirePlaythrough()['id'], $memoryIds, EditArchiveDAO::CHANNEL_PLUGIN, null));
    }

    /**
     * Writes a memory change the editor accepted to the plugin's log and returns the answer as it is.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private function logged(string $what, array $answer): array
    {
        if (isset($answer['audit_id'])) {
            Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "{$what}.");
        }

        return $answer;
    }
}
