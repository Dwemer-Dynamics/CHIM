<?php

/**
 * Stores and reads the Director's public scene notes for the current load of the active playthrough, and the
 * playthrough's one standing scene note.
 *
 * The standing note lives in core_scene_note, one row per playthrough, kept across saves and loads until the
 * player clears it. It is read before the load's own notes.
 * A note lives in core_director_scene_note for LIFETIME_SECONDS of database
 * wall-clock time and is read only while its playthrough is active and its
 * load session is the one the playthrough last recorded. Writes belong
 * inside Playthrough::withActivePlaythrough() with serialized dialogue, so a
 * save or load waits for them; a load deletes every note in its own
 * transaction. PostgreSQL only.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class DirectorSceneNoteDAO
{
    // The outcomes of admit().
    public const STORED = 'stored';
    public const REPEATED = 'repeated';
    public const CONFLICT = 'conflict';
    public const EXPIRED = 'expired';
    public const FULL = 'full';

    // How long a note is shown, in wall-clock seconds; at most MAX_ACTIVE_NOTES are shown at once, each at most MAX_TEXT_BYTES.
    public const LIFETIME_SECONDS = 300;
    public const MAX_ACTIVE_NOTES = 5;
    public const MAX_TEXT_BYTES = 500;

    // An expired note keeps its UUID this much longer, so a late retry is refused instead of written again.
    private const RETRY_MEMORY_SECONDS = 3600;

    private static ?Connection $connection = null;

    /**
     * Uses the connection of the EntityManager shared by every DAO.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$connection = $entityManager->getConnection();
    }

    /**
     * Stores one note for the load, or tells why it is not stored again.
     *
     * The caller has already checked, under the same lock, that the
     * playthrough is active and the load session is current. The same note
     * UUID with the same text is REPEATED (nothing changes); with another
     * text it is a CONFLICT, and once expired it is EXPIRED. A load that
     * already shows MAX_ACTIVE_NOTES unexpired notes is FULL. Notes of any
     * other playthrough or load can never be read again, so they are removed
     * here.
     */
    public static function admit(string $playthroughId, string $sessionId, string $noteId, string $text): string
    {
        $connection = self::connection();
        $connection->executeStatement(
            'DELETE FROM core_director_scene_note WHERE playthrough_id <> ? OR session_id <> ? '
            . 'OR expires_at < clock_timestamp() - make_interval(secs => ?)',
            [$playthroughId, $sessionId, self::RETRY_MEMORY_SECONDS]
        );
        $earlier = $connection->fetchAssociative(
            'SELECT text, CASE WHEN expires_at > clock_timestamp() THEN 1 ELSE 0 END AS current FROM core_director_scene_note '
            . 'WHERE playthrough_id = ? AND session_id = ? AND note_id = ?',
            [$playthroughId, $sessionId, $noteId]
        );
        if ($earlier !== false) {
            return match (true) {
                $earlier['text'] !== $text => self::CONFLICT,
                (int) $earlier['current'] !== 1 => self::EXPIRED,
                default => self::REPEATED,
            };
        }
        $shown = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM core_director_scene_note WHERE playthrough_id = ? AND session_id = ? AND expires_at > clock_timestamp()',
            [$playthroughId, $sessionId]
        );
        if ($shown >= self::MAX_ACTIVE_NOTES) {
            return self::FULL;
        }
        $connection->executeStatement(
            'INSERT INTO core_director_scene_note (playthrough_id, session_id, note_id, text, created_at, expires_at) '
            . 'VALUES (?, ?, ?, ?, statement_timestamp(), statement_timestamp() + make_interval(secs => ?))',
            [$playthroughId, $sessionId, $noteId, $text, self::LIFETIME_SECONDS]
        );

        return self::STORED;
    }

    /**
     * Returns the standing note of an active playthrough, or null when it has none.
     */
    public static function standing(string $playthroughId): ?string
    {
        $text = self::connection()->fetchOne(
            'SELECT n.text FROM core_scene_note n JOIN core_playthrough p ON p.playthrough_id = n.playthrough_id '
            . 'WHERE n.playthrough_id = ? AND p.active',
            [$playthroughId]
        );

        return $text === false || $text === null ? null : (string) $text;
    }

    /**
     * Replaces the standing note of the playthrough, or deletes it when $text is null.
     *
     * The caller has already checked, inside Playthrough::withActivePlaythrough(), that the playthrough is
     * active and the load session is current.
     */
    public static function setStanding(string $playthroughId, ?string $text): void
    {
        if ($text === null) {
            self::connection()->executeStatement('DELETE FROM core_scene_note WHERE playthrough_id = ?', [$playthroughId]);
            return;
        }
        self::connection()->executeStatement(
            'INSERT INTO core_scene_note (playthrough_id, text, updated_at) VALUES (?, ?, statement_timestamp()) '
            . 'ON CONFLICT (playthrough_id) DO UPDATE SET text = EXCLUDED.text, updated_at = EXCLUDED.updated_at',
            [$playthroughId, $text]
        );
    }

    /**
     * Returns the standing note, then the unexpired notes of this load oldest first, or only the standing note
     * once the load changed; nothing once the playthrough is no longer active.
     *
     * @return list<string>
     */
    public static function current(string $playthroughId, string $sessionId): array
    {
        $standing = self::standing($playthroughId);
        $texts = self::connection()->fetchFirstColumn(
            'SELECT n.text FROM core_director_scene_note n JOIN core_playthrough p ON p.playthrough_id = n.playthrough_id '
            . 'WHERE n.playthrough_id = ? AND n.session_id = ? AND p.active AND p.companion_comment_session = n.session_id '
            . 'AND n.expires_at > clock_timestamp() ORDER BY n.created_at, n.id LIMIT ' . self::MAX_ACTIVE_NOTES,
            [$playthroughId, $sessionId]
        );
        $notes = array_map('strval', $texts);

        return $standing === null ? $notes : [$standing, ...$notes];
    }

    /**
     * Returns the text of one unexpired note of this load, or null once it expired or the playthrough or its load changed.
     *
     * Inject & Chat names the note it just posted, so the NPC reacts to that note and not to the conversation alone.
     */
    public static function find(string $playthroughId, string $sessionId, string $noteId): ?string
    {
        $text = self::connection()->fetchOne(
            'SELECT n.text FROM core_director_scene_note n JOIN core_playthrough p ON p.playthrough_id = n.playthrough_id '
            . 'WHERE n.playthrough_id = ? AND n.session_id = ? AND n.note_id = ? AND p.active '
            . 'AND p.companion_comment_session = n.session_id AND n.expires_at > clock_timestamp()',
            [$playthroughId, $sessionId, $noteId]
        );

        return $text === false || $text === null ? null : (string) $text;
    }

    /**
     * Deletes every note; runs inside the load's transaction, so the notes end with the load they belonged to.
     */
    public static function clearForLoad(): void
    {
        self::connection()->executeStatement('DELETE FROM core_director_scene_note');
    }

    /**
     * Returns the configured connection.
     *
     * @throws LogicException When Database::boot() has not configured the DAO.
     */
    private static function connection(): Connection
    {
        return self::$connection ?? throw new LogicException('The Director scene note database is not configured.');
    }
}
