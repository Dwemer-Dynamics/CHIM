<?php

/**
 * Reads what the server knows about an NPC that asks for a first biography, and stores that biography.
 *
 * An object keeps its registration lock and gets only missing fields. The ordinary write fills an NPC whose authored fields are all still empty and whose
 * profile is not locked, in one statement, so it can never replace text
 * somebody wrote.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\System\NpcActor;
use Chim\Core\Entities\System\NpcProfileValues;
use Chim\Core\Entities\System\NpcBiographyTemplate;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class NpcBiographyGenerationDAO
{
    // The columns a generated biography fills.
    public const GENERATED_COLUMNS = ['core', 'npc_static_bio', 'personality', 'occupation', 'speechstyle'];
    // Authored text columns that are not generated but still count as "this NPC has a biography".
    private const OTHER_AUTHORED_COLUMNS = ['appearance', 'skills'];
    // The actor link whose game data and template keys an NPC uses: its first by plugin and reference.
    private const FIRST_ACTOR_SQL = 'SELECT a.plugin, a.refid, a.race, a.gender, a.actor_class, a.base_plugin, a.base_formid, '
        . 'a.template_plugin, a.template_formid FROM core_npc_actor a WHERE a.character_id = %s ORDER BY a.plugin, a.refid LIMIT 1';

    // A recorded import stays protected after a catalog revision, a player clear or a save rewind.
    private const NO_STOCK_SQL = "NOT EXISTS (SELECT 1 FROM core_npc_biography_import i
            WHERE i.character_id = n.character_id)
        AND NOT EXISTS (SELECT 1 FROM core_npc_actor a JOIN core_npc_biography_stock b
            USING (plugin, refid, base_plugin, base_formid) WHERE a.character_id = n.character_id)";

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Uses the shared EntityManager's connection for every statement.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Returns the NPC's name, lock, game data and whether it already has a biography or a matching template; null when it does not exist.
     *
     * The game data is what registration stored on its first actor link
     * (race, gender and class), plus the NPC's base description. A template
     * or stock profile blocks generation. An enabled template matches that actor or its base,
     * the same keys the registration uses.
     *
     * sheet holds the NPC's non-blank authored texts by column (empty for objects).
     *
     * @return array{name: string, locked: bool, has_biography: bool, has_template: bool, base: ?string, sheet: array<string, string>, actor: ?array{race: ?string, gender: ?string, actor_class: ?string}}|null
     */
    public static function findSubject(int $characterId): ?array
    {
        $connection = self::connection();
        $npc = $connection->fetchAssociative(
            "SELECT n.canonical_name, n.lock_profile, n.base, n.metadata->>'kind' AS kind, n.metadata->>'object_profile' AS object_profile, "
            . "n.npc_static_bio, n.personality, n.core, n.occupation, n.appearance, n.speechstyle, n.skills, n.goals, NOT (" . self::emptySql() . ') AS has_biography, NOT (' . self::NO_STOCK_SQL . ') AS has_stock '
            . 'FROM core_npc n WHERE n.character_id = :characterId',
            ['characterId' => $characterId]
        );
        if ($npc === false) {
            return null;
        }
        $actor = $connection->fetchAssociative(sprintf(self::FIRST_ACTOR_SQL, ':characterId'), ['characterId' => $characterId]);

        $object = $npc['kind'] === NpcDAO::OBJECT_KIND;
        $existing = [];
        if ($object) {
            foreach ([...self::GENERATED_COLUMNS, 'appearance', 'goals'] as $key) {
                $value = trim((string) $npc[$key]);
                if ($value !== '' && ($key !== 'goals' || !in_array($value, ['null', '[]', '""'], true))) {
                    $existing[$key] = $value;
                }
            }
        }
        // The current character sheet an author's rewrite builds on (objects keep theirs in existing).
        $sheet = [];
        if (!$object) {
            foreach ([...self::GENERATED_COLUMNS, ...self::OTHER_AUTHORED_COLUMNS] as $key) {
                $value = trim((string) $npc[$key]);
                if ($value !== '') {
                    $sheet[$key] = $value;
                }
            }
        }

        return [
            'sheet' => $sheet,
            'object' => $object,
            'object_complete' => $npc['object_profile'] === 'done' || count($existing) === count(self::GENERATED_COLUMNS) + 2,
            'existing' => $existing,
            'form' => ($actor['base_plugin'] ?? '') . ':' . ($actor['base_formid'] ?? ''),
            'name' => (string) $npc['canonical_name'],
            'locked' => (int) $npc['lock_profile'] !== 0,
            'has_biography' => (bool) $npc['has_biography'],
            'has_template' => (bool) $npc['has_stock'] || ($actor !== false && self::hasTemplate($connection, $actor)),
            'base' => is_string($npc['base']) && trim($npc['base']) !== '' ? trim($npc['base']) : null,
            'actor' => $actor === false ? null : ['race' => $actor['race'], 'gender' => $actor['gender'], 'actor_class' => $actor['actor_class']],
        ];
    }

    /**
     * Stores a generated biography only if the profile is unlocked and every authored field is still empty; returns whether it did.
     *
     * One conditional UPDATE is both the check and the write, so text saved
     * while the model was answering is kept and nothing is written then.
     *
     * @param array<string, string> $fields One text per GENERATED_COLUMNS entry.
     */
    public static function fillEmpty(int $characterId, array $fields): bool
    {
        // Object registration locks the profile itself. Keep that lock and fill only gaps in the current row.
        if (isset($fields['goals'])) {
            $goals = NpcProfileValues::validateGoals([['id' => 'purpose', 'text' => $fields['goals'], 'status' => 'active']]);
            $parameters = ['characterId' => $characterId, 'goals' => json_encode($goals, JSON_THROW_ON_ERROR)];
            $assignments = [];
            foreach ([...self::GENERATED_COLUMNS, 'appearance'] as $column) {
                $assignments[] = "{$column} = CASE WHEN btrim(coalesce({$column}, ''), E' \\t\\n\\r') = '' THEN :{$column} ELSE {$column} END";
                $parameters[$column] = $fields[$column];
            }
            return self::connection()->executeStatement(
                'UPDATE core_npc SET ' . implode(', ', $assignments)
                . ", goals = CASE WHEN goals IS NULL OR goals::text IN ('null', '[]', '\"\"') THEN CAST(:goals AS jsonb) ELSE goals END"
                . ", metadata = metadata || jsonb_build_object('object_profile', 'done')"
                . " WHERE character_id = :characterId AND metadata->>'kind' = 'object' AND metadata->>'object_profile' IS DISTINCT FROM 'done'",
                $parameters
            ) === 1;
        }
        $assignments = [];
        $parameters = ['characterId' => $characterId];
        foreach (self::GENERATED_COLUMNS as $column) {
            $assignments[] = "{$column} = :{$column}";
            $parameters[$column] = $fields[$column];
        }
        $updated = self::connection()->executeStatement(
            'UPDATE core_npc n SET ' . implode(', ', $assignments)
            . ' WHERE n.character_id = :characterId AND n.lock_profile = 0 AND ' . self::emptySql() . ' AND ' . self::NO_STOCK_SQL,
            $parameters
        );

        return $updated === 1;
    }

    /** Retire terminal refusals so they cannot occupy the first worker slot forever. */
    public static function retireObject(int $characterId): void {
        self::connection()->executeStatement(
            "UPDATE core_npc SET metadata = metadata - 'object_profile' WHERE character_id = :id "
            . "AND metadata->>'kind' = 'object' AND metadata->>'object_profile' = 'pending'",
            ['id' => $characterId]
        );
    }

    /** Find explicit object creation requests independently of ambient actor dialogue counts. */
    public static function pendingObjects(array $skip, int $limit): array {
        $rows = self::connection()->fetchAllAssociative(
            "SELECT character_id, canonical_name AS name, 0 AS lines FROM core_npc n WHERE metadata->>'kind' = 'object' "
            . "AND metadata->>'object_profile' = 'pending' AND character_id <> ALL(CAST(:skip AS integer[])) "
            . "AND EXISTS (SELECT 1 FROM core_npc_actor a WHERE a.character_id = n.character_id) ORDER BY character_id LIMIT :count",
            ['skip' => '{' . implode(',', array_map('intval', $skip)) . '}', 'count' => $limit],
            ['count' => ParameterType::INTEGER]
        );
        return $rows;
    }

    /**
     * Tells whether an enabled, undeleted biography template targets this actor or its base record.
     *
     * An actor created at run time has no plugin of its own; its base is the
     * template record it was made from, as at registration.
     *
     * @param array<string, mixed> $actor
     */
    private static function hasTemplate(Connection $connection, array $actor): bool
    {
        foreach (self::templateKeys($actor) as $key) {
            $found = $connection->fetchOne(
                'SELECT 1 FROM core_npc_biography_template WHERE enabled = 1 AND deleted = 0 AND target_key = :key',
                ['key' => $key]
            );
            if ($found !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the template target keys that match this actor or its base record, as hasTemplate() looks them up.
     *
     * An actor created at run time has no plugin of its own; its base is the
     * template record it was made from, as at registration.
     *
     * @param array<string, mixed> $actor
     * @return list<string>
     */
    private static function templateKeys(array $actor): array
    {
        $runtime = (string) $actor['plugin'] === NpcActor::RUNTIME_PLUGIN;
        $basePlugin = $runtime ? $actor['template_plugin'] : $actor['base_plugin'];
        $baseFormid = $runtime ? $actor['template_formid'] : $actor['base_formid'];
        $keys = [];
        if (!$runtime) {
            $keys[] = NpcBiographyTemplate::targetKey(['kind' => 'actor', 'plugin' => (string) $actor['plugin'], 'formid' => (string) $actor['refid']]);
        }
        if ($basePlugin !== null && $baseFormid !== null) {
            $keys[] = NpcBiographyTemplate::targetKey(['kind' => 'base', 'plugin' => (string) $basePlugin, 'formid' => (string) $baseFormid]);
        }

        return $keys;
    }

    /**
     * Returns up to $limit NPCs the Generate biography action would accept that spoke at least $minLines lines of the playthrough, lowest ID first.
     *
     * A line is an observation (ContextEventDAO::observationCountsSql()) of
     * $lineTypes with the NPC as speaker. The NPC is unlocked, has no
     * biography, has an actor link, is not in $skip (NPCs waiting to retry),
     * has no stock match or import, and has no enabled template on its first actor link, with the keys
     * findSubject() uses. Every filter runs before the limit, so NPCs left
     * out never hide later ones. Two read-only statements: the playthrough
     * count with the NPC rows, and one lookup of the matching templates.
     *
     * @param array<int, string> $lineTypes
     * @param list<int> $skip
     * @return list<array{character_id: int, name: string, lines: int}>
     */
    public static function findAutofillCandidates(string $playthroughId, array $lineTypes, int $minLines, int $limit, array $skip = []): array
    {
        $connection = self::connection();
        [$parameters, $types] = ContextEventDAO::observationParameters($playthroughId, $lineTypes, 'speaker');
        $rows = $connection->fetchAllAssociative(
            'SELECT n.character_id, n.canonical_name, s.observed, a.* FROM core_npc n '
            . 'JOIN (' . ContextEventDAO::observationCountsSql() . ') s ON s.character_id = n.character_id '
            . 'CROSS JOIN LATERAL (' . sprintf(self::FIRST_ACTOR_SQL, 'n.character_id') . ') a '
            . 'WHERE n.lock_profile = 0 AND ' . self::emptySql() . ' AND ' . self::NO_STOCK_SQL . ' '
            . 'AND s.observed >= :minLines AND n.character_id <> ALL(CAST(:skip AS integer[])) ORDER BY n.character_id',
            $parameters + ['minLines' => $minLines, 'skip' => '{' . implode(',', array_map('intval', $skip)) . '}'],
            $types + ['minLines' => ParameterType::INTEGER]
        );
        $keys = [];
        foreach ($rows as $index => $row) {
            $rows[$index]['template_keys'] = self::templateKeys($row);
            array_push($keys, ...$rows[$index]['template_keys']);
        }
        $matched = $keys === [] ? [] : array_flip($connection->fetchFirstColumn(
            'SELECT target_key FROM core_npc_biography_template WHERE enabled = 1 AND deleted = 0 AND target_key IN (:keys)',
            ['keys' => array_values(array_unique($keys))],
            ['keys' => ArrayParameterType::STRING]
        ));

        $candidates = [];
        foreach ($rows as $row) {
            if (count($candidates) >= $limit) {
                break;
            }
            if (array_intersect_key(array_flip($row['template_keys']), $matched) !== []) {
                continue;
            }
            $candidates[] = ['character_id' => (int) $row['character_id'], 'name' => (string) $row['canonical_name'], 'lines' => (int) $row['observed']];
        }

        return $candidates;
    }

    /**
     * Returns the SQL condition for "NPC n has no authored biography at all".
     *
     * Every authored text is null or blank and there are no goals. Custom
     * guidance is the author's instruction, not biography, and does not count.
     */
    private static function emptySql(): string
    {
        $conditions = array_map(
            static fn (string $column): string => "(n.{$column} IS NULL OR btrim(n.{$column}, E' \\t\\n\\r') = '')",
            [...self::GENERATED_COLUMNS, ...self::OTHER_AUTHORED_COLUMNS]
        );
        $conditions[] = "(n.goals IS NULL OR n.goals::text IN ('null', '[]', '\"\"'))";

        return implode(' AND ', $conditions);
    }

    /**
     * Returns the shared connection.
     *
     * @throws LogicException When Database::boot() has not been called.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException(
            'Database::boot() must be called before generating a biography.'
        ))->getConnection();
    }
}
