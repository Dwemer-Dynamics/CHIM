<?php

/**
 * Reads and writes NPC point-of-view scans (core_npc_perception), one newest row per NPC and playthrough.
 *
 * Plain SQL through DBAL; values come checked from the NpcPerception system entity.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use LogicException;

final class NpcPerceptionDAO
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

    private static ?self $instance = null;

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
     * Stores a scan unless a newer one (later game time) is already stored; tells whether it was stored.
     *
     * @param list<array<string, mixed>> $tags
     * @throws JsonException
     */
    public static function save(string $playthroughId, int $characterId, string $sessionId, int $gamets, ?string $cell, array $tags, DateTimeImmutable $now): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_npc_perception (playthrough_id, character_id, session_id, gamets, cell, tags, scanned_at) '
            . 'VALUES (:playthrough, :character, :session, :gamets, :cell, CAST(:tags AS JSONB), :now) '
            . 'ON CONFLICT (playthrough_id, character_id) DO UPDATE SET session_id = excluded.session_id, gamets = excluded.gamets, '
            . 'cell = excluded.cell, tags = excluded.tags, scanned_at = excluded.scanned_at '
            . 'WHERE core_npc_perception.session_id <> excluded.session_id OR core_npc_perception.gamets <= excluded.gamets',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'session' => $sessionId, 'gamets' => $gamets, 'cell' => $cell,
                'tags' => json_encode($tags, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'now' => self::format($now)],
            ['character' => ParameterType::INTEGER, 'gamets' => ParameterType::INTEGER]
        ) > 0;
    }

    /**
     * Returns one NPC's newest scan, or null.
     *
     * @return array{session_id: string, gamets: int, cell: ?string, tags: list<array<string, mixed>>, scanned_at: string, pov_text: ?string, pov_gamets: ?int, pov_image_id: ?string, noticed: array<string, int>}|null
     */
    public static function find(string $playthroughId, int $characterId): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT session_id, gamets, cell, tags, scanned_at, pov_text, pov_gamets, pov_image_id, noticed FROM core_npc_perception WHERE playthrough_id = :playthrough AND character_id = :character',
            ['playthrough' => $playthroughId, 'character' => $characterId],
            ['character' => ParameterType::INTEGER]
        );

        return $row === false ? null : self::row($row);
    }

    /**
     * Lists a playthrough's scans, newest first, with the NPCs' names.
     *
     * @return list<array<string, mixed>>
     */
    public static function listForPlaythrough(string $playthroughId, int $limit): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT p.character_id, n.canonical_name AS name, p.session_id, p.gamets, p.cell, p.tags, p.scanned_at, p.pov_text, p.pov_gamets, p.pov_image_id, p.noticed '
            . 'FROM core_npc_perception p LEFT JOIN core_npc n ON n.character_id = p.character_id '
            . 'WHERE p.playthrough_id = :playthrough ORDER BY p.scanned_at DESC LIMIT :limit',
            ['playthrough' => $playthroughId, 'limit' => $limit],
            ['limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => ['character_id' => (int) $row['character_id'], 'name' => $row['name']] + self::row($row), $rows);
    }

    /**
     * Stores the description of a point-of-view picture on the NPC's row, unless a later one is stored; tells whether it was stored.
     */
    public static function savePov(string $playthroughId, int $characterId, string $text, int $gamets, ?string $imageId, DateTimeImmutable $now): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'UPDATE core_npc_perception SET pov_text = :text, pov_gamets = :gamets, pov_described_at = :now, pov_image_id = :image '
            . 'WHERE playthrough_id = :playthrough AND character_id = :character AND (pov_gamets IS NULL OR pov_gamets <= :gamets)',
            ['text' => $text, 'gamets' => $gamets, 'now' => self::format($now), 'image' => $imageId, 'playthrough' => $playthroughId, 'character' => $characterId],
            ['gamets' => ParameterType::INTEGER, 'character' => ParameterType::INTEGER]
        ) > 0;
    }

    /**
     * Counts the point-of-view pictures described since $since, over every NPC.
     */
    public static function countPovSince(DateTimeImmutable $since): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'SELECT COUNT(*) FROM core_npc_perception WHERE pov_described_at >= :since',
            ['since' => self::format($since)]
        );
    }

    /**
     * Replaces the NPC's noticed-sightings map.
     *
     * @param array<string, int> $noticed
     * @throws JsonException
     */
    public static function saveNoticed(string $playthroughId, int $characterId, array $noticed): void
    {
        self::getInstance()->connection()->executeStatement(
            'UPDATE core_npc_perception SET noticed = CAST(:noticed AS JSONB) WHERE playthrough_id = :playthrough AND character_id = :character',
            ['noticed' => json_encode((object) $noticed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'playthrough' => $playthroughId, 'character' => $characterId],
            ['character' => ParameterType::INTEGER]
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array{session_id: string, gamets: int, cell: ?string, tags: list<array<string, mixed>>, scanned_at: string}
     */
    private static function row(array $row): array
    {
        $tags = is_string($row['tags']) ? json_decode($row['tags'], true) : $row['tags'];
        $noticed = is_string($row['noticed'] ?? null) ? json_decode($row['noticed'], true) : ($row['noticed'] ?? []);

        return [
            'session_id' => (string) $row['session_id'],
            'gamets' => (int) $row['gamets'],
            'cell' => $row['cell'] === null ? null : (string) $row['cell'],
            'tags' => is_array($tags) ? array_values($tags) : [],
            'scanned_at' => (string) $row['scanned_at'],
            'pov_text' => isset($row['pov_text']) ? (string) $row['pov_text'] : null,
            'pov_gamets' => isset($row['pov_gamets']) ? (int) $row['pov_gamets'] : null,
            'pov_image_id' => isset($row['pov_image_id']) ? (string) $row['pov_image_id'] : null,
            'noticed' => is_array($noticed) ? $noticed : [],
        ];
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
        return self::$instance ?? throw new LogicException('Database::boot() must be called before reading or writing NPC perception.');
    }
}
