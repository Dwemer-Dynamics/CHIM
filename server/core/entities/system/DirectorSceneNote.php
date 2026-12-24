<?php

/**
 * Provides application-facing operations for the Director's public scene notes.
 *
 * A note is short scene text the player wrote in Director Mode for every NPC
 * that answers during the current load. It is never an order, never enters
 * dialogue history and costs no model call. admit() belongs inside
 * Playthrough::withActivePlaythrough() with serialized dialogue.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\DirectorSceneNoteDAO;
use Chim\Core\Entities\Base\AbstractDirectorSceneNote;

class DirectorSceneNote extends AbstractDirectorSceneNote
{
    public const STORED = DirectorSceneNoteDAO::STORED;
    public const REPEATED = DirectorSceneNoteDAO::REPEATED;
    public const CONFLICT = DirectorSceneNoteDAO::CONFLICT;
    public const EXPIRED = DirectorSceneNoteDAO::EXPIRED;
    public const FULL = DirectorSceneNoteDAO::FULL;
    public const LIFETIME_SECONDS = DirectorSceneNoteDAO::LIFETIME_SECONDS;
    public const MAX_ACTIVE_NOTES = DirectorSceneNoteDAO::MAX_ACTIVE_NOTES;
    public const MAX_TEXT_BYTES = DirectorSceneNoteDAO::MAX_TEXT_BYTES;

    /**
     * Returns the note as one line of text, or null when it is empty, too long or holds control characters.
     *
     * Line breaks and runs of white space become one space, so a note can
     * never start a new line or heading in the prompt.
     */
    public static function normalizedText(mixed $text): ?string
    {
        if (!is_string($text)) {
            return null;
        }
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($line === '' || strlen($line) > self::MAX_TEXT_BYTES || preg_match('/\p{Cc}/u', $line) !== 0) {
            return null;
        }

        return $line;
    }

    /**
     * Stores the note for this load and returns one of the outcome constants (DirectorSceneNoteDAO::admit()).
     */
    public static function admit(string $playthroughId, string $sessionId, string $noteId, string $text): string
    {
        return DirectorSceneNoteDAO::admit($playthroughId, $sessionId, $noteId, $text);
    }

    /**
     * Returns the playthrough's standing note, or null (DirectorSceneNoteDAO::standing()).
     */
    public static function standing(string $playthroughId): ?string
    {
        return DirectorSceneNoteDAO::standing($playthroughId);
    }

    /**
     * Replaces the playthrough's standing note, or clears it when $text is null; inside withActivePlaythrough().
     */
    public static function setStanding(string $playthroughId, ?string $text): void
    {
        DirectorSceneNoteDAO::setStanding($playthroughId, $text);
    }

    /**
     * Returns the standing note, then the unexpired notes of this load, oldest first.
     *
     * @return list<string>
     */
    public static function current(string $playthroughId, string $sessionId): array
    {
        return DirectorSceneNoteDAO::current($playthroughId, $sessionId);
    }

    /**
     * Returns the text of one unexpired note of this load, or null (DirectorSceneNoteDAO::find()).
     */
    public static function find(string $playthroughId, string $sessionId, string $noteId): ?string
    {
        return DirectorSceneNoteDAO::find($playthroughId, $sessionId, $noteId);
    }

    /**
     * Deletes every note; called inside the load's transaction.
     */
    public static function clearForLoad(): void
    {
        DirectorSceneNoteDAO::clearForLoad();
    }
}
