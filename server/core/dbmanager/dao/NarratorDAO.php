<?php

/** Reads and appends narrator branch data inside the active-playthrough transaction. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;

final class NarratorDAO
{
    // How long a kept generation claim refuses its operation before it is pruned.
    private const CLAIM_RETENTION = '1 day';

    public function __construct(private readonly Connection $db, private readonly string $playthrough)
    {
    }

    public function manifest(string $token): ?array
    {
        $json = $this->db->fetchOne(
            'SELECT manifest FROM core_narrator_checkpoint WHERE playthrough_id = ? AND token = ?',
            [$this->playthrough, $token]
        );

        return $json === false ? null : json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    }

    public function operation(string $operation): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT token, parent_token, session_id, action, input_digest, manifest FROM core_narrator_checkpoint WHERE playthrough_id = ? AND operation_id = ?',
            [$this->playthrough, $operation]
        );

        if ($row === false) {
            return null;
        }

        $row['manifest'] = json_decode($row['manifest'], true, 16, JSON_THROW_ON_ERROR);

        return $row;
    }

    /**
     * Reserve one provider attempt per operation, including retries after a lost response.
     *
     * $session is the load that asks, so a cancel can be matched to it. Claims older than CLAIM_RETENTION that were
     * kept to refuse a retry are pruned first; by then the game has long stopped asking for that operation.
     */
    public function claimGeneration(string $operation, ?string $session = null): bool
    {
        $this->db->executeStatement(
            'DELETE FROM core_narrator_generation WHERE playthrough_id = ? AND claimed_at < NOW() - CAST(? AS INTERVAL)',
            [$this->playthrough, self::CLAIM_RETENTION]
        );

        return $this->db->executeStatement(
            'INSERT INTO core_narrator_generation (playthrough_id, operation_id, session_id) VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
            [$this->playthrough, $operation, $session]
        ) === 1;
    }

    public function generationClaimed(string $operation): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM core_narrator_generation WHERE playthrough_id = ? AND operation_id = ?',
            [$this->playthrough, $operation]
        ) !== false;
    }

    /** Releases a claim; a cancelled claim stays, so the operation is still refused and never committed. */
    public function releaseGeneration(string $operation): void
    {
        $this->db->executeStatement(
            'DELETE FROM core_narrator_generation WHERE playthrough_id = ? AND operation_id = ? AND NOT cancelled',
            [$this->playthrough, $operation]
        );
    }

    /**
     * Marks the claim of this load's operation cancelled; repeating it is true. Without a claim, $current (the session is
     * the playthrough's current load) stores one already cancelled, so a later claim of the operation fails; otherwise,
     * and for a claim another load took, the answer is false.
     */
    public function cancelGeneration(string $operation, string $session, bool $current = false): bool
    {
        if (!$current) {
            return $this->db->executeStatement(
                'UPDATE core_narrator_generation SET cancelled = TRUE WHERE playthrough_id = ? AND operation_id = ? AND session_id = ?',
                [$this->playthrough, $operation, $session]
            ) === 1;
        }

        return $this->db->executeStatement(
            'INSERT INTO core_narrator_generation (playthrough_id, operation_id, session_id, cancelled) VALUES (?, ?, ?, TRUE) '
            . 'ON CONFLICT (playthrough_id, operation_id) DO UPDATE SET cancelled = TRUE '
            . 'WHERE core_narrator_generation.session_id = EXCLUDED.session_id',
            [$this->playthrough, $operation, $session]
        ) === 1;
    }

    /** The parent token of a stored checkpoint (null for a first child), or false when the token is unknown. */
    public function checkpointParent(string $token): string|false|null
    {
        $row = $this->db->fetchAssociative(
            'SELECT parent_token FROM core_narrator_checkpoint WHERE playthrough_id = ? AND token = ?',
            [$this->playthrough, $token]
        );

        return $row === false ? false : $row['parent_token'];
    }

    /** Whether the operation's claim was cancelled. */
    public function generationCancelled(string $operation): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM core_narrator_generation WHERE playthrough_id = ? AND operation_id = ? AND cancelled',
            [$this->playthrough, $operation]
        ) !== false;
    }

    public function appendManifest(string $token, ?string $parent, string $operation, string $session, string $action, string $digest, array $manifest): void
    {
        $this->db->insert('core_narrator_checkpoint', [
            'playthrough_id' => $this->playthrough,
            'token' => $token,
            'parent_token' => $parent,
            'operation_id' => $operation,
            'session_id' => $session,
            'action' => $action,
            'input_digest' => $digest,
            'manifest' => json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function definition(string $narrator, string $definition): ?array
    {
        $json = $this->db->fetchOne(
            'SELECT settings FROM core_narrator_definition WHERE playthrough_id = ? AND narrator_id = ? AND definition_id = ?',
            [$this->playthrough, $narrator, $definition]
        );

        return $json === false ? null : json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    }

    public function appendDefinition(string $narrator, string $definition, array $settings): void
    {
        $this->db->insert('core_narrator_definition', [
            'playthrough_id' => $this->playthrough,
            'narrator_id' => $narrator,
            'definition_id' => $definition,
            'settings' => json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function appendEntry(string $narrator, string $entry, ?string $parent, string $role, string $body): void
    {
        $this->db->insert('core_narrator_transcript', [
            'playthrough_id' => $this->playthrough,
            'narrator_id' => $narrator,
            'entry_id' => $entry,
            'parent_id' => $parent,
            'role' => $role,
            'body' => $body,
        ]);
    }

    /** Follow one narrator's ancestry from the exact applied head, then return oldest first. */
    public function history(string $narrator, string $head): array
    {
        $rows = $this->db->fetchAllAssociative(
            <<<'SQL'
                WITH RECURSIVE history AS (
                    SELECT playthrough_id, narrator_id, parent_id, role, body, 1 AS depth
                    FROM core_narrator_transcript
                    WHERE playthrough_id = ? AND narrator_id = ? AND entry_id = ?
                    UNION ALL
                    SELECT entry.playthrough_id, entry.narrator_id, entry.parent_id, entry.role, entry.body, history.depth + 1
                    FROM history
                    JOIN core_narrator_transcript AS entry ON entry.playthrough_id = history.playthrough_id
                        AND entry.narrator_id = history.narrator_id AND entry.entry_id = history.parent_id
                    WHERE history.depth < 32
                )
                SELECT role, body FROM history ORDER BY depth DESC
                SQL,
            [$this->playthrough, $narrator, $head]
        );

        return $rows;
    }
}
