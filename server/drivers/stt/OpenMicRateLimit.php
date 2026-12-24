<?php

/**
 * Caps how many open mic recordings reach the speech provider per minute (speech.open_mic.max_per_minute).
 *
 * The same sliding window, with its own file and a one-hour window, caps the NPC appearances described from new
 * portraits (Chim\Managers\VisionManager\PortraitAppearance).
 *
 * Open mic records whenever the game hears speech, so a noisy room could
 * otherwise send a paid provider a recording every few seconds. Push-to-talk
 * is never counted. The times of admitted recordings are kept in one small
 * JSON file under cache/, read and written under an exclusive lock, so two
 * requests never both take the last slot. Only times are stored: no audio,
 * text or client detail.
 */
declare(strict_types=1);

namespace Chim\Drivers\Stt;

use RuntimeException;

final class OpenMicRateLimit
{
    public const WINDOW_SECONDS = 60;

    /** $windowSeconds is how far back admitted times are counted; open mic counts the last minute. */
    public function __construct(private readonly string $file, private readonly int $windowSeconds = self::WINDOW_SECONDS)
    {
    }

    /** The limiter of this install, kept next to the speech lock. */
    public static function createDefault(): self
    {
        return new self(__DIR__ . '/../../cache/stt-open-mic.json');
    }

    /**
     * Admits one recording and returns true, or returns false when $limit recordings were admitted in the window.
     *
     * @throws RuntimeException When the file cannot be opened or locked.
     */
    public function admit(int $limit, ?float $now = null): bool
    {
        $now ??= microtime(true);
        $windowStart = $now - $this->windowSeconds;
        $handle = @fopen($this->file, 'c+');
        if ($handle === false) {
            throw new RuntimeException('The rate limit file cannot be opened.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('The rate limit file cannot be locked.');
            }
            try {
                $stored = json_decode((string) stream_get_contents($handle), true);
                $times = array_values(array_filter(
                    is_array($stored) ? $stored : [],
                    static fn (mixed $time): bool => (is_float($time) || is_int($time)) && $time > $windowStart && $time <= $now
                ));
                $admitted = count($times) < $limit;
                if ($admitted) {
                    $times[] = $now;
                }
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, (string) json_encode($times));
                fflush($handle);

                return $admitted;
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
