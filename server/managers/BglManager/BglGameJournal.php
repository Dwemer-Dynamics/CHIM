<?php

/**
 * Reads one roster NPC's recent Background Life entries for the game's own History tab, a page at a time.
 *
 * The entries are those of the web page's History (BglManager::journal()):
 * thoughts, diary entries, letters, deals, moves, conversations and planted
 * thoughts (inceptions), newest first, with the same texts: a deal's from
 * BglEconomy::describe() and a move's from BglDrive::describe(). Each entry
 * is reduced to its kind, game time, capped text and a short note in the web
 * page's words; ledger columns, drive arguments and a conversation's lines
 * are not sent. Like the web read, only the newest BglManager::MAX_JOURNAL
 * entries can be paged through. The load is checked before and after the
 * read, so a save or load during it refuses the answer. Nothing is written.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\Entities\System\BglPosition;
use InvalidArgumentException;
use JsonException;
use stdClass;

final class BglGameJournal
{
    public const TYPE = 'bgl.game.journal';

    public const MAX_BODY_BYTES = 512;

    // Most entries one page returns, and how many it returns when the request names no limit.
    public const MAX_LIMIT = 50;
    public const DEFAULT_LIMIT = 20;

    // Longest texts sent; longer ones are cut and end with an ellipsis.
    public const MAX_TEXT = 1000;
    public const MAX_TITLE = 120;
    public const MAX_NOTE = 200;
    public const MAX_NAME = 128;

    // The entry kinds the web History shows, all of which the game may show.
    public const KINDS = ['thought', 'diary', 'letter', 'deal', 'move', 'conversation', 'encounter', 'inception'];

    private const REQUIRED = ['type', 'playthrough_id', 'session_id', 'character_id'];
    private const OPTIONAL = ['limit', 'offset'];

    // The web History's words for a planted thought's state (roleplay-bgl.js INCEPTION_STATES).
    private const INCEPTION_STATES = ['pending' => 'waiting for the next run', 'done' => 'followed', 'cancelled' => 'replaced before a run'];

    /**
     * Uses the given Background Life manager for the journal.
     */
    public function __construct(private readonly BglManager $manager)
    {
    }

    /**
     * Creates the reader on the shared database set up by Database::boot().
     */
    public static function createDefault(): self
    {
        return new self(BglManager::createDefault());
    }

    /**
     * Reads one raw JSON body into the load, NPC and page it names, or refuses it.
     *
     * limit is 1 to MAX_LIMIT (DEFAULT_LIMIT when left out); offset is 0 or
     * more, and offset + limit may not pass BglManager::MAX_JOURNAL.
     *
     * @return array{playthrough_id: string, session_id: string, character_id: int, limit: int, offset: int}
     * @throws InvalidArgumentException When the body is not an exact request.
     */
    public static function parseRequest(string $body): array
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('bad_request');
        }
        try {
            $decoded = json_decode($body, false, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('bad_request', 0, $exception);
        }
        if (!$decoded instanceof stdClass) {
            throw new InvalidArgumentException('bad_request');
        }
        $fields = get_object_vars($decoded);
        $keys = array_keys($fields);
        if (array_diff(self::REQUIRED, $keys) !== [] || array_diff($keys, self::REQUIRED, self::OPTIONAL) !== [] || $fields['type'] !== self::TYPE) {
            throw new InvalidArgumentException('bad_request');
        }
        foreach (['playthrough_id', 'session_id'] as $key) {
            if (!is_string($fields[$key]) || preg_match(BglGameRoster::UUID_PATTERN, $fields[$key]) !== 1) {
                throw new InvalidArgumentException('bad_request');
            }
        }
        $characterId = $fields['character_id'];
        $limit = $fields['limit'] ?? self::DEFAULT_LIMIT;
        $offset = $fields['offset'] ?? 0;
        if (!is_int($characterId) || $characterId < 1 || $characterId > 2147483647
            || !is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT
            || !is_int($offset) || $offset < 0 || $offset + $limit > BglManager::MAX_JOURNAL) {
            throw new InvalidArgumentException('bad_request');
        }

        return ['playthrough_id' => $fields['playthrough_id'], 'session_id' => $fields['session_id'], 'character_id' => $characterId,
            'limit' => $limit, 'offset' => $offset];
    }

    /**
     * Returns one page of the NPC's entries, or null when the load is not (or no longer) the one the server follows.
     *
     * on_roster false means the NPC is not on the roster: no entries are
     * sent. next_offset is the offset of the next page, or null when there
     * is none or the next one would pass BglManager::MAX_JOURNAL (capped).
     *
     * @return array{type: string, playthrough_id: string, session_id: string, character_id: int, name: ?string, on_roster: bool,
     *     offset: int, entries: list<array<string, mixed>>, next_offset: ?int, capped: bool}|null
     */
    public function read(string $playthroughId, string $sessionId, int $characterId, int $limit, int $offset): ?array
    {
        if (!BglGameRoster::isActive($playthroughId, $sessionId)) {
            return null;
        }
        $names = array_column(BglPosition::findRoster(), 'name', 'character_id');
        $onRoster = array_key_exists($characterId, $names);
        $entries = [];
        $nextOffset = null;
        $capped = false;
        if ($onRoster) {
            // The whole window is read and filtered before paging, so a skipped entry never shortens a page or hides the next one.
            // A kind added to the journal later reaches the game only once it is listed in KINDS. A letter to the player that the
            // courier has not delivered in game is left out, so History does not show the player mail before it arrives.
            $raw = $this->manager->journal($playthroughId, $characterId, BglManager::MAX_JOURNAL);
            $all = array_values(array_filter($raw, static fn (array $entry): bool =>
                in_array($entry['kind'] ?? null, self::KINDS, true) && !self::isUndeliveredPlayerLetter($entry)));
            foreach (array_slice($all, $offset, $limit) as $entry) {
                $entries[] = self::entry($entry, $characterId, $names);
            }
            if (count($all) > $offset + $limit) {
                $nextOffset = $offset + $limit;
            } elseif (count($raw) === BglManager::MAX_JOURNAL && $offset + $limit >= count($all)) {
                // The read window is full, so older entries may exist beyond it.
                $capped = true;
            }
        }
        if (!BglGameRoster::isActive($playthroughId, $sessionId)) {
            return null;
        }

        return ['type' => self::TYPE, 'playthrough_id' => $playthroughId, 'session_id' => $sessionId, 'character_id' => $characterId,
            'name' => $onRoster ? self::cut((string) $names[$characterId], self::MAX_NAME) : null, 'on_roster' => $onRoster,
            'offset' => $offset, 'entries' => $entries, 'next_offset' => $nextOffset, 'capped' => $capped];
    }

    /**
     * True for a letter addressed to the player (no recipient NPC) with no "delivered" courier receipt.
     *
     * A letter's delivery column stays "stored"; it reaches the player in game only through a courier receipt in state
     * "delivered". Letters written before the courier existed never get one, so they stay hidden too. Letters between
     * NPCs are not the player's mail and are always shown.
     *
     * @param array<string, mixed> $entry A row of BglManager::journal().
     */
    public static function isUndeliveredPlayerLetter(array $entry): bool
    {
        return ($entry['kind'] ?? null) === 'letter'
            && ($entry['recipient_character_id'] ?? null) === null
            && ($entry['courier_state'] ?? null) !== 'delivered';
    }

    /**
     * Returns one journal entry for the game: kind, id, game time, capped text, a letter's title and a note in the web page's words.
     *
     * @param array<string, mixed> $entry A row of BglManager::journal().
     * @param array<int, string> $names Roster names by character ID, for a letter's recipient.
     * @return array{kind: string, id: int, gamets: int, date: string, time: string, text: string, title: ?string, note: ?string}
     */
    public static function entry(array $entry, int $characterId, array $names = []): array
    {
        $kind = (string) $entry['kind'];

        return [
            'kind' => $kind,
            'id' => (int) $entry['id'],
            'gamets' => (int) $entry['gamets'],
            'date' => (string) ($entry['date'] ?? ''),
            'time' => (string) ($entry['time'] ?? ''),
            'text' => self::cut((string) ($entry['text'] ?? ''), self::MAX_TEXT),
            'title' => $kind === 'letter' ? self::cut((string) ($entry['title'] ?? ''), self::MAX_TITLE) : null,
            'note' => self::note($entry, $characterId, $names),
        ];
    }

    /**
     * The short line the web History shows under an entry's kind, or null when it shows none.
     *
     * @param array<string, mixed> $entry
     * @param array<int, string> $names
     */
    private static function note(array $entry, int $characterId, array $names): ?string
    {
        $note = null;
        switch ($entry['kind']) {
            case 'letter':
                if (($entry['character_id'] ?? null) !== $characterId) {
                    $note = 'From ' . ($entry['name'] ?? 'someone');
                } elseif (($entry['recipient_character_id'] ?? null) === null) {
                    $note = 'To the player';
                } else {
                    $recipient = (int) $entry['recipient_character_id'];
                    $note = 'To ' . ($names[$recipient] ?? '#' . $recipient);
                }
                // The delivery column stays "stored" and is never shown; only a courier receipt says where a letter is in game.
                $courier = $entry['courier_state'] ?? null;
                if ($courier === 'delivered') {
                    $note .= ' · delivered';
                } elseif ($courier === 'queued') {
                    $note .= ' · on its way';
                }
                break;
            case 'deal':
            case 'move':
                $reason = is_string($entry['reason'] ?? null) ? trim($entry['reason']) : '';
                $note = $reason === '' ? null : 'Reason: ' . $reason;
                break;
            case 'conversation':
                $note = 'With ' . (string) ($entry['partner_name'] ?? 'someone') . (($entry['occasion'] ?? null) === 'trade' ? ' · after a deal' : '');
                break;
            case 'inception':
                $status = (string) ($entry['status'] ?? '');
                $note = 'Planted by the player · ' . (self::INCEPTION_STATES[$status] ?? $status);
                break;
        }

        return $note === null ? null : self::cut($note, self::MAX_NOTE);
    }

    /**
     * Cuts text to at most $max characters, ending a cut one with an ellipsis.
     */
    private static function cut(string $text, int $max): string
    {
        $text = trim($text);

        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)) . '…';
    }
}
