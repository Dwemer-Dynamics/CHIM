<?php

/**
 * Reads and writes offline ordinary narrator settings for one playthrough.
 *
 * Callers that insert or replace a row lock that playthrough first, so the
 * 32-row cap and the revision check cannot race. A create request id, when the
 * editor sent one, is unique for that playthrough and keeps the digest of the
 * settings that were stored. The observation row is the last roster a witnessed
 * sync confirmed; these methods never read a transcript or a checkpoint.
 * A retired row stays stored but is not counted towards the cap. Settings hold
 * the base fields and read_all_history, plus any of EXTRA_FIELDS a row has.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use JsonException;
use UnexpectedValueException;

final class NarratorAuthoredDAO
{
    /** The optional ordinary narrator settings a row may also hold, in stored order (NarratorAuthoring::EXTRA_FIELDS). */
    public const EXTRA_FIELDS = [
        'welcome_enabled', 'welcome_cooldown', 'book_mode', 'book_lines_per_batch', 'books_only_narrator',
        'random_enabled', 'random_chance', 'random_cooldown', 'bored_enabled', 'bored_chance',
        'quest_comment_enabled', 'quest_comment_chance', 'quest_comment_cooldown', 'narrator_actions_enabled',
        'prompt_head', 'goals', 'oghma_knowledge_tags', 'welcome_prompt', 'random_prompt', 'bored_prompt', 'quest_comment_prompt',
    ];

    public function __construct(private readonly Connection $db, private readonly string $playthrough)
    {
    }

    /**
     * Lists saved playthroughs, newest update first.
     *
     * The name is the player character's name when this playthrough has one, and otherwise the playthrough id.
     *
     * @return list<array{id: string, name: string}>
     */
    public static function playthroughs(Connection $db): array
    {
        $rows = $db->fetchAllAssociative(
            'SELECT p.playthrough_id AS id, '
            . "COALESCE(NULLIF(BTRIM(n.canonical_name), ''), "
            . "(CASE WHEN p.active THEN 'Current playthrough ' ELSE 'Playthrough ' END) || LEFT(p.playthrough_id::text, 8)) AS name "
            . 'FROM core_playthrough p '
            . "LEFT JOIN core_npc n ON n.character_id = (to_jsonb(p)->>'player_character_id')::integer "
            . 'ORDER BY p.active DESC, p.updated_at DESC, p.playthrough_id'
        );
        $listed = [];
        foreach ($rows as $row) {
            $listed[] = ['id' => (string) $row['id'], 'name' => (string) $row['name']];
        }

        return $listed;
    }

    /**
     * Tells whether this playthrough is stored.
     */
    public static function playthroughExists(Connection $db, string $playthrough): bool
    {
        return $db->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ?', [$playthrough]) !== false;
    }

    /**
     * Locks the playthrough row so a revision replace and an insert cannot pass each other.
     *
     * False when the playthrough is gone. The lock is the same strength a narrator sync already holds.
     */
    public static function lockPlaythrough(Connection $db, string $playthrough): bool
    {
        return $db->fetchOne(
            'SELECT 1 FROM core_playthrough WHERE playthrough_id = ? FOR NO KEY UPDATE',
            [$playthrough]
        ) !== false;
    }

    /**
     * Returns the authored narrators of this playthrough, id order, without their import bookkeeping.
     *
     * origin is created when the editor made the row and discovered when a sync copied it.
     * observed_revision is the revision in $applied, or null when that confirmed parent had none.
     * branch_synced is true when a witnessed checkpoint holds exactly this revision's settings. retired is true
     * for a row retired offline or in the game.
     *
     * @param array<string, int> $applied
     * @return list<array{id: string, revision: int, origin: string, observed_revision: ?int, branch_synced: bool, retired: bool, settings: array<string, mixed>}>
     */
    public function items(array $applied = []): array
    {
        $items = [];
        foreach ($this->rows() as $row) {
            $seen = $applied[$row['id']] ?? null;
            $items[] = [
                'id' => $row['id'],
                'revision' => $row['revision'],
                'origin' => $row['imported_revision'] === null ? 'created' : 'discovered',
                'observed_revision' => is_int($seen) ? $seen : null,
                'branch_synced' => $row['branch_revision'] === $row['revision'],
                'retired' => $row['retired'],
                'settings' => $row['settings'],
            ];
        }

        return $items;
    }

    /**
     * Returns the narrator stored for this create request, or null when this playthrough has none.
     *
     * @return array{id: string, digest: string}|null
     */
    public function createdByRequest(string $requestId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT narrator_id, create_digest FROM core_narrator_authored '
            . 'WHERE playthrough_id = ? AND create_request_id = ?',
            [$this->playthrough, $requestId]
        );
        if ($row === false || !is_string($row['create_digest']) || $row['create_digest'] === '') {
            return null;
        }

        return ['id' => (string) $row['narrator_id'], 'digest' => $row['create_digest']];
    }

    /**
     * The digest of one normalized settings object, so a retried create can be compared without storing a second copy.
     *
     * @param array<string, mixed> $settings
     */
    public static function payloadDigest(array $settings): string
    {
        return hash('sha256', self::encode($settings));
    }

    /**
     * Returns the last confirmed checkpoint's applied revisions, or null when this playthrough has never been witnessed.
     *
     * The caller reads the map through NarratorAuthoring before it leaves the editor.
     *
     * selected_id is the narrator that checkpoint had selected, or null.
     *
     * @return array{applied: array<mixed>, selected_id: ?string}|null
     */
    public function observation(): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT applied, selected_id FROM core_narrator_observed WHERE playthrough_id = ?',
            [$this->playthrough]
        );
        if ($row === false) {
            return null;
        }
        $applied = json_decode((string) $row['applied'], true, 8, JSON_THROW_ON_ERROR);

        return [
            'applied' => is_array($applied) ? $applied : [],
            'selected_id' => is_string($row['selected_id']) ? $row['selected_id'] : null,
        ];
    }

    /**
     * Replaces the confirmed state of this playthrough with the one just witnessed.
     *
     * The map may be empty. That still records that a sync confirmed the parent.
     * The caller passes the parent it read, not a child it is about to write.
     *
     * @param array<string, int> $applied
     */
    public function rememberConfirmed(array $applied, ?string $selected = null): void
    {
        $this->db->executeStatement(
            'INSERT INTO core_narrator_observed (playthrough_id, applied, selected_id) VALUES (?, ?::jsonb, ?) '
            . 'ON CONFLICT (playthrough_id) DO UPDATE SET applied = EXCLUDED.applied, selected_id = EXCLUDED.selected_id',
            [$this->playthrough, self::encodeApplied($applied), $selected]
        );
    }

    /** The server-side checkpoint behind the browser's opaque target ID. */
    public function authoringTarget(): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT target_id, parent_token, observed_session FROM core_narrator_observed WHERE playthrough_id = ? AND target_id IS NOT NULL',
            [$this->playthrough]
        );

        return $row === false ? null : $row;
    }

    /** Records the opaque browser target for the most recent native sync parent. */
    public function observeTarget(?string $parent, ?string $targetId, string $session): void
    {
        $this->db->executeStatement(
            'UPDATE core_narrator_observed SET parent_token = ?, target_id = ?, observed_session = ? WHERE playthrough_id = ?',
            [$parent, $targetId, $session, $this->playthrough]
        );
    }

    /** Preserve the prepared receipt until native acknowledgement or deliberate retargeting. */
    public function draft(string $narrator): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT revision, changes, parent_token, target_id, prepared_token, prepared_session, '
            . 'CASE WHEN applied THEN 1 ELSE 0 END AS applied, CASE WHEN next_sync THEN 1 ELSE 0 END AS next_sync '
            . 'FROM core_narrator_draft WHERE playthrough_id = ? AND narrator_id = ?',
            [$this->playthrough, $narrator]
        );
        if ($row === false) {
            return null;
        }
        $row['revision'] = (int) $row['revision'];
        $row['changes'] = json_decode($row['changes'], true, 8, JSON_THROW_ON_ERROR);
        $row['applied'] = (int) $row['applied'] === 1;
        $row['next_sync'] = (int) $row['next_sync'] === 1;

        return $row;
    }

    /** Blocks new writes to a parent that already has a prepared child awaiting native acknowledgement. */
    public function targetAwaitingAck(string $parent, string $session, ?string $exceptNarrator): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM core_narrator_draft WHERE playthrough_id = ? AND parent_token = ? AND prepared_session = ? '
            . 'AND narrator_id IS DISTINCT FROM CAST(? AS UUID) AND prepared_token IS NOT NULL AND NOT applied LIMIT 1',
            [$this->playthrough, $parent, $session, $exceptNarrator]
        ) !== false;
    }

    /**
     * Stores changed fields with an explicit target, or leaves them untargeted.
     *
     * An untargeted draft with $nextSync is applied by the next witnessed sync of this playthrough, whatever its
     * parent; one without it waits until it is sent to a checkpoint.
     */
    public function stageDraft(string $narrator, int $revision, array $changes, ?array $target, bool $nextSync = false): void
    {
        $this->db->executeStatement(
            'INSERT INTO core_narrator_draft (playthrough_id, narrator_id, revision, changes, parent_token, target_id, next_sync) '
            . 'VALUES (?, ?, ?, ?::jsonb, ?, ?, ?) ON CONFLICT (playthrough_id, narrator_id) DO UPDATE SET '
            . 'revision = EXCLUDED.revision, changes = EXCLUDED.changes, parent_token = EXCLUDED.parent_token, '
            . 'target_id = EXCLUDED.target_id, prepared_token = NULL, prepared_session = NULL, applied = false, next_sync = EXCLUDED.next_sync',
            [$this->playthrough, $narrator, $revision, json_encode((object) $changes, JSON_THROW_ON_ERROR),
                $target['parent_token'] ?? null, $target['target_id'] ?? null, $target === null && $nextSync],
            [6 => \Doctrine\DBAL\ParameterType::BOOLEAN]
        );
    }

    /**
     * Forgets a draft's child that another load or parent prepared and never applied, so this sync prepares it again.
     * A next-sync draft and a draft sent to a checkpoint the sync continues from are both reset this way.
     */
    public function resetPrepared(string $narrator): void
    {
        $this->db->executeStatement(
            'UPDATE core_narrator_draft SET prepared_token = NULL, prepared_session = NULL '
            . 'WHERE playthrough_id = ? AND narrator_id = ? AND NOT applied',
            [$this->playthrough, $narrator]
        );
    }

    /** Stores the immutable child so a lost response can reuse it. */
    public function recordPrepared(string $narrator, int $revision, string $token, string $session): void
    {
        $updated = $this->db->executeStatement(
            'UPDATE core_narrator_draft SET prepared_token = ?, prepared_session = ? '
            . 'WHERE playthrough_id = ? AND narrator_id = ? AND revision = ? AND prepared_token IS NULL',
            [$token, $session, $this->playthrough, $narrator, $revision]
        );
        if ($updated !== 1) {
            throw new \RuntimeException('The narrator draft changed while preparing its checkpoint.');
        }
    }

    /** A monotonic authored revision also witnesses the prepared edit in a descendant checkpoint. */
    public function acknowledgeDrafts(string $parent, array $applied): void
    {
        $this->db->executeStatement(
            'UPDATE core_narrator_draft SET applied = true WHERE playthrough_id = ? AND prepared_token = ? AND NOT applied',
            [$this->playthrough, $parent]
        );
        foreach ($applied as $narrator => $revision) {
            $this->db->executeStatement(
                'UPDATE core_narrator_draft SET applied = true WHERE playthrough_id = ? AND narrator_id = ? AND revision = ? '
                . 'AND prepared_token IS NOT NULL AND NOT applied',
                [$this->playthrough, $narrator, $revision]
            );
        }
    }

    /**
     * Returns every authored row, including whether a sync imported it and at which revision.
     *
     * @return list<array{id: string, revision: int, imported_revision: ?int, settings: array<string, mixed>}>
     */
    public function rows(): array
    {
        $stored = $this->db->fetchAllAssociative(
            'SELECT narrator_id, revision, imported_revision, settings, field_revisions, '
            . 'CASE WHEN retired THEN 1 ELSE 0 END AS retired, branch_revision '
            . 'FROM core_narrator_authored WHERE playthrough_id = ? ORDER BY narrator_id',
            [$this->playthrough]
        );
        $rows = [];
        foreach ($stored as $row) {
            $rows[] = [
                'id' => (string) $row['narrator_id'],
                'revision' => (int) $row['revision'],
                'imported_revision' => $row['imported_revision'] === null ? null : (int) $row['imported_revision'],
                'settings' => $this->settings((string) $row['settings']),
                'field_revisions' => json_decode($row['field_revisions'], true, 8, JSON_THROW_ON_ERROR),
                'retired' => (int) $row['retired'] === 1,
                'branch_revision' => $row['branch_revision'] === null ? null : (int) $row['branch_revision'],
            ];
        }

        return $rows;
    }

    /**
     * Returns the rows a plugin added ("content.narrators"), by narrator id: the plugin and whether the row is retired
     * only because that plugin is disabled or no longer ships it.
     *
     * @return array<string, array{plugin_id: string, plugin_hidden: bool}>
     */
    public function pluginMarkers(): array
    {
        $markers = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT narrator_id, plugin_id, CASE WHEN plugin_hidden THEN 1 ELSE 0 END AS plugin_hidden '
            . 'FROM core_narrator_authored WHERE playthrough_id = ? AND plugin_id IS NOT NULL',
            [$this->playthrough]
        ) as $row) {
            $markers[(string) $row['narrator_id']] = ['plugin_id' => (string) $row['plugin_id'], 'plugin_hidden' => (int) $row['plugin_hidden'] === 1];
        }

        return $markers;
    }

    /** Sets the plugin that owns a row (null: none) and whether its plugin is what hides it. */
    public function markPlugin(string $narrator, ?string $pluginId, bool $hidden): void
    {
        $this->db->executeStatement(
            'UPDATE core_narrator_authored SET plugin_id = ?, plugin_hidden = ? WHERE playthrough_id = ? AND narrator_id = ?',
            [$pluginId, $hidden, $this->playthrough, $narrator],
            [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::BOOLEAN]
        );
    }

    /**
     * Lists the playthroughs that hold a row this plugin added.
     *
     * @return list<string>
     */
    public static function pluginPlaythroughs(Connection $db, string $pluginId): array
    {
        return array_map('strval', $db->fetchFirstColumn(
            'SELECT DISTINCT playthrough_id FROM core_narrator_authored WHERE plugin_id = ?',
            [$pluginId]
        ));
    }

    /** The id of the ordinary profile with this name (the lowest id when several share it), or null. */
    public static function profileIdNamed(Connection $db, string $label): ?int
    {
        $id = $db->fetchOne(
            'SELECT id FROM core_profiles WHERE label = ? AND settings_role IS NULL ORDER BY id LIMIT 1',
            [$label]
        );

        return $id === false ? null : (int) $id;
    }

    /**
     * Returns how many authored narrators this playthrough already has, retired ones left out.
     */
    public function count(): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM core_narrator_authored WHERE playthrough_id = ? AND NOT retired',
            [$this->playthrough]
        );
    }

    /** Returns how many rows this playthrough stores, retired ones included. */
    public function totalCount(): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM core_narrator_authored WHERE playthrough_id = ?', [$this->playthrough]);
    }

    /** Whether this narrator's row is retired. */
    public function isRetired(string $narrator): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM core_narrator_authored WHERE playthrough_id = ? AND narrator_id = ? AND retired',
            [$this->playthrough, $narrator]
        ) !== false;
    }

    /**
     * Retires or restores a row without changing its settings or revision; false when it does not exist.
     */
    public function markRetired(string $narrator, bool $retired): bool
    {
        return $this->db->executeStatement(
            'UPDATE core_narrator_authored SET retired = ? WHERE playthrough_id = ? AND narrator_id = ?',
            [$retired, $this->playthrough, $narrator],
            [\Doctrine\DBAL\ParameterType::BOOLEAN]
        ) === 1;
    }

    /**
     * Replaces a row with the settings a witnessed checkpoint holds, when its revision is still $expected, and records
     * the new revision as mirroring that checkpoint. Field revisions stay: they record the editor's own changes.
     * A browser still holding the old revision is then refused as stale instead of writing back older values.
     *
     * @param array<string, mixed> $settings
     */
    public function refreshFromBranch(string $narrator, int $expected, array $settings): bool
    {
        return $this->db->executeStatement(
            'UPDATE core_narrator_authored SET revision = revision + 1, branch_revision = revision + 1, settings = ?::jsonb '
            . 'WHERE playthrough_id = ? AND narrator_id = ? AND revision = ? AND revision < 2147483647',
            [self::encode($settings), $this->playthrough, $narrator, $expected]
        ) === 1;
    }

    /** Records that a witnessed checkpoint already holds exactly this revision's settings. */
    public function markBranchSynced(string $narrator, int $revision): void
    {
        $this->db->executeStatement(
            'UPDATE core_narrator_authored SET branch_revision = revision WHERE playthrough_id = ? AND narrator_id = ? AND revision = ?',
            [$this->playthrough, $narrator, $revision]
        );
    }

    /**
     * Tells whether this narrator already has an authored row.
     */
    public function exists(string $narrator): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM core_narrator_authored WHERE playthrough_id = ? AND narrator_id = ?',
            [$this->playthrough, $narrator]
        ) !== false;
    }

    /**
     * Returns the stored revision, or null when this narrator has no authored row.
     */
    public function revision(string $narrator): ?int
    {
        $revision = $this->db->fetchOne(
            'SELECT revision FROM core_narrator_authored WHERE playthrough_id = ? AND narrator_id = ?',
            [$this->playthrough, $narrator]
        );

        return $revision === false ? null : (int) $revision;
    }

    /**
     * Inserts a new authored narrator at revision 1.
     *
     * $importedRevision is 1 when a sync copied an existing branch entry, and null when the editor created it.
     * $requestId and $digest are both set for an editor create that sent a request id, and both null otherwise.
     * A sync copy leaves them null. The caller has already locked the playthrough and checked the 32-row cap.
     *
     * @param array<string, mixed> $settings
     */
    public function insert(string $narrator, ?int $importedRevision, array $settings, ?string $requestId = null, ?string $digest = null): void
    {
        // A sync copy mirrors its checkpoint from the start.
        $this->db->executeStatement(
            'INSERT INTO core_narrator_authored '
            . '(playthrough_id, narrator_id, revision, imported_revision, settings, field_revisions, create_request_id, create_digest, branch_revision) '
            . 'VALUES (?, ?, 1, ?, ?::jsonb, ?::jsonb, ?, ?, ?)',
            [$this->playthrough, $narrator, $importedRevision, self::encode($settings),
                json_encode($importedRevision === null ? array_fill_keys(array_keys($settings), 1) : (object) [], JSON_THROW_ON_ERROR),
                $requestId, $digest, $importedRevision === null ? null : 1]
        );
    }

    /**
     * Replaces the settings when the revision is still $expected, and returns the new revision.
     *
     * Null when the row is gone or the revision moved. The import marker is left as it was.
     *
     * @param array<string, mixed> $settings
     */
    public function replace(string $narrator, int $expected, array $settings): ?int
    {
        $revision = $this->db->fetchOne(
            'WITH proposed AS (SELECT ?::jsonb AS settings) '
            . 'UPDATE core_narrator_authored AS current SET revision = current.revision + 1, settings = proposed.settings, '
            . "field_revisions = current.field_revisions || COALESCE((SELECT jsonb_object_agg(change.key, current.revision + 1) "
            . 'FROM jsonb_each(proposed.settings) AS change WHERE current.settings->change.key IS DISTINCT FROM change.value), '
            . "'{}'::jsonb) FROM proposed "
            . 'WHERE current.playthrough_id = ? AND current.narrator_id = ? AND current.revision = ? RETURNING current.revision',
            [self::encode($settings), $this->playthrough, $narrator, $expected]
        );

        return $revision === false ? null : (int) $revision;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function encode(array $settings): string
    {
        $ordered = [
            'name' => $settings['name'],
            'personality' => $settings['personality'],
            'background' => $settings['background'],
            'style' => $settings['style'],
            'voice' => $settings['voice'],
            'profile_id' => $settings['profile_id'],
            'read_all_history' => $settings['read_all_history'],
        ];
        foreach (self::EXTRA_FIELDS as $field) {
            if (array_key_exists($field, $settings)) {
                $ordered[$field] = $settings[$field];
            }
        }

        return json_encode($ordered, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, int> $applied
     */
    private static function encodeApplied(array $applied): string
    {
        ksort($applied);

        return json_encode($applied === [] ? (object) [] : $applied, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(string $json): array
    {
        try {
            $value = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UnexpectedValueException('Authored narrator settings could not be read.', 0, $exception);
        }
        if (!is_array($value) || array_is_list($value)) {
            throw new UnexpectedValueException('Authored narrator settings are not an object.');
        }
        $profile = $value['profile_id'] ?? null;
        if (is_string($profile) && preg_match('/\A[1-9][0-9]{0,9}\z/', $profile) === 1) {
            $profile = (int) $profile;
            $value['profile_id'] = $profile;
        }
        if (($profile !== null && !is_int($profile)) || !is_bool($value['read_all_history'] ?? null)) {
            throw new UnexpectedValueException('Authored narrator settings are incomplete.');
        }

        $settings = [
            'name' => $value['name'],
            'personality' => $value['personality'],
            'background' => $value['background'],
            'style' => $value['style'],
            'voice' => $value['voice'],
            'profile_id' => $profile,
            'read_all_history' => $value['read_all_history'],
        ];
        // The database check already holds each optional setting to its type and limit.
        foreach (self::EXTRA_FIELDS as $field) {
            if (array_key_exists($field, $value)) {
                $settings[$field] = $value[$field];
            }
        }

        return $settings;
    }
}
