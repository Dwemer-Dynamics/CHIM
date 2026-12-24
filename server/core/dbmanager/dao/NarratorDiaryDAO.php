<?php

/** Store the author confirmed by the game, per-author permission and completed diary entries. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use DomainException;

final class NarratorDiaryDAO
{
    /** All reads use the same connection as the active playthrough lock. */
    public function __construct(private readonly Connection $db, private readonly string $game)
    {
    }

    /** Stage a change until the game confirms it, or remember a settled load. */
    public function target(string $session, string $token, bool $confirmed): void
    {
        $this->db->executeStatement(
            'INSERT INTO core_narrator_diary_target (playthrough_id, session_id, token, confirmed) VALUES (?, ?, ?, ?)
             ON CONFLICT (playthrough_id) DO UPDATE SET session_id = excluded.session_id, token = excluded.token,
             confirmed = excluded.confirmed',
            [$this->game, $session, $token, $confirmed ? 1 : 0]
        );
    }

    /** A late acknowledgement cannot replace another selection or a reloaded save. */
    public function confirm(string $session, string $operation): void
    {
        if ($this->db->executeStatement(
            "UPDATE core_narrator_diary_target t SET confirmed = TRUE FROM core_narrator_checkpoint c
             WHERE t.playthrough_id = ? AND t.session_id = ? AND c.playthrough_id = t.playthrough_id
             AND c.token = t.token AND c.session_id = t.session_id AND c.operation_id = ?
             AND c.action IN ('select', 'edit', 'retire')",
            [$this->game, $session, $operation]
        ) !== 1) {
            throw new DomainException('stale_author');
        }
    }

    /** Only a confirmed selection can write. Never substitute an addressed speaker, a draft or a matching name. */
    public function selected(string $session): ?array
    {
        $row = $this->db->fetchAssociative(
            "SELECT t.token, d.narrator_id, d.definition_id, d.settings, COALESCE(s.enabled, FALSE) AS enabled,
                    COALESCE(s.revision, 0) AS revision
             FROM core_narrator_diary_target t
             JOIN core_narrator_checkpoint c ON c.playthrough_id = t.playthrough_id AND c.token = t.token
             JOIN core_narrator_definition d ON d.playthrough_id = t.playthrough_id
               AND d.narrator_id = (c.manifest->>'selected')::uuid
               AND d.definition_id = (c.manifest->'narrators'->(c.manifest->>'selected')->>'definition')::uuid
             LEFT JOIN core_narrator_authored a ON a.playthrough_id = t.playthrough_id AND a.narrator_id = d.narrator_id
             LEFT JOIN core_narrator_diary_setting s ON s.playthrough_id = t.playthrough_id AND s.narrator_id = d.narrator_id
             WHERE t.playthrough_id = ? AND t.session_id = ? AND t.confirmed
               AND NOT COALESCE(a.retired OR a.plugin_hidden, FALSE)",
            [$this->game, $session]
        );
        if (!$row) {
            return null;
        }
        $row['settings'] = json_decode($row['settings'], true, 16, JSON_THROW_ON_ERROR);
        $row['revision'] = (int) $row['revision'];

        return $row;
    }

    /** The caller has locked the playthrough for this settings change and checked the previous revision. */
    public function enable(string $author, bool $enabled): void
    {
        $this->db->executeStatement(
            'INSERT INTO core_narrator_diary_setting (playthrough_id, narrator_id, enabled) VALUES (?, ?, ?)
             ON CONFLICT (playthrough_id, narrator_id) DO UPDATE SET enabled = excluded.enabled,
             revision = core_narrator_diary_setting.revision + 1',
            [$this->game, $author, $enabled ? 1 : 0]
        );
    }

    /** Keep past writers readable even when retired or renamed. */
    public function authors(): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT DISTINCT ON (narrator_id) narrator_id, author_name AS name FROM core_narrator_diary
             WHERE playthrough_id = ? ORDER BY narrator_id, id DESC',
            [$this->game]
        );
    }

    /** A decimal string preserves the full entry ID in browsers. */
    public function entries(string $author, int $offset): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT 'narrator' AS author_kind, narrator_id, id::text AS entry_id, author_name, gamets, body AS text
             FROM core_narrator_diary WHERE playthrough_id = ? AND narrator_id = ? ORDER BY id DESC LIMIT 11 OFFSET ?",
            [$this->game, $author, $offset]
        );
    }

    /** Only project player-visible fields. Never pass through arbitrary event text or private payloads. */
    public function events(): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT id AS event_id, gamets, gametm, event_type, left(payload->>'quest_name', 160) AS quest,
                left(payload->>'objective_text', 400) AS objective, payload->>'state' AS state,
                payload->>'cause' AS cause, payload->>'hours' AS hours
             FROM core_context_event WHERE playthrough_id = ? AND request_id IS NOT NULL
               AND COALESCE(payload->>'visibility', 'public') = 'public'
               AND COALESCE(context_metadata->>'visibility', 'public') = 'public'
               AND (event_type = 'quest.objective_displayed' OR (event_type = 'time.skip'
                    AND payload->'interrupted' = 'false'::jsonb AND payload->>'cause' IN ('wait','sleep')
                    AND jsonb_typeof(payload->'hours') = 'number'))
             ORDER BY gamets DESC, gametm DESC, id DESC LIMIT 30",
            [$this->game]
        );
    }

    /** One generation per playthrough at a time, without holding a transaction while the provider runs. */
    public function exclusive(callable $write): array
    {
        $key = 'narrator-diary:' . $this->game;
        if (!$this->db->fetchOne('SELECT pg_try_advisory_lock(hashtext(?))', [$key])) {
            throw new DomainException('busy');
        }
        try {
            return $write();
        } finally {
            $this->db->fetchOne('SELECT pg_advisory_unlock(hashtext(?))', [$key]);
        }
    }

    /** A repeated request about the same adventure must not spend twice. */
    public function existing(string $author, int $event): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM core_narrator_diary WHERE playthrough_id = ? AND narrator_id = ? AND last_event_id = ?',
            [$this->game, $author, $event]
        ) !== false;
    }

    /** Save the exact definition and name used for this entry, including its original voice reference. */
    public function publish(array $author, array $last, string $body): void
    {
        $this->db->insert('core_narrator_diary', [
            'playthrough_id' => $this->game,
            'narrator_id' => $author['narrator_id'],
            'definition_id' => $author['definition_id'],
            'author_name' => $author['settings']['name'],
            'last_event_id' => $last['event_id'],
            'gamets' => $last['gamets'],
            'body' => $body,
        ]);
    }
}
