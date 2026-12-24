<?php

/**
 * Reads and writes core_npc_profile_revision inside the caller's transaction.
 *
 * The table holds previous allowlisted NPC profiles only. It is not
 * core_npc_history, and nothing here copies a game save or restores one.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\System\NpcProfileRevision;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use JsonException;
use LogicException;

final class NpcProfileRevisionDAO
{
    /**
     * Returns the witness of the current profile: 0 when nothing previous is stored, otherwise the newest revision id.
     */
    public static function witness(Connection $connection, int $characterId): int
    {
        $witness = $connection->fetchOne(
            'SELECT COALESCE(MAX(revision_id), 0) FROM core_npc_profile_revision WHERE character_id = ?',
            [$characterId]
        );

        return (int) $witness;
    }

    /**
     * Returns retained previous profiles, newest first. The current profile is not a row.
     *
     * The query itself stops at the retention cap, so a list stays bounded even
     * when more rows are present. Callers that need this list to match the NPC
     * row hold that row for the witness read and this one.
     *
     * @return list<array{revision_id: int, created_at: string, profile: array<string, mixed>}>
     */
    public static function listPrevious(Connection $connection, int $characterId): array
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT revision_id, profile, created_at FROM core_npc_profile_revision '
            . 'WHERE character_id = ? ORDER BY revision_id DESC LIMIT ' . NpcProfileRevision::RETENTION,
            [$characterId]
        );
        $versions = [];
        foreach ($rows as $row) {
            $versions[] = [
                'revision_id' => (int) $row['revision_id'],
                'created_at' => self::createdAt($row['created_at']),
                'profile' => self::decode($row['profile']),
            ];
        }

        return $versions;
    }

    /**
     * Returns one previous profile of this NPC, or null when that revision is not theirs.
     *
     * @return array<string, mixed>|null
     */
    public static function previousProfile(Connection $connection, int $characterId, int $revisionId): ?array
    {
        $profile = $connection->fetchOne(
            'SELECT profile FROM core_npc_profile_revision WHERE revision_id = ? AND character_id = ?',
            [$revisionId, $characterId]
        );
        if ($profile === false) {
            return null;
        }

        return self::decode($profile);
    }

    /**
     * Inserts the previous profile and drops the oldest rows beyond the retention cap.
     *
     * The caller is already changing this NPC in a transaction and holds its row.
     *
     * @param array<string, mixed> $profile
     */
    public static function recordPrevious(Connection $connection, int $characterId, array $profile): void
    {
        if (!$connection->isTransactionActive()) {
            throw new LogicException('A profile version is written only inside the NPC edit transaction.');
        }
        NpcProfileRevision::checkedProfile($profile);
        $connection->executeStatement(
            'INSERT INTO core_npc_profile_revision (character_id, profile, created_at) VALUES (?, ?, ?)',
            [
                $characterId,
                json_encode($profile, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP'),
            ],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING]
        );
        // Keep the newest ids. The nested select is the oldest id that still fits, and older ids go.
        $connection->executeStatement(
            'DELETE FROM core_npc_profile_revision WHERE character_id = ? AND revision_id < ('
            . 'SELECT MIN(revision_id) FROM ('
            . 'SELECT revision_id FROM core_npc_profile_revision WHERE character_id = ? '
            . 'ORDER BY revision_id DESC LIMIT ' . NpcProfileRevision::RETENTION
            . ') AS kept)',
            [$characterId, $characterId],
            [ParameterType::INTEGER, ParameterType::INTEGER]
        );
    }

    /**
     * Turns a stored profile document into the allowlisted array.
     *
     * @return array<string, mixed>
     */
    private static function decode(mixed $profile): array
    {
        if (is_string($profile)) {
            try {
                $profile = json_decode($profile, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('This profile version cannot be restored.', 0, $exception);
            }
        }

        return NpcProfileRevision::checkedProfile($profile);
    }

    /**
     * Returns a stored timestamp as UTC text.
     */
    private static function createdAt(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.u\Z');
        }

        // A stored value with no zone was written as UTC. A value that names its zone keeps that instant.
        return (new DateTimeImmutable((string) $value, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.u\Z');
    }
}
