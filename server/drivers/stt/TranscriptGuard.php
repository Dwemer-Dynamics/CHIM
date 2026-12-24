<?php

/**
 * Checks a transcript before it is answered to the game: the echo guard and the filler filter.
 *
 * Both apply to open mic recordings only: a push-to-talk line was meant by the player. Both checks only
 * ever turn a transcript into an empty one, which the game
 * treats as "nothing heard"; neither changes words. Everything they read is
 * computed by the server from the recording and the stored history, never
 * taken from a client header.
 *
 * - Filler filter (speech.filler_filter): some speech models answer a short,
 *   near-silent recording with a stock phrase ("Thank you.", "Thanks for
 *   watching!"). A transcript that is only such a phrase is dropped when the
 *   recording holds less than FILLER_MAX_VOICED_SECONDS of voiced audio.
 * - Echo guard (speech.echo_guard): with speakers, the microphone can hear an
 *   NPC's voice. A transcript that matches an NPC line recorded in the same
 *   playthrough in the last ECHO_WINDOW_SECONDS is dropped.
 */
declare(strict_types=1);

namespace Chim\Drivers\Stt;

final class TranscriptGuard
{
    // NPC lines this recent (wall-clock seconds) are compared with the transcript.
    public const ECHO_WINDOW_SECONDS = 30;
    // At most this many recent NPC lines are compared.
    public const ECHO_MAX_LINES = 12;
    // A transcript needs this many words before it can count as an echo, so "Yes." never matches.
    public const ECHO_MIN_WORDS = 3;
    // A transcript found inside a longer NPC line needs this many words, so a common phrase such as
    // "I don't know" is never taken for an echo of "I don't know what you're talking about".
    public const ECHO_MIN_CONTAINED_WORDS = 5;
    // similar_text() percentage at or above which a whole transcript matches a line.
    public const ECHO_SIMILARITY = 80.0;
    // Recordings with less voiced audio than this may have their filler phrase dropped.
    public const FILLER_MAX_VOICED_SECONDS = 1.0;

    // A 20 ms frame is voiced when its RMS is at least this (about -40 dBFS of 16-bit full scale).
    private const VOICED_FRAME_RMS = 328.0;
    private const FRAME_SAMPLES = 320;

    /**
     * Normalised stock phrases, compared with the whole normalised transcript.
     *
     * @var list<string>
     */
    // Only text a player would not say as a whole line on its own. Short replies such as "Thank you" or
    // "Okay" are real lines and are never on this list.
    private const FILLERS = [
        'thanks for watching', 'thank you for watching', 'thanks for watching and see you next time',
        'please subscribe', 'subscribe', 'like and subscribe', 'you', 'uh', 'um', 'hmm', 'mm', 'the end',
        'subtitles by the amara org community', 'transcribed by', 'music', 'applause', 'silence', 'laughter',
    ];

    /**
     * Returns the transcript lowercased, with punctuation and brackets removed and spaces collapsed.
     */
    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = (string) preg_replace('/[^\p{L}\p{N}\s\']+/u', ' ', $text);
        $text = str_replace("'", '', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Returns the seconds of voiced audio in a canonical 16 kHz mono 16-bit WAV, counted in 20 ms frames.
     *
     * The body must already have passed SpeechWav::fromBytes().
     */
    public static function voicedSeconds(string $wav): float
    {
        $data = substr($wav, SpeechWav::HEADER_BYTES);
        $samples = intdiv(strlen($data), 2);
        $voicedFrames = 0;
        for ($start = 0; $start + self::FRAME_SAMPLES <= $samples; $start += self::FRAME_SAMPLES) {
            $frame = unpack('s' . self::FRAME_SAMPLES, $data, $start * 2);
            if ($frame === false) {
                break;
            }
            $sum = 0.0;
            foreach ($frame as $sample) {
                $sum += $sample * $sample;
            }
            if (sqrt($sum / self::FRAME_SAMPLES) >= self::VOICED_FRAME_RMS) {
                $voicedFrames++;
            }
        }

        return $voicedFrames * self::FRAME_SAMPLES / SpeechWav::SAMPLE_RATE;
    }

    /**
     * Tells whether the transcript is only a stock filler phrase from a recording with little voiced audio.
     */
    public static function isFiller(string $text, float $voicedSeconds): bool
    {
        $normalized = self::normalize($text);
        if ($normalized === '') {
            return true;
        }

        return $voicedSeconds < self::FILLER_MAX_VOICED_SECONDS && in_array($normalized, self::FILLERS, true);
    }

    /**
     * Tells whether the transcript repeats one of the given NPC lines.
     *
     * After normalising both, a transcript of ECHO_MIN_CONTAINED_WORDS or more words matches when it appears
     * inside the line as whole words, and a transcript of ECHO_MIN_WORDS or more matches when it is
     * ECHO_SIMILARITY percent similar to the line and of a similar length (0.6 to 1.6 times).
     *
     * @param list<string> $recentLines
     */
    public static function echoesLine(string $text, array $recentLines): bool
    {
        $transcript = self::normalize($text);
        $words = $transcript === '' ? 0 : count(explode(' ', $transcript));
        if ($words < self::ECHO_MIN_WORDS) {
            return false;
        }
        foreach ($recentLines as $line) {
            $candidate = self::normalize($line);
            if ($candidate === '') {
                continue;
            }
            // Whole words only, and only for a transcript long enough not to be a common phrase.
            if ($words >= self::ECHO_MIN_CONTAINED_WORDS && str_contains(' ' . $candidate . ' ', ' ' . $transcript . ' ')) {
                return true;
            }
            // A whole-line match: similar text of a similar length.
            $ratio = strlen($transcript) / max(1, strlen($candidate));
            similar_text($transcript, $candidate, $percent);
            if ($ratio >= 0.6 && $ratio <= 1.6 && $percent >= self::ECHO_SIMILARITY) {
                return true;
            }
        }

        return false;
    }
}
