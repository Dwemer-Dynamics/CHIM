<?php

/**
 * Gives the distro assistant its conversations, turns, messages, audit log and database tools.
 *
 * A thin business facade over AssistantDAO, so managers never call the DAO directly. Bounds:
 * at most MAX_CONVERSATIONS unarchived conversations per surface (older ones are archived, never
 * deleted) and history reads of at most a few hundred messages.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\AssistantDAO;

final class AssistantStore
{
    public const MAX_CONVERSATIONS = 200;

    /**
     * Creates a conversation and archives the oldest ones beyond the bound.
     *
     * @return array<string, mixed>
     */
    public static function startConversation(string $surface, ?string $playthroughId): array
    {
        $row = AssistantDAO::createConversation(self::uuid(), $surface, $playthroughId, '');
        if (AssistantDAO::countConversations($surface) > self::MAX_CONVERSATIONS) {
            AssistantDAO::archiveBeyond($surface, self::MAX_CONVERSATIONS);
        }

        return $row;
    }

    /**
     * Returns a conversation, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function conversation(string $id): ?array
    {
        return AssistantDAO::conversation($id);
    }

    /**
     * Returns the playthrough's current game conversation, creating it when there is none.
     *
     * @return array<string, mixed>
     */
    public static function gameConversation(string $playthroughId): array
    {
        return AssistantDAO::latestGameConversation($playthroughId) ?? self::startConversation('game', $playthroughId);
    }

    /**
     * Lists the newest conversations of a surface.
     *
     * @return list<array<string, mixed>>
     */
    public static function conversations(string $surface, int $limit = 30): array
    {
        return AssistantDAO::conversations($surface, $limit);
    }

    /**
     * Archives a conversation; its history stays stored.
     */
    public static function archive(string $id): bool
    {
        return AssistantDAO::archiveConversation($id);
    }

    /**
     * Sets the first title and touches the conversation.
     */
    public static function touch(string $conversationId, ?string $title = null): void
    {
        AssistantDAO::touchConversation($conversationId, $title);
    }

    /**
     * Starts a queued turn and returns its id.
     */
    public static function startTurn(string $conversationId, string $source, ?string $operationId = null, ?string $sessionId = null): string
    {
        $id = self::uuid();
        AssistantDAO::createTurn($id, $conversationId, $source, $operationId, $sessionId);

        return $id;
    }

    /**
     * Returns a turn, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function turn(string $id): ?array
    {
        return AssistantDAO::turn($id);
    }

    /**
     * Returns the turn of a game operation, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function turnByOperation(string $operationId): ?array
    {
        return AssistantDAO::turnByOperation($operationId);
    }

    /**
     * Returns the turn that runs as a DwemerDistro Core request, with its data decoded, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function turnByCoreRequest(string $coreRequestId): ?array
    {
        return self::decodeData(AssistantDAO::turnByCoreRequest($coreRequestId));
    }

    /**
     * Lists the open DwemerDistro-answered turns, oldest first, with their data decoded.
     *
     * @return list<array<string, mixed>>
     */
    public static function distroTurns(int $limit = 20): array
    {
        return array_map(static fn (array $row): array => self::decodeData($row), AssistantDAO::distroTurns($limit));
    }

    /**
     * Stores a turn's DwemerDistro link data and, once known, its Core request id.
     *
     * @param array<string, mixed> $data
     */
    public static function saveTurnData(string $turnId, array $data, ?string $coreRequestId = null): void
    {
        AssistantDAO::saveTurnData($turnId, $data, $coreRequestId);
    }

    /**
     * Changes a turn's data under a row lock; $change gets the current data and returns the new data.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     */
    public static function changeTurnData(string $turnId, \Closure $change): void
    {
        AssistantDAO::changeTurnData($turnId, $change);
    }

    /**
     * Records the DwemerDistro Core conversation a conversation continues in.
     */
    public static function setCoreConversation(string $conversationId, string $coreConversationId): void
    {
        AssistantDAO::setCoreConversation($conversationId, $coreConversationId);
    }

    /**
     * Decodes a turn row's JSON data into an array (empty when absent).
     *
     * @param array<string, mixed>|null $row
     * @return ($row is null ? null : array<string, mixed>)
     */
    private static function decodeData(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $data = is_string($row['data'] ?? null) ? json_decode($row['data'], true) : null;
        $row['data'] = is_array($data) ? $data : [];

        return $row;
    }

    /**
     * Moves a turn between states under compare-and-swap.
     *
     * @param list<string> $from
     */
    public static function moveTurn(string $id, array $from, string $to, ?string $error = null): bool
    {
        return AssistantDAO::moveTurn($id, $from, $to, $error);
    }

    /**
     * Returns the conversation's newest open turn, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function openTurn(string $conversationId): ?array
    {
        return AssistantDAO::openTurn($conversationId);
    }

    /**
     * Returns whether the conversation is busy with an earlier turn.
     */
    public static function hasOpenTurn(string $conversationId): bool
    {
        return AssistantDAO::hasOpenTurn($conversationId);
    }

    /**
     * Counts recent turns of a surface, for rate limits.
     */
    public static function recentTurns(string $surface, int $seconds): int
    {
        return AssistantDAO::recentTurns($surface, $seconds);
    }

    /**
     * Appends a message and returns its id.
     *
     * @param array<string, mixed>|null $data
     */
    public static function addMessage(string $conversationId, ?string $turnId, string $role, string $text, ?array $data = null): int
    {
        return AssistantDAO::addMessage($conversationId, $turnId, $role, mb_substr($text, 0, 16000, 'UTF-8'), $data);
    }

    /**
     * Lists messages after an id.
     *
     * @return list<array<string, mixed>>
     */
    public static function messages(string $conversationId, int $after = 0, int $limit = 300): array
    {
        return AssistantDAO::messages($conversationId, $after, $limit);
    }

    /**
     * Returns the last user and assistant lines, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function recentDialogue(string $conversationId, int $limit): array
    {
        return AssistantDAO::recentDialogue($conversationId, $limit);
    }

    /**
     * Runs one read-only query for the assistant and returns at most $maxRows rows.
     *
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, more: bool}
     */
    public static function readQuery(string $sql, int $maxRows, int $timeoutSeconds): array
    {
        return AssistantDAO::readQuery($sql, $maxRows, $timeoutSeconds);
    }

    /** Yields a read-only report with its column headings first. */
    public static function exportRows(string $sql, int $timeoutSeconds): \Generator
    {
        return AssistantDAO::exportRows($sql, $timeoutSeconds);
    }

    /**
     * Runs one data change for the assistant, commits it and returns the affected row count.
     */
    public static function writeQuery(string $sql, int $timeoutSeconds): int
    {
        return AssistantDAO::writeQuery($sql, $timeoutSeconds);
    }

    /**
     * Lists the database tables with their column counts.
     *
     * @return list<array<string, mixed>>
     */
    public static function schemaTables(): array
    {
        return AssistantDAO::schemaTables();
    }

    /**
     * Lists the columns of one database table.
     *
     * @return list<array<string, mixed>>
     */
    public static function schemaColumns(string $table): array
    {
        return AssistantDAO::schemaColumns($table);
    }

    /**
     * Appends an audit row; values are bounded here.
     *
     * @param array<string, string|null> $row
     */
    public static function audit(string $surface, string $actor, string $event, array $row = []): void
    {
        $clip = static fn (?string $value, int $max): ?string => $value === null ? null : mb_substr($value, 0, $max, 'UTF-8');
        AssistantDAO::audit([
            'surface' => $surface,
            'actor' => $clip($actor, 80) ?: 'local',
            'event' => $clip($event, 40),
            'kind' => $clip($row['kind'] ?? null, 40),
            'target' => $clip($row['target'] ?? null, 120),
            'outcome' => $clip($row['outcome'] ?? null, 40),
        ]);
    }

    /**
     * Lists the newest audit rows.
     *
     * @return list<array<string, mixed>>
     */
    public static function auditRows(int $limit = 50): array
    {
        return AssistantDAO::auditRows($limit);
    }

    /**
     * Returns a new random version 4 UUID.
     */
    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20));
    }
}
