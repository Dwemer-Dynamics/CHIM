<?php

/**
 * Separates the narration an NPC writes between asterisks ("*She sighs.* Fine.") from the words it says, in one
 * reply line, and gives the text each audience of the line needs: subtitle, speech, history, and the ordered
 * narrator and NPC parts. Also formats marked actions in the final voice text of player input.
 *
 * It only reads the line it is given. The narration setting, the asterisk options and whether the reply is
 * complete are passed in by the caller.
 *
 * UTF-8: text that is still arriving may stop inside a character; leadingPair() waits for the rest of that
 * character before it decides anything that depends on it. project() takes only complete logical lines of valid
 * UTF-8 and rejects anything else with an InvalidArgumentException, so it never shows or says broken text.
 */
declare(strict_types=1);

namespace Chim\Managers\ListenerManager;

use InvalidArgumentException;

final class InlineNarration
{
    /** Narration is neither shown nor said: its words are left out of the NPC's subtitle, speech and parts. */
    public const DISABLED = 'disabled';

    /** Narration is said by the narrator's voice, in its own parts before, between or after the NPC's words. */
    public const NARRATOR = 'narrator';

    /** Narration stays in the NPC's line, and the NPC's voice says it. */
    public const NPC = 'npc';

    /** Narration is shown, between asterisks, in the NPC's subtitle, but nobody says it. */
    public const TEXT_ONLY = 'text_only';

    /** Every mode this class knows. */
    public const MODES = [self::DISABLED, self::NARRATOR, self::NPC, self::TEXT_ONLY];

    /**
     * The emotes CHIM drops, marks and all, from what the NPC's voice says and shows when NPC asterisks are
     * stripped. Matching is case-sensitive so other marked words keep their emphasis.
     */
    private const KNOWN_EMOTES = [
        '*Smirks*', '*smirks*', '*smiles*', '*Smile*', '*smile*', '*winks*', '*wink*', '*smirk*', '*gasps*',
        '*chuckles*', '*giggles*', '*Giggles*', '*laughs*', '*gasp*', '*moans*', '*whispers*', '*moan*', '*pant*',
        '*cough*', '*hiccup*', '*whimper*', '*sigh*', '*sighs*', '*Sigh*', '*Sighs*',
    ];

    /**
     * One asterisk on each side of some words, with no space just inside either mark: "*nods*", "*She sighs. Then
     * nods.*". The opening mark may not follow a letter or digit and the closing one may not precede one, so "3*4*5"
     * stays literal. Doubled marks ("**bold**") never form such a pair.
     */
    private const TIGHT_PAIR = '/(?<![\p{L}\p{N}*])\*(?=[^\s*])([^*]*?[^\s*])\*(?![\p{L}\p{N}*])/u';

    /** Two asterisks on each side of some words, as Markdown writes bold: their words are kept, their marks are not said. */
    private const DOUBLE_PAIR = '/(?<!\*)\*\*(?=[^\s*])([^*]*?[^\s*])\*\*(?!\*)/u';

    /**
     * An asterisk that is neither between two letters or digits ("3*4", "x*y") nor between two spaces ("2 * 3"):
     * a mark left without its partner, which is not said and not shown in a stripped subtitle.
     */
    private const STRAY_MARK = '/\*(?!(?<=[\p{L}\p{N}]\*)[\p{L}\p{N}])(?!(?<=\s\*)\s)/u';

    /** Punctuation that ends a sentence and is written before a space: . ! ? and the ellipsis. */
    private const SPACED_SENTENCE_END = '.!?\x{2026}';

    /** Full-width punctuation that ends a sentence with no space after it: 。！？ */
    private const WIDE_SENTENCE_END = '\x{3002}\x{FF01}\x{FF1F}';

    /** Closing quotes and brackets that may follow a sentence end. */
    private const CLOSERS = '"\'\x{201D}\x{2019})\]\x{300D}\x{300F}';

    /** Punctuation written right after a closing asterisk that belongs to the narration, with or without a space after it. */
    private const SPACED_ATTACHED = '.!?,;:\-\x{2013}\x{2014}\x{2026}';

    /** Full-width punctuation written right after a closing asterisk that belongs to the narration: 、。，：；！？ */
    private const WIDE_ATTACHED = '\x{3001}\x{3002}\x{FF0C}\x{FF1A}\x{FF1B}\x{FF01}\x{FF1F}';

    /**
     * Punctuation written right after the closing asterisk ("*nods*. Yes.", "*nods*.Yes.", "*nods*... Yes.",
     * "*点头*。好。"), which belongs to the narration: the NPC's words start after it.
     */
    private const ATTACHED_PUNCTUATION = '/\G\h*[' . self::SPACED_ATTACHED . self::WIDE_ATTACHED . ']+/u';

    /** What can follow a closing asterisk at the end of text still arriving without deciding where the pair ends. */
    private const UNDECIDED_TAIL = '/\G\h*[' . self::SPACED_ATTACHED . self::WIDE_ATTACHED . ']*\z/u';

    /** Text still arriving that could yet start with a pair: nothing but space, or an opening mark with no partner. */
    private const OPENING = '/^\s*(?:\*(?:[^\s*][^*]*)?)?\z/u';

    /** A lone asterisk and a space at the start of a line, left over when a reply was cut inside its narration. */
    private const LEFTOVER_PREFIX = '/^\s*\*(?!\*)\s+/u';

    /** A line that opens with one tight asterisk and has no other: narration whose closing mark never came. */
    private const UNCLOSED_START = '/^\s*\*(?=[^\s*])[^*]*$/u';

    /** A line that ends at a sentence end, with any closing quotes or brackets. */
    private const SENTENCE_END = '/[' . self::SPACED_SENTENCE_END . self::WIDE_SENTENCE_END . '][' . self::CLOSERS . ']*\s*$/u';

    /** A character cut short at the end of text: the bytes a valid UTF-8 character starts with, without its last ones. */
    private const INCOMPLETE_CHARACTER = '/(?:[\xC2-\xDF]|\xE0[\xA0-\xBF]?|[\xE1-\xEC\xEE\xEF][\x80-\xBF]?|\xED[\x80-\x9F]?'
        . '|\xF0(?:[\x90-\xBF][\x80-\xBF]?)?|[\xF1-\xF3](?:[\x80-\xBF][\x80-\xBF]?)?|\xF4(?:[\x80-\x8F][\x80-\xBF]?)?)\z/';

    /**
     * Sets how narration is presented for one NPC reply.
     *
     * @param string $mode One of the MODES.
     * @param bool $stripNpcMarks True to show the NPC's own words in subtitles without their asterisks, and to drop
     *                            CHIM's known emotes ("*smiles*") from what the NPC's voice says and shows; narration
     *                            the subtitle shows as narration keeps its marks.
     * @param bool $preserveInContext True to keep the whole line, asterisks and narration included, in the history
     *                                text, emphasis and bold marks included; false to keep what the NPC's voice said.
     */
    public function __construct(
        private readonly string $mode,
        private readonly bool $stripNpcMarks = true,
        private readonly bool $preserveInContext = false
    ) {
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException("Unknown inline narration mode '{$mode}'.");
        }
    }

    /** Returns the mode given to this reply. */
    public function mode(): string
    {
        return $this->mode;
    }

    /**
     * Returns every presentation of one complete reply line.
     *
     * Narration is one tight asterisk pair at the start of the line, with any punctuation written right after its
     * closing mark. A later pair, including one that starts a sentence in a later chunk ("Stay close. *She nods.*"),
     * is emphasis: its words stay in the NPC's line. A pair inside a sentence ("I *really* mean it") is emphasis too.
     * The line is complete, so its end decides a pair that closes there; the narration at its start ends where
     * leadingPair() reports once anything follows the line. When the reply is complete, a line that opens with an
     * asterisk that never closes and ends at a sentence end is narration too. Before then nothing is guessed: such
     * a line is the NPC's words and "unclosed" is true, as leadingPair() is still open on it.
     *
     * - source: the line exactly as received.
     * - narration: the words of the leading direction, without marks or attached punctuation, or none.
     * - unclosed: true when the reply is not complete and the line opens with an asterisk that has not closed.
     * - subtitle: what is shown, direction and dialogue. speech: the NPC's own spoken words, direction excluded.
     * - context: the history text. With history on, the direction and the dialogue; with it off, only the dialogue.
     * - parts: the direction and the dialogue in order. audio is who can say the part, or none when it is only shown.
     *   history is the text that part may contribute, or empty when history does not keep it.
     *
     * @param string $line One complete logical line of valid UTF-8.
     * @param bool $final True when the reply is complete, so no later text can close an asterisk this line opened.
     * @return array{source: string, narration: list<string>, unclosed: bool, subtitle: string, speech: string,
     *     context: string, parts: list<array{role: 'narration'|'npc', audio: 'narrator'|'npc'|'none', subtitle: string, speech: string|null, history: string}>}
     * @throws InvalidArgumentException When the line is not valid UTF-8, including when it stops inside a character.
     */
    public function project(string $line, bool $final, bool $opening = true): array
    {
        if (preg_match('//u', $line) !== 1) {
            throw new InvalidArgumentException('Inline narration takes complete lines of valid UTF-8 only.');
        }
        [$segments, $unclosed] = self::segments($line, $final, $opening);

        $narration = [];
        $subtitles = [];
        $speeches = [];
        $parts = [];
        foreach ($segments as [$isNarration, $text, $attached]) {
            if (!$isNarration) {
                $subtitle = $this->npcSubtitle($text);
                $said = $this->npcSpoken($text);
                $subtitles[] = $subtitle;
                $speeches[] = $said;
                if ($this->mode !== self::DISABLED) {
                    // History keeps emphasis and bold when asked. Speech still drops the marks.
                    self::addPart($parts, 'npc', 'npc', $subtitle, $said, $this->preserveInContext ? self::tidy($text) : $said);
                }
                continue;
            }
            $shown = self::tidy($text);
            $said = self::spoken($text) . $attached;
            $marked = "*{$shown}*{$attached}";
            $narration[] = $shown;
            // Disabled drops the direction. A known emote is dropped from an NPC-voiced direction when marks are stripped.
            if ($this->mode === self::DISABLED
                || ($this->mode === self::NPC && $this->stripNpcMarks && in_array("*{$text}*", self::KNOWN_EMOTES, true))) {
                continue;
            }
            if ($this->mode === self::NARRATOR) {
                $subtitles[] = $marked;
                self::addPart($parts, 'narration', 'narrator', $marked, $said, $this->preserveInContext ? $marked : '');
            } elseif ($this->mode === self::NPC) {
                $subtitle = $this->stripNpcMarks ? $said : $marked;
                $subtitles[] = $subtitle;
                self::addPart($parts, 'narration', 'npc', $subtitle, $said, $this->preserveInContext ? $marked : '');
            } else {
                $subtitles[] = $marked;
                self::addPart($parts, 'narration', 'none', $marked, null, $this->preserveInContext ? $marked : '');
            }
        }

        $subtitle = self::join($subtitles);
        $speech = self::join($speeches);
        if ($this->mode === self::DISABLED) {
            self::addPart($parts, 'npc', 'npc', $subtitle, $speech, $this->preserveInContext ? self::tidy($line) : $speech);
        }

        return [
            'source' => $line,
            'narration' => $narration,
            'unclosed' => $unclosed,
            'subtitle' => $subtitle,
            'speech' => $speech,
            'context' => self::join(array_map(static fn (array $part): string => $part['history'], $parts)),
            'parts' => $parts,
        ];
    }

    /**
     * Tells whether text that is still arriving starts with a narration pair, and where it ends.
     *
     * It finds the pair as project() does at the start of a line. "open" is true while the text could still start
     * with one and does not yet show where it ends: nothing but space has arrived, an opening tight asterisk waits
     * for its partner, the partner is the last character received, only space or punctuation follows it, or the
     * text stops inside a UTF-8 character. "end" is the byte position just after the closing asterisk and any
     * punctuation attached to it once the pair is known; a sentence end before it is inside the narration. Both
     * are false and null when no such pair can start the text, which includes text that is not UTF-8 apart from
     * an unfinished last character. Once "end" or that "no" answer is given, no further text changes it. Nothing
     * here limits how long the pair may stay open: the caller's line length limits decide when to stop waiting.
     *
     * @return array{open: bool, end: int|null}
     */
    public static function leadingPair(string $text): array
    {
        $none = ['open' => false, 'end' => null];
        $open = ['open' => true, 'end' => null];
        if (preg_match('//u', $text) !== 1) {
            // Only an unfinished last character is waited on; any other broken byte can never become a pair.
            if (preg_match(self::INCOMPLETE_CHARACTER, $text, $tail) !== 1) {
                return $none;
            }
            // The cut character is the next one after what is kept, so whatever it would decide stays open.
            $text = substr($text, 0, -strlen($tail[0]));
            if (preg_match('//u', $text) !== 1) {
                return $none;
            }
        }

        $from = preg_match(self::LEFTOVER_PREFIX, $text, $prefix) === 1 ? strlen($prefix[0]) : 0;
        if (preg_match(self::TIGHT_PAIR, $text, $pair, PREG_OFFSET_CAPTURE, $from) === 1
            && self::isBlank(substr($text, $from, $pair[0][1] - $from))) {
            $closed = $pair[0][1] + strlen($pair[0][0]);
            // A letter, digit or asterisk still to come would undo the pair; more punctuation would join it.
            if (preg_match(self::UNDECIDED_TAIL, $text, $tail, 0, $closed) === 1) {
                return $open;
            }

            return ['open' => false, 'end' => self::boundary($text, $closed)];
        }

        return preg_match(self::OPENING, substr($text, $from)) === 1 ? $open : $none;
    }

    /**
     * Splits a line into narration and NPC words, and tells whether it opens with an asterisk not yet closed.
     *
     * Only a pair at the start of the line is narration. A pair after a sentence end stays in the dialogue,
     * so a direction cannot begin in a later chunk. A punctuation mark written right after the closing asterisk
     * goes with the direction.
     *
     * A line that is not the opening of the reply keeps a leading asterisk pair as emphasis.
     *
     * @return array{0: list<array{0: bool, 1: string, 2: string}>, 1: bool} The pieces as [is narration, text,
     *     attached punctuation], and the unclosed flag.
     */
    private static function segments(string $line, bool $final, bool $opening = true): array
    {
        if (!$opening) {
            return [self::isBlank($line) ? [] : [[false, $line, '']], false];
        }
        $position = preg_match(self::LEFTOVER_PREFIX, $line, $prefix) === 1 ? strlen($prefix[0]) : 0;
        if ($position === 0 && preg_match(self::UNCLOSED_START, $line) === 1) {
            // Only a complete reply can show that the closing asterisk will never come.
            if ($final && preg_match(self::SENTENCE_END, $line) === 1) {
                return [[[true, preg_replace('/^\s*\*/u', '', $line), '']], false];
            }

            return [self::isBlank($line) ? [] : [[false, $line, '']], !$final];
        }

        if (preg_match(self::TIGHT_PAIR, $line, $pair, PREG_OFFSET_CAPTURE, $position) === 1) {
            [$whole, $start] = $pair[0];
            $before = substr($line, $position, $start - $position);
            if (self::isBlank($before)) {
                $closed = $start + strlen($whole);
                $end = self::boundary($line, $closed);
                $attached = preg_replace('/^\h+/u', '', substr($line, $closed, $end - $closed)) ?? '';
                $rest = substr($line, $end);
                // A reply wrapped in one pair is narration, unless the text after its first sentence is spoken.
                if (self::isBlank($rest)) {
                    $salvaged = self::salvageWrappedReply($pair[1][0]);
                    if ($salvaged !== null) {
                        return [[[true, $salvaged[0], ''], [false, $salvaged[1], '']], false];
                    }
                }
                $segments = [[true, $pair[1][0], $attached]];
                if (!self::isBlank($rest)) {
                    $segments[] = [false, $rest, ''];
                }

                return [$segments, false];
            }
        }
        $rest = substr($line, $position);

        return [self::isBlank($rest) ? [] : [[false, $rest, '']], false];
    }

    /**
     * Returns the byte position where a narration closed at $closed ends: after any punctuation attached to it.
     */
    private static function boundary(string $text, int $closed): int
    {
        return preg_match(self::ATTACHED_PUNCTUATION, $text, $punctuation, 0, $closed) === 1
            ? $closed + strlen($punctuation[0])
            : $closed;
    }

    /**
     * Tells whether text holds nothing but spaces or line breaks, Unicode ones included.
     */
    private static function isBlank(string $text): bool
    {
        return preg_match('/^\s*$/u', $text) === 1;
    }

    /**
     * Returns the NPC's own words as its subtitle shows them: with or without their asterisks, as set.
     */
    private function npcSubtitle(string $text): string
    {
        return $this->stripNpcMarks ? $this->npcSpoken($text) : self::tidy($text);
    }

    /**
     * Returns the NPC's own words as its voice says them, without CHIM's known emotes when NPC marks are stripped.
     */
    private function npcSpoken(string $text): string
    {
        if ($this->stripNpcMarks) {
            $text = self::withoutKnownEmotes($text);
        }

        return self::spoken(preg_replace('/\([^()]*\)/u', '', $text) ?? $text);
    }

    /**
     * Removes CHIM's known emotes from one ordinary reply line and tidies the spaces they leave.
     *
     * Other asterisks stay. The line is not split into narration parts, and this does not decide
     * whether a direction is spoken. This is also the fallback for clients using the single-speech payload in an enabled mode.
     */
    public static function withoutKnownEmotes(string $text): string
    {
        $cleaned = preg_replace_callback(self::TIGHT_PAIR, static function (array $match): string {
            return in_array($match[0], self::KNOWN_EMOTES, true) ? '' : $match[0];
        }, $text);

        if ($cleaned === null || $cleaned === $text) {
            return $text;
        }
        if (!preg_match('/[\p{L}\p{N}]/u', $cleaned)) {
            return '';
        }

        $cleaned = ltrim($cleaned, " \t\n\r,;:");

        return self::tidy(preg_replace('/\h+([,.!?;:])/u', '$1', $cleaned) ?? $cleaned);
    }

    /** Detects a spoken word before any opening mark that could make it a removable aside. */
    public static function hasUnmarkedSpeech(string $text): bool
    {
        return preg_match('/^[^*()]*[\p{L}\p{N}]/u', $text) === 1;
    }

    /**
     * Drops stage directions and parenthetical asides from spoken-only replies.
     *
     * A leading direction that introduces the words, such as "*She sighs, then says,* 'Well?'", goes with their quotes.
     */
    public static function spokenOnly(string $text): string
    {
        $text = preg_replace('/\([^()]*\)/u', '', $text) ?? $text;
        // Drop leading directions and known emotes. A marked word inside dialogue still carries meaning.
        if (preg_match(self::TIGHT_PAIR, ltrim($text), $leading, PREG_OFFSET_CAPTURE) === 1 && $leading[0][1] === 0) {
            $direction = $leading[1][0];
            // Bare emphasis at a line boundary can carry meaning. Only a clear direction can be dropped.
            $introduces = preg_match('/\s(?:says?|adds?|asks?|mutters?|mumbles?|whispers?|replies|reply)\s*[,:]$/iu', $direction) === 1;
            if ($introduces || preg_match('/^(?:he|she|they)\s+\S+/iu', $direction) === 1
                || (preg_match('/\s+\p{L}/u', $direction) === 1 && preg_match(self::SENTENCE_END, $direction) === 1)) {
                $text = substr(ltrim($text), strlen($leading[0][0]));
                if ($introduces) {
                    $text = preg_replace('/^\s*(?:\'(.+)\'|"(.+)"|‘(.+)’|“(.+)”)\s*$/us', '$1$2$3$4', $text) ?? $text;
                }
            }
        }
        $said = self::spoken(self::withoutKnownEmotes($text));

        return preg_match('/[\p{L}\p{N}]/u', $said) === 1
            ? (preg_replace('/\h+([,.!?;:])/u', '$1', ltrim($said, " ,;:")) ?? $said)
            : '';
    }

    /**
     * Tells whether a single asterisk span is still open, ignoring Markdown bold marks.
     *
     * Literal multiplication and Markdown bold do not hold the line.
     */
    public static function singleAsteriskOpen(string $text): bool
    {
        $count = preg_match_all(self::STRAY_MARK, preg_replace(self::DOUBLE_PAIR, '$1', $text) ?? $text);

        return is_int($count) && ($count % 2) !== 0;
    }

    /** Applies the selected asterisk handling only to the original player line about to be synthesized. */
    public static function playerVoiceText(string $text, mixed $mode): string
    {
        if ($mode !== 'keep_words' && $mode !== 'skip_actions') {
            return $text;
        }
        if ($mode === 'skip_actions') {
            $text = preg_replace(self::TIGHT_PAIR, ' ', $text) ?? $text;
        }
        return self::spoken($text);
    }

    /** Normalizes the generated line for presentation while retaining allowed stage directions. */
    public static function respeechText(string $text, bool $allowDirection, ?string $speakerName = null): string
    {
        $text = str_replace(["\r", "\n"], ' ', $text);
        // An echoed wrapper encloses the spoken words, not a separate stage direction.
        if (preg_match('/^\s*\*\*\((.*)\)(?:\*\*)?\s*$/u', $text, $wrapped) === 1) {
            $text = $wrapped[1];
        }
        $text = $allowDirection ? self::parentheticalsToDirection($text) : self::stripLeadingRespeechNarration($text);
        if ($allowDirection) {
            $text = self::stripSpeakerPrefixAfterDirection($text, $speakerName);
        }
        $text = self::stripSpeakerPrefix($text, $speakerName);
        $text = $allowDirection ? self::parentheticalsToDirection($text) : self::stripLeadingRespeechNarration($text);

        return self::tidy($text);
    }

    /** Sends the words of allowed directions to TTS without narration or aside marks. */
    public static function respeechVoice(string $text, bool $allowDirection, ?string $speakerName = null): string
    {
        $text = self::respeechText($text, $allowDirection, $speakerName);

        return self::spoken(preg_replace('/\([^()]*\)/u', '', $text) ?? $text);
    }

    /**
     * Splits a fully wrapped reply after its first sentence when the rest is spoken dialogue.
     *
     * The cues are CHIM's. A wrapped line that stays narration, including one that only describes the scene, is left whole.
     *
     * @return array{0: string, 1: string}|null Narration sentence, then the spoken remainder.
     */
    private static function salvageWrappedReply(string $inner): ?array
    {
        $sentences = self::sentences($inner);
        if (count($sentences) < 2) {
            return null;
        }
        $narration = $sentences[0];
        $dialogue = trim(implode(' ', array_slice($sentences, 1)));
        if ($narration === '' || $dialogue === '' || !self::looksSpoken($dialogue)) {
            return null;
        }

        return [$narration, $dialogue];
    }

    /**
     * Splits text at a sentence end that is followed by a space, keeping an ellipsis inside its sentence.
     *
     * @return list<string>
     */
    private static function sentences(string $text): array
    {
        $parts = preg_split('/(?:(?<=[.!?])|(?<=。)|(?<=？)|(?<=！))(?<!\.\.)(?<!\.\.\.)\s+/u', trim($text));
        if (!is_array($parts)) {
            return [trim($text)];
        }
        $sentences = [];
        foreach ($parts as $part) {
            if (is_string($part) && trim($part) !== '') {
                $sentences[] = trim($part);
            }
        }

        return $sentences === [] ? [trim($text)] : $sentences;
    }

    /** Tells whether the remainder of a wrapped reply reads as a spoken line rather than more narration. */
    private static function looksSpoken(string $text): bool
    {
        $lead = preg_replace('/^[\s"\'\(\[\{]+/u', '', trim($text)) ?? trim($text);
        if ($lead === '') {
            return false;
        }
        if (preg_match('/\b(?:you|he|she|they)\s+(?:say|says|said|ask|asks|asked|reply|replies|replied|whisper|whispers|whispered|murmur|murmurs|murmured)\b/iu', $lead) === 1) {
            return false;
        }
        if (preg_match('/^(?:indeed|yes|no|of course|certainly|very well|as you wish|understood|ready|i am|i\'m|i will|i\'ll|i can|i cannot|i do|i did|i have|i\'ve|i understand|i obey|i serve|forgive me|thank you)\b/iu', $lead) === 1) {
            return true;
        }
        if (preg_match('/,\s*(?:my lord|milord|my lady|your majesty|your highness|my friend|sister|brother)\b/iu', $lead) === 1) {
            return true;
        }

        return preg_match('/\b(?:if i do say so myself|i suppose|i think|i know|i dare say)\b/iu', $lead) === 1;
    }

    /** Removes a leading generated direction, including an echoed autochat marker, until the spoken line remains. */
    private static function stripLeadingRespeechNarration(string $text): string
    {
        do {
            $previous = $text;
            if (preg_match('/^\s*\*\*\((.*)\)\*\*\s*$/su', $text, $matches) === 1
                || preg_match('/^\s*\*\*\((.*)\)\s*$/su', $text, $matches) === 1) {
                $text = $matches[1];
            }
            $text = preg_replace('/^\s*\*\*\([^)]*\)\*\*\s*/u', '', $text) ?? $text;
            $text = preg_replace('/^\s*\*\*\([^)]*\)\s*/u', '', $text) ?? $text;
            $text = preg_replace('/^\s*(?:(?:\([^)]*\))|(?:\*[^*]+\*))\s*/u', '', $text) ?? $text;
        } while ($text !== $previous);

        return $text;
    }

    /** Turns one or more leading parenthetical blocks into a single-asterisk direction. */
    private static function parentheticalsToDirection(string $text): string
    {
        if (preg_match('/^\s*((?:\([^)]*\)\s*)+)/u', $text, $matches) !== 1) {
            return $text;
        }
        preg_match_all('/\(([^)]*)\)/u', $matches[1], $blocks);
        $narration = [];
        foreach ($blocks[1] as $block) {
            if (is_string($block) && trim($block) !== '') {
                $narration[] = '*' . trim($block) . '*';
            }
        }
        $rest = preg_replace('/^\s*(?:\([^)]*\)\s*)+/u', '', $text) ?? '';
        if ($narration === []) {
            return ltrim($rest);
        }

        return trim(implode(' ', $narration) . ' ' . ltrim($rest));
    }

    /** Removes a speaker label that the model repeated after a leading direction. */
    private static function stripSpeakerPrefixAfterDirection(string $text, ?string $speakerName): string
    {
        if ($speakerName === null || $speakerName === '') {
            return $text;
        }
        $stripped = preg_replace(
            '/^(\s*(?:\*[^*]+\*\s*)+)' . preg_quote($speakerName, '/') . '\s*:\s*/iu',
            '$1',
            $text
        );

        return is_string($stripped) ? $stripped : $text;
    }

    /** Removes one leading speaker label. */
    private static function stripSpeakerPrefix(string $text, ?string $speakerName): string
    {
        if ($speakerName === null || $speakerName === '') {
            return $text;
        }
        $stripped = preg_replace('/^' . preg_quote($speakerName, '/') . '\s*:\s*/iu', '', $text);

        return is_string($stripped) ? $stripped : $text;
    }

    /**
     * Returns text as a voice says it: the words of asterisk pairs without their marks, and stray marks dropped.
     *
     * A literal asterisk, between two digits or letters or between two spaces, is kept.
     */
    private static function spoken(string $text): string
    {
        $text = preg_replace(self::DOUBLE_PAIR, '$1', $text);
        $text = preg_replace(self::TIGHT_PAIR, '$1', $text);

        return self::tidy(preg_replace(self::STRAY_MARK, '', $text));
    }

    /**
     * Returns text with its spaces trimmed and every run of spaces or line breaks made one space.
     */
    private static function tidy(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Joins the non-empty texts with one space.
     *
     * @param list<string> $texts
     */
    private static function join(array $texts): string
    {
        return implode(' ', array_filter($texts, static fn (string $text): bool => $text !== ''));
    }

    /**
     * Adds a part, or extends the last one when it has the same role and audio, so one direction stays one part.
     *
     * A part with nothing to show or say is not added. history is joined only when this part contributes any.
     *
     * @param list<array{role: 'narration'|'npc', audio: 'narrator'|'npc'|'none', subtitle: string, speech: string|null, history: string}> $parts
     * @param 'narration'|'npc' $role
     * @param 'narrator'|'npc'|'none' $audio
     * @param string|null $speech What the voice says; null when the part is only shown.
     */
    private static function addPart(array &$parts, string $role, string $audio, string $subtitle, ?string $speech, string $history): void
    {
        if ($subtitle === '' && ($speech ?? '') === '') {
            return;
        }
        $last = array_key_last($parts);
        if ($last !== null && $parts[$last]['role'] === $role && $parts[$last]['audio'] === $audio) {
            $parts[$last]['subtitle'] = self::join([$parts[$last]['subtitle'], $subtitle]);
            $parts[$last]['speech'] = $speech === null && $parts[$last]['speech'] === null
                ? null
                : self::join([$parts[$last]['speech'] ?? '', $speech ?? '']);
            $parts[$last]['history'] = self::join([$parts[$last]['history'], $history]);

            return;
        }
        $parts[] = ['role' => $role, 'audio' => $audio, 'subtitle' => $subtitle, 'speech' => $speech, 'history' => $history];
    }
}
