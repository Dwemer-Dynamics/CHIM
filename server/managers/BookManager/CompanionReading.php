<?php

/** Reads a held book through the ordinary dialogue queue, one confirmed passage at a time. */
declare(strict_types=1);

namespace Chim\Managers\BookManager;

use Chim\Core\DbManager\Dao\CompanionReadingDAO;
use Chim\Core\Entities\System\Book;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Chim\Managers\MessageHandler\Message\MessageStateException;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\MessageHandler;
use Throwable;

final class CompanionReading
{
    public const QUEUE_SCOPE = 'companion_reading';
    private const PASSAGE_BYTES = 480;
    private const PROGRESS_BATCH_SIZE = 3;
    private const MAX_BOOK_BYTES = 200000;
    private const MAX_TITLE_BYTES = 512;
    private const PLAYER = '00000014';
    private const QUEUE_TAG = 'companion_book_passage';

    /** Checks the book's reserved passage under the active playthrough lock. */
    public static function hasPendingPassage(string $playthrough, string $session): bool
    {
        $state = CompanionReadingDAO::lock($playthrough);
        return ($state['session'] ?? null) === $session && isset($state['reading']['pending']);
    }

    /** Takes the turn fence before other dialogue messages are cancelled or enqueued. */
    public static function admit(array $input, MessageRequest $request, MessageHandler $messages, ?string $reader): ?array
    {
        $playthrough = $input['playthrough_id'];
        $state = CompanionReadingDAO::lock($playthrough, true);
        if (($state['session'] ?? null) !== $input['session_id']) {
            $state = [];
        }
        self::pause($state, $input, $messages);
        $state['session'] = $input['session_id'];
        $state['turn'] = $request->requestId;
        $state['turn_reader'] = $reader;
        $state['turn_chain'] = $input['chain_id'];
        $state['turn_conversation'] = isset($input['multichat']) ? ($input['conversation_id'] ?? null) : null;
        CompanionReadingDAO::store($playthrough, $state);

        if (($state['reading']['reader'] ?? null) !== $reader || !isset($state['reading'])) {
            return null;
        }
        $book = $state['reading'];
        $heard = substr($book['text'], 0, $book['offset']);

        return ['title' => $book['title'], 'heard' => mb_strcut($heard, max(0, strlen($heard) - self::PASSAGE_BYTES), self::PASSAGE_BYTES, 'UTF-8')];
    }

    /** A matching input/cancel also fences an LLM or book lookup still in flight. */
    public static function cancel(array $input, MessageHandler $messages): void
    {
        Playthrough::withActivePlaythrough($input['playthrough_id'], static function () use ($input, $messages): void {
            $state = CompanionReadingDAO::lock($input['playthrough_id']);
            if ($state === null || ($input['session_id'] ?? null) !== ($state['session'] ?? null) ||
                ($input['conversation_id'] ?? null) !== ($state['turn_conversation'] ?? null) ||
                (isset($input['request_id']) && $input['request_id'] !== ($state['turn'] ?? null)) ||
                (isset($input['chain_id']) && $input['chain_id'] !== ($state['turn_chain'] ?? null))) {
                return;
            }
            self::pause($state, $input, $messages);
            $state['turn'] = null;
            CompanionReadingDAO::store($input['playthrough_id'], $state);
        });
    }

    /**
     * Separates an exact leading form id from the book title the game should find.
     *
     * The id is anchored at the start: 0x and one to eight hex digits, or exactly eight
     * hex digits, then a colon and a non-empty title. An identifier may be wrapped in backticks.
     * The id comes back as eight uppercase
     * digits with no 0x. 00000000 is returned as that id so the caller can refuse it.
     * Any other text is the title alone, and no id is added.
     *
     * @return array{title: string, base_rid: string|null}
     */
    public static function readBookTarget(string $item): array
    {
        $value = trim($item);
        $identifier = str_starts_with($value, '`') && str_ends_with($value, '`')
            ? trim(substr($value, 1, -1))
            : $value;
        if (preg_match('/^((?:0x[0-9A-Fa-f]{1,8})|(?:[0-9A-Fa-f]{8})):(.+)$/s', $identifier, $matches) === 1) {
            $title = trim($matches[2]);
            $digits = $matches[1];
            if (stripos($digits, '0x') === 0) {
                $digits = substr($digits, 2);
            }
            if ($title !== '' && $digits !== '' && ctype_xdigit($digits)) {
                return ['title' => $title, 'base_rid' => str_pad(strtoupper($digits), 8, '0', STR_PAD_LEFT)];
            }
        }

        return ['title' => $value, 'base_rid' => null];
    }

    /**
     * Builds a query lookup from the player line admitted for this request.
     *
     * The line is sent whole as the required title, with query set true.
     * A blank line, or one longer than the title the game accepts, is not shortened and is not looked up.
     * A form id written inside the line stays part of that line.
     *
     * @return array{title: string, query: true}|null
     */
    public static function admittedLineQuery(string $line): ?array
    {
        if (trim($line) === '' || strlen($line) > self::MAX_TITLE_BYTES) {
            return null;
        }

        return ['title' => $line, 'query' => true];
    }

    /**
     * Builds the exact lookup for the book title the reply model wrote, used when the player's line names no book.
     *
     * The hint is parsed like action_item (readBookTarget). A blank hint, one longer than the title the game
     * accepts, or the zero form id gives null. The game still searches only the reader and the player.
     *
     * @return array{lookup: array<string, mixed>, base_rid: string|null}|null
     */
    public static function hintedLookup(string $hint, string $session, string $reader): ?array
    {
        $target = self::readBookTarget($hint);
        if ($target['title'] === '' || strlen($target['title']) > self::MAX_TITLE_BYTES || $target['base_rid'] === '00000000') {
            return null;
        }
        $lookup = ['session_id' => $session, 'reader' => ['rid' => $reader], 'title' => $target['title']];
        if ($target['base_rid'] !== null) {
            $lookup['base_rid'] = $target['base_rid'];
        }

        return ['lookup' => $lookup, 'base_rid' => $target['base_rid']];
    }

    /**
     * Whether an empty book item should continue the reading already attached to this character and load.
     *
     * The passage offset on that reading is left untouched. Another character, another load, or no reading does not resume.
     *
     * @param array<string, mixed> $state
     */
    public static function resumesAttachedReading(array $state, string $session, string $reader, int $characterId): bool
    {
        $reading = $state['reading'] ?? null;

        return ($state['session'] ?? null) === $session
            && is_array($reading)
            && ($reading['reader'] ?? null) === $reader
            && ($reading['character_id'] ?? null) === $characterId
            && is_int($reading['offset'] ?? null)
            && $reading['offset'] >= 0;
    }

    /**
     * Checks a book.lookup answer and returns the book to read, or the line to say instead.
     *
     * The session, reader, outcome, holder and book shape are the same checks as a title lookup.
     * When a base id was requested, book.rid must be that id as well. A different id is not read.
     * A query lookup is read only when the answer echoes query true. Anything else is left unread.
     *
     * @param array<string, mixed> $answer
     * @return array{title: string, rid: string, content: string}|string
     */
    public static function readableBook(array $answer, string $session, string $reader, ?string $baseRid, bool $query = false): array|string
    {
        if ($query && ($answer['query'] ?? null) !== true) {
            return 'I can’t check for that book right now.';
        }
        if (($answer['session_id'] ?? null) !== $session || ($answer['reader']['rid'] ?? null) !== $reader) {
            return 'I can’t check for that book right now.';
        }
        if (($answer['outcome'] ?? null) !== 'found') {
            return match ($answer['outcome'] ?? null) {
                'ambiguous' => 'More than one book has that title. I can’t tell which one you mean.',
                'missing', 'nonbook' => 'I don’t see that book among our things.',
                default => 'I can’t check for that book right now.',
            };
        }
        $book = $answer['book'] ?? null;
        if (!is_array($book) || !is_string($book['content'] ?? null) || strlen($book['content']) > self::MAX_BOOK_BYTES ||
            !is_string($book['title'] ?? null) || $book['title'] === '' || strlen($book['title']) > self::MAX_TITLE_BYTES ||
            !is_string($book['rid'] ?? null) || preg_match('/^[0-9A-F]{8}$/D', $book['rid']) !== 1 ||
            ($baseRid !== null && $book['rid'] !== $baseRid) ||
            !in_array($answer['holder'] ?? null, ['reader', 'player'], true)) {
            return 'I couldn’t read that book.';
        }

        return ['title' => $book['title'], 'rid' => $book['rid'], 'content' => $book['content']];
    }

    /**
     * Resolves or resumes a book and returns the NPC's short response.
     * A successful control also reserves a passage, launched after the reply's receipt.
     */
    public static function control(
        string $action,
        string $title,
        array $input,
        MessageRequest $request,
        int $replyId,
        string $reader,
        int $characterId,
        array $speech,
        MessageHandler $messages,
        string $titleHint = '',
    ): string {
        $resolved = null;
        if ($action === 'read_book') {
            $title = trim($title);
            if (strlen($title) > self::MAX_TITLE_BYTES) {
                return 'Which book would you like me to read?';
            }
            $lookup = null;
            $baseRid = null;
            $queryLookup = false;
            $hinted = null;
            if ($title === '') {
                $choice = self::emptyItemChoice($input, $request, $reader, $characterId);
                if ($choice === null) {
                    return '';
                }
                if (!$choice) {
                    $hinted = self::hintedLookup($titleHint, $input['session_id'], $reader);
                    $line = $input['dialogue']['text'] ?? null;
                    $seed = self::admittedLineQuery(is_string($line) ? $line : '');
                    if ($seed === null && $hinted === null) {
                        return 'Which book would you like me to read?';
                    }
                    if ($seed === null) {
                        ['lookup' => $lookup, 'base_rid' => $baseRid] = $hinted;
                        $hinted = null;
                    } else {
                        $queryLookup = true;
                        $lookup = [
                            'session_id' => $input['session_id'],
                            'reader' => ['rid' => $reader],
                            'title' => $seed['title'],
                            'query' => true,
                        ];
                    }
                }
            } else {
                $target = self::readBookTarget($title);
                if ($target['base_rid'] === '00000000') {
                    return 'I don’t see that book among our things.';
                }
                $baseRid = $target['base_rid'];
                $lookup = [
                    'session_id' => $input['session_id'],
                    'reader' => ['rid' => $reader],
                    'title' => $target['title'],
                ];
                if ($baseRid !== null) {
                    $lookup['base_rid'] = $baseRid;
                }
            }
            if ($lookup !== null) {
                try {
                    $answer = GameRpcClient::fromConfig(require __DIR__ . '/../../config/config.inc.php')->call('book.lookup', $lookup, 4000);
                } catch (GameRpcException) {
                    return 'I can’t check for that book right now.';
                }
                $book = self::readableBook($answer, $input['session_id'], $reader, $baseRid, $queryLookup);
                // A line such as "can you read it?" names no book. The title the reply model gave is then looked
                // up exactly, and the game still reads it only from the reader's or the player's inventory.
                if (is_string($book) && $hinted !== null && ($answer['outcome'] ?? null) === 'missing'
                    && ($answer['query'] ?? null) === true) {
                    try {
                        $answer = GameRpcClient::fromConfig(require __DIR__ . '/../../config/config.inc.php')
                            ->call('book.lookup', $hinted['lookup'], 4000);
                    } catch (GameRpcException) {
                        return 'I can’t check for that book right now.';
                    }
                    $book = self::readableBook($answer, $input['session_id'], $reader, $hinted['base_rid']);
                }
                if (is_string($book)) {
                    return $book;
                }
                $plain = trim(preg_replace('/\s+/u', ' ', Book::plainText($book['content'])) ?? '');
                if ($plain === '' || strlen($plain) > self::MAX_BOOK_BYTES) {
                    return 'I couldn’t read the text in that book.';
                }
                $resolved = ['title' => $book['title'], 'rid' => $book['rid'], 'text' => $plain, 'text_hash' => hash('sha256', $plain),
                    'offset' => 0, 'summarized' => 0, 'passages' => 0, 'progress_passages' => 0];
            }
        }

        $outcome = Playthrough::withActivePlaythrough($input['playthrough_id'], static function () use (
            $action, $input, $request, $replyId, $reader, $characterId, $speech, $resolved
        ): string {
            $state = CompanionReadingDAO::lock($input['playthrough_id']);
            if (($state['turn'] ?? null) !== $request->requestId || ($state['session'] ?? null) !== $input['session_id'] ||
                ($state['turn_reader'] ?? null) !== $reader) {
                return '';
            }
            $current = $state['reading'] ?? null;
            if ($action === 'read_book' && $resolved === null
                && !self::resumesAttachedReading(is_array($state) ? $state : [], $input['session_id'], $reader, $characterId)) {
                return 'I don’t have a reading to pick up.';
            }
            if ($action !== 'read_book' && ($current['reader'] ?? null) !== $reader) {
                return 'I don’t have a reading to pick up.';
            }
            if ($action === 'stop_reading') {
                unset($state['reading']);
                CompanionReadingDAO::store($input['playthrough_id'], $state);

                return 'Of course. I’ll stop here.';
            }
            if (!CompanionReadingDAO::lockSpeechConnectors($speech)) {
                return 'I can’t read aloud because my configured model connector is missing.';
            }
            $reading = $resolved ?? $current;
            $config = new ConfigManager();
            $reading['comments_enabled'] = $config->explain(ConfigManager::BOOK_COMMENTS_ENABLED, $characterId)['value'];
            $reading['passages_before_comment'] = $config->explain(ConfigManager::BOOK_PASSAGES_BEFORE_COMMENT, $characterId)['value'];
            if (!$reading['comments_enabled']) {
                $reading['passages'] = 0;
            }
            $reading['reader'] = $reader;
            $reading['character_id'] = $characterId;
            $reading['chain'] = $input['chain_id'];
            $reading['speech'] = $speech;
            $reading['pending'] = ['id' => $replyId, 'request' => $request->requestId, 'kind' => 'intro'];
            $state['reading'] = $reading;
            CompanionReadingDAO::store($input['playthrough_id'], $state);

            return $resolved === null ? 'I’ll pick up where I left off.' : 'I’ll read “' . $reading['title'] . '”.';
        });

        return $outcome['result'] ?? '';
    }

    /**
     * Chooses what an empty book item does for this request.
     *
     * The same character and load keep the attached reading, so its passage position stays.
     * False permits a lookup on the current admitted input. A different turn returns null.
     *
     * @param array<string, mixed> $input
     */
    private static function emptyItemChoice(array $input, MessageRequest $request, string $reader, int $characterId): ?bool
    {
        $choice = Playthrough::withActivePlaythrough($input['playthrough_id'], static function () use ($input, $request, $reader, $characterId): ?bool {
            $state = CompanionReadingDAO::lock($input['playthrough_id']);
            if (!is_array($state) || ($state['turn'] ?? null) !== $request->requestId
                || ($state['session'] ?? null) !== $input['session_id'] || ($state['turn_reader'] ?? null) !== $reader) {
                return null;
            }
            return self::resumesAttachedReading($state, $input['session_id'], $reader, $characterId);
        });

        return $choice['result'] ?? null;
    }

    /** Consumes only the exact currently pending message. Ordinary dialogue still owns its own reports. */
    public static function acceptReceipt(array $input, MessageHandler $messages): ?array
    {
        $next = Playthrough::withActivePlaythrough($input['playthrough_id'], static function () use ($input, $messages): ?array {
            $state = CompanionReadingDAO::lock($input['playthrough_id']);
            $reading = $state['reading'] ?? null;
            $pending = $reading['pending'] ?? null;
            if ($pending === null || $pending['id'] !== $input['message_id'] ||
                $pending['request'] !== ($input['request_id'] ?? null) || $reading['chain'] !== ($input['chain_id'] ?? null) ||
                $state['session'] !== ($input['session_id'] ?? null)) {
                return null;
            }
            if (QueuedMessage::findById($pending['id'])?->getStatus() !== MessageStatus::Delivered) {
                return null;
            }
            if ($input['status'] !== 'spoken') {
                self::pause($state, $input, $messages);
                CompanionReadingDAO::store($input['playthrough_id'], $state);

                return null;
            }
            if ($pending['kind'] === 'end') {
                unset($state['reading']);
                CompanionReadingDAO::store($input['playthrough_id'], $state);

                return null;
            }
            $commentsEnabled = $reading['comments_enabled'] ?? true;
            $cadence = $reading['passages_before_comment'] ?? ConfigManager::DEFAULT_BOOK_PASSAGES_BEFORE_COMMENT;
            // Legacy state only counted passages since the last spoken comment.
            $reading['progress_passages'] ??= $reading['offset'] === $reading['summarized']
                ? 0
                : min(self::PROGRESS_BATCH_SIZE - 1, $reading['passages']);
            if ($pending['kind'] === 'passage') {
                $reading['offset'] = $pending['end'];
                ++$reading['progress_passages'];
                if ($commentsEnabled) {
                    $reading['passages'] = min($cadence, $reading['passages'] + 1);
                }
            } elseif ($pending['kind'] === 'comment') {
                $reading['passages'] = 0;
            }
            $offset = $reading['offset'];
            $comment = null;
            if ($offset >= strlen($reading['text']) || $reading['progress_passages'] >= self::PROGRESS_BATCH_SIZE) {
                self::summarize($reading, $input);
            }
            $end = $offset;
            if ($offset >= strlen($reading['text'])) {
                $kind = 'end';
                $text = 'And that’s the end of “' . $reading['title'] . '”.';
            } elseif ($commentsEnabled && $reading['passages'] >= $cadence) {
                $kind = 'comment';
                $text = 'Let’s see what comes next.';
                $heard = substr($reading['text'], 0, $offset);
                $comment = ['title' => $reading['title'],
                    'heard' => mb_strcut($heard, max(0, strlen($heard) - self::PASSAGE_BYTES), self::PASSAGE_BYTES, 'UTF-8')];
            } else {
                $kind = 'passage';
                $slice = mb_strcut($reading['text'], $offset, self::PASSAGE_BYTES, 'UTF-8');
                if ($offset + strlen($slice) < strlen($reading['text']) &&
                    preg_match('/^(.{80,}[.!?])\s/su', $slice, $match) === 1) {
                    $slice = $match[1];
                } elseif ($offset + strlen($slice) < strlen($reading['text']) &&
                    preg_match('/^(.{80,})\s/su', $slice, $match) === 1) {
                    $slice = $match[1];
                }
                $end += strlen($slice);
                $text = trim($slice);
            }
            $request = $messages->createRequest(self::QUEUE_SCOPE, ['type' => self::QUEUE_TAG]);
            $message = $messages->enqueue($request, 'dialogue');
            $reading['pending'] = ['id' => $message->id, 'request' => $request->requestId, 'kind' => $kind, 'end' => $end];
            $state['reading'] = $reading;
            CompanionReadingDAO::store($input['playthrough_id'], $state);

            return ['id' => $message->id, 'request' => $request->requestId, 'session' => $state['session'], 'text' => $text,
                'chain' => $reading['chain'], 'reader' => $reading['reader'], 'character_id' => $reading['character_id'],
                'speech' => $reading['speech'], 'comment' => $comment, 'kind' => $kind];
        });
        return $next['result'] ?? null;
    }

    /** Identifies passage reports even after a pause or load removed their pending record. */
    public static function isPassage(int $messageId): bool
    {
        return (QueuedMessage::findById($messageId)?->getRequestPayload()['type'] ?? null) === self::QUEUE_TAG;
    }

    /** Persists the speech under the same fence that reserved it, then notifies outside the transaction. */
    public static function publish(array $input, array $line, MessageHandler $messages): void
    {
        try {
            $payload = ReadingSpeech::makePayload($line, $input);
            $result = Playthrough::withActivePlaythrough($input['playthrough_id'], static function () use ($input, $line, $payload, $messages) {
                $state = CompanionReadingDAO::lock($input['playthrough_id']);
                if (($state['reading']['pending']['id'] ?? null) !== $line['id'] || ($state['session'] ?? null) !== $line['session']) {
                    return null;
                }

                return $messages->complete($line['id'], $payload, announceNow: false);
            });
        } catch (Throwable $failure) {
            // A publication failure leaves the confirmed position available for an explicit resume.
            Logger::log(Logger::ERROR, 'CompanionReading', 'Book passage unavailable: ' . $failure::class);
            Playthrough::withActivePlaythrough($input['playthrough_id'], static function () use ($input, $line, $messages): void {
                $state = CompanionReadingDAO::lock($input['playthrough_id']);
                if (($state['reading']['pending']['id'] ?? null) === $line['id']) {
                    self::pause($state, $input, $messages);
                    CompanionReadingDAO::store($input['playthrough_id'], $state);
                }
            });

            return;
        }
        if (isset($result['result'])) {
            $messages->announce($result['result']);
        }
    }

    private static function pause(array &$state, array $input, MessageHandler $messages): void
    {
        if (!isset($state['reading'])) {
            return;
        }
        $reading = &$state['reading'];
        if (isset($reading['pending']) && $reading['pending']['kind'] !== 'intro') {
            try {
                $messages->cancel($reading['pending']['id']);
            } catch (MessageStateException) {
                // A delivered or expired message cannot be cancelled. Its receipt is now stale.
            }
        }
        unset($reading['pending']);
        self::summarize($reading, $input);
    }

    /** Records only the newly confirmed range, never the words of the book. */
    private static function summarize(array &$reading, array $input): void
    {
        if ($reading['offset'] === $reading['summarized']) {
            return;
        }
        ContextManager::createDefault()->record(ContextEventInput::fromArray([
            'playthrough_id' => $input['playthrough_id'],
            'gamets' => $input['gamets'],
            'gametm' => $input['gametm'],
            'event_type' => 'npc.action',
            'characters_present' => [
                ['character_id' => $reading['character_id'], 'role' => 'actor'],
                ['rid' => self::PLAYER, 'role' => 'listener'],
            ],
            'chain_id' => $reading['chain'],
            'payload' => ['action' => 'read_book', 'title' => $reading['title'], 'from_byte' => $reading['summarized'],
                'to_byte' => $reading['offset'], 'text' => 'The companion read from “' . $reading['title'] . '” aloud.'],
        ]));
        $reading['summarized'] = $reading['offset'];
        $reading['progress_passages'] = 0;
    }
}
