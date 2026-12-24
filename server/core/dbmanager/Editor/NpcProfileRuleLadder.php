<?php

/**
 * Read side of the Assignment rules page: who each rule catches among the NPCs already met, the choices its pickers
 * offer, and the atomic reorder. Nothing here changes an NPC; EntityEditor::applyProfileRules() does that.
 *
 * Each known NPC is matched with NpcProfileRuleDAO::matches(), the predicate registration uses, against the inputs
 * registration would have given it, taken from one stored actor row: race, gender and class as stored, and the base
 * record's plugin and FormID (the template's for an actor created at run time). When an NPC has several actor rows,
 * the one with the lowest plugin, then reference ID is used. Factions are the NPC's stored memberships, named as
 * registration names them (plugin|FormID, game name, shown name) with today's names. Characters made in the
 * creator are left out: rules never give them a profile.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Editor;

use Chim\Core\DbManager\Dao\NpcProfileRuleDAO;
use Chim\Managers\FactionManager\FactionCatalog;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final class NpcProfileRuleLadder
{
    // The most NPCs one "Apply to existing NPCs" lists and changes; the rest wait for the next run.
    public const APPLY_MAX = 500;
    // The ID a draft rule that is not saved yet takes in a preview: above every real ID, so it loses priority ties.
    private const DRAFT_ID = 2147483647;
    // Past this many NPCs a preview would take too long to answer while typing, so it is refused.
    private const MAX_KNOWN = 50000;
    private const SAMPLE = 8;
    private const MAX_CHOICES = 300;
    // The faction shortcuts of Basic, found by the editor ID or game name of a faction this server has seen.
    // Possible followers is the verified Skyrim.esm faction and is offered even before the game reported it.
    private const FOLLOWER_FACTION = ['Skyrim.esm', '0005C84D'];
    private const SHORTCUT_NAMES = ['guards' => 'guarddialoguefaction', 'shopkeepers' => 'jobmerchantfaction'];
    private const RULE_FIELDS = ['label', 'enabled', 'priority', 'profile_id', 'race', 'gender', 'actor_class', 'plugin', 'local_formid', 'faction'];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Counts what each enabled rule decides among the NPCs met so far and, for a draft, who it catches and who a rule
     * above it takes. The draft replaces the saved rule of the same id; a new draft goes in with the next free ID.
     *
     * @param array<string, mixed> $body {} or {"draft": {rule fields, optional id}}
     * @return array<string, mixed>
     */
    public function preview(array $body): array
    {
        if (array_diff(array_keys($body), ['draft']) !== []) {
            throw EditError::invalid('A preview takes only a draft rule.');
        }
        $draft = array_key_exists('draft', $body) && $body['draft'] !== null ? $this->draft($body['draft']) : null;
        $rules = $this->rules();
        if ($draft !== null) {
            $rules = array_filter($rules, static fn (array $rule): bool => $rule['id'] !== $draft['id']);
            $rules[] = ['enabled' => true] + $draft;
        }
        $rows = $this->evaluate($rules, $draft === null ? null : $draft['id']);

        $decides = [];
        foreach ($rules as $rule) {
            if ($rule['enabled'] && $rule['id'] !== self::DRAFT_ID) {
                $decides[$rule['id']] = 0;
            }
        }
        $caught = [];
        foreach ($rows as $row) {
            if ($row['winner'] !== null && isset($decides[$row['winner']])) {
                $decides[$row['winner']]++;
            }
            if ($row['draft_match']) {
                $caught[] = $row;
            }
        }
        $result = ['known' => count($rows), 'decides' => (object) $decides, 'draft' => null];
        if ($draft === null) {
            return $result;
        }
        $labels = array_column($rules, 'label', 'id');
        $won = array_values(array_filter($caught, static fn (array $row): bool => $row['winner'] === $draft['id']));
        $takenBy = [];
        foreach ($caught as $row) {
            if ($row['winner'] !== $draft['id'] && $row['winner'] !== null) {
                $takenBy[$row['winner']] = ($takenBy[$row['winner']] ?? 0) + 1;
            }
        }
        arsort($takenBy);
        // NPCs this rule would decide come first in the sample, then those a rule above takes.
        $sample = array_slice(array_merge($won, array_filter($caught, static fn (array $row): bool => $row['winner'] !== $draft['id'])), 0, self::SAMPLE);
        $result['draft'] = [
            'matches' => count($caught),
            'decides' => count($won),
            'sample' => array_column($sample, 'name'),
            'taken_by' => array_map(
                static fn (int $id, int $count): array => ['id' => $id, 'label' => (string) ($labels[$id] ?? ''), 'count' => $count],
                array_keys($takenBy),
                array_values($takenBy)
            ),
        ];

        return $result;
    }

    /**
     * Lists what Basic's pickers offer: races, classes and plugins of the NPCs met (with counts), the factions this
     * server has seen with their member counts, and the faction keys of the Basic shortcuts it could resolve.
     *
     * @return array<string, mixed>
     */
    public function choices(): array
    {
        $actor = $this->actorInputs();
        $count = fn (string $expression): array => array_map(
            static fn (array $row): array => ['value' => (string) $row['value'], 'count' => (int) $row['npcs']],
            $this->connection->fetchAllAssociative(
                "SELECT {$expression} AS value, COUNT(*) AS npcs FROM ({$actor['sql']}) AS a "
                . "WHERE {$expression} IS NOT NULL AND {$expression} <> '' GROUP BY {$expression} ORDER BY npcs DESC, value LIMIT " . self::MAX_CHOICES
            )
        );

        $factions = [];
        $shortcuts = ['followers' => FactionCatalog::key(...self::FOLLOWER_FACTION), 'guards' => null, 'shopkeepers' => null];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT f.id, f.plugin, f.local_formid, f.game_name, f.editor_id, f.is_vendor, f.custom_name, f.custom_description, f.visibility, '
            . '(SELECT COUNT(*) FROM core_npc_faction m WHERE m.faction_id = f.id) AS members '
            . 'FROM core_faction f ORDER BY members DESC, f.id LIMIT ' . self::MAX_CHOICES
        );
        foreach ($rows as $row) {
            $key = FactionCatalog::key((string) $row['plugin'], (string) $row['local_formid']);
            $label = FactionCatalog::describe($row)['label'];
            $factions[] = ['key' => $key, 'name' => $label !== '' ? $label : $key, 'members' => (int) $row['members']];
            foreach (self::SHORTCUT_NAMES as $shortcut => $name) {
                if ($shortcuts[$shortcut] === null
                    && in_array($name, [mb_strtolower((string) $row['editor_id']), mb_strtolower((string) $row['game_name'])], true)) {
                    $shortcuts[$shortcut] = $key;
                }
            }
        }
        // A shortcut faction no NPC has shown yet would also be outside the bounded list above.
        foreach (self::SHORTCUT_NAMES as $shortcut => $name) {
            if ($shortcuts[$shortcut] === null) {
                $found = $this->connection->fetchAssociative(
                    'SELECT plugin, local_formid FROM core_faction WHERE LOWER(editor_id) = :name OR LOWER(game_name) = :name ORDER BY id LIMIT 1',
                    ['name' => $name]
                );
                $shortcuts[$shortcut] = $found === false ? null : FactionCatalog::key((string) $found['plugin'], (string) $found['local_formid']);
            }
        }

        return [
            'races' => $count('a.race'),
            'classes' => $count('a.actor_class'),
            'plugins' => $count('a.plugin'),
            'factions' => $factions,
            'shortcuts' => $shortcuts,
        ];
    }

    /**
     * Puts the saved rules in the given order, 10 apart from the top, in one transaction. The client sends every
     * rule with the priority it last saw; a rule added, removed or changed since then refuses the whole reorder.
     *
     * @param array<string, mixed> $body {"rules": [{"id": int, "priority": int}, ...]} top first
     * @return array{rules: list<array{id: int, priority: int}>}
     */
    public function order(array $body): array
    {
        $given = $body['rules'] ?? null;
        if (array_keys($body) !== ['rules'] || !is_array($given) || !array_is_list($given) || count($given) > NpcProfileRuleDAO::MAX_RULES) {
            throw EditError::invalid('Send rules: every rule, top first, with the id and priority you last saw.');
        }
        $seen = [];
        foreach ($given as $rule) {
            if (!is_array($rule) || array_keys($rule) !== ['id', 'priority'] || !is_int($rule['id']) || $rule['id'] < 1
                || !is_int($rule['priority']) || isset($seen[$rule['id']])) {
                throw EditError::invalid('Each rule needs a distinct id and the priority you last saw.');
            }
            $seen[$rule['id']] = $rule['priority'];
        }

        return $this->connection->transactional(function (Connection $connection) use ($given, $seen): array {
            if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                // The lock rule creation takes, so no rule is added while the order is checked and written.
                $connection->executeStatement("SELECT pg_advisory_xact_lock(hashtext('chim.npc-profile-rule'), 0)");
                $stored = $connection->fetchAllKeyValue('SELECT id, priority FROM core_npc_profile_rule FOR UPDATE');
            } else {
                $stored = $connection->fetchAllKeyValue('SELECT id, priority FROM core_npc_profile_rule');
            }
            $stored = array_map(intval(...), $stored);
            ksort($stored);
            ksort($seen);
            if ($stored !== $seen) {
                throw EditError::conflict('The rules changed since you opened them. Reload and try again.');
            }
            $result = [];
            foreach ($given as $index => $rule) {
                $priority = (count($given) - $index) * 10;
                $connection->executeStatement(
                    'UPDATE core_npc_profile_rule SET priority = :priority WHERE id = :id',
                    ['priority' => $priority, 'id' => $rule['id']],
                    ['priority' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER]
                );
                $result[] = ['id' => $rule['id'], 'priority' => $priority];
            }

            return ['rules' => $result];
        });
    }

    /**
     * Lists exactly what "Apply to existing NPCs" would change now: NPCs whose rule-chosen profile differs from the
     * stored one. By default only NPCs without a profile; include_assigned adds those that have one. Locked NPCs are
     * never changed and are listed apart. At most APPLY_MAX rows are offered; total says how many there are.
     *
     * @param array<string, mixed> $body {"include_assigned": bool}
     * @return array<string, mixed>
     */
    public function applyPreview(array $body): array
    {
        if (array_keys($body) !== ['include_assigned'] || !is_bool($body['include_assigned'])) {
            throw EditError::invalid('Send include_assigned: true or false.');
        }
        $items = [];
        $locked = [];
        $assigned = 0;
        $total = 0;
        foreach ($this->winners() as $winner) {
            if ($winner['new_profile_id'] === $winner['profile_id']) {
                continue;
            }
            $isLocked = $winner['locked'];
            unset($winner['locked']);
            if ($isLocked) {
                $locked[] = $winner;
                continue;
            }
            if ($winner['profile_id'] !== null) {
                $assigned++;
                if (!$body['include_assigned']) {
                    continue;
                }
            }
            $total++;
            if (count($items) < self::APPLY_MAX) {
                $items[] = $winner;
            }
        }

        return [
            'include_assigned' => $body['include_assigned'],
            'total' => $total,
            'limit' => self::APPLY_MAX,
            'items' => $items,
            'assigned' => $assigned,
            'locked_total' => count($locked),
            'locked' => array_slice($locked, 0, self::APPLY_MAX),
        ];
    }

    /**
     * The NPCs met so far whose profile the saved rules would choose today, with their stored profile and lock.
     * With $characterIds only those NPCs are read.
     *
     * @param list<int>|null $characterIds
     * @return list<array{character_id: int, name: string, profile_id: int|null, locked: bool, rule_id: int, rule_label: string, new_profile_id: int}>
     */
    public function winners(?array $characterIds = null): array
    {
        $rules = array_column($this->rules(), null, 'id');
        $winners = [];
        foreach ($this->evaluate($rules, null, $characterIds) as $row) {
            if ($row['winner'] === null) {
                continue;
            }
            $rule = $rules[$row['winner']];
            $winners[] = [
                'character_id' => $row['character_id'],
                'name' => $row['name'],
                'profile_id' => $row['profile_id'],
                'locked' => $row['locked'],
                'rule_id' => $rule['id'],
                'rule_label' => $rule['label'],
                'new_profile_id' => $rule['profile_id'],
            ];
        }

        return $winners;
    }

    /**
     * Checks a draft rule as the rule editor would before saving it. Label and profile may still be blank.
     *
     * @return array<string, mixed>
     */
    private function draft(mixed $draft): array
    {
        if (!is_array($draft) || array_diff(array_keys($draft), ['id', ...self::RULE_FIELDS]) !== []) {
            throw EditError::invalid('The draft rule has an unknown field.');
        }
        $id = $draft['id'] ?? null;
        if ($id !== null && (!is_int($id) || $id < 1 || $id >= self::DRAFT_ID)) {
            throw EditError::invalid('The draft rule id must be a saved rule ID or null.');
        }
        $rule = ['id' => $id ?? self::DRAFT_ID, 'label' => is_string($draft['label'] ?? null) ? mb_substr($draft['label'], 0, 100) : ''];
        $priority = $draft['priority'] ?? 0;
        $profile = $draft['profile_id'] ?? null;
        if (!is_int($priority) || ($profile !== null && !is_int($profile))) {
            throw EditError::invalid('Priority and profile must be whole numbers.');
        }
        $rule['priority'] = NpcProfileRuleValues::normalize('priority', $priority);
        $rule['profile_id'] = $profile;
        foreach (['race' => 128, 'gender' => 6, 'actor_class' => 128, 'plugin' => 255, 'local_formid' => 8, 'faction' => 255] as $field => $length) {
            $value = $draft[$field] ?? null;
            if ($value !== null && (!is_string($value) || mb_strlen($value) > $length)) {
                throw EditError::invalid("The draft {$field} is too long or not text.");
            }
            $rule[$field] = NpcProfileRuleValues::normalize($field, $value);
        }
        NpcProfileRuleValues::checkMatchers($rule);

        return $rule;
    }

    /**
     * Reads the saved rules, top first.
     *
     * @return list<array<string, mixed>>
     */
    private function rules(): array
    {
        return array_map(static function (array $row): array {
            $row['id'] = (int) $row['id'];
            $row['priority'] = (int) $row['priority'];
            $row['profile_id'] = $row['profile_id'] === null ? null : (int) $row['profile_id'];
            $row['enabled'] = (bool) $row['enabled'];

            return $row;
        }, $this->connection->fetchAllAssociative(
            'SELECT id, ' . implode(', ', self::RULE_FIELDS) . ' FROM core_npc_profile_rule ORDER BY priority DESC, id ASC'
        ));
    }

    /**
     * One row per known NPC: the enabled rule that would give it a profile (winner) and whether the draft matches it.
     *
     * @param array<array-key, array<string, mixed>> $rules
     * @param list<int>|null $characterIds
     * @return list<array{character_id: int, name: string, profile_id: int|null, locked: bool, winner: int|null, draft_match: bool}>
     */
    private function evaluate(array $rules, ?int $draftId, ?array $characterIds = null): array
    {
        $rules = array_values(array_filter($rules, static fn (array $rule): bool => $rule['enabled']));
        if ($characterIds === null && (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_npc') > self::MAX_KNOWN) {
            throw EditError::conflict('There are too many NPCs to preview. Rules still work for new NPCs.');
        }
        if ($rules === []) {
            $rules = [['id' => 0, 'priority' => 0, 'profile_id' => null, 'race' => null, 'gender' => null, 'actor_class' => null,
                'plugin' => null, 'local_formid' => null, 'faction' => null]];
        }
        $parameters = [];
        $types = [];
        $values = [];
        $columns = ['id' => 'INTEGER', 'priority' => 'INTEGER', 'profile_id' => 'INTEGER', 'race' => 'TEXT', 'gender' => 'TEXT',
            'actor_class' => 'TEXT', 'plugin' => 'TEXT', 'local_formid' => 'TEXT', 'faction' => 'TEXT'];
        foreach ($rules as $index => $rule) {
            $cells = [];
            foreach ($columns as $column => $type) {
                $name = "r{$index}_{$column}";
                $cells[] = "CAST(:{$name} AS {$type})";
                $parameters[$name] = $rule[$column];
                $types[$name] = $type === 'INTEGER' ? ParameterType::INTEGER : ParameterType::STRING;
            }
            $values[] = '(' . implode(', ', $cells) . ')';
        }
        // Each rule's faction text, resolved to the factions it names; (0, 0) keeps the list valid when there are none.
        $links = ['(0, 0)'];
        foreach ($this->factionIds(array_filter(array_column($rules, 'faction', 'id'), is_string(...))) as $ruleId => $factionIds) {
            foreach ($factionIds as $factionId) {
                $links[] = '(' . (int) $ruleId . ', ' . (int) $factionId . ')';
            }
        }
        $actor = $this->actorInputs();
        $matches = NpcProfileRuleDAO::matches(
            'a.race', 'a.gender', 'a.actor_class', 'a.plugin', 'a.formid',
            'EXISTS (SELECT 1 FROM rule_faction rf JOIN core_npc_faction nf ON nf.faction_id = rf.faction_id '
            . 'WHERE rf.rule_id = r.id AND nf.character_id = a.character_id)'
        );
        $draftColumn = '0';
        if ($draftId !== null) {
            $draftColumn = "CASE WHEN EXISTS (SELECT 1 FROM rules r WHERE r.id = :draftId AND {$matches}) THEN 1 ELSE 0 END";
            $parameters['draftId'] = $draftId;
            $types['draftId'] = ParameterType::INTEGER;
        }
        $only = '';
        if ($characterIds !== null) {
            $only = ' WHERE n.character_id IN (:only)';
            $parameters['only'] = $characterIds === [] ? [0] : $characterIds;
            $types['only'] = ArrayParameterType::INTEGER;
        }
        // A draft without a profile yet still counts as deciding the NPCs it catches.
        $parameters['draftWin'] = $draftId ?? 0;
        $types['draftWin'] = ParameterType::INTEGER;
        $rows = $this->connection->fetchAllAssociative(
            'WITH rules (' . implode(', ', array_keys($columns)) . ') AS (VALUES ' . implode(', ', $values) . '), '
            . 'rule_faction (rule_id, faction_id) AS (VALUES ' . implode(', ', $links) . ') '
            . 'SELECT n.character_id, n.canonical_name, n.profile_id, n.lock_profile, '
            . "(SELECT r.id FROM rules r WHERE (r.profile_id IS NOT NULL OR r.id = :draftWin) AND {$matches} "
            . 'ORDER BY r.priority DESC, r.id ASC LIMIT 1) AS winner, '
            . "{$draftColumn} AS draft_match "
            . "FROM ({$actor['sql']}) AS a JOIN core_npc n ON n.character_id = a.character_id{$only} ORDER BY n.character_id",
            $parameters,
            $types
        );

        return array_map(static fn (array $row): array => [
            'character_id' => (int) $row['character_id'],
            'name' => mb_scrub((string) $row['canonical_name'], 'UTF-8'),
            'profile_id' => $row['profile_id'] === null ? null : (int) $row['profile_id'],
            'locked' => (int) ($row['lock_profile'] ?? 0) !== 0,
            'winner' => $row['winner'] === null || (int) $row['winner'] === 0 ? null : (int) $row['winner'],
            'draft_match' => (int) $row['draft_match'] === 1,
        ], $rows);
    }

    /**
     * The registration inputs of each known NPC, from one of its actor rows (see the class comment).
     *
     * @return array{sql: string}
     */
    private function actorInputs(): array
    {
        $creation = $this->connection->createSchemaManager()->tablesExist(['core_character_creation'])
            ? ' AND NOT EXISTS (SELECT 1 FROM core_character_creation c WHERE c.character_id = x.character_id)'
            : '';

        return ['sql' => 'SELECT x.character_id, x.race, x.gender, x.actor_class, '
            . "CASE WHEN x.plugin = '' THEN x.template_plugin ELSE x.base_plugin END AS plugin, "
            . "CASE WHEN x.plugin = '' THEN x.template_formid ELSE x.base_formid END AS formid "
            . 'FROM core_npc_actor x WHERE NOT EXISTS (SELECT 1 FROM core_npc_actor y WHERE y.character_id = x.character_id '
            . 'AND (y.plugin < x.plugin OR (y.plugin = x.plugin AND y.refid < x.refid)))' . $creation];
    }

    /**
     * Finds the stored factions each rule's faction text names, compared the way registration compares it.
     *
     * @param array<int, string> $texts Rule ID => faction text.
     * @return array<int, list<int>>
     */
    private function factionIds(array $texts): array
    {
        if ($texts === []) {
            return [];
        }
        $wanted = array_map(mb_strtolower(...), $texts);
        $found = [];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, plugin, local_formid, game_name, is_vendor, custom_name, custom_description, visibility FROM core_faction'
        );
        foreach ($rows as $row) {
            $keys = [
                mb_strtolower(FactionCatalog::key((string) $row['plugin'], (string) $row['local_formid'])),
                mb_strtolower((string) $row['game_name']),
                mb_strtolower(FactionCatalog::describe($row)['label']),
            ];
            foreach ($wanted as $ruleId => $text) {
                if ($text !== '' && in_array($text, $keys, true)) {
                    $found[$ruleId][] = (int) $row['id'];
                }
            }
        }

        return $found;
    }
}
