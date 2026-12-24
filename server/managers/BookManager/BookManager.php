<?php

/**
 * Records the books the player reads: the book's text once in core_book, and each read as a context event.
 *
 * The book is identified by its plugin and local FormID, so the runtime ID
 * from the game is decoded with the load order first. The read itself is
 * a book.read event of the ContextManager, so NPCs hear about it and loading
 * an earlier save removes it. The event keeps the title and the book_id, not
 * the long text. A note titled like a Background Life letter to the player
 * marks that letter read.
 */
declare(strict_types=1);

namespace Chim\Managers\BookManager;

use Chim\Core\Entities\System\Book;
use Chim\Managers\BglManager\BglLetters;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\NarrativeText;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use DateTimeImmutable;
use InvalidArgumentException;

final class BookManager
{
    // Runtime ID of the player, the actor of every read.
    private const PLAYER_RID = '00000014';

    /**
     * Uses the given resolver to decode book runtime IDs and the given ContextManager to record reads.
     */
    public function __construct(
        private readonly RuntimeReferenceResolver $references,
        private readonly ContextManager $context,
    ) {
    }

    /**
     * Creates the manager with the application's reference resolver and ContextManager.
     */
    public static function createDefault(): self
    {
        return new self(RuntimeReferenceResolver::createDefault(), ContextManager::createDefault());
    }

    /**
     * Stores the book, records its read as a context event, and returns the book ID and the event ID.
     *
     * @return array{book_id: int, event_id: int}
     * @throws InvalidArgumentException When the book's runtime ID matches no loaded plugin, or the party is invalid.
     */
    public function recordRead(BookReadInput $input, DateTimeImmutable $now): array
    {
        // Without its plugin the book could not be found again after a load order change, so it is refused.
        $formId = $this->references->decode($input->bookRid->value);
        if ($formId === null) {
            throw new InvalidArgumentException(
                "The book rid {$input->bookRid->value} matches no loaded game file; send load-order first."
            );
        }

        $bookId = Book::saveGameBook(
            $formId->plugin,
            $formId->baseId,
            $input->kind,
            $input->title,
            $input->content,
            $input->metadata,
            $now
        );
        $event = $this->context->record(ContextEventInput::fromArray([
            'playthrough_id' => $input->playthroughId,
            'event_type' => ContextEventType::BookRead->value,
            'gamets' => $input->gamets,
            'gametm' => $input->gametm,
            // Only the player takes part; the followers in the party see the read through the party.
            'characters_present' => [['rid' => self::PLAYER_RID, 'role' => 'actor']],
            'party' => $input->party,
            'payload' => [
                // The narrative line the dialogue history and the memories use.
                'text' => sprintf(NarrativeText::PLAYER_NAME . ' read the %s "%s".', $input->kind, $input->title),
                'description' => sprintf('The player reads "%s".', $input->title),
                'title' => $input->title,
                'kind' => $input->kind,
                'book_id' => $bookId,
                'book_rid' => $input->bookRid->value,
                'read_from' => $input->readFrom,
            ],
        ]));

        // A note with the title of a letter an NPC sent the player is that letter: the NPC will know it was read.
        BglLetters::markRead($input->playthroughId, $input->title, $input->gamets);

        return ['book_id' => $bookId, 'event_id' => (int) $event->getId()];
    }
}
