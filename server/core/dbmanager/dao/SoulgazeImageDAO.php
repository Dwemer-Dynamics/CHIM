<?php

/**
 * Reads and writes the Soulgaze gallery rows (core_soulgaze_image) and the NPC portrait links (core_npc.portrait_image_id).
 *
 * Plain SQL through DBAL, like the stored looks, so a write never flushes other pending entity changes. Values come
 * checked from the Gallery manager; this class only stores them.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class SoulgazeImageDAO
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';
    private const COLUMNS = 'i.image_id, i.source, i.playthrough_id, i.subject_kind, i.subject_id, i.subject_name, i.location_name, '
        . 'i.gamets, i.mime, i.bytes, i.width, i.height, i.sha256, i.description, i.prompt, i.parent_image_id, i.created_at, i.updated_at';
    // NPCs (not objects) whose portrait is the game's own headshot and whose headshot has no styled-portrait row.
    // A user's upload, tool result or other chosen picture has another source, so it is never styled or covered.
    private const AUTO_PORTRAIT_SQL = "FROM core_npc n JOIN core_soulgaze_image i ON i.image_id = n.portrait_image_id AND i.source = 'portrait'
        WHERE n.metadata->>'kind' IS DISTINCT FROM 'object' AND (? = 0 OR n.npc_favorite = 1)
        AND NOT EXISTS (SELECT 1 FROM core_npc_styled_portrait s WHERE s.source_image_id = n.portrait_image_id)";

    private static ?self $instance = null;

    /** Return the selected picture without changing the saved character or touching diary state. */
    public static function playerPortrait(string $id): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            "SELECT player_portrait_override_id AS pinned, player_portrait_image_id AS generated,
                    player_portrait_signature AS signature, player_portrait_refresh AS refresh, active, character_name
             FROM core_playthrough WHERE playthrough_id = ?", [$id]
        );
        if (!$row) {
            return null;
        }
        $row['refresh'] = (bool) $row['refresh'];
        $row['active'] = (bool) $row['active'];
        $row['image_id'] = $row['pinned'] ?? $row['generated'] ?? '';
        if (!$row['generated']) {
            $row['signature'] = '';
        }
        return $row;
    }

    /** A manual choice takes precedence even if a new render is already on its way. */
    public static function choosePlayerPortrait(string $id, ?string $image, bool $refresh): bool
    {
        $db = self::getInstance()->connection();
        if ($refresh) {
            return $db->executeStatement('UPDATE core_playthrough SET player_portrait_refresh = TRUE
                WHERE playthrough_id = ? AND active', [$id]) === 1;
        }
        return $db->executeStatement('UPDATE core_playthrough SET player_portrait_override_id = ?
            WHERE playthrough_id = ?', [$image, $id]) === 1;
    }

    /** Publish only into the load that sent the still. Lock the row before reading its previous picture. */
    public static function publishPlayerPortrait(string $id, string $session, string $image, string $signature): ?array
    {
        return self::getInstance()->connection()->transactional(static function (Connection $db) use ($id, $session, $image, $signature) {
            $old = $db->fetchAssociative('SELECT player_portrait_image_id FROM core_playthrough
                WHERE active AND playthrough_id = ? AND companion_comment_session = ? FOR UPDATE', [$id, $session]);
            if (!$old) {
                return null;
            }
            $db->executeStatement('UPDATE core_playthrough SET player_portrait_image_id = ?,
                player_portrait_signature = ?, player_portrait_refresh = FALSE WHERE playthrough_id = ?', [$image, $signature, $id]);
            return $old;
        });
    }

    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Configures the shared DAO instance.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Stores one new row.
     *
     * @param array<string, mixed> $row Every column but created_at and updated_at.
     */
    public static function insert(array $row, DateTimeImmutable $now): void
    {
        $row['created_at'] = self::format($now);
        $row['updated_at'] = $row['created_at'];
        self::getInstance()->connection()->insert('core_soulgaze_image', $row);
    }

    /**
     * Returns one row with the NPCs that use it as their portrait, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $imageId): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT ' . self::COLUMNS . ' FROM core_soulgaze_image i WHERE i.image_id = :id',
            ['id' => $imageId]
        );
        if ($row === false) {
            return null;
        }

        return self::withPortraits([$row])[0];
    }

    /**
     * Lists rows newest first, with filters, and the total that matches.
     *
     * @param array{sources?: ?list<string>, media?: ?string, playthrough?: ?string, q?: ?string} $filters
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public static function list(array $filters, int $limit, int $offset): array
    {
        $where = ['TRUE'];
        $values = [];
        $types = [];
        if (($filters['sources'] ?? null) !== null) {
            $where[] = 'i.source IN (:sources)';
            $values['sources'] = $filters['sources'];
            $types['sources'] = ArrayParameterType::STRING;
        }
        if (($filters['media'] ?? null) === 'video') {
            $where[] = "i.mime = 'video/mp4'";
        } elseif (($filters['media'] ?? null) === 'image') {
            $where[] = "i.mime <> 'video/mp4'";
        }
        if (($filters['playthrough'] ?? null) !== null) {
            $where[] = "(i.playthrough_id = :playthrough OR i.playthrough_id = '')";
            $values['playthrough'] = $filters['playthrough'];
        }
        if (($filters['q'] ?? null) !== null) {
            $where[] = "(COALESCE(i.description, '') ILIKE :q OR COALESCE(i.subject_name, '') ILIKE :q OR COALESCE(i.location_name, '') ILIKE :q OR COALESCE(i.prompt, '') ILIKE :q)";
            $values['q'] = '%' . addcslashes((string) $filters['q'], '%_\\') . '%';
        }
        $sql = ' FROM core_soulgaze_image i WHERE ' . implode(' AND ', $where);
        $connection = self::getInstance()->connection();
        $total = (int) $connection->fetchOne('SELECT COUNT(*)' . $sql, $values, $types);
        $rows = $connection->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . $sql . ' ORDER BY i.created_at DESC, i.image_id LIMIT :limit OFFSET :offset',
            $values + ['limit' => $limit, 'offset' => $offset],
            $types + ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER]
        );

        return ['items' => self::withPortraits($rows), 'total' => $total];
    }

    /**
     * Replaces the description; tells whether the row exists.
     */
    public static function updateDescription(string $imageId, ?string $description, DateTimeImmutable $now): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'UPDATE core_soulgaze_image SET description = :description, updated_at = :now WHERE image_id = :id',
            ['description' => $description, 'now' => self::format($now), 'id' => $imageId]
        ) > 0;
    }

    /**
     * Deletes one row and clears every portrait that named it, in one transaction; returns the cleared NPC names.
     *
     * @return list<string>|null null when there was no such row.
     */
    public static function delete(string $imageId, bool $automaticOnly = false): ?array
    {
        $connection = self::getInstance()->connection();

        return $connection->transactional(static function (Connection $connection) use ($imageId, $automaticOnly): ?array {
            if ($connection->fetchOne('SELECT 1 FROM core_soulgaze_image WHERE image_id = :id FOR UPDATE', ['id' => $imageId]) === false) {
                return null;
            }
            // A replaced render can still be a chosen portrait, or an original for a gallery tool.
            if ($automaticOnly && $connection->fetchOne("SELECT 1 FROM core_soulgaze_image i WHERE i.image_id = :id AND
                (i.source <> 'player' OR i.description IS NOT NULL OR EXISTS (SELECT 1 FROM core_playthrough
                 WHERE player_portrait_override_id = :id OR player_portrait_image_id = :id)
                 OR EXISTS (SELECT 1 FROM core_npc WHERE portrait_image_id = :id)
                 OR EXISTS (SELECT 1 FROM core_soulgaze_image WHERE parent_image_id = :id))", ['id' => $imageId])) {
                return null;
            }
            $names = $connection->fetchFirstColumn(
                'UPDATE core_npc SET portrait_image_id = NULL WHERE portrait_image_id = :id RETURNING canonical_name',
                ['id' => $imageId]
            );
            $connection->executeStatement('UPDATE core_soulgaze_image SET parent_image_id = NULL WHERE parent_image_id = :id', ['id' => $imageId]);
            // A deleted styled copy keeps its row, so Auto NPC Portraits never styles that headshot again.
            $connection->executeStatement('UPDATE core_npc_styled_portrait SET styled_image_id = NULL WHERE styled_image_id = :id', ['id' => $imageId]);
            $connection->executeStatement('DELETE FROM core_npc_styled_portrait WHERE source_image_id = :id', ['id' => $imageId]);
            $connection->executeStatement('DELETE FROM core_soulgaze_image WHERE image_id = :id', ['id' => $imageId]);

            return array_map('strval', $names);
        });
    }

    /**
     * Points an NPC's portrait at an image (null clears it); tells whether the NPC exists.
     */
    public static function setPortrait(int $characterId, ?string $imageId): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'UPDATE core_npc SET portrait_image_id = :image WHERE character_id = :id',
            ['image' => $imageId, 'id' => $characterId]
        ) > 0;
    }

    /** Resolve by primary key on each display request. Only a portrait can point to a full figure. */
    public static function fullBodyFor(string $headshot): ?string
    {
        $id = self::getInstance()->connection()->fetchOne(
            "SELECT parent_image_id FROM core_soulgaze_image WHERE image_id = ? AND source = 'portrait'",
            [$headshot]
        );

        return is_string($id) ? $id : null;
    }

    /** Resolve the styled copy Auto NPC Portraits made of this headshot, if it still exists. */
    public static function styledFor(string $headshot): ?string
    {
        $id = self::getInstance()->connection()->fetchOne(
            'SELECT styled_image_id FROM core_npc_styled_portrait WHERE source_image_id = ?',
            [$headshot]
        );

        return is_string($id) ? $id : null;
    }

    /**
     * Returns NPCs whose portrait is still the game's headshot and was never styled: favourites first, newest headshot first.
     *
     * @return list<array{character_id: int, image_id: string, name: string}>
     */
    public static function autoPortraitCandidates(bool $favoritesOnly, int $limit): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT n.character_id, n.portrait_image_id AS image_id, n.canonical_name AS name ' . self::AUTO_PORTRAIT_SQL
            . ' ORDER BY n.npc_favorite DESC, i.created_at DESC LIMIT ' . max(1, $limit),
            [$favoritesOnly ? 1 : 0]
        );

        return array_map(static fn (array $row): array => [
            'character_id' => (int) $row['character_id'], 'image_id' => (string) $row['image_id'], 'name' => (string) $row['name'],
        ], $rows);
    }

    /** Counts the NPCs autoPortraitCandidates() would style, for the status line and the All NPCs warning. */
    public static function countAutoPortraitCandidates(bool $favoritesOnly): int
    {
        return (int) self::getInstance()->connection()->fetchOne('SELECT COUNT(*) ' . self::AUTO_PORTRAIT_SQL, [$favoritesOnly ? 1 : 0]);
    }

    /** Counts the styled portraits that still exist. */
    public static function countStyledPortraits(): int
    {
        return (int) self::getInstance()->connection()->fetchOne('SELECT COUNT(*) FROM core_npc_styled_portrait WHERE styled_image_id IS NOT NULL');
    }

    /**
     * Links a styled copy to its headshot only while the NPC still shows that headshot; tells whether it was linked.
     */
    public static function linkStyledPortrait(string $headshot, int $characterId, string $styled, string $style): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_npc_styled_portrait (source_image_id, character_id, styled_image_id, style)
             SELECT :headshot, :id, :styled, :style WHERE EXISTS
                (SELECT 1 FROM core_npc WHERE character_id = :id AND portrait_image_id = :headshot)
             ON CONFLICT (source_image_id) DO NOTHING',
            ['headshot' => $headshot, 'id' => $characterId, 'styled' => $styled, 'style' => $style]
        ) > 0;
    }

    /** A gallery user can select either member of the pair. Older and uploaded pictures stand alone. */
    public static function headshotFor(string $imageId): string
    {
        $id = self::getInstance()->connection()->fetchOne(
            "SELECT image_id FROM core_soulgaze_image WHERE source = 'portrait' AND parent_image_id = ? LIMIT 1",
            [$imageId]
        );

        return is_string($id) ? $id : $imageId;
    }

    /**
     * Returns the portrait image id of each given NPC that has one.
     *
     * @param list<int> $characterIds
     * @return array<int, string>
     */
    public static function portraitsOf(array $characterIds): array
    {
        if ($characterIds === []) {
            return [];
        }
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT character_id, portrait_image_id FROM core_npc WHERE character_id IN (:ids) AND portrait_image_id IS NOT NULL',
            ['ids' => $characterIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['character_id']] = (string) $row['portrait_image_id'];
        }

        return $map;
    }

    /**
     * Returns the number of rows and their total bytes.
     *
     * @return array{count: int, bytes: int}
     */
    public static function usage(): array
    {
        $row = self::getInstance()->connection()->fetchAssociative('SELECT COUNT(*) AS n, COALESCE(SUM(bytes), 0) AS b FROM core_soulgaze_image');

        return ['count' => (int) ($row['n'] ?? 0), 'bytes' => (int) ($row['b'] ?? 0)];
    }

    /**
     * Adds to each row the NPCs whose portrait it is.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function withPortraits(array $rows): array
    {
        $ids = array_map(static fn (array $row): string => (string) $row['image_id'], $rows);
        $byImage = [];
        if ($ids !== []) {
            foreach (self::getInstance()->connection()->fetchAllAssociative(
                'SELECT portrait_image_id, character_id, canonical_name FROM core_npc WHERE portrait_image_id IN (:ids) ORDER BY canonical_name',
                ['ids' => $ids],
                ['ids' => ArrayParameterType::STRING]
            ) as $npc) {
                $byImage[(string) $npc['portrait_image_id']][] = ['character_id' => (int) $npc['character_id'], 'name' => (string) $npc['canonical_name']];
            }
        }

        return array_map(static fn (array $row): array => $row + ['portrait_of' => $byImage[(string) $row['image_id']] ?? []], $rows);
    }

    private static function format(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException('Database::boot() must be called before reading or writing the Soulgaze gallery.');
    }
}
