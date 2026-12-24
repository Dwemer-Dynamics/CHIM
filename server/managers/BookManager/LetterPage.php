<?php

/**
 * Draws a letter's text in handwriting on a note page, as a PNG the game shows in its book menu.
 *
 * The page (resources/letters/page.png) is transparent, because the game draws the
 * paper. A note in the game has one page that cannot be turned, so the whole letter
 * is always on it: the writing gets smaller until the text fits, and a letter that
 * never fits is refused. The picture is drawn
 * SCALE times larger than the game shows it, so small writing stays readable.
 * Nothing is stored; the plugin keeps the picture.
 */
declare(strict_types=1);

namespace Chim\Managers\BookManager;

use GdImage;
use InvalidArgumentException;
use RuntimeException;

final class LetterPage
{
    // The size the book menu shows the page at, and how much larger it is drawn.
    public const WIDTH = 371;
    public const HEIGHT = 471;
    public const SCALE = 3;
    // The plugin's own limits for a title and a text.
    public const MAX_TITLE_BYTES = 480;
    public const MAX_TEXT_BYTES = 16000;

    // The part of the page the writing may use, in shown pixels. The seal is below BOTTOM on the right.
    private const LEFT = 22;
    private const RIGHT = 349;
    private const TOP = 22;
    private const BOTTOM = 412;
    // Font sizes in points at the shown size: the normal one, the smallest tried and the step between them.
    private const FONT_SIZE = 14.0;
    private const MIN_FONT_SIZE = 3.0;
    private const FONT_STEP = 0.5;
    // Distances in font sizes: from the top of a line to its letters' base, between lines, and after a paragraph.
    private const ASCENT = 1.45;
    private const LINE_HEIGHT = 1.9;
    private const PARAGRAPH_GAP = 0.8;
    // Words are measured once at this size; their width grows with the font size.
    private const MEASURE_SIZE = 100.0;

    private const RESOURCES = __DIR__ . '/../../resources/letters/';
    // Everything the font cannot draw.
    private const UNDRAWABLE = '/[^\n\x{20}-\x{7E}\x{A0}-\x{12C}\x{12E}-\x{131}\x{134}-\x{137}\x{139}-\x{149}\x{14C}-\x{17E}'
        . '\x{1FC}-\x{1FF}\x{218}\x{219}\x{1E80}-\x{1E85}\x{1EF2}\x{1EF3}\x{2013}\x{2014}\x{2018}-\x{201A}\x{201C}-\x{201E}'
        . '\x{2020}-\x{2022}\x{2026}\x{2039}\x{203A}\x{20AC}\x{2122}\x{2212}]/u';

    /**
     * Returns the letter as PNG bytes.
     *
     * @throws InvalidArgumentException When the text is empty, too long or does not fit, or is written in letters the font does not have.
     * @throws RuntimeException When GD or a resource file is missing.
     */
    public static function draw(string $text): string
    {
        $paragraphs = self::paragraphs($text);
        $font = realpath(self::RESOURCES . 'GloriaHallelujah-Regular.ttf');
        if ($font === false || !extension_loaded('gd') || !(gd_info()['FreeType Support'] ?? false)) {
            throw new RuntimeException('Drawing a letter needs its font and the PHP GD extension with FreeType.');
        }

        // The first size whose lines end above BOTTOM is used, and the smallest one may go down beside the seal.
        $widths = [];
        for ($size = self::FONT_SIZE; $size > self::MIN_FONT_SIZE; $size -= self::FONT_STEP) {
            $lines = self::lines($paragraphs, $size, $font, $widths);
            if (self::TOP + end($lines)['base'] <= self::BOTTOM) {
                break;
            }
        }
        $lines = self::lines($paragraphs, $size, $font, $widths);
        if (self::TOP + end($lines)['base'] > self::HEIGHT - self::TOP / 2) {
            throw new InvalidArgumentException('The letter does not fit on its page.');
        }

        $page = self::emptyPage();
        $ink = imagecolorallocate($page, 0, 0, 0);
        foreach ($lines as $line) {
            $drawn = imagettftext(
                $page,
                $size * self::SCALE,
                0,
                self::LEFT * self::SCALE,
                (int) round((self::TOP + $line['base']) * self::SCALE),
                $ink,
                $font,
                $line['text'],
            );
            if ($drawn === false) {
                throw new RuntimeException('The letter could not be written on its page.');
            }
        }

        return self::encode($page);
    }

    /**
     * Cleans the text and splits it into paragraphs of words; an empty line is an empty paragraph.
     *
     * @return non-empty-list<list<string>>
     */
    private static function paragraphs(string $text): array
    {
        if (strlen($text) > self::MAX_TEXT_BYTES || !mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('The letter is too long or is not valid UTF-8.');
        }
        // Dashes, spaces and combined accents the font lacks have an equivalent it can draw.
        $text = class_exists(\Normalizer::class) ? (\Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text) : $text;
        $text = (string) preg_replace(['/\r\n?/', '/[\x{2010}\x{2011}]/u', '/[\t\x{2000}-\x{200A}\x{202F}]/u'], ["\n", '-', ' '], $text);
        // A letter in another alphabet cannot be drawn; a symbol such as an emoji is only left out.
        preg_match_all(self::UNDRAWABLE, $text, $missing);
        if (preg_match('/\p{L}/u', implode('', $missing[0])) === 1) {
            throw new InvalidArgumentException('The letter uses characters the handwriting font does not have.');
        }
        $text = trim((string) preg_replace(self::UNDRAWABLE, '', $text));
        if ($text === '') {
            throw new InvalidArgumentException('The letter has no text.');
        }
        // Several empty lines in a row count as one.
        $text = (string) preg_replace('/\n[ ]*(?:\n[ ]*)+/', "\n\n", $text);

        return array_map(
            static fn (string $paragraph): array => preg_split('/ +/', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            explode("\n", $text),
        );
    }

    /**
     * Breaks the paragraphs into lines for one font size; base is the line's distance from the top of the writing.
     *
     * @param non-empty-list<list<string>> $paragraphs
     * @param array<string, float> $widths Word widths already measured, filled here.
     * @return non-empty-list<array{text: string, base: float}>
     */
    private static function lines(array $paragraphs, float $size, string $font, array &$widths): array
    {
        $room = self::RIGHT - self::LEFT;
        $base = self::ASCENT * $size;
        $space = self::width(' ', $size, $font, $widths);
        $lines = [];
        foreach ($paragraphs as $words) {
            $line = '';
            $used = 0.0;
            foreach ($words as $word) {
                // A word wider than the whole line is cut into letters that are joined without spaces.
                $whole = self::width($word, $size, $font, $widths) <= $room;
                foreach ($whole ? [$word] : mb_str_split($word) as $index => $piece) {
                    $gap = $line !== '' && $index === 0 ? $space : 0.0;
                    $width = self::width($piece, $size, $font, $widths);
                    if ($line !== '' && $used + $gap + $width > $room) {
                        $lines[] = ['text' => $line, 'base' => $base];
                        $base += self::LINE_HEIGHT * $size;
                        [$line, $used, $gap] = ['', 0.0, 0.0];
                    }
                    $line .= ($gap > 0 ? ' ' : '') . $piece;
                    $used += $gap + $width;
                }
            }
            if ($line !== '') {
                $lines[] = ['text' => $line, 'base' => $base];
                $base += self::LINE_HEIGHT * $size;
            }
            $base += self::PARAGRAPH_GAP * $size;
        }

        return $lines;
    }

    /**
     * Returns how wide a word is at one font size, in shown pixels.
     *
     * @param array<string, float> $widths
     */
    private static function width(string $word, float $size, string $font, array &$widths): float
    {
        // Measured between two bars, so the space around the word's letters counts too.
        $widths['||'] ??= self::measure('||', $font);
        $widths[$word] ??= self::measure("|{$word}|", $font) - $widths['||'];

        return $widths[$word] * $size / self::MEASURE_SIZE;
    }

    /**
     * Measures a text at MEASURE_SIZE.
     */
    private static function measure(string $text, string $font): float
    {
        $box = imagettfbbox(self::MEASURE_SIZE, 0, $font, $text);
        if ($box === false) {
            throw new RuntimeException('The letter font could not be read.');
        }

        return (float) ($box[2] - $box[0]);
    }

    /**
     * Returns the empty page at its drawn size, with its transparency kept.
     */
    private static function emptyPage(): GdImage
    {
        $source = imagecreatefrompng(self::RESOURCES . 'page.png');
        $page = imagecreatetruecolor(self::WIDTH * self::SCALE, self::HEIGHT * self::SCALE);
        if ($source === false || $page === false) {
            throw new RuntimeException('The letter page could not be opened.');
        }
        imagealphablending($page, false);
        imagesavealpha($page, true);
        imagecopyresampled($page, $source, 0, 0, 0, 0, imagesx($page), imagesy($page), imagesx($source), imagesy($source));
        imagealphablending($page, true);

        return $page;
    }

    /**
     * Returns the picture as PNG bytes.
     */
    private static function encode(GdImage $page): string
    {
        ob_start();
        try {
            $encoded = imagepng($page, null, 9);
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$encoded || !is_string($bytes) || $bytes === '') {
            throw new RuntimeException('The letter could not be encoded as PNG.');
        }

        return $bytes;
    }
}
