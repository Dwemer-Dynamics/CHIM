<?php

/** Applies an explicit biography or the reviewed stock fallback inside the transaction creating its NPC and actor link. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\Entities\System\NpcBiographyTemplate;
use Chim\Core\Entities\System\NpcProfileValues;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class NpcBiographyApplicationDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    /** Uses the existing database owner for application-report reads. */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Returns a durable witness, or null for an NPC that received no authored template. */
    public static function read(int $characterId): ?array
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->fetchOne('SELECT 1 FROM core_npc WHERE character_id = ?', [$characterId]) === false) {
            throw EditError::notFound('NPC not found.');
        }
        $row = $connection->fetchAssociative('SELECT * FROM core_npc_biography_application WHERE character_id = ?', [$characterId]);
        if ($row === false) {
            return null;
        }
        $row['character_id'] = (int) $row['character_id'];
        $row['template_revision'] = (int) $row['template_revision'];
        $row['report'] = is_string($row['report']) ? json_decode($row['report'], true, 64, JSON_THROW_ON_ERROR) : $row['report'];
        return $row;
    }

    /** Called only for a newly inserted NPC; no independent transaction or connection is opened. */
    public static function applyNew(
        Connection $connection,
        int $characterId,
        string $plugin,
        string $refId,
        ?string $basePlugin,
        ?string $baseFormid
    ): void {
        if (!$connection->isTransactionActive()) {
            throw new LogicException('A biography must be applied inside NPC creation.');
        }
        $actorKey = $plugin === '' ? null : NpcBiographyTemplate::targetKey(['kind' => 'actor', 'plugin' => $plugin, 'formid' => $refId]);
        $baseKey = $basePlugin === null || $baseFormid === null ? null
            : NpcBiographyTemplate::targetKey(['kind' => 'base', 'plugin' => $basePlugin, 'formid' => $baseFormid]);
        if ($actorKey === null && $baseKey === null) {
            return;
        }
        $lock = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? ' FOR SHARE' : '';
        $rows = $connection->fetchAllAssociative('SELECT * FROM core_npc_biography_template '
            . 'WHERE enabled = 1 AND deleted = 0 AND (target_key = :actor OR target_key = :base) ORDER BY target_key' . $lock,
            ['actor' => $actorKey, 'base' => $baseKey]);
        $selected = null;
        foreach ($rows as $row) {
            if ($selected === null || $row['target_key'] === $actorKey) {
                $selected = $row;
            }
        }
        if ($selected === null) {
            // Runtime references never identify a reviewed stock placement.
            if ($actorKey !== null && $baseKey !== null && $connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                NpcBiographyImportDAO::applyStock($connection, $characterId, $plugin, $refId);
            }
            return;
        }
        $document = is_string($selected['document']) ? json_decode($selected['document'], true, 64, JSON_THROW_ON_ERROR) : $selected['document'];
        $document = NpcBiographyTemplate::validate($document);
        $target = $document['target'];
        $report = ['target' => $target, 'outcome' => 'applied', 'fields' => []];
        if ($target['kind'] === 'actor' && ($target['base_plugin'] !== $basePlugin || $target['base_formid'] !== $baseFormid)) {
            // An explicit actor binding with the wrong or missing base blocks fallback to a broader base template.
            $report['outcome'] = $baseKey === null ? 'base_unknown' : 'base_mismatch';
        } else {
            $columns = ['core', 'npc_static_bio', 'appearance', 'personality', 'sentiments', 'occupation',
                'speechstyle', 'voiceid', 'oghma_knowledge_tags', 'goals'];
            $npc = $connection->fetchAssociative('SELECT lock_profile, ' . implode(', ', [...$columns, 'voicefilter'])
                . ' FROM core_npc WHERE character_id = ?', [$characterId]);
            if ($npc === false) {
                throw new LogicException('The newly created NPC disappeared.');
            }
            if ((int) $npc['lock_profile'] !== 0) {
                $report['outcome'] = 'profile_locked';
            } else {
                $fields = $document['fields'];
                $values = array_intersect_key($fields, array_flip($columns));
                if (isset($fields['skills']) && trim($fields['skills']) !== '') {
                    $values['npc_static_bio'] = NpcProfileValues::withExpertise($fields['npc_static_bio'] ?? null, $fields['skills']);
                    $report['fields']['skills'] = 'combined_with_background';
                }
                foreach (['gender', 'race', 'refid'] as $field) {
                    if (array_key_exists($field, $fields)) {
                        $report['fields'][$field] = 'retained_template_metadata';
                    }
                }
                if (isset($fields['tts_filter_preset'])) {
                    if (VoiceFilterCatalog::isKnown($fields['tts_filter_preset'])) {
                        $values['voicefilter'] = $fields['tts_filter_preset'];
                        $report['fields']['tts_filter_preset'] = 'mapped_to_voicefilter';
                    } else {
                        $report['fields']['tts_filter_preset'] = 'unsupported_filter_retained';
                    }
                }
                $filled = false;
                foreach ($values as $column => $value) {
                    if ($npc[$column] !== null) {
                        $report['fields'][$column] = 'kept';
                    } elseif ($value === null) {
                        $report['fields'][$column] = 'no_value';
                    } else {
                        $connection->executeStatement('UPDATE core_npc SET ' . $column . ' = :value '
                            . 'WHERE character_id = :id AND ' . $column . ' IS NULL', ['value' => $value, 'id' => $characterId],
                            $column === 'goals' ? ['value' => Types::JSON] : []);
                        $report['fields'][$column] = 'filled';
                        $filled = true;
                    }
                }
                if (!$filled) {
                    $report['outcome'] = 'no_fields_filled';
                }
            }
        }
        $connection->insert('core_npc_biography_application', [
            'character_id' => $characterId, 'template_id' => $selected['id'],
            'template_revision' => (int) $selected['revision'], 'report' => $report,
        ], ['report' => Types::JSON]);
    }
}
