<?php

/** Separates known delivery directions from dialogue while keeping ordinary asides intact. */
declare(strict_types=1);

namespace Chim\Drivers\Tts;

final class DeliveryCues
{
    // Emotions Inworld documents as delivery tags.
    public const EMOTIONS = ['happy', 'sad', 'calm', 'angry', 'surprised', 'fearful', 'disgusted'];
    // Emotions the dialogue model often uses, mapped to the closest documented one.
    private const EMOTION_MAP = [
        'aroused' => 'happy',
        'arousal' => 'happy',
        'adoring' => 'happy',
        'adoration' => 'happy',
        'affectionate' => 'happy',
        'playful' => 'happy',
        'amused' => 'happy',
        'devoted' => 'calm',
        'devotion' => 'calm',
        'joy' => 'happy',
        'joyful' => 'happy',
        'anxious' => 'fearful',
        'nervous' => 'fearful',
        'worried' => 'fearful',
        'scared' => 'fearful',
        'resentful' => 'angry',
        'offended' => 'angry',
        'grieving' => 'sad',
        'disappointed' => 'sad',
    ];
    public const NON_VERBAL_TAGS = ['breathe', 'clear_throat', 'cough', 'laugh', 'sigh', 'yawn'];

    /** Normalizes a written cue or structured emotion to a supported delivery tag. */
    public static function emotion(string $name): ?string {
        return in_array($name, self::EMOTIONS, true) ? $name : (self::EMOTION_MAP[$name] ?? null);
    }

    /** Keep a direction-only line visible when there are no spoken words to display. */
    public static function display(string $source): string {
        $words = self::extract($source);

        return $words === '' ? $source : $words;
    }

    /** A cue alone can be displayed, but it has no words for the voice to read. */
    public static function isCueOnly(string $source): bool {
        return strpbrk($source, '([{*') !== false && trim(self::extract($source), " \t\r\n.,!?;:") === '';
    }

    /** Returns the spoken words and captures the first delivery tag for a voice that supports it. */
    public static function extract(string $source, ?string &$delivery = null): string {
        $delivery = '';
        $text = preg_replace_callback(
            '/\(([^()\r\n]{1,48})\)|\[([^\[\]\r\n]{1,48})\]|\{([^{}\r\n]{1,48})\}|\*([^*\r\n]{1,48})\*/u',
            static function (array $match) use (&$delivery): string {
                // Ignore paired emphasis for matching only. Unknown asides retain their original text.
                $cue = strtolower(trim(end($match)));
                if (str_starts_with($cue, '*') && str_ends_with($cue, '*')) {
                    $cue = trim(substr($cue, 1, -1));
                }
                // Accept common modifiers on delivery cues without stripping a whole aside
                // just because it contains a word such as "quiet" or "laugh".
                $action = preg_replace('/^(?:quiet|soft|hushed|barely audible|softly|quietly) | (?:softly|quietly|gently|nervously|lightly|deeply)$/D', '', $cue);
                $style = match (true) {
                    preg_match('/^(?:whisper|whipser|murmur)(?:s|ing|ed)?$/D', $action) === 1,
                    in_array($cue, ['quiet', 'soft', 'quietly', 'softly', 'hushed', 'low voice', 'in a low voice',
                        'in a whisper', 'under breath', 'under her breath', 'under his breath'], true) => 'whispering',
                    preg_match('/^(?:laughs?|laughing|chuckles?|chuckling|giggles?|giggling)$/D', $action) === 1 => 'laughing',
                    preg_match('/^(?:smile|grin|pause|wink|nod|shrug|blush|smirk|sigh|gasp|groan|growl|moan|cough|yawn)(?:s|es)?$/D', $action) === 1,
                    $action === 'clears throat' => '',
                    default => self::emotion($cue),
                };
                if ($style === null || ($match[0][0] === '[' && in_array($cue, self::NON_VERBAL_TAGS, true))) {
                    return $match[0];
                }
                if ($delivery === '') {
                    $delivery = $style;
                }

                return ' ';
            },
            $source
        );
        // Delivery cues are gone now. Only approved sounds may precede a recipient note.
        if ($text !== null && str_contains($text, 'to ')) {
            $sounds = implode('|', self::NON_VERBAL_TAGS);
            $text = preg_replace('/^(\h*(?:\[(?:' . $sounds . ')\]\h*)*)\(\h*to \p{Lu}[\p{L} \'-]{0,40}\h*\)/u', '$1 ', $text);
        }
        if ($text === null || $text === $source) {
            return $source;
        }

        return trim((string) preg_replace(['/ +([,.!?;:])/', '/ {2,}/'], ['$1', ' '], $text));
    }
}
