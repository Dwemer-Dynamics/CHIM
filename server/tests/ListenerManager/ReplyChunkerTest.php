<?php

/**
 * Checks how a reply is cut into lines, both whole and while it is still arriving.
 */
declare(strict_types=1);

namespace Chim\Tests\ListenerManager;

use Chim\Managers\ListenerManager\Listener;
use Chim\Managers\ListenerManager\ListenerRouter;
use Chim\Managers\ListenerManager\ReplyChunker;
use Chim\Managers\ListenerManager\ReplyLineLimits;
use PHPUnit\Framework\TestCase;

final class ReplyChunkerTest extends TestCase
{
    /** Builds one sentence with the given number of one-letter words, so the character limit stays out of the way. */
    private static function sentence(int $words): string
    {
        return ucfirst(trim(str_repeat('a ', $words))) . '.';
    }

    /**
     * Cuts a whole text for one listener and returns the text of each line.
     *
     * @param ReplyLineLimits|null $limits The length limits to cut with; null uses the defaults.
     * @return array<int, string>
     */
    private static function cut(string $text, ?ReplyLineLimits $limits = null): array
    {
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]), $limits);

        return array_column(array_merge($chunker->feed($text), $chunker->finish()), 'text');
    }

    /** Short replies stay whole, even with several sentences. */
    public function testShortReplyStaysWhole(): void
    {
        $text = 'Fair enough. Keep an eye out, Varek!';

        self::assertSame([$text], self::cut($text));
    }

    /** After the first line, a question or exclamation does not close a line, however many words it has. */
    public function testOnlyAPeriodClosesALaterLineByLength(): void
    {
        $first = self::sentence(20);
        $text = ucfirst(trim(str_repeat('a ', 70))) . '? Really? Yes!';

        self::assertSame([$first, $text], self::cut("{$first} {$text}"));
    }

    /** The first line closes at the first sentence end of any kind once it has 15 characters. */
    public function testFirstLineClosesAtAnySentenceEndAfterFifteenCharacters(): void
    {
        $first = 'Hey! What do you want from me, stranger?';
        $rest = "I'm busy today. Come back later!";

        self::assertSame([$first, $rest], self::cut("{$first} {$rest}"));
    }

    /** A short opening such as "Ok." waits for more words, and a whole short reply is still said when it ends. */
    public function testShortOpeningWaitsAndShortReplyFlushesAtTheEnd(): void
    {
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));

        self::assertSame([], $chunker->feed('Ok. Fine. '));
        self::assertSame([], $chunker->feed('Go'));
        self::assertSame(['Ok. Fine. Go.'], array_column(array_merge($chunker->feed('.'), $chunker->finish()), 'text'));
    }

    /** The period of a title or an initial is not a sentence end, so it never closes a line. */
    public function testTitlesAndInitialsDoNotEndASentence(): void
    {
        $text = 'Yesterday I met the steward and Mr. Smith in town. Then J. R. Hollis came by with Dr. Vane, and we talked.';

        self::assertSame(['Yesterday I met the steward and Mr. Smith in town.',
            'Then J. R. Hollis came by with Dr. Vane, and we talked.'], self::cut($text));
    }

    /** "etc." before a lowercase word stays inside its sentence, but still ends one before a capital. */
    public function testEtcEndsASentenceOnlyBeforeACapital(): void
    {
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));
        $first = 'We sold swords, shields, helmets, gauntlets, etc. and then boots, belts, etc.';

        self::assertSame([], $chunker->feed('We sold swords, shields, helmets, gauntlets, etc. and then '));
        self::assertSame([$first], array_column($chunker->feed('boots, belts, etc. Then we left.'), 'text'));
        self::assertSame(['Then we left.'], array_column($chunker->finish(), 'text'));
    }

    /** An ellipsis before a lowercase word stays inside its sentence, but still ends one before a capital. */
    public function testEllipsisEndsASentenceOnlyBeforeACapital(): void
    {
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));

        self::assertSame([], $chunker->feed("Oh, it's nothing... just a long night\u{2026} "));
        self::assertSame(["Oh, it's nothing... just a long night\u{2026}"], array_column($chunker->feed('The Mare'), 'text'));
        self::assertTrue($chunker->firstLineMayGoEarly());
    }

    /** The last sentence only ever comes from finish(), even after trailing spaces or a stray mark. */
    public function testLastSentenceWaitsForFinish(): void
    {
        $first = self::sentence(20);
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));

        self::assertSame([$first], array_column($chunker->feed("{$first} Last words here.  !  "), 'text'));
        self::assertSame(['Last words here.  !'], array_column($chunker->finish(), 'text'));
    }

    /** A long first sentence is not cut at a comma before its end arrives; afterwards it is cut as usual. */
    public function testLongFirstSentenceIsCutOnlyOnceComplete(): void
    {
        $opening = str_repeat('a', 80) . ', ' . str_repeat('b', 100) . ',';
        $ending = str_repeat('c', 60) . ' and more.';
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));

        self::assertSame([], $chunker->feed("{$opening} {$ending}"));
        self::assertSame([$opening], array_column($chunker->feed(' Next'), 'text'));
        // The comma cut keeps the batch lines, but such a first line never goes out before the reply is complete.
        self::assertFalse($chunker->firstLineMayGoEarly());
        self::assertSame(["{$ending} Next"], array_column($chunker->finish(), 'text'));
    }

    /** A first line that closes at the end of a whole sentence of 15 characters or more may go out early. */
    public function testFirstLineAtASentenceEndMayGoEarly(): void
    {
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));

        self::assertSame(['Hey! What do you want from me, stranger?'],
            array_column($chunker->feed('Hey! What do you want from me, stranger? I am'), 'text'));
        self::assertTrue($chunker->firstLineMayGoEarly());
    }

    /** A short first line closed for another listener keeps its line, but waits for the whole reply. */
    public function testShortFirstLineAtAListenerSwitchDoesNotGoEarly(): void
    {
        $varek = new Listener('Varek', '00000014');
        $lydia = new Listener('Lydia', '0000A2C8');
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([$varek, $lydia]));

        $lines = $chunker->feed('Hm. Lydia, be on guard and watch the road behind us. And');

        self::assertSame(['Hm.'], array_column($lines, 'text'));
        self::assertFalse($chunker->firstLineMayGoEarly());
        self::assertSame(['Lydia, be on guard and watch the road behind us.', 'And'], array_column($chunker->finish(), 'text'));
    }

    /** A short first line closed because the next sentence would pass the limit also waits for the whole reply. */
    public function testShortFirstLineAtTheLimitDoesNotGoEarly(): void
    {
        $long = ucfirst(str_repeat('b', 196)) . '.';
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));

        self::assertSame(['Ok.', $long], array_column($chunker->feed("Ok. {$long} And"), 'text'));
        self::assertFalse($chunker->firstLineMayGoEarly());
    }

    /** Several closing quotes and brackets stay with their sentence end, and dotted initials never end one. */
    public function testClosingMarksAndDottedInitials(): void
    {
        $first = '(We heard her shout "Run, they are coming!")';
        $second = 'J.R.R. Hollis wrote it down for the steward, with the date.';
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));

        self::assertSame([$first], array_column($chunker->feed("{$first} {$second} And"), 'text'));
        self::assertTrue($chunker->firstLineMayGoEarly());
        self::assertSame(["{$second} And"], array_column($chunker->finish(), 'text'));
    }

    /** The first sentence end past the minimum closes the line, and the rest stays together. */
    public function testFirstPeriodPastTheMinimumClosesTheLine(): void
    {
        $first = 'Oh, hello there!';
        $second = "You've arrived just in time to help me stir the pot, so to speak. Life is just a stew, and you're the one holding the ladle today, aren't you? It's a lovely afternoon for a chat, don't you think?";

        self::assertSame([$first, $second], self::cut("{$first} {$second}"));
    }

    /** The first line closes at the first sentence end with 15 characters or more. */
    public function testFirstLineClosesAtPeriodAfterFifteenCharacters(): void
    {
        $first = self::sentence(4) . ' ' . self::sentence(4);
        $rest = self::sentence(2);

        self::assertSame([$first, $rest], self::cut("{$first} {$rest}"));
    }

    /** A sentence end before 15 characters does not close the line. */
    public function testFirstLineWaitsForEnoughCharacters(): void
    {
        $text = self::sentence(3) . ' ' . self::sentence(3) . ' Ok then?';

        self::assertSame([$text], self::cut($text));
    }

    /** Lines after the first need 120 characters. */
    public function testLaterLinesNeedOneHundredTwentyCharacters(): void
    {
        $first = self::sentence(30);
        $second = self::sentence(30) . ' ' . self::sentence(30);
        $tail = self::sentence(3);

        self::assertSame([$first, $second, $tail], self::cut("{$first} {$second} {$tail}"));
    }

    /** Questions in a row pass the limit without a period, so the line closes at the last one that fits. */
    public function testLineWithoutPeriodClosesBeforeTheLimit(): void
    {
        $first = self::sentence(20);
        $question = ucfirst(trim(str_repeat('word ', 19))) . '?';

        self::assertSame([$first, "{$question} {$question}", $question],
            self::cut("{$first} {$question} {$question} {$question}"));
    }

    /** A sentence with no end before the limit is cut at its last comma inside the limit. */
    public function testLongSentenceCutsAtLastPunctuationInsideLimit(): void
    {
        $opening = str_repeat('a', 80) . ', ' . str_repeat('b', 100) . ',';
        $ending = str_repeat('c', 60) . ' and more.';

        self::assertSame([$opening, $ending], self::cut("{$opening} {$ending}"));
    }

    /** A comma right at the start is skipped, and a mark after the limit is used instead. */
    public function testLeadingCommaIsNotACut(): void
    {
        $opening = 'Well, ' . str_repeat('x', 210) . ',';
        $ending = 'then we go.';

        self::assertSame([$opening, $ending], self::cut("{$opening} {$ending}"));
    }

    /** A long sentence without punctuation has nowhere to be cut. */
    public function testLongSentenceWithoutPunctuationStaysWhole(): void
    {
        $text = str_repeat('longword ', 30) . 'end.';

        self::assertSame([$text], self::cut($text));
    }

    /** A decimal point stays inside its sentence and a closing quote stays with the sentence it closes. */
    public function testDecimalsAndQuotesKeepTheirText(): void
    {
        // "It now costs 3." alone would be long enough for a first line, so a decimal taken as a sentence end would show.
        $first = 'It now costs 3.5 septims.';
        $second = self::sentence(20) . ' "' . self::sentence(60) . '"';

        self::assertSame([$first, $second, 'Bye.'], self::cut("{$first} {$second} Bye."));
    }

    /** Multibyte text is measured in characters and never cut inside one. */
    public function testMultibyteTextIsCutAtCharacters(): void
    {
        $opening = str_repeat("\u{00F1}", 150) . ',';
        $ending = str_repeat("\u{00E1}", 80) . '.';

        self::assertSame([$opening, $ending], self::cut("{$opening} {$ending}"));
    }

    /** A stray mark stays with the line before it. */
    public function testStrayPunctuationNeverBecomesALine(): void
    {
        $line = self::sentence(30);

        self::assertSame(['Short. !'], self::cut('Short. !'));
        self::assertSame(["{$line} !"], self::cut("{$line} !"));
    }

    /** A reply with no words is still delivered, so the NPC does not stay silent. */
    public function testReplyWithOnlyPunctuationIsOneLine(): void
    {
        self::assertSame(['...'], self::cut('...'));
    }

    /** Text received one character at a time, or in two pieces split anywhere, gives the same lines as the whole text. */
    public function testStreamedTextGivesTheSameLines(): void
    {
        $text = "Oh, hello! It is such a glorious afternoon here at the farm, don't you think? I was just admiring these "
            . "clouds, they look exactly like a warm, sugary sweetroll, and that reminds me of the time my neighbor's goat "
            . "got stuck in the apple tree trying to reach a treat just like that! I'm Nodie, and I'm simply delighted to "
            . 'meet you, though I must confess, I tend to forget which way is north, but goodness, isn\'t the world full of '
            . "wonders today? It costs 3.5 septims, \u{00F1}and\u{00FA} \u{2014} really. \u{201C}Mr. Smith said so!\u{201D} "
            . "Bye\u{2026} J. Hollis agrees.";
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));
        $lines = [];
        foreach (mb_str_split($text) as $character) {
            $lines = array_merge($lines, $chunker->feed($character));
        }
        $lines = array_merge($lines, $chunker->finish());

        $whole = self::cut($text);
        self::assertSame($whole, array_column($lines, 'text'));
        self::assertGreaterThan(1, count($lines));
        for ($split = 1; $split < mb_strlen($text); $split++) {
            $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));
            $pieces = array_merge($chunker->feed(mb_substr($text, 0, $split)), $chunker->feed(mb_substr($text, $split)), $chunker->finish());
            self::assertSame($whole, array_column($pieces, 'text'), "split at character {$split}");
        }
    }

    /** A finished line is returned as soon as the text after it starts, before the reply ends. */
    public function testLineIsReadyBeforeTheReplyEnds(): void
    {
        $line = self::sentence(30);
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));

        self::assertSame([], $chunker->feed($line));
        self::assertSame([$line], array_column($chunker->feed(' And'), 'text'));
        self::assertSame(['And'], array_column($chunker->finish(), 'text'));
    }

    /** A sentence naming someone else starts a new line, even if the line has few words. */
    public function testSentenceForAnotherListenerStartsANewLine(): void
    {
        $varek = new Listener('Varek', '00000014');
        $lydia = new Listener('Lydia', '0000A2C8');
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([$varek, $lydia]));

        $lines = array_merge($chunker->feed('Varek, mira esto que tengo. Lydia, deberias de ponerte en guardia.'), $chunker->finish());

        self::assertSame(['Varek, mira esto que tengo.', 'Lydia, deberias de ponerte en guardia.'], array_column($lines, 'text'));
        self::assertSame([$varek, $lydia], array_column($lines, 'listener'));
    }

    /** The rest of a cut sentence keeps its listener instead of moving to the next one in the rotation. */
    public function testRestOfACutSentenceKeepsItsListener(): void
    {
        $varek = new Listener('Varek', '00000014');
        $lydia = new Listener('Lydia', '0000A2C8');
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([$varek, $lydia]));
        $opening = str_repeat('a', 190) . ',';

        $lines = array_merge($chunker->feed("{$opening} and the rest of it."), $chunker->finish());

        self::assertSame([$opening, 'and the rest of it.'], array_column($lines, 'text'));
        self::assertSame([$varek, $varek], array_column($lines, 'listener'));
    }

    /** Limits without arguments are the chunker's constants, and a minimum above the cap counts as the cap. */
    public function testLimitsDefaultToTheConstantsAndStayWithinTheCap(): void
    {
        $defaults = new ReplyLineLimits();
        $clamped = new ReplyLineLimits(300, 400, 100, 150);
        $first = self::sentence(20);
        $later = self::sentence(30);
        $text = "{$first} {$later} {$later} Bye then?";

        self::assertSame([15, 120, 200, 30], [$defaults->firstLineMin, $defaults->laterLineMin, $defaults->max, $defaults->minCut]);
        self::assertSame([100, 100, 100, 100], [$clamped->firstLineMin, $clamped->laterLineMin, $clamped->max, $clamped->minCut]);
        // 40 characters close the first line; the later one closes at the period that reaches 121.
        self::assertSame([$first, "{$later} {$later}", 'Bye then?'], self::cut($text, $defaults));
    }

    /** A lower first-line minimum lets a short opening sentence be the first line. */
    public function testFirstLineMinimumSettingMovesTheFirstCut(): void
    {
        $text = 'Ok. Sure. Come back later, stranger!';

        self::assertSame([$text], self::cut($text));
        self::assertSame(['Ok.', 'Sure. Come back later, stranger!'], self::cut($text, new ReplyLineLimits(firstLineMin: 3)));
    }

    /** A lower later-line minimum closes the later lines at earlier periods. */
    public function testLaterLineMinimumSettingMovesTheLaterCuts(): void
    {
        $first = self::sentence(20);
        $short = self::sentence(15);
        $tail = self::sentence(3);
        $text = "{$first} {$short} {$short} {$tail}";

        self::assertSame([$first, "{$short} {$short} {$tail}"], self::cut($text));
        self::assertSame([$first, $short, $short, $tail], self::cut($text, new ReplyLineLimits(laterLineMin: 30)));
    }

    /** A lower cap closes a line of questions sooner and cuts a shorter sentence at its comma. */
    public function testLineCapSettingMovesTheCap(): void
    {
        $limits = new ReplyLineLimits(max: 60);
        $first = self::sentence(20);
        $question = 'Word word word word word?';
        $questions = "{$first} {$question} {$question} {$question}";
        $opening = str_repeat('a', 40) . ',';
        $ending = str_repeat('b', 40) . ' and more.';

        self::assertSame([$first, "{$question} {$question} {$question}"], self::cut($questions));
        self::assertSame([$first, "{$question} {$question}", $question], self::cut($questions, $limits));
        self::assertSame(["{$opening} {$ending}"], self::cut("{$opening} {$ending}"));
        self::assertSame([$opening, $ending], self::cut("{$opening} {$ending}", $limits));
    }

    /** A lower minimum cut lets a long sentence be cut right after a short opening. */
    public function testMinimumCutSettingAllowsAnEarlierCut(): void
    {
        $long = str_repeat('x', 210) . ',';
        $text = "Well, {$long} then we go.";

        self::assertSame(["Well, {$long}", 'then we go.'], self::cut($text));
        self::assertSame(['Well,', $long, 'then we go.'], self::cut($text, new ReplyLineLimits(minCut: 5)));
    }

    /** The wide CJK full stop, question mark and exclamation mark end a sentence with no space, and none is added. */
    public function testWideMarksEndASentenceWithoutASpace(): void
    {
        // U+3002 is the CJK full stop, U+FF1F the wide question mark and U+FF01 the wide exclamation mark.
        $first = str_repeat("\u{3042}", 30) . "\u{3002}";
        $question = str_repeat("\u{3044}", 10) . "\u{FF1F}";
        $exclamation = str_repeat("\u{3046}", 10) . "\u{FF01}";
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));

        self::assertSame([$first], array_column($chunker->feed($first . $question . $exclamation), 'text'));
        self::assertTrue($chunker->firstLineMayGoEarly());
        self::assertSame([$question . $exclamation], array_column($chunker->finish(), 'text'));
        // A wide question mark closes the first line too, and the halfwidth full stop (U+FF61) is a full stop.
        self::assertSame([str_repeat("\u{3044}", 30) . "\u{FF1F}", "\u{3048}\u{FF61}"],
            self::cut(str_repeat("\u{3044}", 30) . "\u{FF1F}\u{3048}\u{FF61}"));
    }

    /** Only a wide full stop closes a later line by length; wide question and exclamation marks do not. */
    public function testOnlyAWideFullStopClosesALaterLineByLength(): void
    {
        $first = str_repeat("\u{3042}", 30) . "\u{3002}";
        $statement = str_repeat("\u{3044}", 40) . "\u{3002}";
        $question = str_repeat("\u{3046}", 40) . "\u{FF1F}";
        $tail = "\u{3048}\u{3048}\u{3002}";

        self::assertSame([$first, $statement . $statement . $statement, $tail],
            self::cut($first . $statement . $statement . $statement . $tail));
        self::assertSame([$first, $question . $question . $question . $tail],
            self::cut($first . $question . $question . $question . $tail));
    }

    /** A run of wide marks and a closing corner bracket stay with their sentence, and an ellipsis inside one does not end it. */
    public function testWideMarkRunsBracketsAndEllipsisKeepTheirSentence(): void
    {
        // U+300C and U+300D are the corner brackets, U+2026 the ellipsis.
        $quoted = "\u{300C}" . str_repeat("\u{3042}", 30) . "\u{FF1F}\u{FF01}\u{300D}";
        $rest = "\u{305D}\u{308C}\u{3067}\u{3002}";
        $paused = "\u{3042}\u{306E}\u{2026}\u{2026}" . str_repeat("\u{3059}", 30) . "\u{3002}";

        self::assertSame([$quoted, $rest], self::cut($quoted . $rest));
        self::assertSame([$paused, $rest], self::cut($paused . $rest));
    }

    /** Every CJK closing bracket and wide quote stays with the sentence it closes. */
    public function testEveryWideClosingMarkStaysWithItsSentence(): void
    {
        $opening = str_repeat("\u{3042}", 30) . "\u{3002}";
        $rest = str_repeat("\u{3044}", 5) . "\u{3002}";
        $marks = ["\u{300D}", "\u{300F}", "\u{3009}", "\u{300B}", "\u{3011}", "\u{3015}", "\u{3017}", "\u{3019}",
            "\u{FF09}", "\u{FF3D}", "\u{FF5D}", "\u{FF02}", "\u{FF07}"];
        foreach ($marks as $mark) {
            self::assertSame([$opening . $mark, $rest], self::cut($opening . $mark . $rest), sprintf('U+%04X', mb_ord($mark)));
        }
    }

    /** A quote closed by a bracket and followed by と or って stays in the sentence that reports it; other words still start a new one. */
    public function testQuoteBeforeItsReportingVerbStaysInOneSentence(): void
    {
        // 「はい。」と言った。 and 「はい。」って。 report "yes"; after それで (hiragana) or 彼 (kanji) the quote is a sentence of its own.
        $opening = str_repeat("\u{3042}", 30);
        $quoted = "{$opening}\u{300C}\u{306F}\u{3044}\u{3002}\u{300D}";
        $reported = "{$quoted}\u{3068}\u{8A00}\u{3063}\u{305F}\u{3002}";
        $casual = "{$quoted}\u{3063}\u{3066}\u{3002}";
        $rest = "\u{305D}\u{308C}\u{3067}\u{3002}";
        $kanji = "\u{5F7C}\u{306F}\u{884C}\u{3063}\u{305F}\u{3002}";

        self::assertSame([$reported, $rest], self::cut($reported . $rest));
        self::assertSame([$casual, $rest], self::cut($casual . $rest));
        self::assertSame([$quoted, $rest], self::cut($quoted . $rest));
        self::assertSame([$quoted, $kanji], self::cut($quoted . $kanji));
    }

    /** The danda and double danda end a sentence as full stops. */
    public function testDandaEndsASentence(): void
    {
        // U+0964 is the danda and U+0965 the double danda; U+0915 is a Devanagari letter.
        $first = str_repeat("\u{0915}", 30) . "\u{0964}";
        $question = str_repeat("\u{0916}", 11) . '?';
        $statement = str_repeat("\u{0917}", 6) . "\u{0965}";
        $tail = "\u{0918}\u{0918}\u{0964}";
        $text = "{$first} {$question} {$statement} {$tail}";

        self::assertSame([$first, "{$question} {$statement} {$tail}"], self::cut($text));
        self::assertSame([$first, "{$question} {$statement}", $tail], self::cut($text, new ReplyLineLimits(laterLineMin: 15)));
    }

    /** The Arabic question mark closes the first line, and the Arabic full stop closes any line. */
    public function testArabicMarksEndASentence(): void
    {
        // U+061F is the Arabic question mark and U+06D4 the Arabic full stop; U+0628 and U+062A are Arabic letters.
        $question = str_repeat("\u{0628}", 30) . "\u{061F}";
        $statement = str_repeat("\u{062A}", 20) . "\u{06D4}";
        $tail = "\u{0628}\u{062A}\u{06D4}";
        $text = "{$question} {$statement} {$tail}";

        self::assertSame([$question, "{$statement} {$tail}"], self::cut($text));
        self::assertSame([$question, $statement, $tail], self::cut($text, new ReplyLineLimits(laterLineMin: 15)));
    }

    /** "Dra." and the "z." of "z. B." do not end a sentence; other lowercase initials do. */
    public function testSpanishTitleAndGermanInitialsDoNotEndASentence(): void
    {
        $fixtures = [
            [['Ya le entregamos el informe a la Dra.', ' Rivera. Puedes pasar.'], 'Ya le entregamos el informe a la Dra. Rivera.', 'Puedes pasar.'],
            [['Das kannst du auf verschiedene Arten machen, z.', ' B. zu Fuß. Komm mit.'],
                'Das kannst du auf verschiedene Arten machen, z. B. zu Fuß.', 'Komm mit.'],
        ];
        foreach ($fixtures as [[$opening, $rest], $first, $last]) {
            $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));

            self::assertSame([], $chunker->feed($opening));
            self::assertSame([$first], array_column($chunker->feed($rest), 'text'));
            self::assertTrue($chunker->firstLineMayGoEarly());
            self::assertSame([$last], array_column($chunker->finish(), 'text'));
        }
        // "z." waits while only "B" has arrived, then "B." keeps the sentence and "Bauer" ends it.
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));
        self::assertSame([], $chunker->feed('Das kannst du auf verschiedene Arten machen, z. B'));
        self::assertSame([], $chunker->feed('. zu Fuß'));
        self::assertSame(['Wir nehmen den Weg mit dem Schild z.', 'Bauer kommt mit.'],
            self::cut('Wir nehmen den Weg mit dem Schild z. Bauer kommt mit.'));
        self::assertSame(['Nimm für die lange Reise etwas mit, z.B. frisches Brot.', 'Komm.'],
            self::cut('Nimm für die lange Reise etwas mit, z.B. frisches Brot. Komm.'));
        // A "B" that ends the reply after "z." can no longer become "B.", so the "z." ends its sentence.
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));
        self::assertSame([], $chunker->feed('The last symbol on the map is lowercase z. B'));
        self::assertSame(['The last symbol on the map is lowercase z.', 'B'], array_column($chunker->finish(), 'text'));
        // Any other lowercase initial ends its sentence once the next word arrives, even when that word is an initial.
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));
        self::assertSame([], $chunker->feed('The last symbol on the map is lowercase x.'));
        self::assertSame(['The last symbol on the map is lowercase x.'], array_column($chunker->feed(' A.'), 'text'));
    }

    /** The Arabic question mark and full stop end a sentence with no space before an Arabic letter, and none is added. */
    public function testUnspacedArabicMarksEndASentence(): void
    {
        $question = 'هل يمكنك الانتظار عند بوابة المدينة؟';
        $answer = 'نعم، سأنتظر.';
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));

        self::assertSame([], $chunker->feed($question));
        self::assertSame([$question], array_column($chunker->feed($answer), 'text'));
        self::assertTrue($chunker->firstLineMayGoEarly());
        self::assertSame([$answer], array_column($chunker->finish(), 'text'));
        // U+06D4 closes a later line with no space; after a closing quote the Arabic letter still starts a new sentence.
        $statement = str_repeat("\u{062A}", 20) . "\u{06D4}";
        self::assertSame([$question, $statement, "\u{0628}\u{062A}\u{061F}\u{00BB}\u{0628}\u{06D4}"],
            self::cut($question . $statement . "\u{0628}\u{062A}\u{061F}\u{00BB}\u{0628}\u{06D4}", new ReplyLineLimits(laterLineMin: 15)));
        // Kana after an Arabic mark is not an Arabic word, and a CJK full stop after it still ends the sentence as CJK.
        self::assertSame([$question . "\u{3042}\u{3002}", "\u{3044}"], self::cut($question . "\u{3042}\u{3002}\u{3044}"));
        self::assertSame([str_repeat("\u{0628}", 30) . "\u{061F}\u{3002}", "\u{3044}"],
            self::cut(str_repeat("\u{0628}", 30) . "\u{061F}\u{3002}\u{3044}"));
    }

    /** A long sentence is also cut at the CJK comma, with no space, and at the Arabic comma before a space. */
    public function testLongSentenceCutsAtCjkAndArabicCommas(): void
    {
        // U+3001 is the CJK comma and U+060C the Arabic comma.
        $wideOpening = str_repeat("\u{3042}", 150) . "\u{3001}";
        $wideEnding = str_repeat("\u{3044}", 80) . "\u{3002}";
        $arabicOpening = str_repeat("\u{0628}", 150) . "\u{060C}";
        $arabicEnding = str_repeat("\u{062A}", 80) . "\u{06D4}";

        self::assertSame([$wideOpening, $wideEnding], self::cut($wideOpening . $wideEnding));
        self::assertSame([$arabicOpening, $arabicEnding], self::cut("{$arabicOpening} {$arabicEnding}"));
    }

    /** Text in several scripts, received one character at a time or split anywhere, gives the same lines as the whole text. */
    public function testStreamedMixedScriptTextGivesTheSameLines(): void
    {
        $text = str_repeat("\u{3042}", 30) . "\u{3002}\u{300C}" . str_repeat("\u{3044}", 10) . "\u{FF1F}\u{FF01}\u{300D}"
            . str_repeat("\u{3046}", 10) . "\u{2026}\u{2026}" . str_repeat("\u{3048}", 10) . "\u{3002} Then Mr. Smith and J. Hollis came by, "
            . 'e.g. for 3.5 septims. ' . str_repeat("\u{0915}", 30) . "\u{0964} " . str_repeat("\u{0916}", 5) . "\u{0965} "
            . str_repeat("\u{0628}", 30) . "\u{061F} " . str_repeat("\u{062A}", 5) . "\u{06D4} "
            . "La Dra. Rivera va a pie, z. B. zu Fu\u{00DF} jetzt. \u{0628}\u{062A}\u{061F}\u{0628}\u{06D4}\u{062A}\u{06D4} Bye.";
        $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));
        $lines = [];
        foreach (mb_str_split($text) as $character) {
            $lines = array_merge($lines, $chunker->feed($character));
        }
        $lines = array_merge($lines, $chunker->finish());

        $whole = self::cut($text);
        self::assertSame($whole, array_column($lines, 'text'));
        self::assertGreaterThan(1, count($whole));
        // The title, the initial, "e.g." and the decimal all stay inside one sentence.
        self::assertStringContainsString('Then Mr. Smith and J. Hollis came by, e.g. for 3.5 septims.', implode("\n", $whole));
        self::assertStringContainsString("La Dra. Rivera va a pie, z. B. zu Fu\u{00DF} jetzt.", implode("\n", $whole));
        for ($split = 1; $split < mb_strlen($text); $split++) {
            $chunker = new ReplyChunker((new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]));
            $pieces = array_merge($chunker->feed(mb_substr($text, 0, $split)), $chunker->feed(mb_substr($text, $split)), $chunker->finish());
            self::assertSame($whole, array_column($pieces, 'text'), "split at character {$split}");
        }
    }

    /** A later line that opens with emphasis is not held as a new direction. */
    public function testLaterEmphasisDoesNotWaitForANarrationPair(): void
    {
        $limits = new ReplyLineLimits(20, 20, 200, 10);
        $picker = (new ListenerRouter())->listenerPicker([new Listener('Varek', '00000014')]);
        $chunker = new ReplyChunker($picker, $limits, true);
        $first = $chunker->feed('*She nods.* Stay with me tonight please friend. *very');
        self::assertNotSame([], $first);
        $later = $chunker->feed('* important words follow here now.');
        $later = array_merge($later, $chunker->finish());
        self::assertNotSame([], $later);
        self::assertStringContainsString('*very*', implode(' ', array_column($later, 'text')));
    }
}
