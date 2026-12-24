<?php

/**
 * Orders a private narrator's reading of one captured book: exact lines, one comment per batch, then the end.
 *
 * The sequence only decides what comes next and what a matching completion
 * confirms. It touches no database, queue, provider or playback. The caller
 * keeps toArray() in the existing private narrator checkpoint, which holds
 * no book words: restore() rebuilds the lines from the core_book text and
 * refuses it when that text no longer has the frozen hash.
 */
declare(strict_types=1);

namespace Chim\Managers\BookManager;

use Chim\Managers\MessageHandler\Message\MessageRequest;
use DomainException;
use InvalidArgumentException;

final class NarratorBookSequence
{
    // Changing the line split or the stored fields needs a new format, so older states are refused, not misread.
    public const FORMAT = 1;

    // Auto comments and carries on; stop comments and waits for an explicit resume.
    public const MODE_AUTO = 'auto';
    public const MODE_STOP = 'stop';
    public const DEFAULT_LINES_PER_BATCH = 8;

    // Same text bound as a book read from the game.
    private const MAX_TEXT_BYTES = 200000;
    // A line is one sentence, cut at a word when longer, so each voiced line stays short.
    private const LINE_BYTES = 240;
    // A comment or the closing remark only sees the end of what was already heard.
    private const HEARD_BYTES = 2000;

    /**
     * @param list<string> $lines
     */
    private function __construct(
        private readonly array $identity,
        private readonly array $lines,
        private readonly int $position,
        private readonly int $batch,
        private readonly bool $waiting,
        private readonly bool $finished,
    ) {
    }

    /**
     * Starts a reading at its first line, freezing the book text, the narrator definition and the cadence.
     *
     * The reading ID is new for each admission, so a completion from an earlier reading never matches.
     *
     * @throws InvalidArgumentException When an ID, the mode, the batch size or the text is invalid.
     */
    public static function start(
        int $bookId,
        string $plainText,
        string $readingId,
        string $narratorId,
        string $definitionId,
        string $mode = self::MODE_AUTO,
        int $linesPerBatch = self::DEFAULT_LINES_PER_BATCH,
    ): self {
        $lines = self::segment($plainText);
        $identity = self::identity([
            'format' => self::FORMAT,
            'reading_id' => $readingId,
            'book_id' => $bookId,
            'text_hash' => hash('sha256', $plainText),
            'line_count' => count($lines),
            'narrator_id' => $narratorId,
            'definition_id' => $definitionId,
            'mode' => $mode,
            'lines_per_batch' => $linesPerBatch,
        ]);

        return new self($identity, $lines, 0, 0, false, false);
    }

    /**
     * Rebuilds a stored reading from its checkpoint state and the book's current plain text.
     *
     * Every field is checked against the others, so a damaged state is refused rather than repaired.
     *
     * @throws InvalidArgumentException When the state is malformed or inconsistent.
     * @throws DomainException When the book text changed since the reading started.
     */
    public static function restore(array $state, string $plainText): self
    {
        $expected = ['format', 'reading_id', 'book_id', 'text_hash', 'line_count', 'narrator_id', 'definition_id',
            'mode', 'lines_per_batch', 'position', 'batch', 'waiting', 'finished'];
        if (array_is_list($state) || array_diff($expected, array_keys($state)) !== [] || count($state) !== count($expected)) {
            throw new InvalidArgumentException('The narrator book state has unexpected fields.');
        }
        $identity = self::identity(array_diff_key($state, array_flip(['position', 'batch', 'waiting', 'finished'])));
        if (!hash_equals($identity['text_hash'], hash('sha256', $plainText))) {
            throw new DomainException('The book text changed since this reading started.');
        }
        $lines = self::segment($plainText);
        if (count($lines) !== $identity['line_count']) {
            throw new InvalidArgumentException('The narrator book state does not match the book lines.');
        }

        [$position, $batch, $waiting, $finished] = [$state['position'], $state['batch'], $state['waiting'], $state['finished']];
        if (!is_int($position) || !is_int($batch) || !is_bool($waiting) || !is_bool($finished)
            || $position < 0 || $position > count($lines) || $batch < 0 || $batch > min($position, $identity['lines_per_batch'])
            // The last line always belongs to a batch, only the end finishes, and only a stop comment leaves a wait.
            || ($position === count($lines) && $batch === 0)
            || ($finished && ($position !== count($lines) || $waiting))
            || ($waiting && ($identity['mode'] !== self::MODE_STOP || $batch !== 0 || $position === 0 || $position === count($lines)))) {
            throw new InvalidArgumentException('The narrator book state is inconsistent.');
        }

        return new self($identity, $lines, $position, $batch, $waiting, $finished);
    }

    /**
     * Returns the small state for the checkpoint: identities, hash, cadence and confirmed position, never book words.
     */
    public function toArray(): array
    {
        return $this->identity + [
            'position' => $this->position,
            'batch' => $this->batch,
            'waiting' => $this->waiting,
            'finished' => $this->finished,
        ];
    }

    /**
     * Tells whether the reading has a next item, waits for an explicit resume, or has finished.
     */
    public function status(): string
    {
        return $this->finished ? 'finished' : ($this->waiting ? 'waiting' : 'reading');
    }

    /**
     * Returns the next item to deliver without changing the reading, or null while waiting or after the end.
     *
     * Asking again returns the same item until a matching completion is accepted, so a cancelled or
     * lost delivery replays it. The end wins over a comment due on the last line. A comment and the
     * end only receive lines already confirmed since the previous comment, never a later line.
     *
     * @return array{key: string, kind: string, text: ?string, heard: ?string, digest: string}|null
     */
    public function next(): ?array
    {
        if ($this->finished || $this->waiting) {
            return null;
        }
        if ($this->position === count($this->lines)) {
            [$key, $kind] = ['end', 'end'];
        } elseif ($this->batch === $this->identity['lines_per_batch']) {
            [$key, $kind] = ['comment:' . $this->position, 'comment'];
        } else {
            [$key, $kind] = ['line:' . $this->position, 'line'];
        }

        $text = $kind === 'line' ? $this->lines[$this->position] : null;
        $heard = null;
        if ($kind !== 'line') {
            $heard = implode(' ', array_slice($this->lines, $this->position - $this->batch, $this->batch));
            $heard = mb_strcut($heard, max(0, strlen($heard) - self::HEARD_BYTES), self::HEARD_BYTES, 'UTF-8');
        }
        $digest = hash('sha256', json_encode([$this->identity, $key, $text, $heard], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return ['key' => $key, 'kind' => $kind, 'text' => $text, 'heard' => $heard, 'digest' => $digest];
    }

    /**
     * Confirms the current item from a completion report and returns the advanced reading, or null when it does not count.
     *
     * Only a "completed" report whose key and digest match the current next() item counts; audio is
     * optional, so a text-only completion counts the same. A repeated, stale, foreign or cancelled
     * report returns null and confirms nothing. Load, operation and session checks stay with the caller.
     *
     * @param array{key?: mixed, digest?: mixed, status?: mixed} $receipt
     */
    public function accept(array $receipt): ?self
    {
        $item = $this->next();
        if ($item === null || ($receipt['status'] ?? null) !== 'completed' || ($receipt['key'] ?? null) !== $item['key']
            || !is_string($receipt['digest'] ?? null) || !hash_equals($item['digest'], $receipt['digest'])) {
            return null;
        }

        return match ($item['kind']) {
            'line' => new self($this->identity, $this->lines, $this->position + 1, $this->batch + 1, false, false),
            // Exactly one comment per batch: the count restarts, and stop mode waits before the next line.
            'comment' => new self($this->identity, $this->lines, $this->position, 0, $this->identity['mode'] === self::MODE_STOP, false),
            'end' => new self($this->identity, $this->lines, $this->position, $this->batch, false, true),
        };
    }

    /**
     * Continues a stop-mode reading after its comment.
     *
     * @throws DomainException When the reading is not waiting.
     */
    public function resume(): self
    {
        if (!$this->waiting) {
            throw new DomainException('The narrator book reading is not waiting for a resume.');
        }

        return new self($this->identity, $this->lines, $this->position, 0, false, false);
    }

    /**
     * Splits plain book text into short lines: paragraphs, then sentences, then words for an over-long sentence.
     *
     * The split depends only on the text, so the same text always gives the same numbered lines.
     *
     * @return list<string>
     * @throws InvalidArgumentException When the text is empty, too long or not UTF-8.
     */
    private static function segment(string $plainText): array
    {
        if (strlen($plainText) > self::MAX_TEXT_BYTES || !mb_check_encoding($plainText, 'UTF-8') || str_contains($plainText, "\0")) {
            throw new InvalidArgumentException('The book text is too long or is not UTF-8.');
        }
        $lines = [];
        foreach (preg_split('/\n\s*\n/u', $plainText) ?: [] as $paragraph) {
            $paragraph = trim(preg_replace('/\s+/u', ' ', $paragraph) ?? '');
            foreach ($paragraph === '' ? [] : preg_split('/(?<=[.!?])\s+/u', $paragraph) as $sentence) {
                $line = '';
                foreach (explode(' ', $sentence) as $word) {
                    // A word longer than a line, such as a run of symbols, is cut on a character boundary.
                    while (strlen($word) > self::LINE_BYTES) {
                        if ($line !== '') {
                            $lines[] = $line;
                            $line = '';
                        }
                        $piece = mb_strcut($word, 0, self::LINE_BYTES, 'UTF-8');
                        $lines[] = $piece;
                        $word = substr($word, strlen($piece));
                    }
                    if ($line !== '' && strlen($line) + 1 + strlen($word) > self::LINE_BYTES) {
                        $lines[] = $line;
                        $line = '';
                    }
                    $line = $line === '' ? $word : $line . ' ' . $word;
                }
                if ($line !== '') {
                    $lines[] = $line;
                }
            }
        }
        if ($lines === []) {
            throw new InvalidArgumentException('The book has no text to read.');
        }

        return $lines;
    }

    /**
     * Checks the frozen fields shared by start() and restore() and returns them in their stored order.
     *
     * @throws InvalidArgumentException When a field is missing or out of range.
     */
    private static function identity(array $fields): array
    {
        foreach (['reading_id', 'narrator_id', 'definition_id'] as $id) {
            if (!is_string($fields[$id] ?? null) || preg_match(MessageRequest::REQUEST_ID_PATTERN, $fields[$id]) !== 1) {
                throw new InvalidArgumentException("The narrator book {$id} is invalid.");
            }
        }
        $batch = $fields['lines_per_batch'] ?? null;
        if (($fields['format'] ?? null) !== self::FORMAT
            || !is_int($fields['book_id'] ?? null) || $fields['book_id'] < 1
            || !is_string($fields['text_hash'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $fields['text_hash']) !== 1
            || !is_int($fields['line_count'] ?? null) || $fields['line_count'] < 1
            || !in_array($fields['mode'] ?? null, [self::MODE_AUTO, self::MODE_STOP], true)
            || !is_int($batch) || $batch < 1) {
            throw new InvalidArgumentException('The narrator book identity or cadence is invalid.');
        }

        return [
            'format' => self::FORMAT,
            'reading_id' => $fields['reading_id'],
            'book_id' => $fields['book_id'],
            'text_hash' => $fields['text_hash'],
            'line_count' => $fields['line_count'],
            'narrator_id' => $fields['narrator_id'],
            'definition_id' => $fields['definition_id'],
            'mode' => $fields['mode'],
            'lines_per_batch' => $batch,
        ];
    }
}
