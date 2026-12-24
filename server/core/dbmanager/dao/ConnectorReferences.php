<?php

/** Keeps connector deletion and non-FK references serialized on the connector row. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Managers\CharacterManager\NpcDialogueModel;
use Chim\Managers\ConfigManager\ConfigManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final class ConnectorReferences
{
    private const PROFILE_FIELDS = [
        'llm' => ['llm_formatter_id', 'llm_fallback_id', 'diary_connector_id'],
        'tts' => ['tts_connector_id'],
        'itt' => ['itt_connector_id'],
        'stt' => [],
        'music' => [],
    ];

    /** Holds the connector until the caller commits a reference change or deletion. */
    public static function lock(Connection $connection, string $type, int $id, bool $deleting = false): bool
    {
        $suffix = '';
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $suffix = $deleting ? ' FOR UPDATE' : ' FOR KEY SHARE';
        }

        return $connection->fetchOne("SELECT id FROM core_{$type}_connector WHERE id = ?" . $suffix, [$id]) !== false;
    }

    /** Reports the references that an editor deletion would otherwise silently break. */
    public static function find(Connection $connection, string $type, int $id): array
    {
        $references = [];
        // A book comment with no stored model still calls this connector. NPC routes do not.
        // TTS connector 4 is protected by the player.tts_connector_id reference below while that
        // assignment, including its default, still names it.
        if ($type === 'llm' && $id === NpcDialogueModel::COMPATIBILITY_CONNECTOR_ID) {
            $references[] = 'Book reading without a pinned model';
        }
        foreach (self::PROFILE_FIELDS[$type] as $field) {
            $ids = $connection->fetchFirstColumn("SELECT id FROM core_profiles WHERE {$field} = ? ORDER BY id LIMIT 5", [$id]);
            foreach ($ids as $profileId) {
                $references[] = "Profile #{$profileId} ({$field})";
            }
        }
        if ($type === 'llm') {
            foreach ($connection->fetchFirstColumn('SELECT name FROM core_chat_mode WHERE connector_id = ? ORDER BY position, id', [$id]) as $mode) {
                $references[] = "Chat mode {$mode}";
            }
            $rows = $connection->fetchAllAssociative(
                'SELECT profile_id, mode_key FROM core_profile_chat_mode WHERE connector_id = ? ORDER BY profile_id, mode_key LIMIT 5',
                [$id]
            );
            foreach ($rows as $row) {
                $references[] = "Profile #{$row['profile_id']} (chat mode {$row['mode_key']})";
            }
        }
        foreach (ConfigManager::connectorSettings() as $key => $connectorType) {
            if ($type === $connectorType && (int) (new ConfigManager())->getLocked($key)[0] === $id) {
                $references[] = "Global setting {$key}";
            }
        }
        if (in_array($type, ['llm', 'tts'], true) && $connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $field = $type === 'llm' ? 'llm_connector_id' : 'connector';
            $ids = $connection->fetchFirstColumn(
                "SELECT playthrough_id FROM core_companion_reading WHERE state #> '{reading,pending}' IS NOT NULL AND state #>> '{reading,speech,{$field}}' = ? LIMIT 5",
                [(string) $id]
            );
            foreach ($ids as $playthroughId) {
                $references[] = "Book reading in playthrough {$playthroughId}";
            }
        }

        return $references;
    }
}
