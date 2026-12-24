<?php

/**
 * Reads and writes core_npc_greeting under the caller's transaction.
 *
 * Admission holds the playthrough dialogue lock, so two greetings for the
 * same playthrough see each other's row. The cooldown anchor is the newest
 * retained direct player/NPC exchange or audible greeting at or before the
 * request, or the zero sentinel when neither exists.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class NpcGreetingDAO
{
    private const EXCLUDED_SOURCES = "'companion_comment', 'combat_bark', 'npc_greeting', 'npc_bored', 'quest_comment', 'plugin_comment'";

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Returns the newest cooldown anchor at or before $gamets, or null for the zero sentinel.
     *
     * A typed exchange counts only when a spoken player line and that NPC's
     * spoken reply share one server request and name each other as speaker
     * and listener. A menu exchange counts when two game-authored lines share
     * a chain and those same roles. Ambient, overheard, quest, bored,
     * companion and greeting lines are not exchanges. An audible greeting is
     * a played or interrupted row of this actor.
     *
     * @return array{key: string, gamets: int, gametm: int}|null
     */
    public static function latestAnchor(string $playthroughId, int $characterId, int $gamets): ?array
    {
        $excluded = self::EXCLUDED_SOURCES;
        $row = self::entityManager()->getConnection()->fetchAssociative(
            'WITH scope AS ('
            . 'SELECT CAST(:playthrough AS uuid) AS playthrough_id, CAST(:character AS integer) AS character_id, '
            . 'CAST(:gamets AS bigint) AS gamets'
            . '), exchanges AS ('
            . 'SELECT ' . self::pairAnchor('request:', 'request_id', 'dialogue', "AND p.dialogue_status = 'spoken' AND n.dialogue_status = 'spoken'")
            . ' UNION ALL '
            . 'SELECT ' . self::pairAnchor('menu:', 'chain_id', 'menu_dialogue', 'AND (p.dialogue_status IS NULL OR p.dialogue_status = \'spoken\') '
                . 'AND (n.dialogue_status IS NULL OR n.dialogue_status = \'spoken\') AND p.chain_id <> \'\'')
            . ' UNION ALL '
            . "SELECT 'greeting:' || g.request_id, g.gamets, g.gametm FROM core_npc_greeting g, scope s "
            . "WHERE g.playthrough_id = s.playthrough_id AND g.character_id = s.character_id "
            . "AND g.status IN ('played', 'interrupted') AND g.gamets <= s.gamets"
            . ') SELECT anchor_key, gamets, gametm FROM exchanges ORDER BY gamets DESC, gametm DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'gamets' => $gamets]
        );
        if ($row === false) {
            return null;
        }

        return [
            'key' => (string) $row['anchor_key'],
            'gamets' => (int) $row['gamets'],
            'gametm' => (int) $row['gametm'],
        ];
    }

    /**
     * Releases this actor's lease when its wall-clock time has passed or its queue request ended without playback.
     */
    public static function releaseRecoverable(string $playthroughId, int $characterId, DateTimeImmutable $now): void
    {
        self::entityManager()->getConnection()->executeStatement(
            'UPDATE core_npc_greeting g SET status = \'released\' '
            . 'WHERE g.playthrough_id = :playthrough AND g.character_id = :character AND g.status = \'leased\' '
            . 'AND (g.leased_until <= :now OR EXISTS ('
            . 'SELECT 1 FROM core_message_queue m WHERE m.request_id = g.request_id AND m.status IN (\'cancelled\', \'expired\')) '
            . 'OR NOT EXISTS (SELECT 1 FROM core_message_queue m WHERE m.request_id = g.request_id))',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'now' => $now],
            ['now' => PreciseDateTimeType::NAME]
        );
    }

    /**
     * Tells whether a kept greeting already owns this anchor.
     */
    public static function keptForAnchor(string $playthroughId, int $characterId, string $anchorKey): bool
    {
        return self::entityManager()->getConnection()->fetchOne(
            'SELECT 1 FROM core_npc_greeting WHERE playthrough_id = :playthrough AND character_id = :character '
            . 'AND anchor_key = :anchor AND status IN (\'played\', \'interrupted\') LIMIT 1',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'anchor' => $anchorKey]
        ) !== false;
    }

    /**
     * Tells whether a lease for this anchor is still inside its wall-clock time.
     */
    public static function leaseHeld(string $playthroughId, int $characterId, string $anchorKey, DateTimeImmutable $now): bool
    {
        return self::entityManager()->getConnection()->fetchOne(
            'SELECT 1 FROM core_npc_greeting WHERE playthrough_id = :playthrough AND character_id = :character '
            . 'AND anchor_key = :anchor AND status = \'leased\' AND leased_until > :now LIMIT 1',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'anchor' => $anchorKey, 'now' => $now],
            ['now' => PreciseDateTimeType::NAME]
        ) !== false;
    }

    /**
     * Stores the lease that owns one admitted queue request.
     */
    public static function lease(
        string $playthroughId,
        int $characterId,
        string $speakerRid,
        string $anchorKey,
        int $anchorGamets,
        int $gamets,
        int $gametm,
        string $requestId,
        string $sessionId,
        string $chainId,
        DateTimeImmutable $leasedUntil
    ): void {
        self::entityManager()->getConnection()->executeStatement(
            'INSERT INTO core_npc_greeting ('
            . 'playthrough_id, character_id, speaker_rid, anchor_key, anchor_gamets, gamets, gametm, '
            . 'request_id, session_id, chain_id, status, leased_until'
            . ') VALUES ('
            . ':playthrough, :character, :rid, :anchor, :anchor_gamets, :gamets, :gametm, '
            . ':request, :session, :chain, \'leased\', :leased_until)',
            [
                'playthrough' => $playthroughId,
                'character' => $characterId,
                'rid' => $speakerRid,
                'anchor' => $anchorKey,
                'anchor_gamets' => $anchorGamets,
                'gamets' => $gamets,
                'gametm' => $gametm,
                'request' => $requestId,
                'session' => $sessionId,
                'chain' => $chainId,
                'leased_until' => $leasedUntil,
            ],
            ['leased_until' => PreciseDateTimeType::NAME]
        );
    }

    /**
     * Returns the leased request for this playthrough, ready session and chain, or null.
     */
    public static function leasedRequest(string $playthroughId, string $sessionId, string $chainId): ?string
    {
        $requestId = self::entityManager()->getConnection()->fetchOne(
            'SELECT request_id FROM core_npc_greeting WHERE playthrough_id = :playthrough AND session_id = :session '
            . 'AND chain_id = :chain AND status = \'leased\' ORDER BY greeting_id DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'session' => $sessionId, 'chain' => $chainId]
        );

        return $requestId === false ? null : (string) $requestId;
    }

    /**
     * Releases one leased request. A played or interrupted row is left as it is.
     */
    public static function releaseRequest(string $requestId): void
    {
        self::entityManager()->getConnection()->executeStatement(
            'UPDATE core_npc_greeting SET status = \'released\' WHERE request_id = :request AND status = \'leased\'',
            ['request' => $requestId]
        );
    }

    /**
     * Releases every lease whose queue request was cancelled or expired, or no longer exists.
     */
    public static function releaseUnconfirmed(): void
    {
        self::entityManager()->getConnection()->executeStatement(
            'UPDATE core_npc_greeting g SET status = \'released\' WHERE g.status = \'leased\' AND ('
            . 'EXISTS (SELECT 1 FROM core_message_queue m WHERE m.request_id = g.request_id AND m.status IN (\'cancelled\', \'expired\')) '
            . 'OR NOT EXISTS (SELECT 1 FROM core_message_queue m WHERE m.request_id = g.request_id))'
        );
    }

    /**
     * Keeps a leased greeting when playback was heard, or releases it when playback never started.
     *
     * A row that is not the leased reservation of this request, playthrough and load is unchanged,
     * so a late receipt cannot confirm a newer reservation.
     */
    public static function applyReceipt(string $requestId, string $playthroughId, string $sessionId, string $playback): void
    {
        $status = match ($playback) {
            'spoken' => 'played',
            'interrupted' => 'interrupted',
            'skipped' => 'released',
            default => null,
        };
        if ($status === null) {
            return;
        }
        self::entityManager()->getConnection()->executeStatement(
            'UPDATE core_npc_greeting SET status = :status WHERE request_id = :request AND playthrough_id = :playthrough '
            . 'AND session_id = :session AND status = \'leased\'',
            [
                'status' => $status,
                'request' => $requestId,
                'playthrough' => $playthroughId,
                'session' => $sessionId,
            ]
        );
    }

    /**
     * Deletes greeting rows after a save or load point. The row at that exact game time stays.
     */
    public static function rewind(string $playthroughId, int $gamets): void
    {
        self::entityManager()->getConnection()->executeStatement(
            'DELETE FROM core_npc_greeting WHERE playthrough_id = :playthrough AND gamets > :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
    }

    /**
     * Deletes outstanding leases for a playthrough, including one saved before its receipt.
     */
    public static function dropLeases(string $playthroughId): void
    {
        self::entityManager()->getConnection()->executeStatement(
            'DELETE FROM core_npc_greeting WHERE playthrough_id = :playthrough AND status = \'leased\'',
            ['playthrough' => $playthroughId]
        );
    }

    /**
     * Returns one status for a request, or null when it has no greeting row.
     */
    public static function statusForRequest(string $requestId): ?string
    {
        $status = self::entityManager()->getConnection()->fetchOne(
            'SELECT status FROM core_npc_greeting WHERE request_id = :request ORDER BY greeting_id DESC LIMIT 1',
            ['request' => $requestId]
        );

        return $status === false ? null : (string) $status;
    }

    /**
     * Builds one SELECT of a direct exchange: $idColumn is request_id or chain_id.
     */
    private static function pairAnchor(string $prefix, string $idColumn, string $eventType, string $statusSql): string
    {
        $excluded = self::EXCLUDED_SOURCES;
        $source = "AND (e.payload->>'source' IS NULL OR e.payload->>'source' NOT IN ({$excluded}))";
        $playerSpeaker = "e.characters_present @> '[{\"player\": true, \"role\": \"speaker\"}]'::jsonb";
        $playerListener = "e.characters_present @> '[{\"player\": true, \"role\": \"listener\"}]'::jsonb";
        $npc = static fn (string $role): string => "e.characters_present @> jsonb_build_array(jsonb_build_object("
            . "'character_id', s.character_id, 'role', '{$role}'))";

        return "'{$prefix}' || p.{$idColumn} AS anchor_key, "
            . 'CASE WHEN n.gamets > p.gamets OR (n.gamets = p.gamets AND n.gametm >= p.gametm) THEN n.gamets ELSE p.gamets END AS gamets, '
            . 'CASE WHEN n.gamets > p.gamets OR (n.gamets = p.gamets AND n.gametm >= p.gametm) THEN n.gametm ELSE p.gametm END AS gametm '
            . 'FROM core_context_event p '
            . 'JOIN core_context_event n ON n.playthrough_id = p.playthrough_id AND n.' . $idColumn . ' = p.' . $idColumn . ' AND n.id <> p.id '
            . 'JOIN scope s ON p.playthrough_id = s.playthrough_id '
            . "WHERE p.event_type = '{$eventType}' AND n.event_type = '{$eventType}' {$statusSql} "
            . "AND p.{$idColumn} IS NOT NULL "
            . 'AND p.gamets <= s.gamets AND n.gamets <= s.gamets '
            . 'AND ' . str_replace('e.', 'p.', $playerSpeaker) . ' AND ' . str_replace('e.', 'p.', $npc('listener')) . ' '
            . 'AND ' . str_replace('e.', 'n.', $playerListener) . ' AND ' . str_replace('e.', 'n.', $npc('speaker')) . ' '
            . str_replace('e.', 'p.', $source) . ' ' . str_replace('e.', 'n.', $source);
    }

    /**
     * Returns the shared EntityManager.
     */
    private static function entityManager(): EntityManagerInterface
    {
        if (self::$entityManager === null) {
            throw new LogicException('NpcGreetingDAO::configure() must be called before the DAO is used.');
        }

        return self::$entityManager;
    }
}
