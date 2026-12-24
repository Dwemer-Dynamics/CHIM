<?php

/**
 * Stores and reads the memory recall audit: one row for every memory search of a dialogue request.
 *
 * MemoryManager writes a row when the prompt's memories are searched (phase "prompt") and when the reply is
 * searched again (phase "after_reply"). Auditing must never break a dialogue line: a storage error is written to
 * the application log and the line carries on unrecorded.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\MemoryRecallAuditDAO;
use Chim\Lib\Logger;
use Throwable;

final class MemoryRecallAudit
{
    public const PHASE_PROMPT = 'prompt';
    public const PHASE_AFTER_REPLY = 'after_reply';

    /** Memories were found and used. */
    public const OUTCOME_FOUND = 'found';
    /** The search ran and nothing qualified; the reason says why. */
    public const OUTCOME_NONE = 'none';
    /** The line did not search (MiniMe said NO_TRIGGER, or there was nothing to search with). */
    public const OUTCOME_SKIPPED = 'skipped';
    /** memory.recall.enabled is off. */
    public const OUTCOME_DISABLED = 'disabled';
    /** The search failed with an error. */
    public const OUTCOME_FAILED = 'failed';

    /** The longest stored query text and candidate excerpt, in characters. */
    public const MAX_QUERY_CHARS = 2000;
    public const MAX_EXCERPT_CHARS = 160;

    /**
     * Records one search; any storage error is logged and swallowed.
     *
     * @param array<string, mixed> $row The columns of core_memory_recall_audit except id and created_at.
     */
    public static function record(array $row): void
    {
        try {
            $row['query_text'] = mb_substr((string) $row['query_text'], 0, self::MAX_QUERY_CHARS);
            MemoryRecallAuditDAO::add($row);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'MemoryRecallAudit', 'Could not record the memory search: ' . $exception->getMessage());
        }
    }

    /**
     * Returns the searches of one dialogue request (its server request ID), oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function forRequest(string $requestId): array
    {
        return MemoryRecallAuditDAO::forRequest($requestId);
    }
}
