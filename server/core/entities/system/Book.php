<?php

/**
 * Provides application-facing operations for books, notes and letters (core_book).
 *
 * Each read is not stored here: it is a book.read context event that names the book_id.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\BookDAO;
use Chim\Core\Entities\Base\AbstractBook;
use DateTimeImmutable;

class Book extends AbstractBook
{
    use CopiesMappedEntity;

    // Where a text comes from: a book record of a plugin, or (not written yet) a note or letter made outside the game.
    public const SOURCE_GAME = 'game';
    public const SOURCE_DYNAMIC = 'dynamic';

    // What the text is: a bound book, or a note, letter or scroll.
    public const KIND_BOOK = 'book';
    public const KIND_NOTE = 'note';

    // How the player opened the book: where it lies in the world, or from the inventory.
    public const READ_FROM_WORLD = 'world';
    public const READ_FROM_INVENTORY = 'inventory';

    /**
     * Stores a book record of a plugin, or updates the stored copy, and returns its ID.
     *
     * The plugin and its local FormID identify the book, so the same book is
     * found again whatever the load order.
     *
     * @param array<string, mixed> $metadata
     */
    public static function saveGameBook(
        string $plugin,
        string $baseId,
        string $kind,
        string $title,
        string $content,
        array $metadata,
        DateTimeImmutable $now
    ): int {
        return BookDAO::save(self::SOURCE_GAME, $plugin . ':' . $baseId, $plugin, $baseId, $kind, $title, $content, $metadata, $now);
    }

    /**
     * Returns one book, or null when it does not exist.
     */
    public static function find(int $id): ?self
    {
        $book = BookDAO::find($id);

        return $book === null ? null : self::copyOf($book);
    }

    /**
     * Returns the stored copy of a plugin's book record, or null when the player never read it.
     */
    public static function findGameBook(string $plugin, string $baseId): ?self
    {
        $book = BookDAO::findBySourceKey(self::SOURCE_GAME, $plugin . ':' . $baseId);

        return $book === null ? null : self::copyOf($book);
    }

    /**
     * Returns the text without the game's markup, with paragraphs and page breaks as blank lines.
     *
     * Books use a small HTML-like markup (<p>, <br>, <font>, <img>) and
     * [pagebreak]; a prompt or a memory only needs the words.
     */
    public function getPlainText(): string
    {
        return self::plainText($this->content);
    }

    /** Uses the same markup conversion for an on-demand inventory book. */
    public static function plainText(string $content): string
    {
        $text = str_ireplace(['[pagebreak]', '<br>', '<br/>', '<br />', '</p>'], ["\n\n", "\n", "\n", "\n", "\n\n"], $content);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text) ?? $text;

        return trim(preg_replace("/\s*\n\s*\n\s*/", "\n\n", $text) ?? $text);
    }
}
