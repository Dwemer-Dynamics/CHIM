<?php

/** Validates the fields and combined matchers of an automatic NPC profile rule. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Editor;

use Chim\Core\DbManager\Dao\NpcProfileRuleDAO;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final class NpcProfileRuleValues
{
    /** Cleans a single field after the edit API has checked its type. */
    public static function normalize(string $column, mixed $value): mixed
    {
        if ($column === 'priority' && ($value < -2147483648 || $value > 2147483647)) {
            throw EditError::invalid('Priority must fit in a signed 32-bit integer.');
        }
        if ($value === null || !is_string($value)) {
            return $value;
        }
        $value = trim($value);
        if ($column === 'label') {
            if ($value === '') {
                throw EditError::invalid('Give the rule a name.');
            }

            return $value;
        }
        if ($value === '') {
            return null;
        }
        if ($column === 'gender') {
            $value = strtolower($value);
            if (!in_array($value, ['female', 'male'], true)) {
                throw EditError::invalid('Gender must be female or male.');
            }
        }
        if ($column === 'plugin') {
            $value = LoadOrderSynchronizer::canonicalName($value);
            if (str_contains($value, '/') || str_contains($value, '\\')
                || preg_match('/^.+\.(esm|esp|esl)$/D', $value) !== 1) {
                throw EditError::invalid('Use the base or template plugin filename ending in .esm, .esp or .esl.');
            }
        }
        // A faction given as "plugin|FormID" (or with a colon) is stored in the one form registration compares.
        if ($column === 'faction' && preg_match('/\A(.+\.(?:esm|esp|esl))\s*[|:]\s*([0-9a-f]{1,8})\z/iu', $value, $form) === 1) {
            if (hexdec($form[2]) > 0xFFFFFF) {
                throw EditError::invalid('Enter the faction FormID without its load-order prefix.');
            }
            $value = LoadOrderSynchronizer::canonicalName($form[1]) . '|' . str_pad(strtoupper($form[2]), 8, '0', STR_PAD_LEFT);
        }
        if ($column === 'local_formid') {
            if (preg_match('/^[0-9a-f]{1,8}$/iD', $value) !== 1 || hexdec($value) > 0xFFFFFF) {
                throw EditError::invalid('Enter a hexadecimal local FormID without its load-order prefix.');
            }
            $value = str_pad(strtoupper($value), 8, '0', STR_PAD_LEFT);
        }

        return $value;
    }

    /** Checks the effective fields together, including unchanged values on a partial edit. */
    public static function checkMatchers(array $rule): void
    {
        if ($rule['local_formid'] !== null && $rule['plugin'] === null) {
            throw EditError::invalid('Choose the base or template plugin when entering a local FormID.');
        }
        if ($rule['race'] === null && $rule['gender'] === null && $rule['actor_class'] === null && $rule['plugin'] === null
            && ($rule['faction'] ?? null) === null) {
            throw EditError::invalid('Enter at least one match condition.');
        }
    }

    /** Validates a profile selected for a new rule or explicitly changed by the editor. */
    public static function checkTarget(Connection $connection, ?int $profileId): void
    {
        if ($profileId === null || $profileId < 1 || $profileId > 2147483647) {
            throw EditError::invalid('Choose an existing NPC profile.');
        }
        $row = $connection->fetchAssociative('SELECT settings_role FROM core_profiles WHERE id = ?', [$profileId]);
        if ($row === false) {
            throw EditError::conflict('The selected NPC profile no longer exists.');
        }
        // The NPC defaults profile applies to every NPC already; a rule cannot assign it.
        if ($row['settings_role'] !== null) {
            throw EditError::invalid('Choose an existing NPC profile.');
        }
    }

    /** Serializes the count and insert inside the rule creation transaction. */
    public static function checkCreateCapacity(Connection $connection): void
    {
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $connection->executeStatement("SELECT pg_advisory_xact_lock(hashtext('chim.npc-profile-rule'), 0)");
        }
        if ((int) $connection->fetchOne('SELECT COUNT(*) FROM core_npc_profile_rule') >= NpcProfileRuleDAO::MAX_RULES) {
            throw EditError::conflict('The limit is ' . NpcProfileRuleDAO::MAX_RULES . ' NPC profile rules. Delete a rule before adding another.');
        }
    }
}
