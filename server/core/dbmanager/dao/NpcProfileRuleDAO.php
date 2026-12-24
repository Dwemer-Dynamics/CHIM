<?php

/** Chooses the first valid profile for a newly registered NPC. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final class NpcProfileRuleDAO
{
    public const MAX_RULES = 128;

    /**
     * Supplies the profile expression and parameters for the NPC INSERT. The selected
     * profile stays valid through that INSERT, even if another request is deleting profiles.
     * A rule's faction matches when it names, ignoring case, one of the NPC's faction keys:
     * a "plugin|local_formid", a game name or a shown name.
     *
     * @param list<string> $factionKeys Lowercase.
     * @return array{string, array<string, string|list<string>|null>, array<string, ArrayParameterType>}
     */
    public static function selection(
        Connection $connection,
        ?string $race,
        ?string $gender,
        ?string $actorClass,
        ?string $plugin,
        ?string $localFormid,
        array $factionKeys = []
    ): array {
        if ($race === null && $gender === null && $actorClass === null && $plugin === null && $factionKeys === []) {
            return ['NULL', [], []];
        }

        $query = 'SELECT p.id FROM core_npc_profile_rule r JOIN core_profiles p ON p.id = r.profile_id WHERE r.enabled AND '
            . self::matches(':ruleRace', ':ruleGender', ':ruleClass', ':rulePlugin', ':ruleFormid', 'LOWER(r.faction) IN (:ruleFactions)')
            . ' ORDER BY r.priority DESC, r.id ASC LIMIT 1';
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $query .= ' FOR KEY SHARE OF p';
        }

        return ['(' . $query . ')', [
            'ruleRace' => $race,
            'ruleGender' => $gender,
            'ruleClass' => $actorClass,
            'rulePlugin' => $plugin,
            'ruleFormid' => $localFormid,
            // An empty list cannot be bound; no rule's faction is the empty text.
            'ruleFactions' => $factionKeys === [] ? [''] : $factionKeys,
        ], ['ruleFactions' => ArrayParameterType::STRING]];
    }

    /**
     * The conditions a rule (alias r) puts on one NPC, given the SQL expressions of that NPC's registration inputs.
     * selection() and the Assignment rules preview (NpcProfileRuleLadder) both use it, so they cannot drift apart.
     * $faction is the condition that holds when r.faction names one of the NPC's factions.
     */
    public static function matches(string $race, string $gender, string $actorClass, string $plugin, string $formid, string $faction): string
    {
        return 'COALESCE(r.race, r.gender, r.actor_class, r.plugin, r.faction) IS NOT NULL'
            . " AND (r.race IS NULL OR LOWER(r.race) = LOWER(TRIM({$race})))"
            . " AND (r.gender IS NULL OR r.gender = LOWER(TRIM({$gender})))"
            . " AND (r.actor_class IS NULL OR LOWER(r.actor_class) = LOWER(TRIM({$actorClass})))"
            . " AND (r.plugin IS NULL OR r.plugin = {$plugin})"
            . " AND (r.local_formid IS NULL OR r.local_formid = {$formid})"
            . " AND (r.faction IS NULL OR {$faction})";
    }
}
