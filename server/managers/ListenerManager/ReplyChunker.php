<?php

/**
 * Cuts an NPC reply into lines while it is still being generated, so each line can be voiced and sent as soon as it is ready.
 */
declare(strict_types=1);

namespace Chim\Managers\ListenerManager;

use Closure;

final class ReplyChunker
{
    // Built-in line lengths. ReplyLineLimits carries the values in use; callers may pass other limits.

    /**
     * Characters the first line of a reply needs before the end of a sentence can close it. Short enough that an
     * opening such as "Dangerous work, eh?" is voiced on its own instead of waiting for the next sentence, and long
     * enough that its audio outlasts the time the second line needs to be written and voiced.
     */
    public const FIRST_LINE_MIN_CHARACTERS = 15;

    /** Characters every later line needs: the game is already speaking, so these lines can be longer. */
    public const LATER_LINE_MIN_CHARACTERS = 120;

    /** A line or sentence longer than this many characters is cut at other punctuation. */
    public const MAX_SENTENCE_CHARACTERS = 200;

    /** A cut never leaves fewer characters than this before it, so a leading "Well," is not a line of its own. */
    public const MIN_CUT_CHARACTERS = 30;

    /**
     * Full stops, which can close any line: the period and the ellipsis, the CJK full stops (U+3002, U+FF61),
     * the danda and double danda of Devanagari and other Indic scripts (U+0964, U+0965) and the Arabic full stop (U+06D4).
     */
    private const FULL_STOPS = '.\x{2026}\x{3002}\x{FF61}\x{0964}\x{0965}\x{06D4}';

    /** Question and exclamation marks, which end a sentence but close only the first line: Latin, wide CJK (U+FF01, U+FF1F) and Arabic (U+061F). */
    private const QUESTION_MARKS = '!?\x{FF01}\x{FF1F}\x{061F}';

    /** The wide CJK sentence marks. Japanese and Chinese put no space after them, so they end a sentence without one. */
    private const WIDE_ENDS = '\x{3002}\x{FF61}\x{FF01}\x{FF1F}';

    /**
     * Closing quotes and brackets that stay with the sentence they close: the CJK corner, lenticular, tortoise shell,
     * angle and white brackets (U+300D to U+3019), and the wide parenthesis, square and curly brackets and quotes
     * (U+FF09, U+FF3D, U+FF5D, U+FF02, U+FF07).
     */
    private const CLOSING_MARKS = '"\'\x{00BB}\x{201D}\x{2019})\]\x{300D}\x{300F}\x{3011}\x{300B}\x{3009}\x{3015}\x{3017}\x{3019}'
        . '\x{FF09}\x{FF3D}\x{FF5D}\x{FF02}\x{FF07}';

    /** The Arabic question mark and full stop (U+061F, U+06D4), which may be written with no space before the next word. */
    private const ARABIC_ENDS = '\x{061F}\x{06D4}';

    /**
     * A sentence ends at a full stop, question mark or exclamation mark of any script, with any closing quotes or
     * brackets, before a space and the next word. A wide CJK mark, with any marks and closing brackets right after it,
     * also ends one without a space. Decimals such as 3.5 do not match, nor does an ellipsis inside a sentence written
     * without spaces. A quote closed by a bracket and followed by the quoting particle と or って (U+3068, or the small
     * U+3063 that starts って), as in 「はい。」と言った。, is part of the sentence that reports it, so it does not end one
     * there; any other word after the bracket starts a new sentence. An Arabic question mark or full stop, with any
     * closing quotes, also ends one without a space when an Arabic letter follows; it never takes in a CJK mark, and
     * the quoting particle rule is Japanese only. Waiting for the next letter or digit keeps the reply's last sentence
     * for finish(). The match is the space only, or nothing after a wide or Arabic mark.
     */
    private const SENTENCE_BREAK = '/(?:[' . self::FULL_STOPS . self::QUESTION_MARKS . '][' . self::CLOSING_MARKS . ']*\K\s+'
        . '|[' . self::WIDE_ENDS . '][' . self::FULL_STOPS . self::QUESTION_MARKS . self::CLOSING_MARKS . ']*+\K'
        . '(?!(?<=[' . self::CLOSING_MARKS . '])[\x{3068}\x{3063}])'
        . '|[' . self::ARABIC_ENDS . '][' . self::CLOSING_MARKS . ']*+\K(?=\p{Arabic})(?=\p{L}))'
        . '(?=[^\s\p{L}\p{N}]*[\p{L}\p{N}])/u';

    /**
     * Text that ends in a title such as "Mr." or "Dra.", in initials such as "J." or "J.R.R.", or in the German "z.B." or
     * "z. B.", whose period does not end the sentence.
     */
    private const ABBREVIATION_END = '/(?:^|[\s(\["\'\x{00AB}\x{201C}\x{2018}])(?:(?:\p{Lu}\.)+|z\.\s?B\.'
        . '|(?:Mr|Mrs|Ms|Dr|Dra|St|Sr|Sra|Jr|Mt|Prof|Gen|Capt|Lt|Sgt|Col|Rev|e\.g|i\.e)\.)$/u';

    /** Text that ends in "etc.", whose period does not end the sentence when a lowercase word follows. */
    private const ETC_END = '/(?:^|[\s(\["\'\x{00AB}\x{201C}\x{2018}])etc\.$/u';

    /** Text that ends in an ellipsis, which is a pause inside the sentence when a lowercase word follows. */
    private const ELLIPSIS_END = '/(?:\.\.\.|\x{2026})$/u';

    /** Text that ends in the "z." of "z. B.". */
    private const LOWERCASE_INITIAL_END = '/(?:^|[\s(\["\'\x{00AB}\x{201C}\x{2018}])z\.$/u';

    /** A lowercase letter at the search offset, so the word there continues the sentence before it. */
    private const LOWERCASE_START = '/\G\p{Ll}/u';

    /** The "B." of "z. B." at the search offset, or a "B" that ends the text so far. */
    private const INITIAL_START = '/\GB(?:\.|\z)/u';

    /** A piece that ends at a full stop, with its closing quote or bracket. Only these can close a later line by length. */
    private const PERIOD_END = '/[' . self::FULL_STOPS . '][' . self::CLOSING_MARKS . ']*$/u';

    /** A piece that ends at any sentence end, with its closing quote or bracket. These can close the first line. */
    private const SENTENCE_END = '/[' . self::FULL_STOPS . self::QUESTION_MARKS . '][' . self::CLOSING_MARKS . ']*$/u';

    /** Any letter or digit: text without one is not something the NPC can say on its own. */
    private const WORD_CHARACTER = '/[\p{L}\p{N}]/u';

    /**
     * Punctuation inside a sentence where a cut sounds natural. Before a space: comma, semicolon, colon, long dashes,
     * and the Arabic comma and semicolon (U+060C, U+061B). With or without one: the CJK comma (U+3001) and the wide
     * comma, semicolon and colon (U+FF0C, U+FF1B, U+FF1A).
     */
    private const CLAUSE_MARK = '/[,;:\x{2014}\x{2013}\x{060C}\x{061B}](?=\s)|[\x{3001}\x{FF0C}\x{FF1B}\x{FF1A}]/u';

    /** Text received that is not yet a complete sentence or a piece of one. */
    private string $buffer = '';
    /** The line being gathered. */
    private string $line = '';
    /** Who the line being gathered is spoken to. */
    private ?Listener $lineListener = null;
    /** What joins the line being gathered to its next piece: a space, or nothing when no space followed the sentence before. */
    private string $joiner = ' ';
    /** True when the next piece is the rest of a sentence that was cut. */
    private bool $sentenceContinues = false;
    /** How many lines have been closed so far. */
    private int $closedLines = 0;
    /** Whether the first line closed at the end of a whole sentence long enough to be said on its own. */
    private bool $firstLineAtSentenceEnd = false;
    /** @var array{text: string, listener: Listener}|null Latest clean line, held so the reply can still end if the rest is removed. */
    private ?array $cleanTail = null;
    /** The length limits of this reply. */
    private readonly ReplyLineLimits $limits;

    /**
     * Creates a chunker for one reply.
     *
     * @param Closure(string, bool): Listener $pickListener Picks the listener of a sentence or piece; see ListenerRouter::listenerPicker().
     * @param ReplyLineLimits|null $limits Length limits for this reply; null uses the built-in lengths.
     * @param bool $protectLeadingNarration True to keep a narration pair that starts a sentence ("*She sighs. Then
     *                                      nods.* Fine.") whole: no sentence end or cut is taken inside it while it
     *                                      fits the maximum line length. False, the default, cuts as before.
     * @param (Closure(string): string)|null $cleanLine Cleans a complete line before it goes to playback.
     * @param (Closure(string): bool)|null $hasSpokenTail Tests whether buffered text already has words the cleaner cannot remove.
     * @param (Closure(string, int): string)|null $rewriteLine Rewrites a complete, cleaned line, given its index, before
     *     it goes to playback (the dialogue.reply.text hook). A rewritten line keeps no marked history.
     */
    public function __construct(
        private readonly Closure $pickListener,
        ?ReplyLineLimits $limits = null,
        private readonly bool $protectLeadingNarration = false,
        private readonly ?Closure $cleanLine = null,
        private readonly bool $keepMarkedHistory = false,
        private readonly ?Closure $hasSpokenTail = null,
        private readonly ?Closure $rewriteLine = null
    ) {
        $this->limits = $limits ?? new ReplyLineLimits();
    }

    /**
     * Adds newly received text and returns the lines it completed.
     *
     * The pieces of text can be split anywhere between characters.
     *
     * @return array<int, array{text: string, listener: Listener}>
     */
    public function feed(string $text): array
    {
        $this->buffer .= $text;
        $lines = [];
        $this->closeReadyPieces($lines);
        // When the next line already has unmarked speech, it can close playback even if an emote follows it.
        if ($this->cleanTail !== null && $this->hasSpokenTail !== null
            && ($this->hasSpokenTail)($this->line . ' ' . $this->buffer)) {
            $lines[] = $this->cleanTail;
            $this->cleanTail = null;
        }

        return $lines;
    }

    /**
     * Tells whether the first line may be sent before the reply is complete.
     *
     * True only when it closed at the end of a whole sentence (a full stop,
     * question mark or exclamation mark of any script) with at least the
     * first-line minimum of characters, and words.
     * A first line closed for another listener, by the length limit or at a
     * cut inside its sentence is false, so the caller waits for the whole
     * reply; the lines themselves stay the same.
     */
    public function firstLineMayGoEarly(): bool
    {
        return $this->firstLineAtSentenceEnd;
    }

    /**
     * Closes the reply and returns the lines still open.
     *
     * When feed() returned lines, this returns at least one more. A cleaner may
     * drop the ending, so it keeps one non-empty line available for finish().
     *
     * @return array<int, array{text: string, listener: Listener}>
     */
    public function finish(): array
    {
        $lines = [];
        $this->closeReadyPieces($lines, true);
        $rest = trim($this->buffer);
        $this->buffer = '';
        if ($rest !== '') {
            $this->addPiece($rest, false, $lines);
        }
        if ($this->line !== '') {
            $this->closeLine($lines);
        }
        if ($this->cleanTail !== null) {
            $lines[] = $this->cleanTail;
            $this->cleanTail = null;
        }

        return $lines;
    }

    /**
     * Takes every complete sentence, or forced piece of a long sentence, out of the buffer.
     *
     * A sentence that has passed the limit is cut as soon as its punctuation
     * is known, even if its end has not arrived yet, except in the first line:
     * that one is only ever closed once a whole sentence is known, so a long
     * first sentence is cut when its end arrives. A long sentence without any
     * punctuation keeps waiting for its end.
     *
     * @param array<int, array{text: string, listener: Listener}> $lines
     * @param bool $finishing True when the reply is complete, so nothing more can follow the buffer.
     */
    private function closeReadyPieces(array &$lines, bool $finishing = false): void
    {
        while (true) {
            $this->buffer = ltrim($this->buffer);
            // A leading direction stays together when a new playback line begins.
            $from = $this->protectLeadingNarration && $this->line === '' && !$this->sentenceContinues
                ? $this->leadingNarrationEnd($finishing) : 0;
            if ($from === null) {
                return;
            }
            // Once the buffered span outgrows a line, use normal sentence and clause limits.
            $holdLimit = $this->protectLeadingNarration && mb_strlen($this->buffer) <= $this->limits->max ? $this->limits->max : 0;
            $end = self::sentenceBreak($this->buffer, $finishing, $from, $holdLimit);
            $sentence = $end === null ? $this->buffer : substr($this->buffer, 0, $end[0]);
            $mayCut = $end !== null || $finishing || $this->closedLines > 0;
            $cut = $mayCut && mb_strlen($sentence) > $this->limits->max ? $this->findCut($sentence, $this->buffer, $from) : null;
            if ($cut !== null) {
                $this->addPiece(substr($sentence, 0, $cut), true, $lines);
                $this->buffer = substr($this->buffer, $cut);
                $this->joiner = ' ';
                continue;
            }
            if ($end === null) {
                return;
            }
            $this->addPiece($sentence, false, $lines);
            $this->buffer = substr($this->buffer, $end[0] + $end[1]);
            // Text written without spaces between its sentences is joined again without one.
            $this->joiner = $end[1] === 0 ? '' : ' ';
        }
    }

    /**
     * Returns the byte position where a narration pair at the start of the buffer ends, 0 when none is kept whole,
     * or null while one may still be kept whole and its end has not arrived.
     *
     * The pair and its end are InlineNarration::leadingPair()'s, attached punctuation included. It is kept whole
     * only when it fits: its characters, from the start of the buffer to that end, are at most the maximum line
     * length. While it is open the text received so far, without trailing spaces or a cut last character, is a
     * lower bound of that length, so once it passes the maximum the pair cannot fit and the usual rules apply at
     * once; a pair that would fit is waited for without taking any line out. Both depend only on the text, not on
     * how it was split. At the end of the reply a line break stands in for what can no longer follow, which
     * decides a pair closed at the very end; an opening asterisk that never closed gets the usual rules.
     */
    private function leadingNarrationEnd(bool $finishing): ?int
    {
        $pair = InlineNarration::leadingPair($finishing ? $this->buffer . "\n" : $this->buffer);
        if ($pair['end'] !== null) {
            return mb_strlen(substr($this->buffer, 0, $pair['end'])) <= $this->limits->max ? $pair['end'] : 0;
        }
        if (!$pair['open'] || $finishing) {
            return 0;
        }
        $received = $this->buffer;
        for ($i = 0; $i < 3 && !mb_check_encoding($received, 'UTF-8'); $i++) {
            $received = substr($received, 0, -1);
        }
        $received = preg_replace('/\h+\z/u', '', $received) ?? $received;

        return mb_strlen($received) <= $this->limits->max ? null : 0;
    }

    /**
     * Returns the byte position and length of the space after the first real sentence end, or null when none has arrived.
     *
     * The length is 0 after a wide CJK or Arabic mark that no space follows.
     * The period of a title or an initial ("Mr. Smith", "J. Smith") is not a sentence end, nor is "etc." or an
     * ellipsis before a lowercase word ("It's nothing... just tired"), nor the "z." of "z. B.". A "z." waits while only the "B" of the next word has arrived, so text split there gives the same lines as the whole text.
     *
     * @param bool $finishing True when the reply is complete, so a "B" after "z." can no longer gain its period.
     * @param int $from Byte position no sentence end may come before: the end of a narration pair kept whole. A
     *                  sentence end right at it, such as the attached period of "*nods*. Yes", still counts.
     * @param int $asteriskHoldLimit Characters an open single-asterisk span can defer a break, or zero to use normal breaks.
     * @return array{0: int, 1: int}|null
     */
    private static function sentenceBreak(string $text, bool $finishing = false, int $from = 0, int $asteriskHoldLimit = 0): ?array
    {
        // Search from the last character before $from, so only a mark that ends at or after it is found.
        $offset = $from;
        if ($offset > 0) {
            do {
                $offset--;
            } while ($offset > 0 && (ord($text[$offset]) & 0xC0) === 0x80);
        }
        while (preg_match(self::SENTENCE_BREAK, $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$space, $position] = $match[0];
            if ($asteriskHoldLimit > 0 && mb_strlen(substr($text, 0, $position)) <= $asteriskHoldLimit
                && InlineNarration::singleAsteriskOpen(substr($text, 0, $position))) {
                $next = $position + strlen($space);
                if ($next <= $position) {
                    $next = $position + 1;
                    $length = strlen($text);
                    while ($next < $length && (ord($text[$next]) & 0xC0) === 0x80) {
                        $next++;
                    }
                }
                $offset = $next;
                continue;
            }
            // The match waits for the next letter or digit, so the word after an ellipsis is known here.
            if ($space !== '' && preg_match(self::ELLIPSIS_END, substr($text, 0, $position)) === 1
                && preg_match(self::LOWERCASE_START, $text, $unused, 0, $position + strlen($space)) === 1) {
                $offset = $position + strlen($space);
                continue;
            }
            // Only a period can be that of a title, an initial or "etc."; a wide or Arabic mark never is.
            if ($space === '' || $text[$position - 1] !== '.') {
                return [$position, strlen($space)];
            }
            $before = substr($text, 0, $position);
            $offset = $position + strlen($space);
            // The match waits for the next letter or digit, so the word after "etc." is known here.
            $etcContinues = preg_match(self::ETC_END, $before) === 1
                && preg_match(self::LOWERCASE_START, $text, $unused, 0, $offset) === 1;
            if ($etcContinues || preg_match(self::ABBREVIATION_END, $before) === 1) {
                continue;
            }
            if (preg_match(self::LOWERCASE_INITIAL_END, $before) !== 1
                || preg_match(self::INITIAL_START, $text, $initial, 0, $offset) !== 1) {
                return [$position, strlen($space)];
            }
            if (!str_ends_with($initial[0], '.')) {
                // Only the "B" after "z." has arrived: its period, or the rest of a word, decides; at the end nothing can.
                return $finishing ? [$position, strlen($space)] : null;
            }
        }

        return null;
    }

    /**
     * Adds a sentence or piece to the current line and closes the line when the rules say so.
     *
     * A line is closed before a piece for another listener or one that would
     * pass the limit, and after a forced cut or at a sentence end once it is
     * long enough: any sentence end with words for the first line, a full
     * stop for the later ones.
     *
     * @param bool $forcedCut True when this piece ends at a cut inside its sentence.
     * @param array<int, array{text: string, listener: Listener}> $lines
     */
    private function addPiece(string $piece, bool $forcedCut, array &$lines): void
    {
        // A stray mark such as "!" belongs to the line before it, and is dropped if that line has already gone.
        if (preg_match(self::WORD_CHARACTER, $piece) !== 1 && ($this->line !== '' || $this->closedLines > 0)) {
            if ($this->line !== '') {
                $this->line .= $this->joiner . $piece;
            }

            return;
        }

        $listener = ($this->pickListener)($piece, $this->sentenceContinues);
        $this->sentenceContinues = $forcedCut;
        if ($this->line !== '' && ($listener !== $this->lineListener
            || mb_strlen($this->line . $this->joiner) + mb_strlen($piece) > $this->limits->max)) {
            $this->closeLine($lines);
        }
        $this->line = $this->line === '' ? $piece : $this->line . $this->joiner . $piece;
        $this->lineListener = $listener;

        if ($this->closedLines === 0) {
            $endsLine = preg_match(self::SENTENCE_END, $piece) === 1 && mb_strlen($this->line) >= $this->limits->firstLineMin
                && preg_match(self::WORD_CHARACTER, $this->line) === 1;
        } else {
            $endsLine = preg_match(self::PERIOD_END, $piece) === 1 && mb_strlen($this->line) >= $this->limits->laterLineMin;
        }
        if ($forcedCut || $endsLine) {
            $this->closeLine($lines, $endsLine);
        }
    }

    /**
     * Moves the current line to the finished lines.
     *
     * @param array<int, array{text: string, listener: Listener}> $lines
     * @param bool $atSentenceEnd True when the line closed at a sentence end by the rules of its position.
     */
    private function closeLine(array &$lines, bool $atSentenceEnd = false): void
    {
        $text = $this->cleanLine === null ? $this->line : ($this->cleanLine)($this->line);
        if ($text !== '') {
            if ($this->closedLines === 0) {
                $this->firstLineAtSentenceEnd = $atSentenceEnd;
            }
            $said = $this->rewriteLine === null ? $text : ($this->rewriteLine)($text, $this->closedLines);
            $line = ['text' => $said, 'listener' => $this->lineListener];
            if ($this->keepMarkedHistory && $text !== $this->line && $said === $text) {
                $line['marked_history'] = $this->line;
            }
            if ($this->cleanLine === null) {
                $lines[] = $line;
            } else {
                if ($this->cleanTail !== null) {
                    $lines[] = $this->cleanTail;
                }
                $this->cleanTail = $line;
            }
            $this->closedLines++;
        }
        // A cleaned-away line never takes a playback slot or creates a dialogue event.
        $this->line = '';
        $this->lineListener = null;
    }

    /**
     * Returns the byte position just after the best punctuation mark, or null when there is none.
     *
     * The best mark is the last one inside the limit, which keeps the line as
     * long as allowed; without one, it is the first mark after the limit.
     * There is no cut until a letter or digit has arrived after the mark, so
     * the words after a cut are always still to come.
     *
     * @param string $buffer Everything received after the start of the sentence, its end included.
     * @param int $from Byte position no cut may come before: the end of a narration pair kept whole, itself a
     *                  cut when it leaves at least the minimum cut length.
     */
    private function findCut(string $sentence, string $buffer, int $from = 0): ?int
    {
        preg_match_all(self::CLAUSE_MARK, $sentence, $marks, PREG_OFFSET_CAPTURE);
        // The end of a narration kept whole fits the limit, so it can be cut at like a mark, and before one past the limit.
        $best = $from > 0 && mb_strlen(substr($sentence, 0, $from)) >= $this->limits->minCut ? $from : null;
        foreach ($marks[0] as [$mark, $offset]) {
            $end = $offset + strlen($mark);
            if ($end < $from) {
                continue;
            }
            $characters = mb_strlen(substr($sentence, 0, $end));
            if ($characters > $this->limits->max) {
                $best ??= $end;
                break;
            }
            if ($characters >= $this->limits->minCut) {
                $best = $end;
            }
        }

        if ($best === null || preg_match(self::WORD_CHARACTER, substr($buffer, $best)) !== 1) {
            return null;
        }
        return $best;
    }
}
