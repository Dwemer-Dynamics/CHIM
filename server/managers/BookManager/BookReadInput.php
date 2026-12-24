<?php

/**
 * Holds one validated book.read request from the DLL: the book the player opened, its text, and when and how.
 *
 * party is not checked here: it goes to the book.read context event unchanged,
 * and ContextEventInput checks it like the party of any game event.
 */
declare(strict_types=1);

namespace Chim\Managers\BookManager;

use Chim\Core\Entities\System\Book;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class BookReadInput
{
    // The request type of the books/read endpoint.
    public const GAME_REQUEST_TYPE = 'book.read';
    // Longest text kept; the longest game books are far shorter.
    public const MAX_CONTENT_LENGTH = 200000;
    private const MAX_TITLE_LENGTH = 512;
    private const MAX_NAME_LENGTH = 128;
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /**
     * Keeps already validated values; use fromGameRequest() to create one.
     *
     * @param array<string, string> $metadata Optional details, such as the skill or spell the book teaches.
     * @param array<int, mixed> $party The player's followers as the DLL sent them, for the context event.
     */
    private function __construct(
        public readonly string $playthroughId,
        public readonly int $gamets,
        public readonly int $gametm,
        public readonly string $readFrom,
        public readonly RuntimeId $bookRid,
        public readonly string $kind,
        public readonly string $title,
        public readonly string $content,
        public readonly array $metadata,
        public readonly array $party,
    ) {
    }

    /**
     * Validates one book.read request.
     *
     * Required: playthrough_id, gamets, gametm, read_from ("world" or
     * "inventory"), and book with rid, title and content. Optional: party
     * (followers as in context events), book.kind ("book", the default, or
     * "note"), book.teaches_skill and book.teaches_spell.
     *
     * @throws InvalidArgumentException When a field is missing or invalid.
     */
    public static function fromGameRequest(mixed $input): self
    {
        if (!is_array($input) || ($input['type'] ?? null) !== self::GAME_REQUEST_TYPE) {
            throw new InvalidArgumentException('The request type must be ' . self::GAME_REQUEST_TYPE . '.');
        }
        $playthroughId = is_string($input['playthrough_id'] ?? null) ? strtolower(trim($input['playthrough_id'])) : '';
        if (preg_match(self::UUID_PATTERN, $playthroughId) !== 1) {
            throw new InvalidArgumentException('The playthrough_id field must be a UUID.');
        }
        foreach (['gamets', 'gametm'] as $field) {
            if (!is_int($input[$field] ?? null) || $input[$field] < 0) {
                throw new InvalidArgumentException("The {$field} field must be a non-negative integer.");
            }
        }
        $readFrom = $input['read_from'] ?? null;
        if (!in_array($readFrom, [Book::READ_FROM_WORLD, Book::READ_FROM_INVENTORY], true)) {
            throw new InvalidArgumentException('The read_from field must be "world" or "inventory".');
        }

        $party = $input['party'] ?? [];
        if (!is_array($party) || !array_is_list($party)) {
            throw new InvalidArgumentException('The party field must be a list.');
        }

        $book = $input['book'] ?? null;
        if (!is_array($book) || array_is_list($book)) {
            throw new InvalidArgumentException('The book field must be an object.');
        }
        $rid = RuntimeId::tryParse($book['rid'] ?? null);
        if ($rid === null) {
            throw new InvalidArgumentException('The book.rid field must be a runtime FormID as hexadecimal text.');
        }
        $kind = $book['kind'] ?? Book::KIND_BOOK;
        if (!in_array($kind, [Book::KIND_BOOK, Book::KIND_NOTE], true)) {
            throw new InvalidArgumentException('The book.kind field must be "book" or "note".');
        }
        $title = self::text($book, 'title', self::MAX_TITLE_LENGTH);
        if ($title === '') {
            throw new InvalidArgumentException('The book.title field must not be empty.');
        }
        // An empty text is allowed: some notes only show a picture.
        $content = self::text($book, 'content', self::MAX_CONTENT_LENGTH);

        $metadata = [];
        foreach (['teaches_skill', 'teaches_spell'] as $field) {
            if (array_key_exists($field, $book)) {
                $value = self::text($book, $field, self::MAX_NAME_LENGTH);
                if ($value !== '') {
                    $metadata[$field] = $value;
                }
            }
        }

        return new self($playthroughId, $input['gamets'], $input['gametm'], $readFrom, $rid, $kind, $title, $content, $metadata, $party);
    }

    /**
     * Returns a required text field of the book, trimmed, or fails when it is not text or is too long.
     *
     * @param array<string, mixed> $book
     */
    private static function text(array $book, string $field, int $maxLength): string
    {
        $value = $book[$field] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException("The book.{$field} field must be text.");
        }
        if (strlen($value) > $maxLength) {
            throw new InvalidArgumentException("The book.{$field} field is longer than {$maxLength} bytes.");
        }

        return trim($value);
    }
}
