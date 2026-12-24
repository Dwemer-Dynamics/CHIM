<?php

/**
 * Reads and writes core_narrator_npc_action, the ledger of the narrator's NPC actions, and finds the registered NPCs
 * a player's line may name.
 *
 * One row is one applied narrator_teleport_npc (written when its applied receipt is recorded) or one character
 * narrator_spawn_npc made (written when the profile is created, before the game places it). The rows are the caps'
 * counts, the per-NPC cooldown and the provenance of a narrator-made NPC: which narrator, from which idea, when.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class NarratorNpcActionDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Returns the shared database connection.
     */
    public static function connection(): Connection
    {
        return self::entityManager()->getConnection();
    }

    /**
     * Registered NPCs with exactly one actor link, not stored as essential, whose name contains one of $words.
     *
     * At most $limit rows, ordered by character. The caller keeps only the ones its line really names.
     *
     * @param list<string> $words Lower-case words of at least three letters.
     * @return list<array{character_id: int, name: string, plugin: string, refid: string}>
     */
    public static function namedActors(array $words, int $limit): array
    {
        $words = array_values(array_slice(array_unique($words), 0, 12));
        if ($words === []) {
            return [];
        }
        $patterns = array_map(static fn (string $word): string => '%' . addcslashes($word, '%_\\') . '%', $words);
        $rows = self::connection()->fetchAllAssociative(
            'SELECT n.character_id, n.canonical_name, MIN(a.plugin) AS plugin, MIN(a.refid) AS refid FROM core_npc n '
            . 'JOIN core_npc_actor a ON a.character_id = n.character_id '
            . 'WHERE (' . implode(' OR ', array_fill(0, count($patterns), 'LOWER(n.canonical_name) LIKE ?')) . ') '
            . 'GROUP BY n.character_id, n.canonical_name '
            // One actor link only, and never one the game reported essential.
            . 'HAVING COUNT(*) = 1 AND BOOL_OR(a.is_essential IS TRUE) = FALSE '
            . 'ORDER BY n.character_id LIMIT ' . max(1, min(64, $limit)),
            $patterns
        );

        return array_map(static fn (array $row): array => [
            'character_id' => (int) $row['character_id'],
            'name' => (string) $row['canonical_name'],
            'plugin' => (string) $row['plugin'],
            'refid' => (string) $row['refid'],
        ], $rows);
    }

    /**
     * Counts one action's rows of a playthrough: all of them, and those written at or after $since.
     *
     * @return array{total: int, since: int}
     */
    public static function counts(string $playthroughId, string $action, string $since): array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT COUNT(*) AS total, COUNT(*) FILTER (WHERE created_at >= CAST(? AS timestamptz)) AS since '
            . 'FROM core_narrator_npc_action WHERE playthrough_id = ? AND action = ?',
            [$since, $playthroughId, $action]
        );

        return ['total' => (int) ($row['total'] ?? 0), 'since' => (int) ($row['since'] ?? 0)];
    }

    /**
     * Counts the narrator-made NPCs of a playthrough that are still placed: linked to an actor and active.
     *
     * A save loaded from before a spawn deactivates that NPC (SaveState), so it no longer counts.
     */
    public static function activeSpawns(string $playthroughId, string $action): int
    {
        return (int) self::connection()->fetchOne(
            'SELECT COUNT(*) FROM core_narrator_npc_action s JOIN core_npc n ON n.character_id = s.character_id '
            . "WHERE s.playthrough_id = ? AND s.action = ? AND (n.metadata->>'active') = 'true' "
            . 'AND EXISTS (SELECT 1 FROM core_npc_actor a WHERE a.character_id = s.character_id)',
            [$playthroughId, $action]
        );
    }

    /**
     * The characters one action touched in a playthrough at or after $since.
     *
     * @return list<int>
     */
    public static function charactersSince(string $playthroughId, string $action, string $since): array
    {
        return array_map('intval', self::connection()->fetchFirstColumn(
            'SELECT DISTINCT character_id FROM core_narrator_npc_action '
            . 'WHERE playthrough_id = ? AND action = ? AND created_at >= CAST(? AS timestamptz)',
            [$playthroughId, $action, $since]
        ));
    }

    /**
     * The character a narrator.action message already made or moved, or null when it has no row.
     */
    public static function characterOf(int $messageId): ?int
    {
        $found = self::connection()->fetchOne(
            'SELECT character_id FROM core_narrator_npc_action WHERE action_message_id = ?',
            [$messageId]
        );

        return $found === false ? null : (int) $found;
    }

    /**
     * Writes one row. A second row for the same message is ignored; true when this call wrote it.
     */
    public static function record(
        string $playthroughId,
        string $action,
        int $messageId,
        int $characterId,
        string $narratorId,
        string $narratorName,
        ?string $idea
    ): bool {
        return self::connection()->executeStatement(
            'INSERT INTO core_narrator_npc_action '
            . '(playthrough_id, action, action_message_id, character_id, narrator_id, narrator_name, idea) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT (action_message_id) DO NOTHING',
            [$playthroughId, $action, $messageId, $characterId, $narratorId, $narratorName, $idea]
        ) === 1;
    }

    /**
     * Returns the configured EntityManager.
     */
    private static function entityManager(): EntityManagerInterface
    {
        if (self::$entityManager === null) {
            throw new LogicException('NarratorNpcActionDAO::configure() must be called before the DAO is used.');
        }

        return self::$entityManager;
    }
}
