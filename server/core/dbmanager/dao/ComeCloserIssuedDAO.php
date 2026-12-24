<?php

/**
 * Reads and writes core_come_closer_issued under the caller's transaction.
 *
 * One table holds each published direct action that uses this timeline.
 * The action column keeps come_closer, toast, follow_player and wait_here apart. Rows written before
 * that column existed are come_closer. Publication claims a row only while
 * it holds the playthrough dialogue lock (Playthrough::withActivePlaythrough
 * with serializeDialogue). Two publishers of the same playthrough then see
 * each other's row. The receipt table is not this ledger.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class ComeCloserIssuedDAO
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
     * Returns the newest issued gamets of this actor at or before $gamets, or null when none remains.
     *
     * A row after $gamets belongs to a future a save or load has not yet cut,
     * so it does not hold the actor. Another action's row does not hold this one.
     */
    public static function latestGamets(string $playthroughId, int $characterId, int $gamets, string $action): ?int
    {
        $issued = self::entityManager()->getConnection()->fetchOne(
            'SELECT gamets FROM core_come_closer_issued '
            . 'WHERE playthrough_id = :playthrough AND character_id = :character AND action = :action AND gamets <= :gamets '
            . 'ORDER BY gamets DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'action' => $action, 'gamets' => $gamets]
        );

        return $issued === false ? null : (int) $issued;
    }

    /**
     * Returns the newest gamets at or before $gamets for each named action.
     *
     * Actions with no remaining row are absent. One read covers the offered order holds.
     * A row after $gamets belongs to a future a save or load has not yet cut.
     * Another action's row is not returned under this action.
     *
     * @param list<string> $actions
     * @return array<string, int>
     */
    public static function latestGametsForActions(string $playthroughId, int $characterId, int $gamets, array $actions): array
    {
        if ($actions === []) {
            return [];
        }
        $rows = self::entityManager()->getConnection()->fetchAllAssociative(
            'SELECT DISTINCT ON (action) action, gamets FROM core_come_closer_issued '
            . 'WHERE playthrough_id = :playthrough AND character_id = :character AND gamets <= :gamets AND action IN (:actions) '
            . 'ORDER BY action, gamets DESC',
            [
                'playthrough' => $playthroughId,
                'character' => $characterId,
                'gamets' => $gamets,
                'actions' => array_values($actions),
            ],
            ['actions' => ArrayParameterType::STRING]
        );
        $issued = [];
        foreach ($rows as $row) {
            $action = $row['action'] ?? null;
            if (is_string($action)) {
                $issued[$action] = (int) $row['gamets'];
            }
        }

        return $issued;
    }

    /**
     * Records one published issue at the line's gamets for that action only.
     */
    public static function record(string $playthroughId, int $characterId, int $gamets, string $action): void
    {
        self::entityManager()->getConnection()->executeStatement(
            'INSERT INTO core_come_closer_issued (playthrough_id, character_id, gamets, action) '
            . 'VALUES (:playthrough, :character, :gamets, :action)',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'gamets' => $gamets, 'action' => $action]
        );
    }

    /**
     * Deletes the one issue recorded at exactly this gamets for this actor and action, if it is still there.
     *
     * A later claim of the same hold has a later gamets, so it stays.
     */
    public static function release(string $playthroughId, int $characterId, int $gamets, string $action): void
    {
        self::entityManager()->getConnection()->executeStatement(
            'DELETE FROM core_come_closer_issued WHERE issue_id = ('
            . 'SELECT issue_id FROM core_come_closer_issued '
            . 'WHERE playthrough_id = :playthrough AND character_id = :character AND action = :action AND gamets = :gamets '
            . 'ORDER BY issue_id DESC LIMIT 1)',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'gamets' => $gamets, 'action' => $action]
        );
    }

    /**
     * Deletes issues after a save or load point, for every action in this table. The row at that exact gamets stays, as a context event does.
     */
    public static function rewind(string $playthroughId, int $gamets): void
    {
        self::entityManager()->getConnection()->executeStatement(
            'DELETE FROM core_come_closer_issued WHERE playthrough_id = :playthrough AND gamets > :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
    }

    /**
     * Returns the shared EntityManager.
     */
    private static function entityManager(): EntityManagerInterface
    {
        if (self::$entityManager === null) {
            throw new LogicException('ComeCloserIssuedDAO::configure() must be called before the DAO is used.');
        }

        return self::$entityManager;
    }
}
