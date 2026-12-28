<?php

/** Changes an NPC's favorite flag when it still matches the value reviewed by the caller, or once when it joins the party. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Editor\EditError;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class NpcFavoriteDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** The single conditional UPDATE is the comparison and write; no read-then-write gap exists. */
    public static function set(int $id, bool $favorite, bool $expected): array
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Favorite writes must not be enclosed in another transaction.');
        }
        $changed = $connection->executeStatement('UPDATE core_npc SET npc_favorite = :favorite WHERE character_id = :id AND npc_favorite = :expected AND npc_favorite <> :favorite',
            ['favorite' => (int) $favorite, 'id' => $id, 'expected' => (int) $expected],
            ['favorite' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER, 'expected' => ParameterType::INTEGER]);
        if ($changed === 1) {
            return ['item' => ['character_id' => $id, 'npc_favorite' => (int) $favorite], 'changed' => true];
        }
        if ($changed !== 0) {
            throw new LogicException('Favorite update affected an unexpected number of NPCs.');
        }
        $actual = $connection->fetchOne('SELECT npc_favorite FROM core_npc WHERE character_id = ?', [$id]);
        if ($actual === false) {
            throw EditError::notFound('The NPC no longer exists.');
        }
        if ($favorite === $expected && $actual !== null && (string) $actual === (string) (int) $expected) {
            return ['item' => ['character_id' => $id, 'npc_favorite' => (int) $favorite], 'changed' => false];
        }
        throw EditError::conflict('The favorite flag changed or is not a supported flag value. Refresh the NPC list before trying again.');
    }

    /**
     * Favorites each NPC the first time it is seen in the party.
     *
     * party_favorited marks the NPC for good, so one the user un-stars later is never starred again.
     * Returns how many NPCs were newly marked.
     *
     * @param list<int> $ids
     */
    public static function favoriteNewPartyMembers(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return (int) (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection()->executeStatement(
            'UPDATE core_npc SET npc_favorite = 1, party_favorited = :marked WHERE character_id IN (:ids) AND party_favorited = :unmarked',
            ['marked' => true, 'unmarked' => false, 'ids' => $ids],
            ['marked' => ParameterType::BOOLEAN, 'unmarked' => ParameterType::BOOLEAN, 'ids' => ArrayParameterType::INTEGER]
        );
    }
}
